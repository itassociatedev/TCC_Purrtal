<?php

namespace App\Services;

use App\Http\Controllers\Admin\AssetArchiveController;
use App\Http\Controllers\Admin\AssetImportController;
use App\Http\Controllers\Admin\AssetController;
use App\Http\Controllers\Admin\AssetImportBatchController;
use App\Http\Controllers\Admin\AssetMissingDetailsController;
use App\Http\Controllers\Admin\AssetSetController;
use App\Http\Controllers\Admin\AssetSettingsController;
use App\Models\Asset;
use App\Models\AssetBranchLocation;
use App\Models\AssetChangeRequest;
use App\Models\AssetDropdownOption;
use App\Models\AssetImportBatch;
use App\Models\Branch;
use App\Models\User;
use App\Notifications\AssetReviewFeedback;
use App\Support\AssetAccess;
use App\Support\AssetRules;
use App\Support\SharedTeam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use UnexpectedValueException;

class AssetChangeApprovalService
{
    public const ACTION_LABELS = [
        'admin.assets.store' => 'Create asset',
        'admin.assets.update' => 'Edit asset',
        'admin.assets.archive' => 'Archive asset',
        'admin.assets.bulk-transfer' => 'Bulk transfer assets',
        'admin.assets.bulk-archive' => 'Bulk archive assets',
        'admin.assets.unassign' => 'Unassign assets',
        'admin.assets.accountability' => 'Update asset accountability',
        'admin.assets.set' => 'Make asset set',
        'admin.assets.set.remove' => 'Remove from asset set',
        'admin.assets.import' => 'Import asset CSV',
        'admin.assets.import-workbook' => 'Import asset workbook',
        'admin.assets.import-batches.reverse' => 'Reverse saved import',
        'admin.assets.archived.restore' => 'Restore archived asset',
        'admin.assets.confirm-return' => 'Confirm asset return',
        AssetTickets::UPDATE_ACTION => 'Update asset from its ticket',
        AssetMissingDetailsController::FILL_ACTION => 'Fill missing details',
        'admin.assets.settings.options.store' => 'Add dropdown option',
        'admin.assets.settings.options.update' => 'Rename dropdown option',
        'admin.assets.settings.options.destroy' => 'Remove dropdown option',
        'admin.assets.settings.locations.store' => 'Add sub-location',
        'admin.assets.settings.locations.update' => 'Edit sub-location',
        'admin.assets.settings.locations.destroy' => 'Remove sub-location',
        'admin.assets.settings.branch-prefixes.update' => 'Change tag prefix',
    ];

    /** Fields shown side by side on the approval page. */
    public const COMPARED_FIELDS = [
        'name' => 'Asset name', 'asset_tag' => 'Asset tag', 'category' => 'Category', 'classification' => 'Classification',
        'branch' => 'Branch', 'department' => 'Department', 'area' => 'Area', 'condition' => 'Condition', 'asset_status' => 'Status',
        'serial_no' => 'Serial no.', 'model_no' => 'Model no.', 'color' => 'Color', 'remarks' => 'Remarks', 'supplier_name' => 'Supplier',
        'purchase_date' => 'Purchase date', 'warranty_expiration' => 'Warranty', 'unit_value' => 'Unit value', 'qty' => 'Quantity',
    ];

    /** Requests that change an asset's details or holder. */
    private const COMPARED_ACTIONS = ['admin.assets.update', 'admin.assets.accountability', 'admin.assets.bulk-transfer', 'admin.assets.unassign', AssetTickets::UPDATE_ACTION];

    /** Requests that give assets to people. */
    private const PEOPLE_ACTIONS = ['admin.assets.store', 'admin.assets.accountability', 'admin.assets.bulk-transfer'];

    /** Requests that can be the same as another one. Imports, settings and returns are always checked on their own. */
    private const REPEATABLE_ACTIONS = [
        ...self::PEOPLE_ACTIONS, 'admin.assets.update', 'admin.assets.archive', 'admin.assets.bulk-archive', 'admin.assets.unassign', 'admin.assets.archived.restore',
        AssetMissingDetailsController::FILL_ACTION, 'admin.assets.import-workbook',
    ];

    /** Assets listed per request on the approvals page. The request itself always covers all of them. */
    public const ASSETS_SHOWN = 50;

