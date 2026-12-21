<?php

namespace App\Http\Controllers\Admin;

use App\Exports\AssetTemplateExport;
use App\Http\Controllers\Concerns\AuthorizesAssetChanges;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetImportBatch;
use App\Models\Branch;
use App\Models\SystemLog;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Services\AssetBranchLocationService;
use App\Services\AssetTagGenerator;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use App\Support\AssetImportHeaderMatcher;
use App\Support\AssetImportWorksheetSelector;
use App\Support\AssetTask;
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
use Maatwebsite\Excel\Facades\Excel;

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
        'asset_status' => ['status', 'assigned personnel', 'assigned personel', 'assigned_personnel', 'assigned_personel', 'personnel', 'personel'],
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
            'fallback_branch' => ['nullable', 'string', 'max:255'],
        ]);
        $file = $request->file('file');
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
            RunAssetImport::dispatch(Auth::id(), $batch->id, $task, $fallbackBranch);

            return back();
        }

        try {
            return back()->with('success', $this->runImport($batch, $file, $fallbackBranch, AccountabilityContext::fromRequest($request, 'import'), $request->attributes->get('asset_import_progress')));
        } catch (\Throwable $e) {
            $batch->update(['status' => 'failed']);
            if (! $e instanceof UniqueConstraintViolationException) Log::error('Asset workbook import failed', ['exception' => $e]);

            return back()->withErrors(['file' => self::failureMessage($e)]);
        }
    }

    public static function failureMessage(?\Throwable $e): string
    {
        return $e instanceof UniqueConstraintViolationException
            ? 'Someone else added an asset with the same tag during this import, so nothing was imported. Import the file again.'
            : 'Import failed: '.($e?->getMessage() ?: 'the import stopped before it finished.');
    }

    /** Reads the workbook and saves its rows. Returns the summary shown to the user; throws when nothing was imported. */
    public function runImport(AssetImportBatch $batch, UploadedFile $file, ?string $fallbackBranch, AccountabilityContext $importCtx, ?callable $progress = null): string
    {
        // A masterlist can hold over a thousand rows, more than the usual 30 seconds allows.
        $timeLimit = (int) ini_get('max_execution_time');
        if ($timeLimit > 0 && $timeLimit < 300) set_time_limit(300);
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

        $rows = array_slice($rows, $headerRowIndex + 1);
        $created = 0; $updated = 0; $unmatchedPersonnelCount = 0;
        $unreadDates = 0; $keptTeams = []; $waitingTags = [];
        $branchCodes = self::branchCodeMap();

        $employees = User::query()->get(['id', 'name']);

        $accountability = app(AssetAccountabilityService::class);
        $tagsInReview = array_map('strtolower', AssetTagGenerator::waitingTags());
        DB::transaction(function () use ($progress, $rows, $headers, $batch, $branchCodes, $workbookBranch, $fallbackBranch, $employees, $importCtx, $accountability, $tagsInReview, &$created, &$updated, &$unmatchedPersonnelCount, &$unreadDates, &$keptTeams, &$waitingTags) {
            $assocRows = array_map(fn ($values) => array_combine($headers, array_pad(array_slice($values, 0, count($headers)), count($headers), null)), $rows);
            // Remarks beside a "Verification Flag" column are the checker's notes about the list, not about the asset.
            $importRemarks = in_array('remarks', $headers, true) && ! in_array('verification flag', $headers, true);
            $assocRows = $this->matchMasterlistRows($assocRows, $workbookBranch ?: $fallbackBranch);
            $expanded = $this->expandImportRows($assocRows, $workbookBranch ?: $fallbackBranch);
            // Read once: a search through every asset, or every employee, for each row made big imports take minutes.
            $idsByTag = Asset::toBase()->pluck('id', 'asset_tag')->mapWithKeys(fn ($id, $savedTag) => [strtolower(trim($savedTag)) => $id])->all();
            $people = [];
            foreach (array_values($expanded) as $position => $row) {
                if ($progress && $position % 25 === 0) $progress($position, count($expanded));
                $tag = trim((string) ($row['tag'] ?? $row['asset tag'] ?? $row['assettag'] ?? $row['asset_tag'] ?? ''));
                $name = trim((string) ($row['name'] ?? $row['asset name'] ?? $row['asst name'] ?? ''));
                if ($tag === '' && $name === '') continue;
                if ($tag === '') {
                    // No tag in the workbook: use the next branch number (GH-00378) when the branch
                    // is known; otherwise keep the old random placeholder so the row still imports.
                    $tagBranchCode = AssetTagGenerator::codeForBranch(trim((string) ($row['branch'] ?? '')) ?: $workbookBranch ?: $fallbackBranch);
                    $tag = $tagBranchCode
                        ? app(AssetTagGenerator::class)->next($tagBranchCode)
                        : 'AST-' . strtoupper(substr(hash('sha256', $name . microtime(true)), 0, 8));
                }

                $savedId = $idsByTag[strtolower($tag)] ?? null;
                $asset = $savedId ? Asset::find($savedId) : null;
                $isNew = !$asset;
                if ($isNew && in_array(strtolower($tag), $tagsInReview, true)) {
                    $waitingTags[] = $tag;
                    continue;
                }
                $rowBranch = trim((string) ($row['branch'] ?? ''));
                // An asset keeps its tag when it moves to another branch, so the tag only decides for new assets.
                $branch = $isNew
                    ? (self::branchFromAssetTag($tag, $branchCodes) ?? $rowBranch ?: $workbookBranch ?: $fallbackBranch)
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
                if ($person !== '' && ! $user && ! $keepHolder) $unmatchedPersonnelCount++;
                if ($person !== '' && $keepHolder && ! $inTeam
                    && self::nameSet($person) !== self::nameSet($asset->accountableUsers->pluck('name')->implode(','))) {
                    $keptTeams[] = $tag;
                }
                $importDate = function (array $cells) use ($row, &$unreadDates): ?string {
                    foreach ($cells as $cell) {
                        $value = trim((string) ($row[$cell] ?? ''));
                        if ($value === '') continue;
                        $date = self::parseImportDate($value);
                        if ($date === null && preg_match('/\d/', $value)) $unreadDates++;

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
                    'condition' => $row['condition'] ?? 'Good', 'asset_status' => $person ? 'Assigned' : ($row['status'] ?? 'New'),
                    'qty' => max(1, (int) ($row['qty'] ?? $row['quantity'] ?? 1)),
                    'unit_value' => (float) preg_replace('/[^0-9.\-]/', '', (string) ($row['unit value'] ?? $row['value'] ?? 0)),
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
                    }
                }
                if ($keepHolder) unset($values['asset_status']);
                $asset->fill($values);
                $asset->total_value = $asset->qty * $asset->unit_value;
                $movesTeam = $staysShared && $asset->isDirty(['branch', 'department']);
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
        });
        $batch->update(['created_count' => $created, 'updated_count' => $updated, 'status' => 'completed']);
        $message = "Import complete: {$created} created, {$updated} updated.";
        if ($unmatchedPersonnelCount > 0) {
            $message .= " Warning: {$unmatchedPersonnelCount} row(s) had personnel names that could not be matched uniquely; those names were kept as text without an employee assignment.";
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
        $knownCodes = implode('|', array_map(
            fn ($code) => preg_quote($code, '/'),
            array_keys(self::branchCodeMap())
        ));
        $branchCodePattern = '/^('.$knownCodes.')\b/i';

        foreach ($rows as $row) {
            $tag = '';
            foreach ($tagKeys as $key) {
                $tag = trim((string) ($row[$key] ?? ''));
                if ($tag !== '') break;
            }
            $qty = max(1, (int) preg_replace('/[^0-9]/', '', (string) ($row['qty'] ?? $row['quantity'] ?? '1')));
            $range = $tag !== '' ? AssetTagGenerator::expandRange($tag) : [];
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

    public function import(Request $request)
    {
        $this->authorizeAsset($request, AssetAccess::canDirectly($request->user(), AssetAccess::IMPORT));
        $request->validate([
            'file' => 'required|file',
        ]);

        try {
            $file = $request->file('file');
            $extension = strtolower($file->getClientOriginalExtension());

            if (!in_array($extension, ['csv', 'txt'])) {
                return back()->withErrors(['file' => 'ERROR: You must open your Excel file and click "Save As -> CSV (Comma delimited)" before uploading.']);
            }

            $csvData = file_get_contents($file->getRealPath());
            $csvData = preg_replace('/\r\n|\r/', "\n", $csvData);
            $csvData = preg_replace('/^\xEF\xBB\xBF/', '', $csvData);
            
            $lines = explode("\n", $csvData);

            if (count($lines) < 2) {
                return back()->withErrors(['file' => 'The file is empty or only contains headers.']);
            }

            $headers = str_getcsv(array_shift($lines));
            $headers = array_map(function($col) {
                $col = preg_replace('/[^\x20-\x7E]/', '', $col);
                return trim(strtolower($col));
            }, $headers);

            $importedCount = 0;

            $csvRows = [];
            foreach ($lines as $line) {
                if (empty(trim($line))) continue;

                $data = str_getcsv($line);
                
                if (count($headers) > count($data)) {
                    $data = array_pad($data, count($headers), '');
                } elseif (count($data) > count($headers)) {
                    $data = array_slice($data, 0, count($headers));
                }

                $csvRows[] = array_combine($headers, $data);
            }

            foreach ($this->expandImportRows($csvRows, null) as $row) {

                $assetName = trim($row['asset name'] ?? $row['asst name'] ?? '');
                $assetTag = trim($row['asset tag'] ?? $row['assettag'] ?? $row['asset_tag'] ?? '');

                if (empty($assetTag) && empty($assetName)) continue;

                if (empty($assetTag)) {
                    $tagBranchCode = AssetTagGenerator::codeForBranch(trim($row['branch'] ?? ''));
                    $assetTag = $tagBranchCode
                        ? app(AssetTagGenerator::class)->next($tagBranchCode)
                        : 'AST-' . strtoupper(substr(md5(uniqid()), 0, 6));
                }
                if (empty($assetName)) {
                    $assetName = 'Unnamed Asset';
                }

                $qtyStr = $row['qty'] ?? $row['quantity'] ?? '1';
                $qty = (int) preg_replace('/[^0-9]/', '', $qtyStr);
                if ($qty <= 0) $qty = 1;

                $unitValueStr = $row['unit value'] ?? $row['unit_value'] ?? $row['value'] ?? '0';
                $unitValue = (float) preg_replace('/[^0-9.]/', '', $unitValueStr);

                $personnelName = trim($row['assigned personnel'] ?? $row['assigned_personnel'] ?? $row['personnel'] ?? '');
                $user = !empty($personnelName) ? User::where('name', $personnelName)->first() : null;

                $purchasedDateRaw = trim($row['purchased date'] ?? $row['purchase date'] ?? $row['purchase_date'] ?? '');
                $purchasedDate = (!empty($purchasedDateRaw) && strtotime($purchasedDateRaw)) ? date('Y-m-d', strtotime($purchasedDateRaw)) : null;

                $warrantyDateRaw = trim($row['warranty exp.'] ?? $row['warranty date'] ?? $row['warranty exp'] ?? '');
                $warrantyDate = (!empty($warrantyDateRaw) && strtotime($warrantyDateRaw)) ? date('Y-m-d', strtotime($warrantyDateRaw)) : null;

                $deviation = trim($row['deviation'] ?? '');
                if (empty($deviation) && $purchasedDate && $warrantyDate) {
                    $pDate = strtotime($purchasedDate);
                    $wDate = strtotime($warrantyDate);
                    $diff = round(($wDate - $pDate) / 86400);
                    $deviation = $diff . ' Days';
                }

                $asset = Asset::firstOrNew(['asset_tag' => $assetTag]);
                $asset->name = $assetName;
                $asset->serial_no = trim($row['serial no.'] ?? $row['serial no'] ?? '') ?: null;
                $asset->model_no = trim($row['model no.'] ?? $row['model no'] ?? '') ?: null;
                $asset->color = trim($row['color'] ?? '') ?: null;
                $asset->category = trim($row['category'] ?? '') ?: null;
                $asset->department = trim($row['department'] ?? '') ?: null;
                $asset->branch = trim($row['branch'] ?? '') ?: null;
                $asset->area = trim($row['area'] ?? '') ?: null;
                $asset->supplier_name = trim($row['supplier'] ?? '') ?: null;
                $asset->purchase_date = $purchasedDate;
                $asset->warranty_expiration = $warrantyDate;
                $asset->deviation = $deviation ?: null;
                $asset->qty = $qty;
                $asset->unit_value = $unitValue;
                $asset->total_value = ($qty * $unitValue);
                $asset->condition = trim($row['condition'] ?? 'Good');
                $asset->asset_status = !empty($personnelName) ? 'Assigned' : (trim($row['status'] ?? '') ?: 'New');
                
                $asset->save();
                $this->applyImportedPersonnel($asset, $user, $personnelName, $asset->asset_status, AccountabilityContext::fromRequest($request, 'import'));
                
                $importedCount++;
            }

            if ($importedCount === 0) {
                return back()->withErrors(['file' => 'We opened the file, but no readable data was found. Ensure your columns match the template.']);
            }

            // 🟢 RECORD ACTION TO SYSTEM LOGS
            try {
                SystemLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'Import',
                    'module' => 'Asset Management Module',
                    'description' => "Imported {$importedCount} assets via CSV.",
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent()
                ]);
            } catch (\Exception $e) {
                Log::info("Assets imported by User " . Auth::id() . " - Count: {$importedCount}");
            }

            return back()->with('success', "Success! Imported {$importedCount} assets.");
        } catch (\Throwable $e) {
            Log::error("CSV Import Error: " . $e->getMessage());
            return back()->withErrors(['file' => 'Import Error: ' . $e->getMessage()]);
        }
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
