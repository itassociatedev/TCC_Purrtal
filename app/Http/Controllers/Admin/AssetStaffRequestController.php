<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetApprovalHandoff;
use App\Models\AssetStaffRequest;
use App\Models\SystemLog;
use App\Services\AssetAccountabilityService;
use App\Services\AssetTickets;
use App\Services\BrokenAssetPhotos;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * IT's queue of employee issue reports and return requests. Requests with a ticket are worked on in the
 * ticket; AssetStaffRequest::scopeQueuedFor decides which ones are still listed as active here.
 * Status changes are not accountability changes, so they are not queued for approval.
 * Confirming a return releases the asset and goes through the approval queue like unassign.
 */
class AssetStaffRequestController extends Controller
{
    public const ACTIVE_STATUSES = ['open', 'in_progress'];

    /**
     * Same people who decide approvals: IT Supervisor, EVP, or a supervisor's active delegate. An IT
     * Associate/Intern the supervisor handed a request to handles that request only. Without a row:
     * may this user handle any staff request (opens the list).
     */
    public static function canHandle($user, ?AssetStaffRequest $row = null): bool
    {
        if (self::handlesAll($user)) {
            return true;
        }

        return $row
            ? AssetAccess::activeHandoff($user, $row) !== null
            : AssetAccess::handedOffStaffRequestIds($user) !== [];
    }

    /** Sees and handles every staff request, not only handed-off ones. */
    public static function handlesAll($user): bool
    {
        return AssetAccess::canApprove($user) || AssetAccess::activeAssetDelegation($user) !== null;
    }

    /** A handed-off request is confirmed as returned directly; the supervisor already chose who handles it. */
    public static function confirmsReturnDirectly($user, AssetStaffRequest $row): bool
    {
        return AssetAccess::canDirectly($user, AssetAccess::ASSIGN) || AssetAccess::activeHandoff($user, $row) !== null;
    }

    private function closeHandoffs(AssetStaffRequest $row): void
    {
        if (\Illuminate\Support\Facades\Schema::hasColumn('asset_approval_handoffs', 'asset_staff_request_id')) {
            AssetApprovalHandoff::query()
                ->where('asset_staff_request_id', $row->id)
                ->where('status', AssetApprovalHandoff::ACTIVE)
                ->update(['status' => AssetApprovalHandoff::COMPLETED]);
        }
    }