    public static function comparedColumns(): array
    {
        return [...array_keys(self::COMPARED_FIELDS), 'user_id', 'assigned_personnel', 'accountability_type'];
    }

    /**
     * Before and after for the assets the approvals page shows: saving it for thousands is more than the database accepts
     * in one go (MySQL max_allowed_packet, 1 MB by default). Null when the request is not an edit or a transfer.
     *
     * @return list<array{id: int, asset_tag: ?string, name: ?string, changes: list<array{label: string, now: string, then: string}>}>|null
     */
    public static function comparison(AssetChangeRequest $change, ?Collection $assets = null, ?Collection $usersById = null): ?array
    {
        if (!in_array($change->action, self::COMPARED_ACTIONS, true)) {
            return null;
        }

        $ids = array_slice(self::assetIds($change), 0, self::ASSETS_SHOWN);
        $assets = $assets?->only($ids) ?? Asset::with('excludedUsers:id,name')->whereIn('id', $ids)->get(['id', ...self::comparedColumns()]);
        if (!$usersById) {
            $people = Arr::flatten(Arr::only($change->payload ?? [], ['user_id', 'user_ids', 'team_leader_id', 'excluded_user_ids']));
            $usersById = User::whereIn('id', array_filter($people, 'is_numeric'))->get(['id', 'name'])->keyBy('id');
        }

        return $assets->map(fn (Asset $asset) => [
            'id' => $asset->id,
            'asset_tag' => $asset->asset_tag,
            'name' => $asset->name,
            'changes' => self::changesTo($change, $asset, $usersById),
        ])->values()->all();
    }

    /** What approving would change on an asset now: the current value and the value saved in the request. */
    public static function changesTo(AssetChangeRequest $change, Asset $asset, Collection $usersById): array
    {
        $payload = $change->payload ?? [];
        $rows = [];
        foreach (self::COMPARED_FIELDS as $field => $label) {
            $then = $payload[$field] ?? null;
            // A transfer leaves empty fields as they are.
            if (!array_key_exists($field, $payload) || is_array($then) || (blank($then) && $change->action !== 'admin.assets.update')) {
                continue;
            }
            $now = $asset->getRawOriginal($field);
            if (str_contains($field, 'date') || $field === 'warranty_expiration') {
                [$now, $then] = [substr((string) $now, 0, 10), substr((string) $then, 0, 10)];
            }
            $same = is_numeric($now) && is_numeric($then) ? (float) $now === (float) $then : trim((string) $now) === trim((string) $then);
            if (!$same) {
                $rows[] = ['label' => $label, 'now' => (string) $now, 'then' => (string) $then];
            }
        }

        if ($change->action === 'admin.assets.update' && !empty($payload['changes_set'])) {
            $label = fn (?Asset $main) => $main ? "{$main->name} ({$main->asset_tag})" : '';
            [$now, $then] = [$label($asset->setMain()->first()), $label(empty($payload['set_main_id']) ? null : Asset::find($payload['set_main_id']))];
            if ($now !== $then) {
                $rows[] = ['label' => 'Part of set', 'now' => $now, 'then' => $then];
            }
        }

        return [...$rows, ...self::holderChanges($change->action, $payload, $asset, $usersById)];
    }

