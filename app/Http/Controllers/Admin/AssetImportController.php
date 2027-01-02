<?php

namespace App\Http\Controllers\Admin;

use App\Exports\AssetTemplateExport;
use App\Http\Controllers\Concerns\AuthorizesAssetChanges;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetBranchLocation;
use App\Models\AssetImportBatch;
use App\Models\Branch;
use App\Models\SystemLog;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Services\AssetBranchLocationService;
use App\Services\AssetTagGenerator;
use App\Services\BrokenAssetPhotos;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use App\Support\AssetImportHeaderMatcher;
use App\Support\AssetImportWorksheetSelector;
use App\Support\AssetTask;
use App\Support\CheckedImportFile;
use App\Support\ImportRowCheck;
use App\Services\AssetChangeApprovalService;
use App\Jobs\RunAssetImport;
use Illuminate\Http\UploadedFile;
use App\Support\ImportedPersonnelMatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Exceptions\NoTypeDetectedException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Imports assets from Excel and CSV files, and serves the import template. */
class AssetImportController extends Controller
{
    use AuthorizesAssetChanges;

    /**
     * Imports: a row whose personnel matches an employee assigns that employee (personal) through the
     * service, so the pivot row exists. An unmatched name stays as free text with no linked user and
     * releases the linked holder the asset had. importSpreadsheet() decides which rows keep their holders.
     */
    private function applyImportedPersonnel(Asset $asset, ?User $user, string $person, ?string $status, AccountabilityContext $ctx): void
    {
        $service = app(AssetAccountabilityService::class);
        if ($user) {
            $service->assign($asset, 'individual', [$user->id], $user->id, $ctx);

            return;
        }

        if ($asset->user_id || $asset->accountableUsers()->exists()) {
            $service->release($asset, 'unassigned', $ctx);
        }
        $asset->forceFill([
            'assigned_personnel' => $person !== '' ? $person : null,
            'asset_status' => $status,
        ])->save();
    }

    /** Asset column => the workbook headers that fill it. */
    private const IMPORT_CELLS = [
        'name' => ['name', 'asset name', 'asst name'],
        'branch' => ['branch'],
        'serial_no' => ['serial no.', 'serial no'],
        'model_no' => ['model no.', 'model no'],
        'color' => ['color'],
        'category' => ['category'],
        'classification' => ['asset classification', 'classification', 'noncurrent/supplies'],
        'department' => ['department'],
        'area' => ['area'],
        'supplier_name' => ['supplier'],
        'purchase_date' => ['date', 'purchased date', 'purchase date', 'purchase_date'],
        'warranty_expiration' => ['warranty expiration', 'warranty exp.', 'warranty exp', 'warranty date'],
        'condition' => ['condition'],
        'asset_status' => ['status', 'asset status', 'assigned personnel', 'assigned personel', 'assigned_personnel', 'assigned_personel', 'personnel', 'personel'],
        'unit_value' => ['unit value', 'value'],
        'qty' => ['qty', 'quantity'],
    ];