    public function index(Request $request)
    {
        abort_unless(self::canHandle($request->user()), 403);

        $scope = $request->query('scope') === 'closed' ? 'closed' : 'active';
        $user = $request->user();
        $onlyIds = self::handlesAll($user) ? null : AssetAccess::handedOffStaffRequestIds($user);
        $requests = AssetStaffRequest::with(['user:id,name', 'handledBy:id,name', 'assignment:id,asset_tag,accountability_type,is_team_leader', 'ticket'])
            ->when($onlyIds !== null, fn ($query) => $query->whereIn('id', $onlyIds ?: [0]))
            ->when($scope === 'active',
                fn ($query) => $query->queuedFor($user)->oldest(),
                fn ($query) => $query->whereNotIn('status', self::ACTIVE_STATUSES)->latest('resolved_at')->limit(100))
            ->get();

        $assets = Asset::whereIn('id', $requests->pluck('asset_id')->unique())->get(['id', 'name', 'asset_tag', 'condition', 'asset_status', 'branch'])->keyBy('id');

        // The supervisor sees who holds each handed-off request and can take it back.
        $handoffs = AssetAccess::canManageAssetDelegations($user)
            && \Illuminate\Support\Facades\Schema::hasColumn('asset_approval_handoffs', 'asset_staff_request_id')
            ? AssetApprovalHandoff::with('toUser:id,name')
                ->whereIn('asset_staff_request_id', $requests->pluck('id'))
                ->where('status', AssetApprovalHandoff::ACTIVE)
                ->get()
                ->keyBy('asset_staff_request_id')
            : collect();

        return response()->json([
            'requests' => $requests->map(function (AssetStaffRequest $row) use ($assets, $handoffs, $user) {
                $asset = $assets->get($row->asset_id);
                $handoff = $handoffs->get($row->id);

                return [
                    'id' => $row->id,
                    'kind' => $row->kind,
                    'issue_type' => $row->issue_type,
                    'description' => $row->description,
                    'photo_url' => $row->photo_path ? Storage::disk('public')->url($row->photo_path) : null,
                    'status' => $row->status,
                    'ticket_code' => $row->ticket?->ticket_code,
                    'created_at' => $row->created_at?->toIso8601String(),
                    'employee' => $row->user?->name,
                    'asset_id' => $row->asset_id,
                    'asset_exists' => (bool) $asset,
                    'asset_tag' => $asset?->asset_tag ?? $row->assignment?->asset_tag,
                    'asset_name' => $asset?->name,
                    'asset_condition' => $asset?->condition,
                    'asset_branch' => $asset?->branch,
                    'accountability_type' => $row->assignment?->accountability_type,
                    'handled_by' => $row->handledBy?->name,
                    'resolution_note' => $row->resolution_note,
                    'resolved_at' => $row->resolved_at?->toIso8601String(),
                    'handoff' => $handoff ? ['id' => $handoff->id, 'to' => $handoff->toUser?->only(['id', 'name'])] : null,
                    'can_confirm_directly' => self::confirmsReturnDirectly($user, $row),
                ];
            })->values(),
        ]);
    }

    /** Issue: in_progress / resolved / rejected. Return: in_progress / rejected (resolving is "Confirm return"). */
    public function update(Request $request, AssetStaffRequest $staffRequest)
    {
        abort_unless(self::canHandle($request->user(), $staffRequest), 403);

        $allowed = $staffRequest->kind === 'return' ? ['in_progress', 'rejected'] : ['in_progress', 'resolved', 'rejected'];
        $data = $request->validate([
            'status' => ['required', Rule::in($allowed)],
            'resolution_note' => ['nullable', 'string', 'max:1000', Rule::requiredIf(fn () => $request->input('status') === 'rejected')],
        ], [
            'status.in' => 'Use "Confirm return" to close a return request.',
            'resolution_note.required' => 'Give the employee a reason for rejecting the request.',
        ]);

        DB::transaction(function () use ($request, $staffRequest, $data) {
            $row = AssetStaffRequest::whereKey($staffRequest->id)->lockForUpdate()->firstOrFail();
            $this->ensureActive($row);
            if ($row->ticket_id && !($row->kind === 'return' && $data['status'] === 'rejected')) {
                throw ValidationException::withMessages(['request' => "Work on this in its ticket ({$row->ticket?->ticket_code})."]);
            }

            $closing = $data['status'] !== 'in_progress';
            $row->update([
                'status' => $data['status'],
                'handled_by' => $request->user()->id,
                'resolution_note' => $data['resolution_note'] ?? $row->resolution_note,
                'resolved_at' => $closing ? now() : null,
            ]);
            if ($closing) {
                $this->closeHandoffs($row);
            }
            if ($row->ticket_id) {
                app(AssetTickets::class)->record($row, 'asset_return_declined', "Return declined: {$data['resolution_note']}");
                app(AssetTickets::class)->finishReturn($row, "Return declined: {$data['resolution_note']}");
            }

            $this->log($request, $row, match ($data['status']) {
                'in_progress' => 'marked in progress',
                'resolved' => 'resolved',
                'rejected' => 'rejected',
            });
        });

        return back()->with('success', 'Staff request updated.');
    }