    /** Who is accountable now, and who would be. */
    private static function holderChanges(string $action, array $payload, Asset $asset, Collection $usersById): array
    {
        $name = fn ($id) => $id ? ($usersById->get((int) $id)?->name ?? 'Deleted account') : '';
        // A typed name (an import without a matching account) has no user_id, and taking the holder away clears it.
        $person = fn ($id) => (int) $id === (int) $asset->user_id && ($id || blank($asset->assigned_personnel)) ? [] : [['label' => 'Accountable person', 'now' => (string) $asset->assigned_personnel, 'then' => $name($id)]];

        if ($action === 'admin.assets.update' && empty($payload['changes_accountability'])) {
            $id = array_key_exists('user_id', $payload) ? $payload['user_id'] : $asset->user_id;
            if ($id || $asset->user_id) {
                return $person($id);
            }
            [$now, $then] = [trim((string) $asset->assigned_personnel), trim((string) ($payload['assigned_personnel'] ?? ''))];

            return !array_key_exists('assigned_personnel', $payload) || $now === $then ? [] : [['label' => 'Accountable person', 'now' => $now, 'then' => $then]];
        }
        if ($action === 'admin.assets.unassign') {
            return $person(null);
        }
        if ($action === AssetTickets::UPDATE_ACTION || !in_array($action, self::COMPARED_ACTIONS, true)) {
            return [];
        }

        // A transfer without a person only moves the asset.
        if ($action === 'admin.assets.bulk-transfer' && ($payload['accountability_type'] ?? 'individual') === 'individual' && empty($payload['user_ids']) && empty($payload['user_id'])) {
            return [];
        }

        $rows = [];
        $now = $asset->accountability_type ?: 'individual';
        $then = $payload['type'] ?? $payload['accountability_type'] ?? 'individual';
        if ($now !== $then) {
            $rows[] = ['label' => 'Individual or shared', 'now' => ucfirst($now), 'then' => ucfirst($then)];
        }
        if ($then === 'individual') {
            return [...$rows, ...$person($payload['user_ids'][0] ?? $payload['user_id'] ?? null)];
        }
        // Without a chosen leader the team's own leader is shown, and who that is gets decided on approval.
        if (!empty($payload['team_leader_id'])) {
            $rows = [...$rows, ...$person($payload['team_leader_id'])];
        }
        // The edit form leaves out an empty list when it also sends files.
        if ($action === 'admin.assets.update' && !array_key_exists('excluded_user_ids', $payload)) {
            $payload['excluded_user_ids'] = [];
        }
        if (is_array($payload['excluded_user_ids'] ?? null)) {
            $before = $asset->excludedUsers->pluck('id')->all();
            $after = array_map('intval', $payload['excluded_user_ids']);
            if (array_diff($before, $after) || array_diff($after, $before)) {
                $rows[] = [
                    'label' => 'Not included',
                    'now' => $asset->excludedUsers->pluck('name')->sort()->implode(', '),
                    'then' => collect($after)->map($name)->sort()->implode(', '),
                ];
            }
        }

        return $rows;
    }

    /** An edit counts only when the Accountability Type part of the form was changed. */
    private static function givesPeople(AssetChangeRequest $change): bool
    {
        return in_array($change->action, self::PEOPLE_ACTIONS, true)
            || ($change->action === 'admin.assets.update' && !empty($change->payload['changes_accountability']));
    }

    /**
     * The shared teams a request gives its assets to, as they are now. Empty when it is not for a shared team.
     *
     * @param  array<string, array>  $known  teams already looked up, so a page of requests asks for each one once
     * @return array<string, array{members: array<int, string>, leader: ?int}>  by branch and department
     */
    private static function teams(AssetChangeRequest $change, array &$known = []): array
    {
        $payload = $change->payload ?? [];
        if (!self::givesPeople($change) || ($payload['type'] ?? $payload['accountability_type'] ?? null) !== 'shared') {
            return [];
        }
        $places = $change->action === 'admin.assets.store'
            ? collect([(object) ['branch' => null, 'department' => null]])
            : Asset::whereIn('id', self::assetIds($change))->distinct()->toBase()->get(['branch', 'department']);

        $teams = [];
        foreach ($places as $place) {
            // Empty fields keep the asset's own branch and department.
            $branch = filled($payload['branch'] ?? null) ? $payload['branch'] : $place->branch;
            $department = filled($payload['department'] ?? null) ? $payload['department'] : $place->department;
            $key = "{$branch} / {$department}";
            // A missing branch or department is refused on approval, with its own message.
            $known[$key] ??= rescue(fn () => SharedTeam::members($branch, $department), collect(), false);
            $members = SharedTeam::staying($known[$key], (array) ($payload['excluded_user_ids'] ?? []));
            $teams[$key] = [
                'members' => $members->pluck('name', 'id')->all(),
                'leader' => SharedTeam::leaderId($members, (int) ($payload['team_leader_id'] ?? 0) ?: null),
            ];
        }

        return $teams;
    }

