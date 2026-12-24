<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAssetChanges;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\Department;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Services\AssetDropdownOptionService;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use App\Support\AssetPageRows;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Missing Details: fills what is blank on many assets at once. It never replaces a detail someone else entered:
 * an entry changes an asset only where the detail is blank, or still is what the sender says it was.
 */
class AssetMissingDetailsController extends Controller
{
    use AuthorizesAssetChanges;

    public const FILL_ACTION = 'admin.assets.missing-details.fill';

    /** Column => label. The page shows them in this order; accountability and keep_individual are not plain columns. */
    public const FIELDS = [
        'accountability' => 'Accountability', 'unit_value' => 'Price', 'purchase_date' => 'Purchase date', 'category' => 'Category',
        'classification' => 'Classification', 'supplier_name' => 'Supplier', 'model_no' => 'Model no.', 'serial_no' => 'Serial no.',
        'sticker_code' => 'Sticker code', 'warranty_expiration' => 'Warranty end', 'color' => 'Color', 'department' => 'Department',
        'area' => 'Area', 'condition' => 'Condition', 'asset_status' => 'Status',
    ];

    /** Details that may honestly not exist or not be known. */
    private const CAN_BE_NONE = ['unit_value', 'purchase_date', 'supplier_name', 'model_no', 'serial_no', 'sticker_code', 'warranty_expiration', 'color'];

    private const ONE_PER_ASSET = ['serial_no', 'sticker_code'];

    private const MAX_ASSETS = 500;

