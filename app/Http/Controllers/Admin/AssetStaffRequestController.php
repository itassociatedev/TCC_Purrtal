<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetStaffRequest;
use App\Models\SystemLog;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * IT's queue of employee issue reports and return requests (Staff Requests tab on the Assets page).
 * Status changes are not accountability changes, so they are not queued for approval.
 * Confirming a return releases the asset and goes through the approval queue like unassign.
 */
class AssetStaffRequestController extends Controller
{
    public const ACTIVE_STATUSES = ['open', 'in_progress'];

    public static function canHandle($user): bool
    {
        // Everyone who may assign assets (EVP/executives, IT Supervisor, IT staff).
        return AssetAccess::allows($user, AssetAccess::ASSIGN);
    }

    public function index(Request $request)
    {
        abort_unless(self::canHandle($request->user()), 403);

        $scope = $request->query('scope') === 'closed' ? 'closed' : 'active';
        $requests = AssetStaffRequest::with(['user:id,name', 'handledBy:id,name', 'assignment:id,asset_tag,accountability_type,is_team_leader'])
            ->when($scope === 'active',
                fn ($query) => $query->whereIn('status', self::ACTIVE_STATUSES)->oldest(),
                fn ($query) => $query->whereNotIn('status', self::ACTIVE_STATUSES)->latest('resolved_at')->limit(100))
            ->get();

        $assets = Asset::whereIn('id', $requests->pluck('asset_id')->unique())->get(['id', 'name', 'asset_tag', 'condition', 'asset_status', 'branch'])->keyBy('id');

        return response()->json([
            'requests' => $requests->map(function (AssetStaffRequest $row) use ($assets) {
                $asset = $assets->get($row->asset_id);

                return [
                    'id' => $row->id,
                    'kind' => $row->kind,
                    'issue_type' => $row->issue_type,
                    'description' => $row->description,
                    'photo_url' => $row->photo_path ? Storage::disk('public')->url($row->photo_path) : null,
                    'status' => $row->status,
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
                ];
            })->values(),
        ]);
    }

    /** Issue: in_progress / resolved / rejected. Return: in_progress / rejected (resolving is "Confirm return"). */
    public function update(Request $request, AssetStaffRequest $staffRequest)
    {
        abort_unless(self::canHandle($request->user()), 403);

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

            $closing = $data['status'] !== 'in_progress';
            $row->update([
                'status' => $data['status'],
                'handled_by' => $request->user()->id,
                'resolution_note' => $data['resolution_note'] ?? $row->resolution_note,
                'resolved_at' => $closing ? now() : null,
            ]);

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
        // IT staff reach this only through an approved request (QueueAssetChangesForApproval).
        abort_unless($request->attributes->get('asset_change_approval_bypass')
            || AssetAccess::canDirectly(Auth::user(), AssetAccess::ASSIGN), 403);

        $data = $request->validate([
            'condition_on_return' => ['required', 'string', 'max:100'],
            'resolution_note' => ['nullable', 'string', 'max:1000'],
        ], [
            'condition_on_return.required' => 'Record the condition the asset came back in.',
        ]);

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
            $stillHolds = AssetAssignment::open()->where('asset_id', $asset->id)->where('user_id', $row->user_id)->exists();
            if (!$stillHolds) {
                throw ValidationException::withMessages(['request' => 'This employee no longer holds the asset. Reject the request instead.']);
            }

            $ctx = AccountabilityContext::fromRequest($request, 'return', $data['resolution_note'] ?? null);
            if (!$ctx->requestedBy) {
                $ctx = $ctx->withRequester($row->user);
            }
            app(AssetAccountabilityService::class)->release($asset, 'returned', $ctx, $data['condition_on_return']);
            // Condition is not a holder field: the asset in storage shows what came back.
            $asset->forceFill(['condition' => $data['condition_on_return']])->save();

            $row->update([
                'status' => 'resolved',
                'handled_by' => Auth::id(),
                'resolution_note' => $data['resolution_note'] ?? $row->resolution_note,
                'resolved_at' => now(),
            ]);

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