    /**
     * Who would get the assets if the request is approved now, and what changed about them since it was sent.
     *
     * @return array{team: list<string>, changes: list<array{label: string, names: string}>}
     */
    public static function people(AssetChangeRequest $change, array &$known = []): array
    {
        $payload = $change->payload ?? [];
        $teams = self::teams($change, $known);
        $changes = [];
        foreach ($teams as $key => $now) {
            // Requests sent before the team was saved with them have nothing to compare.
            if (!$then = $payload['team_at_request'][$key] ?? null) {
                continue;
            }
            foreach (['No longer in the team' => array_diff_key($then['members'], $now['members']), 'New in the team' => array_diff_key($now['members'], $then['members'])] as $label => $names) {
                if ($names) {
                    $changes[] = ['label' => $label, 'names' => implode(', ', $names)];
                }
            }
            if ($then['leader'] !== $now['leader']) {
                $changes[] = ['label' => 'Team leader', 'names' => ($then['members'][$then['leader']] ?? 'None').' → '.($now['members'][$now['leader']] ?? 'None')];
            }
        }
        if (!$teams && self::givesPeople($change) && ($ids = array_filter([$payload['user_ids'][0] ?? $payload['user_id'] ?? null, ...array_column($payload['units'] ?? [], 'user_id')]))) {
            if ($gone = User::whereKey($ids)->where('status', 'Disabled')->pluck('name')->implode(', ')) {
                $changes[] = ['label' => 'No longer has an active account', 'names' => $gone];
            }
        }

        return ['team' => collect($teams)->flatMap(fn ($team) => array_values($team['members']))->unique()->values()->all(), 'changes' => $changes];
    }

    /** Requests with the same key ask for the same thing, for different assets. Null: always checked on its own. */
    public static function sameKey(AssetChangeRequest $change): ?string
    {
        if (!in_array($change->action, self::REPEATABLE_ACTIONS, true)) {
            return null;
        }
        if ($change->action === 'admin.assets.update') {
            // The form sends every field, so what counts is what would change.
            $asks = array_column($change->comparison[0]['changes'] ?? [], 'then', 'label');
            if (!$asks) {
                return null;
            }
        } elseif ($change->action === AssetMissingDetailsController::FILL_ACTION) {
            $asks = array_values(array_unique(array_map(fn ($entry) => json_encode(Arr::except($entry, 'ids')), $change->payload['entries'] ?? [])));
        } elseif ($change->action === 'admin.assets.import-workbook') {
            // Files uploaded together are approved together.
            $asks = [];
        } else {
            $asks = array_filter(Arr::except($change->payload ?? [], [
                'id', 'ids', 'updated_at', 'team_at_request', 'asset_tag', 'serial_no', 'sticker_code', 't_number', 'qr_code',
            ]), fn ($value) => filled($value));
        }
        ksort($asks);

        return md5(json_encode([$change->action, $change->requested_by, $asks]));
    }

    /** $summary: what the approver reads, when the caller already knows it. */
    public function submit(Request $request, string $action, ?int $targetId = null, ?string $summary = null): AssetChangeRequest
    {
        if (!isset(self::ACTION_LABELS[$action])) {
            throw new UnexpectedValueException('This asset action cannot be submitted for approval.');
        }

        $payload = $request->input();
        unset($payload['_token'], $payload['_method'], $payload['team_at_request']);
        $files = array_filter(Arr::dot($request->allFiles()), fn ($file) => $file instanceof UploadedFile);

        // One at a time per person, so a second click cannot slip in before the first is saved.
        return Cache::lock('asset-request-'.$request->user()->id, 60)->block(30, fn () => $this->alreadyWaiting($request, $action, $targetId, $payload, $files)
            ?? $this->saveNew($request, $action, $targetId, $summary, $payload, $files));
    }

    private function saveNew(Request $request, string $action, ?int $targetId, ?string $summary, array $payload, array $files): AssetChangeRequest
    {
        $this->tryOut($request, $action, $targetId, $payload);

        return $this->saveRequest($request, $action, $targetId, $summary, $payload, $files);
    }

    /** Requests that only change records here, so they can be done and undone before they are sent. */
    private const TRIED_OUT = [
        'admin.assets.store', 'admin.assets.update', 'admin.assets.bulk-transfer', 'admin.assets.unassign',
        'admin.assets.accountability', 'admin.assets.set', 'admin.assets.set.remove',
    ];

