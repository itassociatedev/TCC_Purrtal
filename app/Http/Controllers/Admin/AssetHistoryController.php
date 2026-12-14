<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Services\AssetTagGenerator;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Asset History tab: the assets a user added, the archives they made or asked for, and their restore
 * requests. Executives and the IT Supervisor see everyone's history and every archived asset.
 */
class AssetHistoryController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::allows($user, AssetAccess::VIEW_HISTORY), 403);
        $all = AssetAccess::seesEverything($user);
        $validated = $request->validate([
            'tab' => ['nullable', Rule::in(['archived', 'added', 'requests'])],
            'search' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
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
            ->latest()
            ->paginate(15, ['id', 'name', 'asset_tag', 'branch', 'department', 'created_by', 'created_at'], 'added_page')
            ->withQueryString();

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
            ->latest('archived_at')
            ->paginate(15, ['*'], 'archived_page')
            ->withQueryString();

        $pendingRestoreIds = AssetChangeRequest::query()
            ->where('action', 'admin.assets.archived.restore')
            ->where('status', 'pending')
            ->pluck('target_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $canRestoreDirectly = AssetAccess::canDirectly($user, AssetAccess::RESTORE);
        $canRequestRestore = AssetAccess::needsApproval($user, AssetAccess::RESTORE);
        $branchCodes = AssetAccess::branchCodes($user);
        $archived->through(fn (ArchivedAsset $asset) => [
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
        ]);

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
            ->latest()
            ->paginate(15, ['*'], 'requests_page')
            ->withQueryString()
            ->through(fn (AssetChangeRequest $change) => [
                'id' => $change->id,
                'action' => $change->action,
                'summary' => $change->summary,
                'status' => $change->status,
                'requester' => $change->requester?->only(['id', 'name']),
                'reviewer' => $change->reviewer?->only(['id', 'name']),
                'review_note' => $change->review_note,
                'created_at' => $change->created_at,
                'reviewed_at' => $change->reviewed_at,
            ]);

        return Inertia::render('Admin/AssetHistory', [
            'added' => $added,
            'archived' => $archived,
            'requests' => $requests,
            'seesEverything' => $all,
            'filters' => $filters,
        ]);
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
