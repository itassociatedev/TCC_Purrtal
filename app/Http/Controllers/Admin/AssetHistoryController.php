<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetChange;
use App\Models\AssetChangeRequest;
use App\Models\AssetPhotoSubmission;
use App\Services\AssetTagGenerator;
use App\Services\TicketAccess;
use App\Support\AssetAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Changes tab: every saved edit of an asset, from any page. The whole IT department sees everyone's; others their own.
 * Asset History tab: the assets a user added, the archives they made or asked for, and their restore
 * requests, plus every rejected approval (asset requests and photo submissions) from Asset Management.
 * Executives and the IT Supervisor see everyone's history and every archived asset; everyone else sees their own.
 * Rejected tab: executives and the IT Supervisor act directly, so nothing of theirs is ever rejected and they see
 * everyone's. IT Associates, Interns and Admins send requests and see everyone's too, with a Mine/Everyone switch
 * (starting on Mine). Inventory and Procurement see only their own.
 */
class AssetHistoryController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::allows($user, AssetAccess::VIEW_HISTORY), 403);
        $all = AssetAccess::seesEverything($user);
        $validated = $request->validate([
            'tab' => ['nullable', Rule::in(['archived', 'added', 'requests', 'rejected', 'changes'])],
            'search' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'scope' => ['nullable', Rule::in(['mine', 'all'])],
            'action' => ['nullable', Rule::in(['admin.assets.store', 'admin.assets.archive', 'admin.assets.bulk-archive', 'admin.assets.archived.restore'])],
        ]);
        $filters = [
            'tab' => $validated['tab'] ?? 'archived',
            'search' => trim((string) ($validated['search'] ?? '')),
            'from' => $validated['from'] ?? '',
            'to' => $validated['to'] ?? '',
            'status' => $validated['status'] ?? '',
            'action' => $validated['action'] ?? '',
        ];
        $search = $filters['search'];
        $term = '%'.$search.'%';
        // Only the opened tab is read; the others show their count.
        $open = fn (string $tab) => $filters['tab'] === $tab;

        $added = Asset::query()
            ->with('creator:id,name')
            ->whereNotNull('created_by')
            ->when(!$all, fn ($query) => $query->where('created_by', $user->id))
            ->when($search !== '', fn ($query) => $query->where(function ($match) use ($term) {
                $match->where('name', 'like', $term)
                    ->orWhere('asset_tag', 'like', $term)
                    ->orWhere('branch', 'like', $term)
                    ->orWhere('department', 'like', $term)
                    ->orWhereHas('creator', fn ($creator) => $creator->where('name', 'like', $term));
            }))
            ->when($filters['from'] !== '', fn ($query) => $query->whereDate('created_at', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn ($query) => $query->whereDate('created_at', '<=', $filters['to']))
            ->latest();

        $archived = ArchivedAsset::query()
            ->visibleTo($user)
            ->with(['archiver:id,name', 'archiveRequester:id,name'])
            ->when($search !== '', fn ($query) => $query->where(function ($match) use ($term) {
                $match->where('name', 'like', $term)
                    ->orWhere('asset_tag', 'like', $term)
                    ->orWhere('branch', 'like', $term)
                    ->orWhere('archive_reason', 'like', $term)
                    ->orWhereHas('archiver', fn ($archiver) => $archiver->where('name', 'like', $term))
                    ->orWhereHas('archiveRequester', fn ($requester) => $requester->where('name', 'like', $term));
            }))
            ->when($filters['from'] !== '', fn ($query) => $query->whereDate('archived_at', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn ($query) => $query->whereDate('archived_at', '<=', $filters['to']))
            ->latest('archived_at');

        $pendingRestoreIds = AssetChangeRequest::query()
            ->where('action', 'admin.assets.archived.restore')
            ->where('status', 'pending')
            ->pluck('target_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $canRestoreDirectly = AssetAccess::canDirectly($user, AssetAccess::RESTORE);
        $canRequestRestore = AssetAccess::needsApproval($user, AssetAccess::RESTORE);
        $branchCodes = AssetAccess::branchCodes($user);
        $archivedRow = fn (ArchivedAsset $asset) => [
            'id' => $asset->id,
            'name' => $asset->name,
            'asset_tag' => $asset->asset_tag,
            'branch' => $asset->branch,
            'archived_at' => $asset->archived_at,
            'archive_reason' => $asset->archive_reason,
            'archived_by' => $asset->archiver?->only(['id', 'name']),
            'requested_by' => $asset->archiveRequester?->only(['id', 'name']),
            'proof_url' => $asset->archive_proof_path ? route('admin.assets.archived.proof', $asset) : null,
            'restore_pending' => in_array((int) $asset->id, $pendingRestoreIds, true),
            'can_restore' => $canRestoreDirectly,
            'can_request_restore' => $canRequestRestore && $this->inUserBranches($user, $asset, $branchCodes),
        ];

        $requests = AssetChangeRequest::query()
            ->with(['requester:id,name', 'reviewer:id,name'])
            ->when(!$all, fn ($query) => $query->where('requested_by', $user->id))
            ->whereIn('action', ['admin.assets.store', 'admin.assets.archive', 'admin.assets.bulk-archive', 'admin.assets.archived.restore'])
            ->when($filters['action'] !== '', fn ($query) => $query->where('action', $filters['action']))
            ->when($filters['status'] !== '', fn ($query) => $query->where('status', $filters['status']))
            ->when($search !== '', fn ($query) => $query->where(function ($match) use ($term) {
                $match->where('action', 'like', $term)
                    ->orWhere('summary', 'like', $term)
                    ->orWhere('review_note', 'like', $term)
                    ->orWhereHas('requester', fn ($requester) => $requester->where('name', 'like', $term))
                    ->orWhereHas('reviewer', fn ($reviewer) => $reviewer->where('name', 'like', $term));
            }))
            ->when($filters['from'] !== '', fn ($query) => $query->whereDate('created_at', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn ($query) => $query->whereDate('created_at', '<=', $filters['to']))
            ->latest();
        $requestRow = fn (AssetChangeRequest $change) => [
            'id' => $change->id,
            'action' => $change->action,
            'summary' => $change->summary,
            'status' => $change->status,
            'requester' => $change->requester?->only(['id', 'name']),
            'reviewer' => $change->reviewer?->only(['id', 'name']),
            'review_note' => $change->review_note,
            'created_at' => $change->created_at,
            'reviewed_at' => $change->reviewed_at,
        ];

        $seesAllChanges = $all || AssetAccess::isItStaff($user);
        $changes = AssetChange::query()
            ->with(['user:id,name', 'requester:id,name', 'ticket:id,ticket_code'])
            ->when(!$seesAllChanges, fn ($query) => $query->where(fn ($mine) => $mine->where('user_id', $user->id)->orWhere('requested_by', $user->id)))
            ->when($search !== '', fn ($query) => $query->where(function ($match) use ($term) {
                $match->where('asset_tag', 'like', $term)
                    ->orWhere('asset_name', 'like', $term)
                    ->orWhere('details', 'like', $term)
                    ->orWhereHas('user', fn ($person) => $person->where('name', 'like', $term))
                    ->orWhereHas('requester', fn ($person) => $person->where('name', 'like', $term))
                    ->orWhereHas('ticket', fn ($ticket) => $ticket->where('ticket_code', 'like', $term));
            }))
            ->when($filters['from'] !== '', fn ($query) => $query->whereDate('created_at', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn ($query) => $query->whereDate('created_at', '<=', $filters['to']))
            ->latest('id');

        $canSwitchRejectedScope = !$all && AssetAccess::isItStaff($user);
        $rejectedScope = $all ? 'all' : ($canSwitchRejectedScope ? ($validated['scope'] ?? 'mine') : 'mine');
        [$rejectedPhotos, $rejectedChanges] = $this->rejectedQueries($user, $rejectedScope === 'mine', $search, $filters);

        return Inertia::render('Admin/AssetHistory', [
            'counts' => [
                'archived' => (clone $archived)->count(),
                'added' => (clone $added)->count(),
                'requests' => (clone $requests)->count(),
                'changes' => (clone $changes)->count(),
                'rejected' => (clone $rejectedPhotos)->count() + (clone $rejectedChanges)->count(),
            ],
            'added' => $open('added') ? $added->paginate(15, ['id', 'name', 'asset_tag', 'branch', 'department', 'created_by', 'created_at'], 'added_page')->withQueryString() : null,
            'archived' => $open('archived') ? $archived->paginate(15, ['*'], 'archived_page')->withQueryString()->through($archivedRow) : null,
            'requests' => $open('requests') ? $requests->paginate(15, ['id', 'action', 'summary', 'status', 'requested_by', 'reviewed_by', 'review_note', 'created_at', 'reviewed_at'], 'requests_page')->withQueryString()->through($requestRow) : null,
            'rejected' => $open('rejected') ? $this->rejectedPage($rejectedPhotos, $rejectedChanges) : null,
            'changes' => $open('changes') ? $changes->paginate(15, ['*'], 'changes_page')->withQueryString() : null,
            'seesAllChanges' => $seesAllChanges,
            'canOpenTickets' => TicketAccess::role($user) !== 'employee',
            'rejectedScope' => $rejectedScope,
            'canSwitchRejectedScope' => $canSwitchRejectedScope,
            'seesEverything' => $all,
            'filters' => $filters,
        ]);
    }

    /**
     * Everything sent for approval in Asset Management that IT rejected: asset requests (add, edit, archive,
     * transfer, import ...) and photo submissions. $onlyMine limits it to what the user sent.
     *
     * @return array{Builder, Builder} photos, requests
     */
    private function rejectedQueries($user, bool $onlyMine, string $search, array $filters): array
    {
        $term = '%'.$search.'%';

        $photos = AssetPhotoSubmission::query()
            ->where('status', 'rejected')
            ->when($onlyMine, fn ($query) => $query->where('submitted_by', $user->id))
            ->when($search !== '', fn ($query) => $query->where(function ($match) use ($term) {
                $match->where('rejection_reason', 'like', $term)
                    ->orWhere('asset_data', 'like', $term)
                    ->orWhereHas('asset', fn ($asset) => $asset->where('name', 'like', $term)->orWhere('asset_tag', 'like', $term))
                    ->orWhereHas('submitter', fn ($person) => $person->where('name', 'like', $term))
                    ->orWhereHas('reviewer', fn ($person) => $person->where('name', 'like', $term));
            }))
            ->when($filters['from'] !== '', fn ($query) => $query->whereDate('reviewed_at', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn ($query) => $query->whereDate('reviewed_at', '<=', $filters['to']));

        $changes = AssetChangeRequest::query()
            ->where('status', 'rejected')
            ->when($onlyMine, fn ($query) => $query->where('requested_by', $user->id))
            ->when($search !== '', fn ($query) => $query->where(function ($match) use ($term) {
                $match->where('action', 'like', $term)
                    ->orWhere('summary', 'like', $term)
                    ->orWhere('review_note', 'like', $term)
                    ->orWhereHas('requester', fn ($person) => $person->where('name', 'like', $term))
                    ->orWhereHas('reviewer', fn ($person) => $person->where('name', 'like', $term));
            }))
            ->when($filters['from'] !== '', fn ($query) => $query->whereDate('reviewed_at', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn ($query) => $query->whereDate('reviewed_at', '<=', $filters['to']));

        return [$photos, $changes];
    }

    /** The database merges and sorts both kinds, so only the 15 rows shown are read in full. */
    private function rejectedPage(Builder $photos, Builder $changes): LengthAwarePaginator
    {
        $rejectedAt = 'COALESCE(reviewed_at, updated_at) AS rejected_at';
        $page = $photos->toBase()->select('id')->selectRaw("'photo' AS kind, {$rejectedAt}")
            ->unionAll($changes->toBase()->select('id')->selectRaw("'change' AS kind, {$rejectedAt}"))
            ->orderByDesc('rejected_at')->orderByDesc('kind')->orderByDesc('id')
            ->paginate(15, ['*'], 'rejected_page')
            ->withQueryString();
        $ids = fn (string $kind) => $page->getCollection()->where('kind', $kind)->pluck('id');

        $rows = [
            'photo' => AssetPhotoSubmission::with(['asset:id,name,asset_tag', 'submitter:id,name', 'reviewer:id,name', 'reviewedOnBehalfOf:id,name'])
                ->whereIn('id', $ids('photo'))->get()->keyBy('id')->map(function (AssetPhotoSubmission $submission) {
                $draft = is_array($submission->asset_data) ? $submission->asset_data : [];

                return [
                    'key' => 'photo-'.$submission->id,
                    'kind' => 'photo',
                    'action' => null,
                    'asset_id' => $submission->asset_id,
                    'asset_tag' => $submission->asset?->asset_tag ?? ($draft['asset_tag'] ?? null),
                    'asset_name' => $submission->asset?->name ?? ($draft['name'] ?? null),
                    'summary' => $submission->submission_type === 'new_asset' ? 'New asset with photo' : 'Photo for an existing asset',
                    'reason' => $submission->rejection_reason,
                    'submitted_by' => $submission->submitter?->only(['id', 'name']),
                    'reviewed_by' => $submission->reviewer?->only(['id', 'name']),
                    'on_behalf_of' => $submission->reviewedOnBehalfOf?->only(['id', 'name']),
                    'rejected_at' => $submission->reviewed_at ?? $submission->updated_at,
                ];
            }),
            'change' => AssetChangeRequest::with(['requester:id,name', 'reviewer:id,name', 'approvedFor:id,name'])
                ->whereIn('id', $ids('change'))->get(['id', 'action', 'summary', 'review_note', 'requested_by', 'reviewed_by', 'approved_for_id', 'reviewed_at', 'updated_at'])->keyBy('id')->map(fn (AssetChangeRequest $change) => [
                'key' => 'change-'.$change->id,
                'kind' => 'request',
                'action' => $change->action,
                'asset_id' => null,
                'asset_tag' => null,
                'asset_name' => null,
                'summary' => $change->summary,
                'reason' => $change->review_note,
                'submitted_by' => $change->requester?->only(['id', 'name']),
                'reviewed_by' => $change->reviewer?->only(['id', 'name']),
                'on_behalf_of' => $change->approvedFor?->only(['id', 'name']),
                'rejected_at' => $change->reviewed_at ?? $change->updated_at,
            ]),
        ];

        return $page->through(fn ($row) => $rows[$row->kind][$row->id]);
    }

    /** IT staff may request any restore; Inventory only for their own branch. */
    private function inUserBranches($user, ArchivedAsset $asset, array $branchCodes): bool
    {
        if (!AssetAccess::isBranchLimited($user)) {
            return true;
        }

        $code = AssetTagGenerator::codeForBranch($asset->branch)
            ?? AssetTagGenerator::codeForBranch(explode('-', (string) $asset->asset_tag)[0]);

        return $code !== null && in_array($code, $branchCodes, true);
    }
}