    /**
     * Does what approving would do, then undoes it, so a request that cannot be approved is refused while the sender
     * still sees the form. Without its photos, because those need OneDrive.
     */
    private function tryOut(Request $request, string $action, ?int $targetId, array $payload): void
    {
        if (!in_array($action, self::TRIED_OUT, true)) {
            return;
        }

        $change = new AssetChangeRequest(['requested_by' => $request->user()->id, 'action' => $action, 'target_id' => $targetId, 'payload' => $payload]);
        DB::beginTransaction();
        try {
            $this->apply($change, $request->user(), null, $errors);
        } catch (RuntimeException $exception) {
            throw $errors ? ValidationException::withMessages($errors) : $exception;
        } finally {
            DB::rollBack();
            app('session')->driver()->forget('success');
        }
    }

    /** The same request, still waiting: on slow internet people send again when no answer came back. Its files must be the same too. */
    private function alreadyWaiting(Request $request, string $action, ?int $targetId, array $payload, array $files): ?AssetChangeRequest
    {
        // Sorted, because MySQL gives saved keys back in its own order.
        $sorted = fn (array $values) => Arr::sortRecursive(json_decode(json_encode($values), true));

        return AssetChangeRequest::where(['requested_by' => $request->user()->id, 'action' => $action, 'target_id' => $targetId, 'status' => 'pending'])
            ->get()->first(fn (AssetChangeRequest $change) => $sorted(Arr::except($change->payload ?? [], ['team_at_request'])) === $sorted($payload)
                && self::sameFiles($change->files ?? [], $files));
    }

    /** @param  array<string, UploadedFile>  $files */
    private static function sameFiles(array $stored, array $files): bool
    {
        $disk = Storage::disk('local');

        return count($stored) === count($files) && collect($files)->every(fn (UploadedFile $file, string $field) => isset($stored[$field])
            && $disk->exists($stored[$field]['path']) && $disk->size($stored[$field]['path']) === $file->getSize()
            && hash_file('sha256', $disk->path($stored[$field]['path'])) === hash_file('sha256', $file->getRealPath()));
    }

    private function saveRequest(Request $request, string $action, ?int $targetId, ?string $summary, array $payload, array $files): AssetChangeRequest
    {
        $change = AssetChangeRequest::create([
            'requested_by' => $request->user()->id,
            'action' => $action,
            'target_id' => $targetId,
            'summary' => $summary ?? $this->summary($action, $targetId, $payload, $request),
            'payload' => $payload,
            'status' => 'pending',
        ]);

        try {
            $change->update(['comparison' => self::comparison($change), 'payload' => $payload + array_filter(['team_at_request' => self::teams($change)])]);
            $change->update(['files' => $this->storeFiles($files, $change->id)]);
        } catch (\Throwable $exception) {
            try {
                Storage::disk('local')->deleteDirectory('asset-change-requests/'.$change->id);
            } catch (\Throwable $cleanupException) {
                Log::error('Partial asset approval files could not be removed.', [
                    'asset_change_request_id' => $change->id,
                    'exception' => $cleanupException->getMessage(),
                ]);
            }
            try {
                $change->delete();
            } catch (\Throwable $cleanupException) {
                Log::error('An incomplete asset approval request could not be removed.', [
                    'asset_change_request_id' => $change->id,
                    'exception' => $cleanupException->getMessage(),
                ]);
            }

            throw $exception;
        }

        self::notifyApprovers($request->user(), 'asked for your approval.', $change->summary, 'changes');

        return $change;
    }

    /** Tells the IT Supervisor, and whoever approves for them right now, that something is waiting. */
    public static function notifyApprovers(User $requester, string $message, string $details, string $tab, ?string $url = null): void
    {
        // The request is already saved; a failed notice must not make it look refused.
        rescue(function () use ($requester, $message, $details, $tab, $url) {
            $approvers = User::notDisabled()->with('position')->whereKeyNot($requester->id)
                ->whereHas('position', fn ($position) => $position->where('name', 'like', 'IT %'))->get()
                ->filter(fn (User $user) => AssetAccess::isItSupervisor($user) || AssetAccess::activeAssetDelegation($user));
            Notification::send($approvers, new AssetReviewFeedback(
                "{$requester->name} {$message}",
                $details,
                $url ?? route('admin.assets.approvals.index', ['tab' => $tab], false)
            ));
        });
    }