    /** One request for approval holds everything sent together, so it is decided once. */
    private const MAX_WAITING_ASSETS = 20000;

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::allows($user, AssetAccess::EDIT), 403);

        return Inertia::render('Admin/AssetMissingDetails', [
            ...AssetPageRows::props('missing-details', $user),
            'users' => fn () => User::notDisabled()->without('role')->with('department:id,name')->orderBy('name')->get(['id', 'name', 'department_id'])
                ->map(fn (User $person) => ['id' => $person->id, 'name' => $person->name, 'department' => $person->department?->name]),
            'departments' => fn () => Department::orderBy('name')->pluck('name'),
            'suppliers' => fn () => Supplier::where('status', 'Active')->orderBy('name')->pluck('name'),
            'assetOptions' => fn () => app(AssetDropdownOptionService::class)->forForms(),
            'needsApproval' => AssetAccess::needsApproval($user, AssetAccess::EDIT),
            'canAssign' => AssetAccess::allows($user, AssetAccess::ASSIGN),
            // "asset id:field" already in a pending request, so nobody enters it a second time.
            'waiting' => fn () => AssetChangeRequest::where('action', self::FILL_ACTION)->where('status', 'pending')->get(['payload'])
                ->flatMap(fn (AssetChangeRequest $change) => $change->payload['entries'] ?? [])
                ->flatMap(fn (array $entry) => array_map(fn ($id) => $id.':'.$entry['field'], $entry['ids'] ?? []))
                ->unique()->values(),
        ]);
    }

    public function fill(Request $request)
    {
        $user = $request->user();
        $entries = self::validated($request);
        $this->authorizeAsset($request, AssetAccess::canDirectly($user, AssetAccess::EDIT)
            && (!self::changesAccountability($entries) || AssetAccess::canDirectly($user, AssetAccess::ASSIGN)));
        $ids = collect($entries)->flatMap(fn (array $entry) => $entry['ids'])->unique()->values();
        if (!$this->isApprovalReplay($request)) {
            AssetAccess::assertVisibleIds($user, $ids);
        }

        $saved = [];
        $skipped = 0;
        $done = 0;
        $progress = $request->attributes->get('asset_import_progress');
        // An approved request can hold thousands of assets, more than the usual 30 seconds allows.
        if (count($ids) > self::MAX_ASSETS && ($limit = (int) ini_get('max_execution_time')) > 0 && $limit < 300) {
            set_time_limit(300);
        }
        DB::transaction(function () use ($request, $entries, $ids, $progress, &$saved, &$skipped, &$done) {
            foreach ($entries as $entry) {
                $assets = Asset::active()->whereIn('id', $entry['ids'])->orderBy('id')->lockForUpdate()->get();
                $skipped += count($entry['ids']) - $assets->count(); // archived while the entry waited for approval
                foreach ($assets as $asset) {
                    $changed = match ($entry['field']) {
                        'accountability' => $this->assign($request, $asset, $entry),
                        'keep_individual' => $this->keepIndividual($asset, $entry),
                        default => $this->fillDetail($asset, $entry),
                    };
                    $changed ? $saved[] = $asset->id : $skipped++;
                    if ($progress && ++$done % 25 === 0) {
                        $progress(min($done, count($ids)), count($ids));
                    }
                }
            }
        });

        if ($request->expectsJson() && !$this->isApprovalReplay($request)) {
            return response()->json(['saved' => $saved, 'skipped' => $skipped, 'assets' => self::rows(Asset::active()->whereIn('id', $ids))]);
        }

        return back()->with('success', count($saved).' details saved.'.($skipped ? " {$skipped} were left alone because they already have a value." : ''));
    }

    /**
     * Checked when the entries are sent, also when they first wait for approval, and again when they are saved.
     *
     * @return list<array<string, mixed>>
     */
    public static function validated(Request $request): array
    {
        $entries = $request->validate([
            'entries' => 'required|array|min:1|max:'.self::MAX_ASSETS,
            // Checked as one list: a rule per number is slow for thousands of assets.
            'entries.*.ids' => ['required', 'array', 'min:1', fn ($name, $ids, $fail) => array_filter((array) $ids, fn ($id) => filter_var($id, FILTER_VALIDATE_INT) === false) ? $fail('Choose assets from the list.') : null],
            'entries.*.field' => 'required|string|in:keep_individual,'.implode(',', array_keys(self::FIELDS)),
            'entries.*.value' => 'nullable|string|max:255',
            'entries.*.none' => 'nullable|boolean',
            'entries.*.was' => 'nullable|string|max:255',
            'entries.*.type' => 'nullable|in:individual,shared',
            'entries.*.user_id' => 'nullable|integer',
            'entries.*.leader_id' => 'nullable|integer',
            'entries.*.excluded_user_ids' => 'nullable|array',
            'entries.*.excluded_user_ids.*' => 'integer',
            'entries.*.department' => 'nullable|string|max:255',
            'entries.*.from' => 'nullable|integer',
        ])['entries'];

        $waits = $request->attributes->get('asset_change_approval_bypass') || AssetAccess::needsApproval($request->user(), AssetAccess::EDIT);
        $most = $waits ? self::MAX_WAITING_ASSETS : self::MAX_ASSETS;
        if (array_sum(array_map(fn ($entry) => count($entry['ids']), $entries)) > $most) {
            self::refuse("Send at most {$most} details at a time.");
        }

        $options = app(AssetDropdownOptionService::class)->forForms();
        $departments = Department::pluck('name')->map(AssetAccess::canonicalDepartment(...));
        foreach ($entries as $index => $entry) {
            $entry['ids'] = array_values(array_unique(array_map('intval', $entry['ids'])));
            $entries[$index] = $entry;
            self::checkEntry($entry, $options, $departments);
        }

        return array_values($entries);
    }

    /** @param  list<array<string, mixed>>  $entries */
    public static function changesAccountability(array $entries): bool
    {
        return array_intersect(array_column($entries, 'field'), ['accountability', 'keep_individual']) !== [];
    }

    /** What the approver reads for one entry. */
    public static function describe(array $entries): array
    {
        $assets = Asset::whereIn('id', collect($entries)->flatMap(fn ($entry) => $entry['ids'] ?? [])->unique())->get(['id', 'name', 'asset_tag'])->keyBy('id');
        $users = User::whereIn('id', array_filter([...array_column($entries, 'user_id'), ...array_column($entries, 'leader_id'), ...collect($entries)->pluck('excluded_user_ids')->flatten()]))->pluck('name', 'id');

        return array_map(function (array $entry) use ($assets, $users) {
            $mine = $assets->only($entry['ids'] ?? []);

            return [
                'title' => match ($entry['field']) {
                    'keep_individual' => 'Keep individual',
                    default => self::FIELDS[$entry['field']] ?? $entry['field'],
                },
                'new_value' => match (true) {
                    $entry['field'] === 'keep_individual' => 'Stays with one person',
                    ($entry['type'] ?? null) === 'shared' => 'Shared by '.$entry['department'].(($entry['leader_id'] ?? null) ? ', shown: '.($users[$entry['leader_id']] ?? 'deleted account') : '')
                        .(!empty($entry['excluded_user_ids']) ? ', not included: '.$users->only($entry['excluded_user_ids'])->implode(', ') : ''),
                    ($entry['type'] ?? null) === 'individual' => 'Individual: '.($users[$entry['user_id']] ?? 'deleted account'),
                    (bool) ($entry['none'] ?? false) => 'None or not known',
                    default => $entry['value'] ?? 'Cleared',
                },
                'assets' => count($entry['ids']).': '.$mine->countBy('name')->map(fn ($count, $name) => $count > 1 ? "{$name} x{$count}" : $name)->implode(', '),
                'tags' => $mine->pluck('asset_tag')->take(10)->implode(', '),
                'asset_count' => count($entry['ids']),
            ];
        }, $entries);
    }

    private static function checkEntry(array $entry, array $options, Collection $departments): void
    {
        $field = $entry['field'];
        if ($field === 'keep_individual') {
            return;
        }
        if ($field === 'accountability') {
            if (($entry['type'] ?? null) === 'individual') {
                User::notDisabled()->whereKey($entry['user_id'] ?? 0)->exists() || self::refuse('Choose the person accountable for this asset.');
            } elseif (($entry['type'] ?? null) !== 'shared' || !$departments->contains(AssetAccess::canonicalDepartment((string) ($entry['department'] ?? '')))) {
                self::refuse('Choose Individual or Shared, then the person or department.');
            }

            return;
        }

        $value = $entry['value'] ?? null;
        if ($entry['none'] ?? false) {
            in_array($field, self::CAN_BE_NONE, true) || self::refuse(self::FIELDS[$field].' cannot be marked as none.');

            return;
        }
        if ($value === null) {
            return; // clears what the sender filled (Undo)
        }

        if (in_array($field, self::ONE_PER_ASSET, true)) {
            count($entry['ids']) === 1 || self::refuse('Each asset has its own '.strtolower(self::FIELDS[$field]).'. Enter them one by one.');
            $field !== 'sticker_code' || mb_strlen($value) <= 50 || self::refuse('A sticker code has at most 50 characters.');
            self::refuseDuplicate($field, $value, $entry['ids'][0]);
        }

        $problem = match ($field) {
            'unit_value' => is_numeric($value) && $value >= 0.01 && $value < 10000000000 ? null : 'Enter a price above zero, like 1850 or 99.50.',
            'purchase_date' => self::isDate($value) && $value <= now()->timezone('Asia/Manila')->toDateString() ? null : 'Choose a purchase date that is not in the future.',
            'warranty_expiration' => self::isDate($value) ? null : 'Choose a valid warranty date.',
            'category' => $options['categories']->contains($value) ? null : 'Choose a category from the list.',
            'condition' => $options['conditions']->contains($value) ? null : 'Choose a condition from the list.',
            // Assigned and In Storage follow the holder; only an accountability change sets them.
            'asset_status' => $options['statuses']->contains($value) && !in_array($value, ['Assigned', 'In Storage'], true) ? null : 'Choose a status from the list.',
            'department' => $departments->contains(AssetAccess::canonicalDepartment($value)) ? null : 'Choose a department from the list.',
            default => null,
        };
        $problem === null || self::refuse($problem);
    }

    private static function isDate(string $value): bool
    {
        return (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $part) && $part[1] >= 1900 && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);
    }

    /** A serial number belongs to one asset; a sticker code to one asset per branch. */
    private static function refuseDuplicate(string $field, string $value, int $assetId): void
    {
        $query = Asset::active()->whereKeyNot($assetId)->whereRaw("LOWER({$field}) = ?", [mb_strtolower($value)]);
        if ($field === 'sticker_code') {
            $query->where('branch', Asset::whereKey($assetId)->value('branch'));
        }
        if ($other = $query->first(['name', 'asset_tag'])) {
            self::refuse("{$value} is already used by {$other->name} {$other->asset_tag}. Check the label again.");
        }
    }

    private static function refuse(string $message): never
    {
        throw ValidationException::withMessages(['entries' => $message]);
    }

    private function fillDetail(Asset $asset, array $entry): bool
    {
        $field = $entry['field'];
        $now = self::current($asset, $field);
        $was = $entry['was'] ?? null;
        $unchanged = $field === 'unit_value' ? (float) $now === (float) $was : $now === $was;
        // A shared asset moves to another team only through the Accountability editor.
        if (($now !== null && !$unchanged) || ($field === 'department' && $asset->accountability_type === 'shared' && $asset->user_id)) {
            return false;
        }

        $none = (bool) ($entry['none'] ?? false);
        $value = $none ? null : ($entry['value'] ?? null);
        if ($value !== null && in_array($field, self::ONE_PER_ASSET, true)) {
            self::refuseDuplicate($field, $value, $asset->id); // two entries of one request can carry the same number
        }

        $asset->{$field} = $value ?? match ($field) {
            'unit_value' => 0,
            'condition', 'asset_status' => '',
            default => null,
        };
        if ($field === 'unit_value') {
            $asset->total_value = (float) $asset->unit_value * (int) $asset->qty;
        }
        if (in_array($field, ['purchase_date', 'warranty_expiration'], true)) {
            $bought = self::current($asset, 'purchase_date');
            $ends = self::current($asset, 'warranty_expiration');
            if ($bought && $ends && $ends < $bought) {
                self::refuse("{$asset->asset_tag}: the warranty cannot end before the purchase date.");
            }
            $asset->deviation = $bought && $ends ? round((strtotime($ends) - strtotime($bought)) / 86400).' Days' : null;
        }
        $asset->save();
        $none ? self::mark($asset->id, $field) : DB::table('asset_detail_marks')->where(['asset_id' => $asset->id, 'field' => $field])->delete();

        return true;
    }

    private function assign(Request $request, Asset $asset, array $entry): bool
    {
        $from = $entry['from'] ?? null;
        $free = !$asset->user_id && !$asset->accountableUsers()->exists();
        // Without "from" only an asset nobody holds; with it, only while that person still holds it alone.
        if ($from ? (int) $asset->user_id !== (int) $from || $asset->accountability_type === 'shared' : !$free) {
            return false;
        }

        $service = app(AssetAccountabilityService::class);
        if ($entry['type'] === 'individual') {
            $service->assign($asset, 'individual', [$entry['user_id']], (int) $entry['user_id'], AccountabilityContext::fromRequest($request, 'missing_details'));

            return true;
        }

        if (AssetAccess::canonicalDepartment((string) $asset->department) !== AssetAccess::canonicalDepartment($entry['department'])) {
            $asset->update(['department' => $entry['department']]);
        }
        $service->assignTeam($asset, $entry['leader_id'] ?? $from, AccountabilityContext::fromRequest($request, AssetAccountabilityService::SHARED_IN_BULK), $entry['excluded_user_ids'] ?? null);

        return true;
    }

    private function keepIndividual(Asset $asset, array $entry): bool
    {
        if (!$asset->user_id || (int) $asset->user_id !== (int) ($entry['from'] ?? 0) || $asset->accountability_type === 'shared') {
            return false;
        }
        self::mark($asset->id, 'keep_individual', (int) $asset->user_id);

        return true;
    }

    private static function mark(int $assetId, string $field, ?int $holderId = null): void
    {
        DB::table('asset_detail_marks')->upsert(
            [['asset_id' => $assetId, 'field' => $field, 'holder_id' => $holderId, 'created_at' => now(), 'updated_at' => now()]],
            ['asset_id', 'field'],
            ['holder_id', 'updated_at']
        );
    }

    /** The detail as text, or null when it is missing. A price of 0 is missing. */
    private static function current(object $asset, string $field): ?string
    {
        $value = trim((string) $asset->{$field});
        if (in_array($field, ['purchase_date', 'warranty_expiration'], true)) {
            $value = substr($value, 0, 10);
        }

        return $value === '' || ($field === 'unit_value' && (float) $value === 0.0) ? null : $value;
    }

    /** What the page needs of each asset. Plain rows, because the page holds the whole list. */
    public static function rows($query): array
    {
        $assets = $query->select(['id', 'name', 'asset_tag', 'branch', 'user_id', 'assigned_personnel', 'accountability_type', ...array_slice(array_keys(self::FIELDS), 1)])
            ->withExists('accountableUsers as has_people')
            ->orderBy('asset_tag')
            ->toBase()->get();
        $marks = DB::table('asset_detail_marks')
            ->whereIn('asset_id', $assets->pluck('id'))
            ->get(['asset_id', 'field', 'holder_id'])->groupBy('asset_id');

        $inSet = DB::table('asset_set_items')->whereIn('asset_id', $assets->pluck('id'))->pluck('main_asset_id', 'asset_id');

        return $assets->map(function (object $asset) use ($marks, $inSet) {
            $row = ['id' => $asset->id, 'name' => $asset->name, 'tag' => $asset->asset_tag, 'branch' => $asset->branch, 'holder' => $asset->user_id, 'person' => $asset->assigned_personnel,
                'held' => $asset->user_id || $asset->has_people ? ($asset->accountability_type ?: 'individual') : null];
            foreach (array_slice(array_keys(self::FIELDS), 1) as $field) {
                $row[$field] = self::current($asset, $field);
            }
            $mine = $marks->get($asset->id) ?? collect();
            $row['none'] = $mine->where('field', '!=', 'keep_individual')->pluck('field')->values()->all();
            if ($inSet->has($asset->id)) {
                $row['none'][] = 'unit_value'; // bought with its set: the price is on the main item
            }
            $row['kept'] = $asset->user_id && $mine->contains(fn ($mark) => $mark->field === 'keep_individual' && (int) $mark->holder_id === (int) $asset->user_id);

            return $row;
        })->all();
    }
}