    /**
     * Counting masterlists have no asset tags, only a Sticker Code (A-1) and a T-Number (T-1). A row whose codes
     * and branch match an asset already in Purrtal gets that asset's tag, so importing the list again updates it.
     * Every code in the row must match, so a renumbered list never overwrites a different asset.
     * Rows with neither a tag nor a name are dropped.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function matchMasterlistRows(array $rows, ?string $defaultBranch): array
    {
        $cell = fn (array $row, string $key) => trim((string) ($row[$key] ?? ''));
        $key = fn (string $branch, string $sticker, string $tNumber) => mb_strtolower($branch.'|'.$sticker.'|'.$tNumber);
        $hasCodes = false;
        $kept = [];
        foreach ($rows as $row) {
            $tag = '';
            foreach (['tag', 'asset tag', 'assettag', 'asset_tag'] as $header) {
                $tag = $tag ?: $cell($row, $header);
            }
            if ($tag === '' && $cell($row, 'name') === '' && $cell($row, 'asset name') === '' && $cell($row, 'asst name') === '') {
                continue;
            }
            $row['__tagless'] = $tag === '';
            $hasCodes = $hasCodes || ($tag === '' && ($cell($row, 'sticker code') !== '' || $cell($row, 't-number') !== ''));
            $kept[] = $row;
        }
        if (! $hasCodes) {
            return $kept;
        }

        $known = [];
        Asset::query()
            ->where(fn ($query) => $query->whereNotNull('sticker_code')->orWhereNotNull('t_number'))
            ->orderBy('id')
            ->get(['id', 'asset_tag', 'branch', 'sticker_code', 't_number'])
            ->each(function (Asset $asset) use (&$known, $key) {
                $known[$key((string) $asset->branch, (string) $asset->sticker_code, (string) $asset->t_number)] ??= $asset->asset_tag;
            });

        foreach ($kept as &$row) {
            $sticker = $cell($row, 'sticker code');
            $tNumber = $cell($row, 't-number');
            if (! $row['__tagless'] || ($sticker === '' && $tNumber === '')) {
                continue;
            }
            $branch = $cell($row, 'branch') ?: (string) $defaultBranch;
            // New assets are saved under the branch name their tag stands for (GH becomes Greenhills).
            $code = AssetTagGenerator::codeForBranch($branch);
            $saved = $code ? self::branchFromAssetTag($code.'-', self::branchCodeMap()) : null;
            $tag = $known[$key($saved ?? $branch, $sticker, $tNumber)] ?? null;
            if ($tag !== null) {
                $row['tag'] = $tag;
            }
        }
        unset($row);

        return $kept;
    }

    public function importSpreadsheet(Request $request)
    {
        $this->authorizeAsset($request, AssetAccess::canDirectly($request->user(), AssetAccess::IMPORT));
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls', 'max:20480'],
            'fallback_branch' => self::branchRule(),
            'existing' => ['nullable', 'in:update,skip'],
            'skip_problems' => ['nullable', 'boolean'],
        ], self::FILE_MESSAGES);
        $file = $request->file('file');
        $options = ['existing' => $request->input('existing', 'update'), 'skip_problems' => $request->boolean('skip_problems')];
        $storedPath = $file->store('asset-imports', 'local');
        if (!is_string($storedPath)) {
            Log::error('Asset workbook could not be saved to private local storage.');

            return back()->withErrors(['file' => 'The workbook could not be saved. No assets were imported.']);
        }
        $hash = hash_file('sha256', $file->getRealPath());
        $task = (string) $request->input('background');
        // An approval replays the saved request and is itself in the background already (RunAssetApproval).
        $background = preg_match('/^[a-z0-9]{10,40}$/', $task) && ! $request->attributes->has('asset_change_request') && AssetTask::workerRunning();
        if ($background && AssetImportBatch::where(['file_hash' => $hash, 'status' => 'processing'])->where('created_at', '>', now()->subHour())->exists()) {
            return back()->withErrors(['file' => 'This file is already being imported. Wait for it to finish.']);
        }
        $batch = AssetImportBatch::create([
            'uploaded_by' => Auth::id(),
            'original_filename' => $file->getClientOriginalName(),
            'stored_path' => $storedPath,
            'file_hash' => $hash,
            'status' => 'processing',
        ]);
        $fallbackBranch = trim((string) $request->input('fallback_branch')) ?: null;

        if ($background) {
            AssetTask::put(Auth::id(), $task, ['type' => 'import', 'state' => 'queued', 'label' => $file->getClientOriginalName()]);
            RunAssetImport::dispatch(Auth::id(), $batch->id, $task, $fallbackBranch, $options);

            return back();
        }

        try {
            return back()->with('success', $this->runImport($batch, $file, $fallbackBranch, AccountabilityContext::fromRequest($request, 'import'), $request->attributes->get('asset_import_progress'), $options));
        } catch (\Throwable $e) {
            $batch->update(['status' => 'failed']);
            if (! $e instanceof UniqueConstraintViolationException && ! $e instanceof ValidationException) Log::error('Asset workbook import failed', ['exception' => $e]);

            return back()->withErrors(['file' => self::failureMessage($e)]);
        }
    }

    private const FILE_MESSAGES = [
        'file.required' => 'Choose an Excel or CSV file first.',
        'file.mimes' => 'This is not an Excel or CSV file, or it is empty or damaged. Open it in Excel, save it again as .xlsx, and try again.',
        'file.max' => 'The file is larger than 20 MB.',
        'file.uploaded' => 'The file did not arrive completely. Check your connection and try again.',
    ];

    /** A chosen branch must be a real one. Without one, every row must name its own (ImportRowCheck). */
    private static function branchRule(): array
    {
        return ['nullable', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) {
            if (is_string($value) && filled($value) && ! AssetTagGenerator::codeForBranch(trim($value))) {
                $fail("\"{$value}\" is not a branch in Purrtal. Choose one from the list.");
            }
        }];
    }

    /** What importing this file would do, without saving anything: the rows to correct, and the saved assets it would change. */
    public function check(Request $request)
    {
        abort_unless(AssetAccess::allows($request->user(), AssetAccess::IMPORT), 403);
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls', 'max:20480'],
            'fallback_branch' => self::branchRule(),
        ], self::FILE_MESSAGES);
        $file = $request->file('file');
        try {
            $result = $this->checkFile($file, trim((string) $request->input('fallback_branch')) ?: null);
        } catch (\Throwable $e) {
            if (! $e instanceof ValidationException) Log::warning('Asset workbook could not be checked', ['exception' => $e]);
            throw ValidationException::withMessages(['file' => self::failureMessage($e)]);
        }

        // Kept, so the import does not send the file a second time over mobile data.
        return response()->json($result + ['checked' => CheckedImportFile::keep($request->user(), $file)]);
    }

    /** @return array{created: int, updated: int, same: int, changes: list<array>, problems: list<array>, problem_count: int, warnings: list<string>, notes: list<string>} */
    public function checkFile(UploadedFile $file, ?string $fallbackBranch): array
    {
        $timeLimit = (int) ini_get('max_execution_time');
        if ($timeLimit > 0 && $timeLimit < 300) set_time_limit(300);
        [$rows, $headers, $workbookBranch, $notes] = $this->readRows($file, $fallbackBranch);
        $problems = $this->rowProblems($rows, $workbookBranch);
        $plan = $this->saveRows(array_filter($rows, fn ($row) => ! isset($problems[$row['__row']])), $headers, $workbookBranch, null, null, null, ['existing' => 'update']);

        return [
            'created' => $plan['created'], 'updated' => count($plan['changes']), 'same' => $plan['updated'] - count($plan['changes']),
            'changes' => array_slice($plan['changes'], 0, 100),
            'problems' => array_slice(array_values($problems), 0, 200), 'problem_count' => count($problems),
            'warnings' => self::rowWarnings($plan['warnings']),
            'notes' => $notes,
        ];
    }

    /**
     * Rows that can be saved, but not as the file says.
     *
     * @param  array<string, array<int, string>>  $warnings
     * @return list<string>
     */
    private static function rowWarnings(array $warnings): array
    {
        $rows = function (array $found, bool $typed = true): string {
            $shown = array_map(fn ($row, $value) => $typed ? "row {$row} (\"{$value}\")" : "row {$row}", array_keys($found), $found);

            return count($found).' row(s): '.self::shortList($shown).'.';
        };

        return array_values(array_filter([
            $warnings['name'] ? 'No name, so the asset is saved as "Unnamed Asset", in '.$rows($warnings['name'], false) : null,
            $warnings['date'] ? 'The date is not a full date, so it is not saved, in '.$rows($warnings['date']) : null,
            $warnings['person'] ? 'The person is not found among the employees, so the name is saved as text only, in '.$rows($warnings['person']) : null,
            $warnings['photo'] ? count($warnings['photo']).' broken asset(s) need a picture. Add them in Asset Entry, Submit Photo, after the import: '.self::shortList($warnings['photo']).'.' : null,
            $warnings['status'] ? 'The row names a person, so its status becomes Assigned, in '.$rows($warnings['status']) : null,
        ]));
    }

    /** In words for the person importing; the technical text is in the log. */
    public static function failureMessage(?\Throwable $e): string
    {
        return match (true) {
            $e instanceof UniqueConstraintViolationException => 'Someone else added an asset with the same tag during this import, so nothing was imported. Import the file again.',
            $e instanceof ValidationException => implode("\n", array_merge(...array_values($e->errors()))),
            $e instanceof HttpExceptionInterface && $e->getMessage() !== '' => $e->getMessage(),
            $e instanceof \PDOException => 'The database could not save this file, so nothing was imported. Try again, and tell IT if it happens again.',
            $e instanceof SpreadsheetException, $e instanceof NoTypeDetectedException, $e instanceof \ValueError => 'This file could not be read. It may be empty, damaged, locked with a password, or not a real Excel or CSV file. Open it in Excel, save it again as .xlsx, and try again.',
            default => 'The import stopped before it finished, so nothing was imported. Try again.',
        };
    }

    /**
     * Reads the workbook and saves its rows. Returns the summary shown to the user; throws when nothing was imported.
     *
     * @param  array{existing?: string, skip_problems?: bool}  $options  existing "skip" leaves assets that are already in Purrtal as they are
     */
    public function runImport(AssetImportBatch $batch, UploadedFile $file, ?string $fallbackBranch, AccountabilityContext $importCtx, ?callable $progress = null, array $options = []): string
    {
        // A masterlist can hold over a thousand rows, more than the usual 30 seconds allows.
        $timeLimit = (int) ini_get('max_execution_time');
        if ($timeLimit > 0 && $timeLimit < 300) set_time_limit(300);
        [$rows, $headers, $workbookBranch] = $this->readRows($file, $fallbackBranch);
        $problems = $this->rowProblems($rows, $workbookBranch);
        if ($problems && ! ($options['skip_problems'] ?? false)) {
            throw ValidationException::withMessages(['file' => 'Nothing was imported. Correct '.(count($problems) === 1 ? 'this row' : 'these '.number_format(count($problems)).' rows')." first:\n".ImportRowCheck::message($problems)]);
        }
        $rows = array_filter($rows, fn ($row) => ! isset($problems[$row['__row']]));
        // All or nothing.
        ['created' => $created, 'updated' => $updated, 'kept' => $kept, 'unmatched' => $unmatchedPersonnelCount, 'unreadDates' => $unreadDates, 'keptTeams' => $keptTeams, 'waitingTags' => $waitingTags, 'warnings' => $warnings]
            = DB::transaction(fn () => $this->saveRows($rows, $headers, $workbookBranch, $batch, $importCtx, $progress, $options));
        $batch->update(['created_count' => $created, 'updated_count' => $updated, 'status' => 'completed']);
        $message = "Import complete: {$created} created, {$updated} updated.";
        if ($kept > 0) {
            $message .= " {$kept} asset(s) already in Purrtal were left as they are.";
        }
        if ($problems) {
            $message .= ' Warning: '.count($problems)." row(s) were left out because they need to be corrected:\n".ImportRowCheck::message($problems);
        }
        if ($unmatchedPersonnelCount > 0) {
            $message .= " Warning: {$unmatchedPersonnelCount} row(s) had personnel names that could not be matched uniquely; those names were kept as text without an employee assignment.";
        }
        foreach (self::rowWarnings(['date' => [], 'person' => []] + $warnings) as $warning) {
            $message .= " Warning: {$warning}";
        }
        if ($unreadDates > 0) {
            $message .= " Warning: {$unreadDates} date(s) were not full dates (for example only a year), so they were not imported. Write the month, day and year.";
        }
        if ($keptTeams) {
            $message .= ' Warning: '.count($keptTeams).' shared asset(s) kept their current team because the file names other people: '.self::shortList($keptTeams).'. Use the Accountability editor to change them.';
        }
        if ($waitingTags) {
            $message .= ' Warning: '.count($waitingTags).' row(s) were skipped because their tag is waiting for photo approval: '.self::shortList($waitingTags).'.';
        }

        return $message;
    }

    /**
     * The rows of the masterlist by lower-case header, with their number in the file (__row), their branch and, when their
     * codes match a saved asset, its tag.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: list<string>, 2: ?string, 3: list<string>} rows, headers, branch of the file, notes
     */
    private function readRows(UploadedFile $file, ?string $fallbackBranch): array
    {
        $sheets = Excel::toArray(null, $file);
        $rows = [];
        $headers = [];
        $headerRowIndex = null;
        $workbookBranch = null;
        $sheetOrder = array_keys($sheets);
        if (in_array(strtolower($file->getClientOriginalExtension()), ['xls', 'xlsx'], true)) {
            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($file->getRealPath());
            $worksheetNames = $reader->listWorksheetNames($file->getRealPath());
            $sheetOrder = AssetImportWorksheetSelector::preferredOrder($worksheetNames, count($sheets));
        }

        // Some masterfiles have title, summary, and grouped-header rows before
        // the actual table. Find the sheet/row containing the asset columns.
        foreach ($sheetOrder as $sheetIndex) {
            $sheetRows = $sheets[$sheetIndex];
            foreach (array_slice($sheetRows, 0, 60, true) as $index => $candidate) {
                $candidateHeaders = array_map([self::class, 'normalizeImportHeader'], $candidate);
                if (AssetImportHeaderMatcher::isMasterlist($candidateHeaders)) {
                    $rows = $sheetRows;
                    $headers = $candidateHeaders;
                    $headerRowIndex = $index;
                    break 2;
                }
            }
        }

        if ($headerRowIndex === null) {
            abort(422, 'No masterlist header was found. Include an Asset Name/Name column and asset details such as Branch, Area or Serial No. Tags are generated automatically when omitted.');
        }

        // Use the workbook-level branch as the fallback for rows that do not
        // carry their own branch value (e.g. the Project Brave masterfile).
        foreach (array_slice($rows, 0, $headerRowIndex) as $metadataRow) {
            foreach ($metadataRow as $column => $value) {
                // The masterfile label is "Branch:" (with a colon) followed by the branch name in the next cell.
                if (rtrim(self::normalizeImportHeader($value), ' :') === 'branch') {
                    $workbookBranch = trim((string) ($metadataRow[$column + 1] ?? '')) ?: null;
                    break 2;
                }
            }
        }

        // The branch chosen for the file wins over the one in its title rows.
        $workbookBranch = $fallbackBranch ?: $workbookBranch;

        $branchNotes = [];
        $assocRows = [];
        foreach (array_slice($rows, $headerRowIndex + 1, null, true) as $index => $values) {
            $row = array_combine($headers, array_pad(array_slice($values, 0, count($headers)), count($headers), null));
            $row['__row'] = $index + 1;
            if ($fallbackBranch) {
                $own = trim((string) ($row['branch'] ?? ''));
                $row['branch'] = $named[$own] ??= self::rowBranch($own, $fallbackBranch);
                if ($own !== '' && $row['branch'] !== $own) $branchNotes[$own][] = $row['branch'];
            }
            $assocRows[] = $row;
        }
        $notes = [];
        foreach ($branchNotes as $own => $given) {
            $notes[] = "\"{$own}\" is not a branch in Purrtal, so ".count($given)." row(s) go to {$given[0]}.";
        }
        $rows = $this->matchMasterlistRows($assocRows, $workbookBranch);
        foreach ($rows as $row) {
            $quantity = ImportRowCheck::quantity(ImportRowCheck::cell($row, ['qty', 'quantity']));
            if ($quantity > ImportRowCheck::MANY_UNITS && $quantity <= ImportRowCheck::MOST_UNITS) {
                $notes[] = "Row {$row['__row']} has quantity {$quantity}, so it makes {$quantity} separate assets.";
            }
        }
        $ranges = [];
        $branchCodePattern = self::branchCodePattern();
        foreach ($rows as $row) {
            $tag = ImportRowCheck::cell($row, self::TAG_HEADERS);
            if ($units = self::tagRange($tag, $branchCodePattern)) {
                $ranges[] = "Row {$row['__row']} has the tag {$tag}, a range, so it makes ".count($units)." assets: {$units[0]} to ".end($units).'.';
            }
        }
        $notes = array_merge($notes, array_slice($ranges, 0, 10), count($ranges) > 10 ? [(count($ranges) - 10).' more row(s) have a range as their tag.'] : []);
        if ($repeated = self::repeatedSerials($rows)) {
            $first = array_key_first($repeated);
            $notes[] = "Serial number {$first} is on more than one asset (".implode(', ', array_slice($repeated[$first], 0, 3)).')'
                .(count($repeated) > 1 ? ', and so are '.(count($repeated) - 1).' other serial number(s)' : '').'. That is allowed: they stay separate assets.';
        }

        return [$rows, $headers, $workbookBranch, $notes];
    }

    /** @return array<string, list<string>> the rows and saved assets with the same serial number */
    private static function repeatedSerials(array $rows): array
    {
        $used = [];
        foreach ($rows as $row) {
            $serial = ImportRowCheck::cell($row, ['serial no.', 'serial no']);
            if (preg_match('/\d/', $serial)) {
                $used[mb_strtoupper($serial)][] = [mb_strtolower(ImportRowCheck::cell($row, self::TAG_HEADERS)), "row {$row['__row']}"];
            }
        }
        Asset::toBase()->whereNotNull('serial_no')->get(['serial_no', 'asset_tag'])->each(function ($asset) use (&$used) {
            $serial = mb_strtoupper(trim($asset->serial_no));
            $tag = mb_strtolower(trim($asset->asset_tag));
            // The saved asset the row is about has the same serial number, of course.
            if (isset($used[$serial]) && ! in_array($tag, array_column($used[$serial], 0), true)) {
                $used[$serial][] = [$tag, $asset->asset_tag];
            }
        });

        return array_map(fn ($uses) => array_column($uses, 1), array_filter($used, fn ($uses) => count($uses) > 1));
    }

    private const TAG_HEADERS = ['tag', 'asset tag', 'assettag', 'asset_tag'];

    private function rowProblems(array $rows, ?string $workbookBranch): array
    {
        $branchCodes = self::branchCodeMap();

        return ImportRowCheck::problems($rows, $workbookBranch, self::parseImportDate(...), fn (string $tag) => self::branchFromAssetTag($tag, $branchCodes));
    }

    /**
     * Saves the rows, or without a batch only works out what saving would do.
     *
     * @return array{created: int, updated: int, kept: int, unmatched: int, unreadDates: int, keptTeams: list<string>, waitingTags: list<string>, changes: list<array>, warnings: array<string, array<int, string>>}
     */
    private function saveRows(array $rows, array $headers, ?string $workbookBranch, ?AssetImportBatch $batch, ?AccountabilityContext $importCtx, ?callable $progress, array $options): array
    {
        $created = 0; $updated = 0; $kept = 0; $unmatchedPersonnelCount = 0;
        // What is saved differently from what the file says, by row number.
        $warnings = ['name' => [], 'date' => [], 'person' => [], 'status' => [], 'photo' => []];
        $unreadDates = 0; $keptTeams = []; $waitingTags = []; $changes = [];
        $branchCodes = self::branchCodeMap();
        $conditions = ImportRowCheck::conditions();
        $statuses = ImportRowCheck::statuses();
        $employees = User::query()->get(['id', 'name']);
        $accountability = app(AssetAccountabilityService::class);
        $tagsInReview = array_map('strtolower', AssetTagGenerator::waitingTags());
        // Remarks beside a "Verification Flag" column are the checker's notes about the list, not about the asset.
        $importRemarks = in_array('remarks', $headers, true) && ! in_array('verification flag', $headers, true);
        $expanded = $this->expandImportRows($rows, $workbookBranch);
        // Read once: a search through every asset, or every employee, for each row made big imports take minutes.
        $idsByTag = Asset::toBase()->pluck('id', 'asset_tag')->mapWithKeys(fn ($id, $savedTag) => [strtolower(trim($savedTag)) => $id])->all();
        $people = [];
        foreach (array_values($expanded) as $position => $row) {
            if ($progress && $position % 25 === 0) $progress($position, count($expanded));
            $tag = trim((string) ($row['tag'] ?? $row['asset tag'] ?? $row['assettag'] ?? $row['asset_tag'] ?? ''));
            $name = trim((string) ($row['name'] ?? $row['asset name'] ?? $row['asst name'] ?? ''));
            if ($tag === '' && $name === '') continue;
            if ($tag === '') {
                // The check lets no row without a known branch through, so its next number is known.
                $tag = app(AssetTagGenerator::class)->next((string) AssetTagGenerator::codeForBranch(trim((string) ($row['branch'] ?? '')) ?: $workbookBranch));
            }

            $savedId = $idsByTag[strtolower($tag)] ?? null;
            $asset = $savedId ? Asset::find($savedId) : null;
            $isNew = !$asset;
            if ($isNew && in_array(strtolower($tag), $tagsInReview, true)) {
                $waitingTags[] = $tag;
                continue;
            }
            if (! $isNew && ($options['existing'] ?? 'update') === 'skip') {
                $kept++;
                continue;
            }
            $rowBranch = trim((string) ($row['branch'] ?? ''));
            // An asset keeps its tag when it moves to another branch, so the tag only decides for new assets.
            $branch = $isNew
                ? (self::branchFromAssetTag($tag, $branchCodes) ?? $rowBranch ?: $workbookBranch)
                : self::importedBranch($asset, $rowBranch, $branchCodes);
            $person = '';
            foreach (['assigned personnel', 'assigned personel', 'assigned_personnel', 'assigned_personel', 'personnel', 'personel'] as $personnelKey) {
                $person = trim((string) ($row[$personnelKey] ?? ''));
                if ($person !== '') break;
            }
            $user = $person ? ($people[$person] ??= [ImportedPersonnelMatcher::match($person, $employees)])[0] : null;
            $before = $asset?->getAttributes();
            $holders = $isNew ? null : $accountability->holders($asset);
            // A shared asset belongs to its team, so a list of names never takes it away. One matched
            // person who is not in the team does: that is a transfer.
            $severalNames = str_contains($person, ',');
            $inTeam = $user && ! $severalNames && in_array($user->id, $holders['ids'] ?? [], true);
            $staysShared = $holders && $holders['type'] === 'shared' && $holders['ids']
                && (! $user || $severalNames || $inTeam);
            $keepHolder = ! $isNew && ($person === ''
                ? (filled($asset->assigned_personnel) || $holders['ids'])
                : $staysShared);
            if ($person !== '' && ! $user && ! $keepHolder) {
                $unmatchedPersonnelCount++;
                $warnings['person'][$row['__row']] = $person;
            }
            if ($name === '' && $isNew) $warnings['name'][$row['__row']] = $tag;
            $typedStatus = ImportRowCheck::cell($row, ['status', 'asset status']);
            $typedStatus = ImportRowCheck::option($statuses, $typedStatus) ?? $typedStatus;
            if ($person !== '' && ! $keepHolder && ! in_array(mb_strtolower($typedStatus), ['', 'new', 'assigned'], true)) {
                $warnings['status'][$row['__row']] = $typedStatus;
            }
            if ($person !== '' && $keepHolder && ! $inTeam
                && self::nameSet($person) !== self::nameSet($asset->accountableUsers->pluck('name')->implode(','))) {
                $keptTeams[] = $tag;
            }
            $importDate = function (array $cells) use ($row, &$unreadDates, &$warnings): ?string {
                foreach ($cells as $cell) {
                    $value = trim((string) ($row[$cell] ?? ''));
                    if ($value === '') continue;
                    $date = self::parseImportDate($value);
                    if ($date === null && ! ImportRowCheck::saysNothing($value)) {
                        $unreadDates++;
                        $warnings['date'][$row['__row']] = $value;
                    }

                    return $date;
                }

                return null;
            };
            $asset ??= new Asset();
            $values = [
                'name' => $name ?: 'Unnamed Asset', 'asset_tag' => $tag,
                'serial_no' => $row['serial no.'] ?? $row['serial no'] ?? null,
                'model_no' => $row['model no.'] ?? $row['model no'] ?? null,
                'color' => $row['color'] ?? null, 'category' => $row['category'] ?? null,
                'classification' => $row['asset classification'] ?? $row['classification'] ?? $row['noncurrent/supplies'] ?? null, 'department' => $row['department'] ?? null,
                'branch' => $branch, 'area' => $row['area'] ?? null, 'supplier_name' => $row['supplier'] ?? null,
                'purchase_date' => $importDate(self::IMPORT_CELLS['purchase_date']),
                'warranty_expiration' => $importDate(self::IMPORT_CELLS['warranty_expiration']),
                'condition' => ImportRowCheck::option($conditions, ImportRowCheck::cell($row, ['condition']) ?: 'Good') ?? 'Good',
                'asset_status' => $person ? 'Assigned' : ($typedStatus ?: 'New'),
                'qty' => ImportRowCheck::quantity(ImportRowCheck::cell($row, ['qty', 'quantity'])) ?? 1,
                'unit_value' => ImportRowCheck::price(ImportRowCheck::cell($row, isset($row['unit value']) ? ['unit value'] : ['value'])) ?? 0,
            ];
            foreach (['sticker_code' => 'sticker code', 't_number' => 't-number'] as $column => $header) {
                $code = trim((string) ($row[$header] ?? ''));
                if ($code !== '') $values[$column] = $code;
            }
            $remarks = $importRemarks ? trim((string) ($row['remarks'] ?? '')) : '';
            if ($remarks !== '') $values['remarks'] = $remarks;
            // Already in Purrtal: a missing, empty or unreadable cell keeps what is there.
            if (! $isNew) {
                foreach (self::IMPORT_CELLS as $column => $cells) {
                    $filled = array_filter($cells, fn ($cell) => trim((string) ($row[$cell] ?? '')) !== '');
                    if (! $filled || $values[$column] === null) unset($values[$column]);
                    // "TBA" is no reason to lose the price that is there.
                    elseif ($column === 'unit_value' && ImportRowCheck::saysNothing(ImportRowCheck::cell($row, $cells))) unset($values[$column]);
                }
            }
            if ($keepHolder) {
                unset($values['asset_status']);
            } elseif ($person === '' && mb_strtolower($values['asset_status'] ?? '') === 'assigned') {
                // Assigned means someone is accountable, and the row names nobody.
                if ($isNew) $values['asset_status'] = 'New';
                else unset($values['asset_status']);
            }
            $asset->fill($values);
            $asset->total_value = $asset->qty * $asset->unit_value;
            if (blank($asset->image_path) && BrokenAssetPhotos::becomesBroken($asset, $asset->condition)) $warnings['photo'][] = $tag;
            $movesTeam = $staysShared && $asset->isDirty(['branch', 'department']);
            if (! $batch) {
                $isNew ? $created++ : $updated++;
                if (! $isNew && $differences = self::differences($asset, $keepHolder ? null : ($user?->name ?? $person))) {
                    $changes[] = ['row' => $row['__row'], 'asset_tag' => $asset->asset_tag, 'name' => $asset->getOriginal('name'), 'changes' => $differences];
                }
                continue;
            }
            $asset->save();
            $idsByTag[strtolower($tag)] = $asset->id;
            if (! $keepHolder) {
                $this->applyImportedPersonnel($asset, $user, $person, $asset->asset_status, $importCtx);
            } elseif ($movesTeam) {
                try {
                    $accountability->assignTeam($asset, $asset->user_id, $importCtx);
                } catch (ValidationException) {
                    $keptTeams[] = $tag; // Nobody works there: the old team keeps it until IT decides.
                }
            }
            // Undoing the import needs the whole group, not only assets.user_id.
            if ($holders && $accountability->holders($asset) !== $holders) $before['__holders'] = $holders;
            $afterHash = hash('sha256', json_encode($asset->fresh()->getAttributes(), JSON_UNESCAPED_UNICODE));
            $batch->items()->create(['asset_id' => $asset->id, 'created_by_batch' => $isNew, 'before_values' => $before, 'after_hash' => $afterHash]);
            $isNew ? $created++ : $updated++;
        }

        return ['created' => $created, 'updated' => $updated, 'kept' => $kept, 'unmatched' => $unmatchedPersonnelCount, 'unreadDates' => $unreadDates, 'keptTeams' => $keptTeams, 'waitingTags' => $waitingTags, 'changes' => $changes, 'warnings' => $warnings];
    }

    /** What saving would change on an asset that is already in Purrtal. $person null: the holder stays. */
    private static function differences(Asset $asset, ?string $person): array
    {
        $rows = [];
        foreach (AssetChangeApprovalService::COMPARED_FIELDS as $field => $label) {
            [$now, $then] = [trim((string) $asset->getRawOriginal($field)), trim((string) ($asset->getAttributes()[$field] ?? ''))];
            if (in_array($field, ['purchase_date', 'warranty_expiration'], true)) {
                [$now, $then] = [substr($now, 0, 10), substr($then, 0, 10)];
            }
            if (is_numeric($now) && is_numeric($then) ? (float) $now !== (float) $then : $now !== $then) {
                $rows[] = ['label' => $label, 'now' => $now, 'then' => $then];
            }
        }
        $holder = trim((string) $asset->getRawOriginal('assigned_personnel'));
        if ($person !== null && $person !== $holder) {
            $rows[] = ['label' => 'Accountable person', 'now' => $holder, 'then' => $person];
        }

        return $rows;
    }

    /**
     * One asset per unit, like the Add Asset form: a row with quantity 3 becomes three rows with quantity 1 and
     * consecutive tags. Blank tags continue from the branch's highest number, a range tag (GH-00004-00022) becomes
     * its individual tags, and a single tag with quantity N keeps that tag and takes the next N-1 numbers.
     * A next number that belongs to another asset or another row is never used. An asset already saved with
     * that quantity stays one asset, so importing our own export does not split it.
     *
     * @param  array<int, array<string, mixed>>  $rows  Rows keyed by lower-case header.
     */
    private function expandImportRows(array $rows, ?string $defaultBranch): array
    {
        $generator = app(AssetTagGenerator::class);
        $cursor = [];
        // Generated tags start above every tag written in this file too, so they never land on another row's asset.
        $highest = fn (string $code): int => max($generator->highest($code), 0, ...array_values(array_map(
            fn ($row) => max(array_map(fn ($key) => AssetTagGenerator::highestNumber($code, (string) ($row[$key] ?? '')), ['tag', 'asset tag', 'assettag', 'asset_tag'])),
            $rows
        )));
        $reserve = function (string $code, int $count) use ($highest, &$cursor): array {
            $cursor[$code] ??= $highest($code);
            $tags = [];
            for ($i = 0; $i < $count; $i++) {
                $tags[] = AssetTagGenerator::format($code, ++$cursor[$code]);
            }

            return $tags;
        };
        $tagKeys = ['tag', 'asset tag', 'assettag', 'asset_tag'];
        $saved = Asset::query()->toBase()->get(['asset_tag', 'name', 'qty'])->keyBy(fn ($asset) => strtolower((string) $asset->asset_tag));
        $inFile = [];
        foreach ($rows as $row) {
            foreach ($tagKeys as $key) {
                $inFile[strtolower(trim((string) ($row[$key] ?? '')))] = true;
            }
        }
        $out = [];
        $branchCodePattern = self::branchCodePattern();

        foreach ($rows as $row) {
            $tag = '';
            foreach ($tagKeys as $key) {
                $tag = trim((string) ($row[$key] ?? ''));
                if ($tag !== '') break;
            }
            $qty = ImportRowCheck::quantity(ImportRowCheck::cell($row, ['qty', 'quantity'])) ?? 1;
            $range = self::tagRange($tag, $branchCodePattern);
            $known = $tag !== '' ? $saved->get(strtolower($tag)) : null;
            if ($known && $qty > 1 && (int) $known->qty === $qty) {
                $out[] = $row;
                continue;
            }
            if ($qty === 1 && ! $range && ($tag !== '' || empty($row['__tagless']))) {
                $out[] = $row;
                continue;
            }

            $code = null;
            if ($tag !== '' && preg_match($branchCodePattern, $tag, $m)) {
                $code = strtoupper($m[1]);
            }
            $code ??= AssetTagGenerator::codeForBranch(trim((string) ($row['branch'] ?? '')) ?: $defaultBranch);

            if ($range) {
                $tags = $range;
            } elseif ($tag === '') {
                $tags = $code ? $reserve($code, $qty) : array_fill(0, $qty, '');
            } else {
                if ($code && preg_match('/^'.preg_quote($code, '/').'-(\d+)$/i', $tag, $m)) {
                    // Keep counting from the given tag: GH-00500 with quantity 2 gives GH-00500 and GH-00501.
                    $first = (int) $m[1];
                    $cursor[$code] = max($cursor[$code] ?? $highest($code), $first + $qty - 1);
                    $name = trim((string) ($row['name'] ?? $row['asset name'] ?? $row['asst name'] ?? '')) ?: $known?->name;
                    $tags = [$tag];
                    for ($n = $first + 1; $n < $first + $qty; $n++) {
                        $next = AssetTagGenerator::format($code, $n);
                        $other = $saved->get(strtolower($next));
                        if (! isset($inFile[strtolower($next)]) && (! $other || strcasecmp((string) $other->name, (string) $name) === 0)) {
                            $tags[] = $next;
                        } elseif (! $known) {
                            $tags[] = $reserve($code, 1)[0];
                        }
                    }
                } else {
                    $tags = $code ? array_merge([$tag], $reserve($code, $qty - 1)) : [$tag];
                }
            }

            foreach ($tags as $unitTag) {
                $inFile[strtolower($unitTag)] = true;
                $copy = $row;
                if (! empty($row['__tagless'])) $copy['tag'] = $unitTag;
                foreach ($tagKeys as $key) {
                    if (array_key_exists($key, $copy)) $copy[$key] = $unitTag;
                }
                foreach (['qty', 'quantity'] as $key) {
                    if (array_key_exists($key, $copy)) $copy[$key] = 1;
                }
                $out[] = $copy;
            }
        }

        return $out;
    }

    private static function branchCodePattern(): string
    {
        return '/^('.implode('|', array_map(fn ($code) => preg_quote($code, '/'), array_keys(self::branchCodeMap()))).')\b/i';
    }

    /** The tags of a range such as GH-00004-00022. Only our own branch codes number that way: IT-2024-050 is one tag. */
    private static function tagRange(string $tag, string $branchCodePattern): array
    {
        return preg_match($branchCodePattern, $tag) ? AssetTagGenerator::expandRange($tag) : [];
    }

    private static function normalizeImportHeader($header): string
    {
        $header = strtolower(trim((string) $header));
        $header = preg_replace('/[\r\n]+/', ' ', $header);
        $header = preg_replace('/\s+/', ' ', $header);
        return trim($header);
    }

    private static function branchFromAssetTag(string $tag, array $branchCodes): ?string
    {
        $knownCodes = implode('|', array_map(
            fn ($code) => preg_quote($code, '/'),
            array_keys($branchCodes)
        ));
        if ($knownCodes !== '' && preg_match('/^('.$knownCodes.')(?:[-_\s]|\d|$)/i', trim($tag), $match)) {
            return $branchCodes[strtolower($match[1])] ?? null;
        }

        return null;
    }

    /** A row keeps the branch it names. A place we do not know, such as "PIF (Makati)", is the chosen branch, unless its brackets name another one. */
    private static function rowBranch(string $own, string $chosen): string
    {
        if ($own === '' || AssetTagGenerator::codeForBranch(trim((string) preg_replace('/\s*\([^)]*\)\s*$/', '', $own)))) {
            return $own;
        }
        $code = AssetTagGenerator::codeForBranch($own);
        $parent = Branch::whereKey(AssetBranchLocation::where('name', $chosen)->value('branch_id'))->value('name');

        return ! $code || in_array($code, [AssetTagGenerator::codeForBranch($chosen), AssetTagGenerator::codeForBranch($parent)], true) ? $chosen : $own;
    }

    /** The branch a row gives an existing asset. The name it already has stays as it is. */
    private static function importedBranch(Asset $asset, string $rowBranch, array $branchCodes): string
    {
        $current = json_decode((string) $asset->branch, true)['name'] ?? (string) $asset->branch;
        if ($rowBranch === '' || strcasecmp($rowBranch, $current) === 0) {
            return (string) $asset->branch;
        }
        $code = AssetTagGenerator::codeForBranch($rowBranch);

        return ($code ? self::branchFromAssetTag($code.'-', $branchCodes) : null) ?? $rowBranch;
    }

    /** "Ana Cruz, Ben Dy" as a sorted list, so the order of the names does not matter. */
    private static function nameSet(string $names): array
    {
        return collect(explode(',', $names))->map(fn ($name) => mb_strtolower(trim($name)))->filter()->sort()->values()->all();
    }

    private static function shortList(array $tags): string
    {
        return implode(', ', array_slice($tags, 0, 5)).(count($tags) > 5 ? ' and '.(count($tags) - 5).' more' : '');
    }

    private static function branchCodeMap(): array
    {
        $branchCodes = Schema::hasTable('branches') && Schema::hasColumn('branches', 'code')
            ? Branch::query()
                ->whereNotNull('code')
                ->get(['name', 'code'])
                ->mapWithKeys(fn (Branch $branch) => [strtolower($branch->code) => $branch->name])
                ->all()
            : [];

        return [
            'gh' => 'Greenhills',
            'mkt' => 'Makati',
            'alb' => 'Alabang',
            ...$branchCodes,
            ...AssetBranchLocationService::tagCodeNames(),
        ];
    }

    private static function parseImportDate($value): ?string
    {
        if (!$value) return null;
        if (is_numeric($value)) {
            // Excel stores dates as day numbers. Outside 1950 to 2099 it is something else, such as the year 2023.
            return $value >= 18264 && $value < 73051 ? date('Y-m-d', (int) (($value - 25569) * 86400)) : null;
        }
        return strtotime((string) $value) ? date('Y-m-d', strtotime((string) $value)) : null;
    }

    public function logTemplateDownload(Request $request)
    {
        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Download',
                'module' => 'Asset Management Module',
                'description' => "Downloaded the Asset Import CSV Template.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
            return back();
        } catch (\Exception $e) {
            Log::error("Failed to log template download: " . $e->getMessage());
            return back();
        }
    }

    public function downloadTemplate(Request $request)
    {
        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Download',
                'module' => 'Asset Management Module',
                'description' => "Downloaded the Asset Import Template.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
        } catch (\Exception $e) {
            Log::info("Template downloaded by User " . Auth::id());
        }

        return Excel::download(new AssetTemplateExport, 'asset_import_template.xlsx');
    }
}