    /** Assets this request would overwrite, where the request holds values from before it is approved. */
    public static function assetIds(AssetChangeRequest $change): array
    {
        return match ($change->action) {
            'admin.assets.update', 'admin.assets.accountability', 'admin.assets.archive', AssetTickets::UPDATE_ACTION => array_filter([(int) $change->target_id]),
            'admin.assets.bulk-transfer', 'admin.assets.bulk-archive', 'admin.assets.unassign', 'admin.assets.set', 'admin.assets.set.remove' => array_map('intval', (array) ($change->payload['ids'] ?? [])),
            default => [],
        };
    }

    /** A restored asset has a new number. Requests that still wait for a decision follow it. */
    public static function assetRestored(int $oldId, int $newId): void
    {
        $swap = fn ($id) => (int) $id === $oldId ? $newId : $id;
        $targets = ['admin.assets.update', 'admin.assets.accountability', 'admin.assets.archive', AssetTickets::UPDATE_ACTION];
        $fields = array_flip(['ids', 'main_id', 'set_main_id', 'entries']);
        foreach (AssetChangeRequest::where('status', 'pending')->where('action', 'like', 'admin.assets.%')->get() as $change) {
            $payload = $change->payload ?? [];
            foreach (array_intersect_key($payload, $fields) as $field => $value) {
                $payload[$field] = match ($field) {
                    'ids' => array_map($swap, (array) $value),
                    'entries' => array_map(fn ($entry) => isset($entry['ids']) ? [...$entry, 'ids' => array_map($swap, $entry['ids'])] : $entry, (array) $value),
                    default => $value === null ? null : $swap($value),
                };
            }
            $change->fill(['payload' => $payload, 'target_id' => in_array($change->action, $targets, true) ? $swap($change->target_id) : $change->target_id]);
            // JSON columns can differ only in how they are written.
            if ($payload != $change->getOriginal('payload') || $change->isDirty('target_id')) {
                $change->save();
            }
        }
    }

    /** Assets saved by someone else after this request's form was opened (or, without that time, after it was sent). */
    public static function newerAssets(AssetChangeRequest $change, Collection $assets): Collection
    {
        $since = $change->created_at;
        $opened = rescue(fn () => Carbon::parse($change->payload['updated_at'] ?? $since), $since, false);
        if ($opened->lt($since)) {
            $since = $opened;
        }

        return $assets->filter(fn (Asset $asset) => $asset->updated_at?->gt($since))->values();
    }

    /** Returns the message of the replayed action, e.g. how many assets an import created. */
    public function apply(AssetChangeRequest $change, User $reviewer, ?callable $progress = null, ?array &$errors = null): ?string
    {
        $payload = $change->payload ?? [];
        $files = $this->restoreFiles($change->files ?? []);
        $request = Request::create('/asset-change-approval/apply', 'POST', $payload, [], $files);
        $session = app('session')->driver();
        $session->forget(['errors', 'success']);
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $reviewer);
        $request->attributes->set('asset_change_approval_bypass', true);
        // Lets the replayed action credit the requester (created_by, archive_requested_by).
        $request->attributes->set('asset_change_requested_by', $change->requested_by);
        // Lets AccountabilityContext::fromRequest() record the requester and request id.
        $request->attributes->set('asset_change_request', $change);
        $request->attributes->set('asset_import_progress', $progress);

        $application = app();
        $originalRequest = $application->make('request');
        $guard = Auth::guard();
        $currentUser = $guard->user();