    /** IT received the returned asset: release it with the condition on return and close the request. */
    public function confirmReturn(Request $request, AssetStaffRequest $staffRequest)
    {
        // IT staff reach this through an approved request (QueueAssetChangesForApproval), or
        // directly when the supervisor handed them this request.
        abort_unless($request->attributes->get('asset_change_approval_bypass')
            || self::confirmsReturnDirectly(Auth::user(), $staffRequest), 403);

        $data = $request->validate([
            'condition_on_return' => ['required', 'string', 'max:100'],
            'resolution_note' => ['nullable', 'string', 'max:1000'],
        ], [
            'condition_on_return.required' => 'Record the condition the asset came back in.',
        ]);
        if (!$request->attributes->get('asset_change_approval_bypass') && $staffRequest->asset) {
            BrokenAssetPhotos::check($request, 'broken_photo', $staffRequest->asset, $data['condition_on_return'], $staffRequest);
        }

        DB::transaction(function () use ($request, $staffRequest, $data) {
            $row = AssetStaffRequest::whereKey($staffRequest->id)->lockForUpdate()->firstOrFail();
            if ($row->kind !== 'return') {
                throw ValidationException::withMessages(['request' => 'Only return requests can be confirmed as returned.']);
            }
            $this->ensureActive($row);

            $asset = Asset::lockForUpdate()->find($row->asset_id);
            if (!$asset) {
                throw ValidationException::withMessages(['request' => 'This asset no longer exists (it may have been archived). Reject the request instead.']);
            }
            // The request belongs to one assignment: if the asset left and came back, it must not release the new one.
            if (!$row->stillHeld()) {
                throw ValidationException::withMessages(['request' => 'This request is outdated: the asset was returned or reassigned after it was sent. Reject the request instead.']);
            }

            $ctx = AccountabilityContext::fromRequest($request, 'return', $data['resolution_note'] ?? null);
            if (!$ctx->requestedBy) {
                $ctx = $ctx->withRequester($row->user);
            }
            $request->attributes->set('asset_change_ticket_id', $row->ticket_id);
            app(AssetAccountabilityService::class)->release($asset, 'returned', $ctx, $data['condition_on_return']);
            // Condition is not a holder field: the asset in storage shows what came back.
            app(BrokenAssetPhotos::class)->keep($asset, $data['condition_on_return'], $request->file('broken_photo'), $row);
            $asset->forceFill(['condition' => $data['condition_on_return']])->save();

            $row->update([
                'status' => 'resolved',
                'handled_by' => Auth::id(),
                'resolution_note' => $data['resolution_note'] ?? $row->resolution_note,
                'resolved_at' => now(),
            ]);

            $this->closeHandoffs($row);
            app(AssetTickets::class)->record($row, 'asset_return_confirmed', "Return confirmed. The asset was received and is now In Storage. Condition: {$data['condition_on_return']}.");
            app(AssetTickets::class)->finishReturn($row, "The asset was received and is now In Storage. Condition: {$data['condition_on_return']}.", $ctx->requestedBy);
            $this->log($request, $row, "confirmed as returned (condition: {$data['condition_on_return']})");
        });

        return back()->with('success', 'Return confirmed. The asset is now In Storage.');
    }

    private function ensureActive(AssetStaffRequest $row): void
    {
        if (!in_array($row->status, self::ACTIVE_STATUSES, true)) {
            throw ValidationException::withMessages(['request' => 'This request is already closed.']);
        }
    }

    private function log(Request $request, AssetStaffRequest $row, string $what): void
    {
        try {
            $asset = Asset::find($row->asset_id);
            $tag = $asset?->asset_tag ?? $row->assignment?->asset_tag ?? "asset #{$row->asset_id}";
            $kind = $row->kind === 'return' ? 'Return request' : 'Issue report';
            $note = $row->resolution_note ? " Note: {$row->resolution_note}" : '';
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Handle Asset Staff Request',
                'module' => AssetAccountabilityService::LOG_MODULE,
                'description' => "{$tag}: {$kind} #{$row->id} from {$row->user?->name} {$what}.{$note}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
            // Logging must not undo the change.
        }
    }
}
