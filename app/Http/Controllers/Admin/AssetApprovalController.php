<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RunAssetApproval;
use App\Models\Asset;
use App\Models\AssetApprovalDelegation;
use App\Models\AssetApprovalHandoff;
use App\Support\AssetAudit;
use App\Models\AssetChangeRequest;
use App\Models\AssetPhotoSubmission;
use App\Models\AssetStaffRequest;
use App\Models\User;
use App\Notifications\AssetReviewFeedback;
use App\Services\AssetChangeApprovalService;
use App\Services\AssetTickets;
use App\Services\TicketAccess;
use App\Support\AssetAccess;
use App\Support\AssetTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;

class AssetApprovalController extends Controller
{
    /** Approving these reads a whole file, which can take minutes. */
    private const IMPORT_ACTIONS = ['admin.assets.import', 'admin.assets.import-workbook'];

    /** Missing details for more assets than this are approved in the background too. */
    private const FILL_IN_REQUEST = 100;

    /** One transfer can hold over a thousand assets; the page shows the first ones and how many more there are. */
    private const ASSETS_SHOWN = AssetChangeApprovalService::ASSETS_SHOWN;

    /** Request data the approval page never shows (full user records, QR secrets, list-only flags). */
    private const HIDDEN_PAYLOAD_KEYS = [
        'accountable_users', 'accountableUsers', 'user', 'supplier', 'open_assignments', 'openAssignments',
        'qr_code', 'created_by', 'needs_new_leader', 'acknowledgment_status', 'pending_assignment_ids', 'disabled_holders', 'team_at_request',
    ];

    /** The asset a change request is about. A confirm-return request targets a staff request, not an asset. */
    private static function targetAssetId(AssetChangeRequest $change): ?int
    {
        if ($change->action === 'admin.assets.confirm-return') {
            return $change->target_id ? \App\Models\AssetStaffRequest::whereKey($change->target_id)->value('asset_id') : null;
        }

        // Other requests point at an import batch, an archived asset or a setting, whose ids can match an unrelated asset.
        return in_array($change->action, ['admin.assets.update', 'admin.assets.archive', 'admin.assets.accountability', AssetTickets::UPDATE_ACTION], true)
            ? $change->target_id
            : null;
    }

    /** @return Collection<int, int> the assets a request names, or those of one entry of a missing details request */
    private static function relatedAssetIds(AssetChangeRequest $change, ?int $entry = null): Collection
    {
        $payload = $change->payload ?? [];
        if ($change->action === AssetMissingDetailsController::FILL_ACTION) {
            $entries = $payload['entries'] ?? [];

            return collect($entry === null ? $entries : [$entries[$entry] ?? []])->pluck('ids')->flatten()->filter()->map(fn ($id) => (int) $id)->unique()->values();
        }

        return collect([self::targetAssetId($change), $payload['id'] ?? null])
            ->merge(is_array($payload['ids'] ?? null) ? $payload['ids'] : [])
            ->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique()->values();
    }

    /** Every asset of a request, a page at a time. The approvals page itself shows only the first ones. */
    private function assets(Request $request, AssetChangeRequest $change)
    {
        $user = $request->user();
        abort_unless(AssetAccess::canDecide($user, $change) || AssetAccess::seesEverything($user)
            || in_array((int) $user->id, [(int) $change->requested_by, (int) $change->reviewed_by], true), 403);
        $data = $request->validate(['entry' => ['nullable', 'integer', 'min:0'], 'search' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'min:1']]);
        $ids = self::relatedAssetIds($change, isset($data['entry']) ? (int) $data['entry'] : null);
        $term = trim($data['search'] ?? '');

        $page = Asset::whereIntegerInRaw('id', $ids->all())
            ->when($term !== '', fn ($query) => $query->where(fn ($match) => collect(['asset_tag', 'name', 'branch', 'area', 'assigned_personnel'])
                ->each(fn ($column) => $match->orWhere($column, 'like', "%{$term}%"))))
            ->orderBy('asset_tag')
            ->paginate(50, ['id', 'asset_tag', 'name', 'branch', 'department', 'area', 'assigned_personnel', 'accountability_type']);