        try {
            $application->instance('request', $request);
            $guard->setUser($reviewer);
            $response = $this->dispatch($change, $request);
            $errors = $response instanceof RedirectResponse ? $response->getSession()->get('errors')?->getBag('default')->getMessages() : null;
            $this->ensureNoRedirectErrors($response);

            return $session->get('success');
        } finally {
            $guard->setUser($currentUser);
            $application->instance('request', $originalRequest);
        }
    }

    public function discardFiles(AssetChangeRequest $change): void
    {
        $paths = array_values(array_filter(array_map(
            static fn (array $file) => $file['path'] ?? null,
            $change->files ?? []
        )));

        if ($paths && !Storage::disk('local')->delete($paths)) {
            throw new RuntimeException('The approval request files could not be removed from temporary storage.');
        }
    }

    public function cleanupAfterDecision(AssetChangeRequest $change): void
    {
        try {
            $this->discardFiles($change);
        } catch (RuntimeException $exception) {
            Log::warning('Temporary asset approval files could not be cleaned up.', [
                'asset_change_request_id' => $change->id,
            ]);
        }
    }

    private function summary(string $action, ?int $targetId, array $payload, Request $request): string
    {
        $label = self::ACTION_LABELS[$action];
        if ($action === AssetMissingDetailsController::FILL_ACTION) {
            $entries = collect($payload['entries']);
            $count = $entries->flatMap(fn ($entry) => $entry['ids'])->unique()->count();

            return $label.': '.$count.' '.Str::plural('asset', $count).' ('.$entries->pluck('field')->unique()->map(fn ($field) => AssetMissingDetailsController::FIELDS[$field] ?? 'Keep individual')->implode(', ').')';
        }
        if ($action === 'admin.assets.confirm-return') {
            $staffRequest = $targetId ? \App\Models\AssetStaffRequest::with('user:id,name')->find($targetId) : null;
            $returned = $staffRequest ? Asset::find($staffRequest->asset_id) : null;

            return $label.': '.($returned ? $returned->asset_tag.' — '.$returned->name : 'asset')
                .' from '.($staffRequest?->user?->name ?? 'employee')
                .' · condition '.($payload['condition_on_return'] ?? 'not given');
        }
        $asset = $targetId && str_starts_with($action, 'admin.assets.') && !str_contains($action, 'import-batches') && !str_contains($action, 'archived')
            ? Asset::find($targetId)
            : null;

        if ($asset) {
            return $label.': '.$asset->asset_tag.' — '.$asset->name;
        }
        if ($action === 'admin.assets.store') {
            $main = empty($payload['set_main_id']) ? null : Asset::find($payload['set_main_id']);

            return $label.': '.($payload['name'] ?? 'Unnamed asset').' · '.($payload['branch'] ?? 'No branch').($main ? " · part of {$main->name} ({$main->asset_tag})" : '')
                .(empty($payload['parts']) ? '' : Str::limit(' · set with '.implode(', ', array_column($payload['parts'], 'name')), 150));
        }
        if ($action === 'admin.assets.archived.restore') {
            $archived = $targetId ? \App\Models\ArchivedAsset::find($targetId) : null;

            return $label.': '.($archived ? $archived->asset_tag.' — '.$archived->name : 'Unknown asset');
        }
        if ($action === 'admin.assets.import-batches.reverse') {
            $batch = $targetId ? AssetImportBatch::find($targetId) : null;
            return $label.': '.($batch?->original_filename ?? 'Unknown workbook');
        }
        if (in_array($action, ['admin.assets.set', 'admin.assets.set.remove'], true)) {
            $names = Asset::whereIn('id', $payload['ids'])->orderBy('id')->get()->map(fn (Asset $part) => "{$part->name} ({$part->asset_tag})")->implode(', ');
            $main = isset($payload['main_id']) ? Asset::find($payload['main_id']) : null;

            return $label.': '.Str::limit(($main ? "{$main->name} ({$main->asset_tag}) with " : '').$names, 200);
        }
        if (isset($payload['ids']) && is_array($payload['ids'])) {
            return $label.': '.count($payload['ids']).' asset(s)';
        }
        if (in_array($action, ['admin.assets.import', 'admin.assets.import-workbook'], true)) {
            return $label.': '.($request->file('file')?->getClientOriginalName() ?? 'Uploaded file');
        }

        return $label;
    }

    /** @param  array<string, UploadedFile>  $files  by field name, such as units.0.image */
    private function storeFiles(array $files, int $requestId): array
    {
        $stored = [];
        foreach ($files as $field => $file) {
            $path = $file->store('asset-change-requests/'.$requestId, 'local');
            if (!$path) {
                throw new RuntimeException('An uploaded file could not be stored for approval.');
            }
            $stored[$field] = [
                'path' => $path,
                'name' => $file->getClientOriginalName(),
                'mime' => $file->getClientMimeType(),
            ];
        }

        return $stored;
    }

    public function restoreFiles(array $storedFiles): array
    {
        $files = [];
        foreach ($storedFiles as $field => $metadata) {
            $path = $metadata['path'] ?? '';
            if ($path === '' || !Storage::disk('local')->exists($path)) {
                throw new RuntimeException('An approval request file is no longer available.');
            }
            Arr::set($files, $field, new UploadedFile(
                Storage::disk('local')->path($path),
                $metadata['name'] ?? basename($path),
                $metadata['mime'] ?? null,
                null,
                true
            ));
        }

        return $files;
    }

    private function dispatch(AssetChangeRequest $change, Request $request): mixed
    {
        $assets = app(AssetController::class);
        $settings = app(AssetSettingsController::class);
        $assetTargetActions = [
            'admin.assets.update',
            'admin.assets.archive',
            'admin.assets.accountability',
            AssetTickets::UPDATE_ACTION,
        ];
        $targetAsset = $change->target_id && in_array($change->action, $assetTargetActions, true) ? Asset::find($change->target_id) : null;
        if (!$targetAsset && in_array($change->action, $assetTargetActions, true)) {
            throw ValidationException::withMessages(['asset' => AssetRules::goneMessage([(int) $change->target_id])]);
        }

        $response = match ($change->action) {
            'admin.assets.store' => $assets->store($request),
            'admin.assets.update' => $assets->update($request, $targetAsset),
            'admin.assets.archive' => app(AssetArchiveController::class)->archive($request, $targetAsset),
            'admin.assets.bulk-transfer' => $assets->bulkTransfer($request),
            'admin.assets.bulk-archive' => app(AssetArchiveController::class)->bulkArchive($request),
            'admin.assets.unassign' => $assets->unassign($request),
            'admin.assets.set' => app()->call([app(AssetSetController::class), 'store'], ['request' => $request]),
            'admin.assets.set.remove' => app()->call([app(AssetSetController::class), 'remove'], ['request' => $request]),
            AssetMissingDetailsController::FILL_ACTION => app(AssetMissingDetailsController::class)->fill($request),
            'admin.assets.accountability' => $assets->syncAccountability($request, $targetAsset),
            'admin.assets.import-workbook' => app(AssetImportController::class)->importSpreadsheet($request),
            'admin.assets.confirm-return' => app(\App\Http\Controllers\Admin\AssetStaffRequestController::class)->confirmReturn(
                $request,
                \App\Models\AssetStaffRequest::findOrFail($change->target_id)
            ),
            AssetTickets::UPDATE_ACTION => app(AssetTickets::class)->updateAsset(
                \App\Models\AssetStaffRequest::findOrFail($change->payload['staff_request_id']),
                $targetAsset,
                Arr::only($change->payload, ['condition', 'asset_status']),
                $request->file('broken_photo')
            ),
            'admin.assets.import-batches.reverse' => app(AssetImportBatchController::class)->reverse(
                $request,
                AssetImportBatch::findOrFail($change->target_id)
            ),
            'admin.assets.archived.restore' => app(AssetArchiveController::class)->restore($request, \App\Models\ArchivedAsset::findOrFail($change->target_id)),
            'admin.assets.settings.options.store' => $settings->storeOption($request),
            'admin.assets.settings.options.update' => $settings->updateOption($request, AssetDropdownOption::findOrFail($change->target_id)),
            'admin.assets.settings.options.destroy' => $settings->destroyOption(AssetDropdownOption::findOrFail($change->target_id)),
            'admin.assets.settings.locations.store' => $settings->storeLocation($request),
            'admin.assets.settings.locations.update' => $settings->updateLocation($request, AssetBranchLocation::findOrFail($change->target_id)),
            'admin.assets.settings.locations.destroy' => $settings->destroyLocation(AssetBranchLocation::findOrFail($change->target_id)),
            'admin.assets.settings.branch-prefixes.update' => $settings->updateBranchPrefix($request, Branch::findOrFail($change->target_id)),
            default => throw new UnexpectedValueException('The approval request contains an unsupported asset action.'),
        };

        return $response;
    }

    private function ensureNoRedirectErrors(mixed $response): void
    {
        if (!$response instanceof RedirectResponse) {
            return;
        }

        $errors = $response->getSession()->get('errors');
        if ($errors instanceof ViewErrorBag && $errors->any()) {
            throw new RuntimeException(implode(' ', $errors->all()));
        }
    }
}
