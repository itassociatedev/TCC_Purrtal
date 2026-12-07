<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetApprovalDelegation;
use App\Models\AssetChangeRequest;
use App\Models\AssetPhotoSubmission;
use App\Models\User;
use App\Notifications\AssetReviewFeedback;
use App\Services\AssetChangeApprovalService;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;

class AssetApprovalController extends Controller
{
    /** The asset a change request is about. A confirm-return request targets a staff request, not an asset. */
    private static function targetAssetId(AssetChangeRequest $change): ?int
    {
        if ($change->action === 'admin.assets.confirm-return') {
            return $change->target_id ? \App\Models\AssetStaffRequest::whereKey($change->target_id)->value('asset_id') : null;
        }

        return $change->target_id;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::canViewAssetApprovals($user), 403);

        $requestDetails = fn (AssetChangeRequest $change) => [
            'id' => $change->id,
            'action' => $change->action,
            'summary' => $change->summary,
            'payload' => $change->payload,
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
                    ->map(fn ($id) => (int) $id);
            })->unique()->values();
            $userIds = $changes->flatMap(function (AssetChangeRequest $change) {
                $payload = $change->payload ?? [];
                return collect([$payload['user_id'] ?? null, $payload['team_leader_id'] ?? null])
                    ->merge(is_array($payload['user_ids'] ?? null) ? $payload['user_ids'] : [])
                    ->filter(fn ($id) => is_numeric($id))
                    ->map(fn ($id) => (int) $id);
            })->unique()->values();
            $assetsById = $assetIds->isEmpty()
                ? collect()
                : Asset::whereIn('id', $assetIds)->get(['id', 'asset_tag', 'name'])->keyBy('id');
            $usersById = $userIds->isEmpty()
                ? collect()
                : User::whereIn('id', $userIds)->get(['id', 'name'])->keyBy('id');

            return $page->through(function (AssetChangeRequest $change) use ($requestDetails, $assetsById, $usersById) {
                $payload = $change->payload ?? [];
                $relatedAssetIds = collect([self::targetAssetId($change), $payload['id'] ?? null])
                    ->merge(is_array($payload['ids'] ?? null) ? $payload['ids'] : [])
                    ->filter(fn ($id) => is_numeric($id))
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();
                $relatedUserIds = collect([$payload['user_id'] ?? null, $payload['team_leader_id'] ?? null])
                    ->merge(is_array($payload['user_ids'] ?? null) ? $payload['user_ids'] : [])
                    ->filter(fn ($id) => is_numeric($id))
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                return $requestDetails($change) + [
                    'related_assets' => $relatedAssetIds->map(fn (int $id) => [
                        'id' => $id,
                        'asset_tag' => $assetsById->get($id)?->asset_tag,
                        'name' => $assetsById->get($id)?->name,
                    ])->values(),
                    'related_users' => $relatedUserIds->map(fn (int $id) => [
                        'id' => $id,
                        'name' => $usersById->get($id)?->name,
                        'role' => (int) ($payload['team_leader_id'] ?? 0) === $id
                            ? 'Team leader'
                            : ((int) ($payload['user_id'] ?? 0) === $id ? 'Assignee' : 'Accountable employee'),
                    ])->values(),
                ];
            });
        };
        $requestQuery = AssetChangeRequest::with(['requester:id,name', 'reviewer:id,name', 'approvedFor:id,name']);
        $requests = $formatRequestPage((clone $requestQuery)
            ->where('status', 'pending')
            ->latest()
            ->paginate(25, ['*'], 'requests_page'));
        $myRequests = $formatRequestPage((clone $requestQuery)
            ->where('requested_by', $user->id)
            ->latest()
            ->paginate(25, ['*'], 'my_requests_page'));
        $history = $formatRequestPage((clone $requestQuery)
            ->whereIn('status', ['approved', 'rejected'])
            ->latest('reviewed_at')
            ->paginate(25, ['*'], 'history_page'));

        $pendingSubmissions = AssetPhotoSubmission::with(['asset:id,name,asset_tag,branch,department,category', 'submitter:id,name'])
            ->where('status', 'pending')
            ->latest()
            ->paginate(25);
        $this->attachDraftAssetData($pendingSubmissions);

        $rejectedPhotoQuery = AssetPhotoSubmission::with([
            'asset:id,name,asset_tag,branch,department,category',
            'submitter:id,name',
            'reviewer:id,name',
            'reviewedOnBehalfOf:id,name',
        ])->where('status', 'rejected');
        if (!AssetAccess::isItIntern($user) && !AssetAccess::isFullManager($user)) {
            $rejectedPhotoQuery->where('submitted_by', $user->id);
        }
        $rejectedSubmissions = $rejectedPhotoQuery->latest()->paginate(25, ['*'], 'rejected_photos_page');
        $this->attachDraftAssetData($rejectedSubmissions);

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
                ->filter(fn (User $candidate) => AssetAccess::isItAssociate($candidate) || AssetAccess::isItIntern($candidate))
                ->map(fn (User $candidate) => [
                    'id' => $candidate->id,
                    'name' => $candidate->name,
                    'position' => $candidate->position?->name ?: $candidate->role?->name,
                ])->values()
            : [];

        return Inertia::render('Admin/AssetApprovals', [
            'requests' => $requests,
            'myRequests' => $myRequests,
            'history' => $history,
            'pendingSubmissions' => $pendingSubmissions,
            'rejectedSubmissions' => $rejectedSubmissions,
            'pendingCount' => AssetPhotoSubmission::where('status', 'pending')->count(),
            'canDecidePhotos' => AssetAccess::canReviewPhotos($user),
            'delegations' => $delegations,
            'associates' => $associates,
            'canApprove' => AssetAccess::canReviewAssetActions($user),
            'canManageDelegations' => AssetAccess::canManageAssetDelegations($user),
            // Staff issue reports and return requests (sent from My Assets) are handled here too.
            'canHandleStaffRequests' => $canHandleStaffRequests = AssetStaffRequestController::canHandle($user),
            'openStaffRequestCount' => $canHandleStaffRequests
                ? \App\Models\AssetStaffRequest::whereIn('status', AssetStaffRequestController::ACTIVE_STATUSES)->count()
                : 0,
            'canConfirmReturnsDirectly' => AssetAccess::canManageAssets($user),
            'conditionOptions' => $canHandleStaffRequests
                ? (app(\App\Services\AssetDropdownOptionService::class)->forForms()['conditions'] ?? [])
                : [],
            'initialTab' => match ($request->query('tab')) {
                'photos' => 'photos',
                'staff-requests' => $canHandleStaffRequests ? 'staffRequests' : 'changes',
                default => 'changes',
            },
            'initialRequestView' => in_array($request->query('view'), ['mine', 'history'], true)
                ? $request->query('view')
                : 'queue',
            'initialPhotoTab' => $request->query('view') === 'mine' ? 'rejected' : 'pending',
        ]);
    }

    private function attachDraftAssetData($page): void
    {
        $page->getCollection()->each(function (AssetPhotoSubmission $submission) {
            if (!$submission->asset && $submission->asset_data) {
                $submission->setRelation('asset', new Asset($submission->asset_data));
            }
        });
    }

    public function downloadFile(Request $request, AssetChangeRequest $change, int $file)
    {
        abort_unless(AssetAccess::canViewAssetApprovals($request->user()), 403);
        abort_if($change->status !== 'pending', 404);

        $metadata = array_values($change->files ?? [])[$file] ?? null;
        $path = $metadata['path'] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404, 'The approval attachment is unavailable.');

        return Storage::disk('local')->download($path, $metadata['name'] ?? basename($path));
    }

    public function approve(Request $request, AssetChangeRequest $change, AssetChangeApprovalService $service)
    {
        $actor = $request->user();
        abort_unless(AssetAccess::canReviewAssetActions($actor), 403);
        abort_if($change->status !== 'pending', 422, 'Only pending asset changes can be approved.');

        $delegation = AssetAccess::isItSupervisor($actor) || AssetAccess::isFullManager($actor)
            ? null
            : AssetAccess::activeAssetDelegation($actor);
        abort_unless(AssetAccess::isItSupervisor($actor) || AssetAccess::isFullManager($actor) || $delegation, 403);

        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        try {
            DB::transaction(function () use ($change, $actor, $delegation, $data, $service) {
                $lockedChange = AssetChangeRequest::query()->lockForUpdate()->findOrFail($change->id);
                abort_if($lockedChange->status !== 'pending', 422, 'Only pending asset changes can be approved.');

                $service->apply($lockedChange, $actor);
                $lockedChange->update([
                    'status' => 'approved',
                    'reviewed_by' => $actor->id,
                    'approved_for_id' => $delegation?->supervisor_id,
                    'reviewed_at' => now(),
                    'review_note' => $data['note'] ?? null,
                    'failure_message' => null,
                ]);
            });
        } catch (ValidationException $exception) {
            return back()->withErrors(['approval' => implode(' ', collect($exception->errors())->flatten()->all())]);
        } catch (RuntimeException $exception) {
            $change->update(['failure_message' => $exception->getMessage()]);

            return back()->withErrors(['approval' => $exception->getMessage()]);
        }

        $service->cleanupAfterDecision($change->fresh());

        return back()->with('success', 'Asset change approved and applied.');
    }

    public function reject(Request $request, AssetChangeRequest $change, AssetChangeApprovalService $service)
    {
        $actor = $request->user();
        abort_unless(AssetAccess::canReviewAssetActions($actor), 403);
        abort_if($change->status !== 'pending', 422, 'Only pending asset changes can be rejected.');

        $delegation = AssetAccess::isItSupervisor($actor) || AssetAccess::isFullManager($actor)
            ? null
            : AssetAccess::activeAssetDelegation($actor);
        abort_unless(AssetAccess::isItSupervisor($actor) || AssetAccess::isFullManager($actor) || $delegation, 403);

        $data = $request->validate(['note' => ['required', 'string', 'max:1000']]);
        DB::transaction(function () use ($change, $actor, $delegation, $data) {
            $lockedChange = AssetChangeRequest::query()->lockForUpdate()->findOrFail($change->id);
            abort_if($lockedChange->status !== 'pending', 422, 'Only pending asset changes can be rejected.');
            $lockedChange->update([
                'status' => 'rejected',
                'reviewed_by' => $actor->id,
                'approved_for_id' => $delegation?->supervisor_id,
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
        });
        $service->cleanupAfterDecision($change->fresh());

        return back()->with('success', 'Asset change request rejected.');
    }

    public function storeDelegation(Request $request)
    {
        $supervisor = $request->user();
        abort_unless(AssetAccess::canManageAssetDelegations($supervisor), 403);

        $data = $request->validate([
            'associate_id' => ['required', 'integer', 'exists:users,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ]);
        $associate = User::findOrFail($data['associate_id']);
        abort_unless(
            AssetAccess::isItAssociate($associate) || AssetAccess::isItIntern($associate),
            422,
            'Choose an IT Associate or IT Intern to delegate approvals to.'
        );

        AssetApprovalDelegation::create([
            'supervisor_id' => $supervisor->id,
            'associate_id' => $associate->id,
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
        ]);

        return back()->with('success', 'Temporary approval delegation created.');
    }

    public function revokeDelegation(Request $request, AssetApprovalDelegation $delegation)
    {
        abort_unless(AssetAccess::canManageAssetDelegations($request->user()), 403);
        abort_unless((int) $delegation->supervisor_id === (int) $request->user()->id, 403);

        if (!$delegation->revoked_at) {
            $delegation->update(['revoked_at' => now()]);
        }

        return back()->with('success', 'Approval delegation revoked.');
    }
}