        return response()->json([
            'assets' => $page->items(),
            'found' => $page->total(),
            'total' => $ids->count(),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
        ]);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::canViewAssetApprovals($user), 403);
        if ($request->filled('assets_of')) {
            return $this->assets($request, AssetChangeRequest::findOrFail($request->integer('assets_of')));
        }
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'action' => ['nullable', Rule::in(array_keys(AssetChangeApprovalService::ACTION_LABELS))],
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
        ]);
        // Only the opened list is read: each one can hold thousands of requests.
        $photosTab = $request->query('tab') === 'photos';
        $view = in_array($request->query('view'), ['mine', 'history'], true) ? $request->query('view') : 'queue';

        $requestDetails = fn (AssetChangeRequest $change) => [
            'id' => $change->id,
            'action' => $change->action,
            'summary' => $change->summary,
            'payload' => $change->action === AssetMissingDetailsController::FILL_ACTION
                ? ['units' => AssetMissingDetailsController::describe($change->payload['entries'] ?? [])]
                : collect($change->payload ?? [])->except(self::HIDDEN_PAYLOAD_KEYS)->all(),
            'files' => collect(array_values($change->files ?? []))->map(fn (array $file, int $index) => [
                'name' => $file['name'] ?? 'Uploaded file',
                'mime' => $file['mime'] ?? null,
                'download_url' => $change->status === 'pending'
                    ? route('admin.assets.approvals.files.download', [$change, $index])
                    : null,
            ]),
            'status' => $change->status,
            'requester' => $change->requester?->only(['id', 'name']),
            'reviewer' => $change->reviewer?->only(['id', 'name']),
            'approved_for' => $change->approvedFor?->only(['id', 'name']),
            'review_note' => $change->review_note,
            'failure_message' => $change->failure_message,
            'created_at' => $change->created_at,
            'reviewed_at' => $change->reviewed_at,
        ];
        $formatRequestPage = function ($page) use ($requestDetails) {
            $changes = $page->getCollection();
            $assetIds = $changes->flatMap(function (AssetChangeRequest $change) {
                $payload = $change->payload ?? [];
                return collect([self::targetAssetId($change), $payload['id'] ?? null])
                    ->merge(is_array($payload['ids'] ?? null) ? $payload['ids'] : [])
                    ->filter(fn ($id) => is_numeric($id))
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->take(self::ASSETS_SHOWN);
            })->unique()->values();
            // Of a large request only the first assets are shown; the rest matter when they changed after it was sent.
            $large = $changes->filter(fn (AssetChangeRequest $change) => $change->status === 'pending' && count(AssetChangeApprovalService::assetIds($change)) > self::ASSETS_SHOWN);
            if ($large->isNotEmpty()) {
                $assetIds = $assetIds->merge(Asset::where('updated_at', '>', $large->min('created_at'))
                    ->whereIntegerInRaw('id', $large->flatMap(fn (AssetChangeRequest $change) => AssetChangeApprovalService::assetIds($change))->unique()->all())
                    ->pluck('id'))->unique()->values();
            }
            $userIds = $changes->flatMap(function (AssetChangeRequest $change) {
                $payload = $change->payload ?? [];
                return collect([$payload['user_id'] ?? null, $payload['team_leader_id'] ?? null])
                    ->merge(is_array($payload['user_ids'] ?? null) ? $payload['user_ids'] : [])
                    ->merge(is_array($payload['excluded_user_ids'] ?? null) ? $payload['excluded_user_ids'] : [])
                    ->merge(collect(is_array($payload['units'] ?? null) ? $payload['units'] : [])->pluck('user_id'))
                    ->filter(fn ($id) => is_numeric($id))
                    ->map(fn ($id) => (int) $id);
            })->unique()->values();
            $assetsById = $assetIds->isEmpty()
                ? collect()
                : Asset::with('excludedUsers:id,name')->whereIn('id', $assetIds)->get(['id', 'image_path', 'updated_at', ...AssetChangeApprovalService::comparedColumns()])->keyBy('id');
            $usersById = $userIds->isEmpty()
                ? collect()
                : User::whereIn('id', $userIds)->get(['id', 'name'])->keyBy('id');

            $teams = [];
            // A confirmed return, or an asset updated from its issue report, is worked on in a ticket.
            $staffRequestId = fn (AssetChangeRequest $change) => match ($change->action) {
                'admin.assets.confirm-return' => $change->target_id,
                AssetTickets::UPDATE_ACTION => $change->payload['staff_request_id'],
                default => null,
            };
            $tickets = AssetStaffRequest::with('ticket:id,ticket_code,sla_state')
                ->whereIn('id', $changes->map($staffRequestId)->filter())->get()->pluck('ticket', 'id');
            $opensTickets = TicketAccess::role(request()->user()) !== 'employee';

            return $page->through(function (AssetChangeRequest $change) use ($requestDetails, $assetsById, $usersById, $tickets, $staffRequestId, $opensTickets, &$teams) {
                $payload = $change->payload ?? [];
                $filling = $change->action === AssetMissingDetailsController::FILL_ACTION;
                $allAssetIds = self::relatedAssetIds($change);
                // Missing details list their assets per entry instead.
                $relatedAssetIds = $filling ? collect() : $allAssetIds;
                $ticket = $tickets->get($staffRequestId($change));
                $relatedUserIds = collect([$payload['user_id'] ?? null, $payload['team_leader_id'] ?? null])
                    ->merge(is_array($payload['user_ids'] ?? null) ? $payload['user_ids'] : [])
                    ->merge(is_array($payload['excluded_user_ids'] ?? null) ? $payload['excluded_user_ids'] : [])
                    ->merge(collect(is_array($payload['units'] ?? null) ? $payload['units'] : [])->pluck('user_id'))
                    ->filter(fn ($id) => is_numeric($id))
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                $newer = $change->status === 'pending'
                    ? AssetChangeApprovalService::newerAssets($change, $assetsById->only(AssetChangeApprovalService::assetIds($change)))
                    : collect();

                return $requestDetails($change) + [
                    'ticket' => $ticket ? ['id' => $ticket->id, 'code' => $ticket->ticket_code, 'can_open' => $opensTickets,
                        'resolves' => $change->action === AssetTickets::UPDATE_ACTION && !empty($ticket->sla_state['held_resolution']['waiting'])] : null,
                    // Approved in the background right now.
                    'applying' => $change->status === 'pending' && Cache::has(self::applyingKey($change->id)),
                    'people' => $change->status === 'pending' ? AssetChangeApprovalService::people($change, $teams) : null,
                    // shortcut: the page groups same requests among the 25 it shows, group in the database if queues get much longer.
                    'same_key' => $change->status === 'pending' ? AssetChangeApprovalService::sameKey($change) : null,
                    'newer_total' => $newer->count(),
                    'newer_assets' => $newer->take(self::ASSETS_SHOWN)->map(fn (Asset $asset) => [
                        'id' => $asset->id,
                        'asset_tag' => $asset->asset_tag,
                        'changed_at' => $asset->updated_at,
                        'changes' => AssetChangeApprovalService::changesTo($change, $asset, $usersById),
                    ]),
                    // Saved when the request was sent. Older requests have none: read it now, while the asset still has the old details.
                    'comparison' => array_slice($change->comparison ?? ($change->status === 'pending' && $newer->isEmpty()
                        ? AssetChangeApprovalService::comparison($change, $assetsById->only($relatedAssetIds->take(self::ASSETS_SHOWN)->all()), $usersById)
                        : null) ?? [], 0, self::ASSETS_SHOWN),
                    'asset_total' => $allAssetIds->count(),
                    'related_assets' => $relatedAssetIds->take(self::ASSETS_SHOWN)->map(fn (int $id) => [
                        'id' => $id,
                        'asset_tag' => $assetsById->get($id)?->asset_tag,
                        'name' => $assetsById->get($id)?->name,
                        'image_path' => $assetsById->get($id)?->image_path,
                    ])->values(),
                    'related_users' => $relatedUserIds->map(fn (int $id) => [
                        'id' => $id,
                        'name' => $usersById->get($id)?->name,
                        'role' => (int) ($payload['team_leader_id'] ?? 0) === $id
                            ? 'Team leader'
                            : (in_array($id, array_map('intval', (array) ($payload['excluded_user_ids'] ?? [])), true) ? 'Not included'
                                : ((int) ($payload['user_id'] ?? 0) === $id || collect($payload['units'] ?? [])->contains('user_id', $id) ? 'Assignee' : 'Accountable employee')),
                    ])->values(),
                ];
            });
        };
        // Full queue for the IT Supervisor, the EVP and date-range delegates; handed-off tasks only for
        // other delegates; nothing to decide for everyone else (they follow their own requests).
        $fullQueue = AssetAccess::canApprove($user) || AssetAccess::activeAssetDelegation($user) !== null;
        $handedChangeIds = $this->handedOffIds($user, 'asset_change_request_id');
        $handedPhotoIds = $this->handedOffIds($user, 'asset_photo_submission_id');

        $requestQuery = AssetChangeRequest::with(['requester:id,name', 'reviewer:id,name', 'approvedFor:id,name']);
        $pendingQuery = (clone $requestQuery)->where('status', 'pending');
        if (!$fullQueue) {
            $pendingQuery->whereIn('id', $handedChangeIds ?: [0]);
        }
        $pendingTotal = (clone $pendingQuery)->count();
        $this->filterRequests($pendingQuery, $filters);
        $showing = fn (string $list) => !$photosTab && $view === $list;
        // "Select all" approves these, so they must be the ones the filters show.
        $pendingChangeIds = $showing('queue') ? (clone $pendingQuery)->orderBy('id')->pluck('id')->all() : [];
        $requests = $showing('queue') ? $formatRequestPage($pendingQuery->latest()->paginate(25, ['*'], 'requests_page')->withQueryString()) : null;
        $myRequests = $showing('mine') ? $formatRequestPage($this->filterRequests((clone $requestQuery)->where('requested_by', $user->id), $filters)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest()
            ->paginate(25, ['*'], 'my_requests_page')->withQueryString()) : null;
        $historyQuery = (clone $requestQuery)->whereIn('status', ['approved', 'rejected']);
        if (!AssetAccess::seesEverything($user)) {
            $historyQuery->where(fn ($query) => $query->where('requested_by', $user->id)->orWhere('reviewed_by', $user->id));
        }
        $history = $showing('history') ? $formatRequestPage($this->filterRequests($historyQuery, $filters)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest('reviewed_at')
            ->paginate(25, ['*'], 'history_page')->withQueryString()) : null;

        $pendingPhotoQuery = AssetPhotoSubmission::with(['asset:id,name,asset_tag,branch,department,category', 'submitter:id,name'])
            ->where('status', 'pending');
        if (!$fullQueue) {
            $pendingPhotoQuery->where(fn ($query) => $query->whereIn('id', $handedPhotoIds ?: [0])->orWhere('submitted_by', $user->id));
        }
        $pendingCount = (clone $pendingPhotoQuery)->count();
        $pendingSubmissions = $photosTab ? $this->attachDraftAssetData($pendingPhotoQuery->latest()->paginate(25)->withQueryString()) : null;

        $rejectedPhotoQuery = AssetPhotoSubmission::with([
            'asset:id,name,asset_tag,branch,department,category',
            'submitter:id,name',
            'reviewer:id,name',
            'reviewedOnBehalfOf:id,name',
        ])->where('status', 'rejected');
        if (!AssetAccess::seesEverything($user) && !AssetAccess::isItStaff($user)) {
            $rejectedPhotoQuery->where('submitted_by', $user->id);
        }
        $rejectedSubmissions = $photosTab
            ? $this->attachDraftAssetData($rejectedPhotoQuery->latest()->paginate(25, ['*'], 'rejected_photos_page')->withQueryString())
            : null;

        // Active per-task handoffs, so the supervisor sees who holds each task and can take it back.
        $activeHandoffs = AssetApprovalHandoff::with('toUser:id,name')
            ->where('status', AssetApprovalHandoff::ACTIVE)
            ->get();
        $handoffFor = fn (string $column) => $activeHandoffs
            ->filter(fn (AssetApprovalHandoff $handoff) => $handoff->{$column})
            ->mapWithKeys(fn (AssetApprovalHandoff $handoff) => [$handoff->{$column} => [
                'id' => $handoff->id,
                'to' => $handoff->toUser?->only(['id', 'name']),
            ]]);

        $delegations = AssetApprovalDelegation::with('associate:id,name,position_id')
            ->where('supervisor_id', $user->id)
            ->latest()
            ->get()
            ->map(fn (AssetApprovalDelegation $delegation) => [
                'id' => $delegation->id,
                'associate' => $delegation->associate?->only(['id', 'name']),
                'starts_at' => $delegation->starts_at,
                'ends_at' => $delegation->ends_at,
                'revoked_at' => $delegation->revoked_at,
            ]);

        $associates = AssetAccess::canManageAssetDelegations($user)
            ? User::with(['department', 'position', 'role'])->orderBy('name')->get()
                ->filter(fn (User $candidate) => AssetAccess::canReceiveHandoff($candidate))
                ->map(fn (User $candidate) => [
                    'id' => $candidate->id,
                    'name' => $candidate->name,
                    'position' => $candidate->position?->name ?: $candidate->role?->name,
                ])->values()
            : [];

        return Inertia::render('Admin/AssetApprovals', [
            // Also the ones still running: another request may have used up the flash, or the page was refreshed.
            'startedTasks' => collect(session('started_asset_tasks', []))
                ->merge(collect($pendingChangeIds)->map(fn ($id) => Cache::get(self::applyingKey($id)))
                    ->filter(fn ($running) => is_array($running) && $running['user'] === $user->id)->pluck('task'))
                ->unique()->values()->all(),
            'requests' => $requests,
            'pendingChangeIds' => $pendingChangeIds,
            'pendingTotal' => $pendingTotal,
            'filters' => $filters,
            'actionOptions' => AssetChangeApprovalService::ACTION_LABELS,
            'myRequests' => $myRequests,
            'history' => $history,
            'pendingSubmissions' => $pendingSubmissions,
            'rejectedSubmissions' => $rejectedSubmissions,
            'pendingCount' => $pendingCount,
            'canDecidePhotos' => AssetAccess::canReviewSomething($user),
            'delegations' => $delegations,
            'associates' => $associates,
            'canApprove' => AssetAccess::canReviewSomething($user),
            'canManageDelegations' => AssetAccess::canManageAssetDelegations($user),
            'canHandOff' => AssetAccess::canManageAssetDelegations($user),
            'changeHandoffs' => AssetAccess::canManageAssetDelegations($user) ? $handoffFor('asset_change_request_id') : [],
            'photoHandoffs' => AssetAccess::canManageAssetDelegations($user) ? $handoffFor('asset_photo_submission_id') : [],
            // Staff issue reports and return requests are handled in their ticket; queuedFor lists the ones still handled here.
            'canHandleStaffRequests' => $canHandleStaffRequests = AssetStaffRequestController::canHandle($user),
            'openStaffRequestCount' => $canHandleStaffRequests
                ? AssetStaffRequest::queuedFor($user)
                    ->when(!AssetStaffRequestController::handlesAll($user), fn ($query) => $query->whereIn('id', AssetAccess::handedOffStaffRequestIds($user) ?: [0]))
                    ->count()
                : 0,
            'canConfirmReturnsDirectly' => AssetAccess::canDirectly($user, AssetAccess::ASSIGN),
            'conditionOptions' => $canHandleStaffRequests
                ? (app(\App\Services\AssetDropdownOptionService::class)->forForms()['conditions'] ?? [])
                : [],
            'initialTab' => $photosTab ? 'photos' : 'changes',
            'initialRequestView' => $view,
            'initialPhotoTab' => $request->query('view') === 'mine' ? 'rejected' : 'pending',
        ]);
    }

    private function filterRequests(Builder $query, array $filters): Builder
    {
        $term = '%'.trim($filters['search'] ?? '').'%';

        return $query
            ->when($term !== '%%', fn ($query) => $query->where(fn ($match) => $match
                ->where('summary', 'like', $term)
                ->orWhere('review_note', 'like', $term)
                ->orWhereHas('requester', fn ($person) => $person->where('name', 'like', $term))
                ->orWhereHas('reviewer', fn ($person) => $person->where('name', 'like', $term))))
            ->when($filters['action'] ?? null, fn ($query, $action) => $query->where('action', $action))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', $from.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('created_at', '<=', $to.' 23:59:59'));
    }

    private function attachDraftAssetData($page)
    {
        $page->getCollection()->each(function (AssetPhotoSubmission $submission) {
            if (!$submission->asset && $submission->asset_data) {
                $submission->setRelation('asset', new Asset($submission->asset_data));
            }
        });

        return $page;
    }

    private function handedOffIds($user, string $column): array
    {
        if (!AssetAccess::isItStaff($user)) {
            return [];
        }

        return AssetApprovalHandoff::query()
            ->where('to_user_id', $user->id)
            ->where('status', AssetApprovalHandoff::ACTIVE)
            ->whereNotNull($column)
            ->pluck($column)
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function downloadFile(Request $request, AssetChangeRequest $change, int $file)
    {
        $user = $request->user();
        // The approver sees the attachments (e.g. the archive photo); so does the requester.
        abort_unless(AssetAccess::canDecide($user, $change) || (int) $change->requested_by === (int) $user->id, 403);
        abort_if($change->status !== 'pending', 404);

        $metadata = array_values($change->files ?? [])[$file] ?? null;
        $path = $metadata['path'] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404, 'The approval attachment is unavailable.');

        return Storage::disk('local')->download($path, $metadata['name'] ?? basename($path));
    }

    public function approve(Request $request, AssetChangeRequest $change, AssetChangeApprovalService $service)
    {
        $actor = $request->user();
        abort_unless(AssetAccess::canDecide($actor, $change), 403, 'Only the IT Supervisor, the EVP, or someone this task was handed to can approve it.');
        throw_if($change->status !== 'pending', ValidationException::withMessages(['approval' => "This request was already {$change->status}."]));

        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000'], 'approve_anyway' => ['nullable', 'boolean']]);
        if (Cache::has(self::applyingKey($change->id))) {
            return back()->withErrors(['approval' => self::ALREADY_APPLYING]);
        }
        if ($task = $this->approveInBackground($actor, $change, $data['note'] ?? null)) {
            return back()->with('started_asset_tasks', [$task]);
        }
        $error = $this->approveOne($actor, $change, $service, $data['note'] ?? null, $request->boolean('approve_anyway'), null, $result);
        if ($error !== null) {
            return back()->withErrors(['approval' => $error]);
        }

        return back()->with('success', $result ? 'Approved. '.$result : 'Asset change approved and applied.');
    }

    private const ALREADY_APPLYING = 'This request is being approved right now. Wait for it to finish.';

    public static function applyingKey(int $changeId): string
    {
        return "asset-approval-{$changeId}";
    }

    /** Starts a long approval (an import, or missing details for many assets) on the background worker. Null when it has to be applied in this request. */
    private function approveInBackground(User $actor, AssetChangeRequest $change, ?string $note): ?string
    {
        $long = in_array($change->action, self::IMPORT_ACTIONS, true)
            || ($change->action === AssetMissingDetailsController::FILL_ACTION && self::relatedAssetIds($change)->count() > self::FILL_IN_REQUEST);
        if (!$long || !AssetTask::workerRunning()) {
            return null;
        }
        // Outlasts the job's own time limit, then frees the request if the worker was stopped halfway.
        $task = 'approval'.$change->id.'x'.strtolower(Str::random(10));
        if (Cache::add(self::applyingKey($change->id), ['user' => $actor->id, 'task' => $task], now()->addMinutes(30))) {
            AssetTask::put($actor->id, $task, ['type' => 'approval', 'state' => 'queued', 'label' => $change->summary]);
            RunAssetApproval::dispatch($actor->id, $change->id, $task, $note);
        }

        return $task;
    }

    /**
     * Approve many requests at once. Each one is checked and applied on its own, so one that
     * fails (or that this user may not decide) does not stop the rest.
     */
    public function bulkApprove(Request $request, AssetChangeApprovalService $service)
    {
        $actor = $request->user();
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $approved = 0;
        $photosWaiting = 0;
        $skipped = 0;
        $failures = [];
        $started = [];
        AssetChangeRequest::whereIn('id', array_unique($data['ids']))->orderBy('id')->get()
            ->each(function (AssetChangeRequest $change) use ($actor, $service, $data, &$approved, &$photosWaiting, &$skipped, &$failures, &$started) {
                if ($change->status !== 'pending' || !AssetAccess::canDecide($actor, $change) || Cache::has(self::applyingKey($change->id))) {
                    $skipped++;

                    return;
                }
                if ($task = $this->approveInBackground($actor, $change, $data['note'] ?? null)) {
                    $started[] = $task;

                    return;
                }
                $error = $this->approveOne($actor, $change, $service, $data['note'] ?? null, result: $result);
                if ($error === null) {
                    $approved++;
                    $photosWaiting += (int) str_contains((string) $result, AssetController::PHOTO_WAITS);
                } else {
                    $failures[] = "#{$change->id} {$change->summary}: {$error}";
                }
            });

        session()->flash('started_asset_tasks', $started);
        if ($started && $approved === 0 && $failures === []) {
            return back();
        }
        if ($approved === 0 && $failures === []) {
            return back()->withErrors(['approval' => 'Nothing to approve: the selected requests are no longer pending.']);
        }
        $photoNote = $photosWaiting ? " {$photosWaiting} of them still need the photo approved in Photo Submissions." : '';
        if ($failures !== []) {
            $response = back()->withErrors(['approval' => count($failures).' request(s) could not be applied: '.implode(' | ', array_slice($failures, 0, 5))]);

            return $approved > 0 ? $response->with('success', "Approved and applied {$approved} request(s).{$photoNote}") : $response;
        }

        return back()->with('success', "Approved and applied {$approved} request(s)".($skipped ? " ({$skipped} skipped)." : '.').$photoNote);
    }

    /** Applies one pending request and marks it approved. Returns null on success, else the reason it failed. */
    public function approveOne($actor, AssetChangeRequest $change, AssetChangeApprovalService $service, ?string $note, bool $approveAnyway = false, ?callable $progress = null, ?string &$result = null): ?string
    {
        $onBehalfOf = AssetAccess::decidingOnBehalfOf($actor, $change);

        AssetController::takePhotosLeft();
        try {
            DB::transaction(function () use ($change, $actor, $onBehalfOf, $note, $service, $approveAnyway, $progress, &$result) {
                $lockedChange = AssetChangeRequest::query()->lockForUpdate()->findOrFail($change->id);
                throw_if($lockedChange->status !== 'pending', ValidationException::withMessages(['approval' => "This request was already {$lockedChange->status}."]));

                // A request saves its whole form, so it would silently undo what others saved in the meantime.
                $newer = AssetChangeApprovalService::newerAssets($lockedChange, Asset::whereIn('id', AssetChangeApprovalService::assetIds($lockedChange))->lockForUpdate()->get());
                if (!$approveAnyway && $newer->isNotEmpty()) {
                    throw ValidationException::withMessages(['approval' => $newer->pluck('asset_tag')->take(3)->implode(', ').' changed after this request was sent. Open the request to compare, then choose "Approve anyway" or reject it.']);
                }
                if (!$approveAnyway && $people = AssetChangeApprovalService::people($lockedChange)['changes']) {
                    throw ValidationException::withMessages(['approval' => 'The people changed after this request was sent ('.collect($people)->map(fn ($row) => "{$row['label']}: {$row['names']}")->implode('; ').'). Open the request to check, then choose "Approve anyway" or reject it.']);
                }

                $result = $service->apply($lockedChange, $actor, $progress);
                $lockedChange->update([
                    'status' => 'approved',
                    'reviewed_by' => $actor->id,
                    'approved_for_id' => $onBehalfOf,
                    'reviewed_at' => now(),
                    'review_note' => $note,
                    'failure_message' => null,
                ]);
                if ($lockedChange->action === AssetTickets::UPDATE_ACTION && $report = AssetStaffRequest::find($lockedChange->payload['staff_request_id'])) {
                    app(AssetTickets::class)->updateDecided($report, true);
                }
                if ((int) $lockedChange->requested_by !== (int) $actor->id) {
                    $lockedChange->requester?->notify(new AssetReviewFeedback(
                        'Your asset change request was approved.',
                        $lockedChange->summary.($result ? '. '.$result : ''),
                        route('admin.assets.approvals.index', ['tab' => 'changes', 'view' => 'mine'], false)
                    ));
                }
            });
            $result .= AssetController::takePhotosLeft();
        } catch (ValidationException $exception) {
            return implode(' ', collect($exception->errors())->flatten()->all());
        } catch (RuntimeException $exception) {
            $change->update(['failure_message' => $exception->getMessage()]);

            return $exception->getMessage();
        }

        $service->cleanupAfterDecision($change->fresh());
        $this->closeHandoffs($change);
        AssetAudit::log('Approve', "Approved asset request #{$change->id} from user #{$change->requested_by}: {$change->summary}".($onBehalfOf ? " (on behalf of user #{$onBehalfOf})" : '').'.');

        return null;
    }

    public function reject(Request $request, AssetChangeRequest $change, AssetChangeApprovalService $service)
    {
        $actor = $request->user();
        abort_unless(AssetAccess::canDecide($actor, $change), 403, 'Only the IT Supervisor, the EVP, or someone this task was handed to can reject it.');
        throw_if($change->status !== 'pending', ValidationException::withMessages(['approval' => "This request was already {$change->status}."]));
        if (Cache::has(self::applyingKey($change->id))) {
            return back()->withErrors(['approval' => self::ALREADY_APPLYING]);
        }

        $onBehalfOf = AssetAccess::decidingOnBehalfOf($actor, $change);

        $data = $request->validate(['note' => ['required', 'string', 'max:1000']]);
        DB::transaction(function () use ($change, $actor, $onBehalfOf, $data) {
            $lockedChange = AssetChangeRequest::query()->lockForUpdate()->findOrFail($change->id);
            throw_if($lockedChange->status !== 'pending', ValidationException::withMessages(['approval' => "This request was already {$lockedChange->status}."]));
            $lockedChange->update([
                'status' => 'rejected',
                'reviewed_by' => $actor->id,
                'approved_for_id' => $onBehalfOf,
                'reviewed_at' => now(),
                'review_note' => $data['note'] ?? null,
                'failure_message' => null,
            ]);
            $lockedChange->loadMissing('requester');
            $lockedChange->requester?->notify(new AssetReviewFeedback(
                'Your asset change request was rejected.',
                $lockedChange->summary.': '.$data['note'],
                route('admin.assets.approvals.index', ['tab' => 'changes', 'view' => 'mine'])
            ));
            if ($change->action === 'admin.assets.confirm-return' && $return = AssetStaffRequest::find($change->target_id)) {
                app(AssetTickets::class)->record($return, 'asset_return_not_approved', "The return was not approved yet: {$data['note']}");
            }
            if ($change->action === AssetTickets::UPDATE_ACTION && $report = AssetStaffRequest::find($change->payload['staff_request_id'])) {
                app(AssetTickets::class)->record($report, 'asset_update_not_approved', "The asset update was not approved yet: {$data['note']}");
                app(AssetTickets::class)->updateDecided($report, false);
            }
        });
        $service->cleanupAfterDecision($change->fresh());
        $this->closeHandoffs($change);
        AssetAudit::log('Reject', "Rejected asset request #{$change->id} from user #{$change->requested_by}: {$change->summary}. Reason: {$data['note']}", 'warning');

        return back()->with('success', 'Asset change request rejected.');
    }

    /** Hand one pending request or photo to an IT Associate or Intern. Only the IT Supervisor. */
    public function storeHandoff(Request $request)
    {
        $supervisor = $request->user();
        abort_unless(AssetAccess::canManageAssetDelegations($supervisor), 403);

        $data = $request->validate([
            'type' => ['required', 'in:change,photo,staff'],
            'id' => ['required_without:ids', 'integer'],
            'ids' => ['nullable', 'array', 'min:1', 'max:500', 'prohibited_if:type,staff'],
            'ids.*' => ['integer', 'distinct'],
            'to_user_id' => ['required', 'integer', 'exists:users,id'],
        ]);
        $delegate = User::with('position')->findOrFail($data['to_user_id']);
        abort_unless(AssetAccess::canReceiveHandoff($delegate), 422, 'Tasks can only be handed to an IT Associate or IT Intern.');

        if (isset($data['ids'])) {
            return $this->handOffTicked($data['type'], $data['ids'], $supervisor, $delegate);
        }

        [$task, $column, $label] = match ($data['type']) {
            'change' => [$task = AssetChangeRequest::findOrFail($data['id']), 'asset_change_request_id', "asset request #{$task->id}"],
            'photo' => [$task = AssetPhotoSubmission::findOrFail($data['id']), 'asset_photo_submission_id', "photo submission #{$task->id}"],
            'staff' => [$task = AssetStaffRequest::findOrFail($data['id']), 'asset_staff_request_id', "staff request #{$task->id}"],
        };
        $open = $data['type'] === 'staff'
            ? in_array($task->status, AssetStaffRequestController::ACTIVE_STATUSES, true)
            : $task->status === 'pending';
        throw_unless($open, ValidationException::withMessages(['approval' => 'This task was already handled, so it cannot be handed off.']));

        DB::transaction(function () use ($column, $task, $supervisor, $delegate) {
            // One holder per task: handing it to someone else takes it back from the previous delegate.
            AssetApprovalHandoff::query()
                ->where($column, $task->id)
                ->where('status', AssetApprovalHandoff::ACTIVE)
                ->update(['status' => AssetApprovalHandoff::TAKEN_BACK, 'taken_back_at' => now()]);

            AssetApprovalHandoff::create([
                $column => $task->id,
                'from_user_id' => $supervisor->id,
                'to_user_id' => $delegate->id,
                'status' => AssetApprovalHandoff::ACTIVE,
            ]);
        });

        AssetAudit::log('Handoff', "Handed {$label} to {$delegate->name} (user #{$delegate->id}).");

        return back()->with('success', "Handed off to {$delegate->name}.");
    }

    /** Every ticked request or photo to one person. One that was handled or handed to someone meanwhile is left as it is, and named. */
    private function handOffTicked(string $type, array $ids, User $supervisor, User $delegate)
    {
        [$model, $column, $label, $word] = $type === 'change'
            ? [AssetChangeRequest::class, 'asset_change_request_id', 'asset request', 'request']
            : [AssetPhotoSubmission::class, 'asset_photo_submission_id', 'photo submission', 'photo'];

        [$handed, $left] = DB::transaction(function () use ($model, $column, $type, $ids, $supervisor, $delegate) {
            $tasks = $model::query()->when($type === 'photo', fn ($query) => $query->with('asset:id,name,asset_tag'))
                ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $holders = AssetApprovalHandoff::with('toUser:id,name')
                ->whereIn($column, $ids)->where('status', AssetApprovalHandoff::ACTIVE)->get()->keyBy($column);
            $left = array_fill(0, count($ids) - $tasks->count(), 'one that no longer exists');
            $handed = [];
            foreach ($tasks as $task) {
                $holder = $holders->get($task->id);
                if ($task->status !== 'pending' || $holder) {
                    $name = $type === 'change' ? $task->summary : ($task->asset?->name ?? $task->asset_data['name'] ?? "photo #{$task->id}");
                    $left[] = $name.($task->status !== 'pending' ? ' (already handled)' : ' (already with '.($holder->toUser?->name ?? 'a former user').')');

                    continue;
                }
                AssetApprovalHandoff::create([
                    $column => $task->id,
                    'from_user_id' => $supervisor->id,
                    'to_user_id' => $delegate->id,
                    'status' => AssetApprovalHandoff::ACTIVE,
                ]);
                $handed[] = $task->id;
            }

            return [$handed, $left];
        });

        foreach ($handed as $id) {
            AssetAudit::log('Handoff', "Handed {$label} #{$id} to {$delegate->name} (user #{$delegate->id}).");
        }
        $count = count($handed);
        if (!$left) {
            return back()->with('success', "Handed off {$count} ".Str::plural($word, $count)." to {$delegate->name}.");
        }
        $more = count($left) - 5;

        return back()->with('error', "Handed off {$count} of ".count($ids)." to {$delegate->name}. Not handed off: "
            .implode(', ', array_slice($left, 0, 5)).($more > 0 ? " and {$more} more" : '').'.');
    }

    public function takeBackHandoff(Request $request, AssetApprovalHandoff $handoff)
    {
        abort_unless(AssetAccess::canManageAssetDelegations($request->user()), 403);
        throw_if($handoff->status !== AssetApprovalHandoff::ACTIVE, ValidationException::withMessages(['approval' => 'This task is no longer handed off.']));

        $handoff->update(['status' => AssetApprovalHandoff::TAKEN_BACK, 'taken_back_at' => now()]);
        $label = match (true) {
            (bool) $handoff->asset_change_request_id => "asset request #{$handoff->asset_change_request_id}",
            (bool) $handoff->asset_photo_submission_id => "photo submission #{$handoff->asset_photo_submission_id}",
            default => "staff request #{$handoff->asset_staff_request_id}",
        };
        AssetAudit::log('Take back', "Took back {$label} from user #{$handoff->to_user_id}.");

        return back()->with('success', 'Task taken back.');
    }

    private function closeHandoffs(AssetChangeRequest $change): void
    {
        AssetApprovalHandoff::query()
            ->where('asset_change_request_id', $change->id)
            ->where('status', AssetApprovalHandoff::ACTIVE)
            ->update(['status' => AssetApprovalHandoff::COMPLETED]);
    }

    public function storeDelegation(Request $request)
    {
        $supervisor = $request->user();
        abort_unless(AssetAccess::canManageAssetDelegations($supervisor), 403);

        $data = $request->validate([
            'associate_id' => ['required', 'integer', 'exists:users,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at', 'after:now'],
        ], ['ends_at.after' => 'Choose an end that is later than the start and than now.']);
        $associate = User::findOrFail($data['associate_id']);
        abort_unless(
            AssetAccess::canReceiveHandoff($associate),
            422,
            'Choose an IT Associate or IT Intern to delegate approvals to.'
        );

        // One period at a time per person, so revoking it really ends their access.
        $overlap = AssetApprovalDelegation::where('supervisor_id', $supervisor->id)->where('associate_id', $associate->id)->whereNull('revoked_at')->where('ends_at', '>', now())
            ->where('starts_at', '<', Carbon::parse($data['ends_at']))->where('ends_at', '>', Carbon::parse($data['starts_at']))->first();
        throw_if($overlap, ValidationException::withMessages(['associate_id' => "{$associate->name} can already approve from {$overlap?->starts_at->format('M j, g:i A')} to {$overlap?->ends_at->format('M j, g:i A')}. Revoke that first, or choose another period."]));

        AssetApprovalDelegation::create([
            'supervisor_id' => $supervisor->id,
            'associate_id' => $associate->id,
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
        ]);
        AssetAudit::log('Handoff', "Delegated all asset approvals to {$associate->name} (user #{$associate->id}) from {$data['starts_at']} to {$data['ends_at']}.");

        return back()->with('success', 'Temporary approval delegation created.');
    }

    public function revokeDelegation(Request $request, AssetApprovalDelegation $delegation)
    {
        abort_unless(AssetAccess::canManageAssetDelegations($request->user()), 403);
        abort_unless((int) $delegation->supervisor_id === (int) $request->user()->id, 403);

        if (!$delegation->revoked_at) {
            // Also the same person's other periods that overlap it, made before this was refused: revoked means no access.
            AssetApprovalDelegation::where('supervisor_id', $delegation->supervisor_id)->where('associate_id', $delegation->associate_id)->whereNull('revoked_at')
                ->where('starts_at', '<', $delegation->ends_at)->where('ends_at', '>', $delegation->starts_at)->update(['revoked_at' => now()]);
            AssetAudit::log('Take back', "Revoked the approval delegation to user #{$delegation->associate_id}.");
        }

        return back()->with('success', 'Approval delegation revoked.');
    }
}
