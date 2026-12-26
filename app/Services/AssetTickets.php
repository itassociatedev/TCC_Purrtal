<?php

namespace App\Services;

use App\Http\Controllers\Admin\AssetStaffRequestController;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetChangeRequest;
use App\Models\AssetStaffRequest;
use App\Models\Branch;
use App\Models\SystemLog;
use App\Models\Ticket;
use App\Models\User;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Links an asset issue report or return request (asset_staff_requests) to the IT ticket that handles it.
 * The ticket carries the work. Changing who holds the asset stays an asset change: confirming a return
 * goes through Asset Approvals when IT staff do it, and so does the condition IT finds on a reported asset.
 */
class AssetTickets
{
    /** The request for approval IT staff send when they update a reported asset in its ticket. */
    public const UPDATE_ACTION = 'admin.assets.ticket-update';

    private const ISSUES = ['damaged' => 'Damaged', 'needs_repair' => 'Needs repair', 'lost' => 'Lost', 'stolen' => 'Stolen', 'other' => 'Issue'];

    /** The employee's own assets for "Report an asset" on the Create Ticket page. */
    public function reportable(User $user): Collection
    {
        $reported = AssetStaffRequest::where('user_id', $user->id)->where('kind', 'issue')->whereIn('status', ['open', 'in_progress'])->pluck('asset_id')->all();

        return Asset::whereIn('id', AssetAssignment::open()->where('user_id', $user->id)->select('asset_id'))->orderBy('asset_tag')->get(['id', 'name', 'asset_tag'])
            ->map(fn (Asset $asset) => [...$asset->only(['id', 'name', 'asset_tag']), 'reported' => in_array($asset->id, $reported)]);
    }

    /** Saves and logs the employee's request. Call inside a transaction, together with its ticket. */
    public function request(Asset $asset, AssetAssignment $assignment, User $user, string $kind, array $fields): AssetStaffRequest
    {
        // Lock the holder's row so two quick submissions can't both pass the duplicate check.
        AssetAssignment::whereKey($assignment->id)->lockForUpdate()->first();

        $duplicate = AssetStaffRequest::where('asset_id', $asset->id)
            ->where('user_id', $user->id)
            ->where('kind', $kind)
            ->whereIn('status', ['open', 'in_progress'])
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'request' => $kind === 'return'
                    ? 'You already have an open return request for this asset.'
                    : 'You already have an open issue report for this asset. IT will follow up on it.',
            ]);
        }

        $row = AssetStaffRequest::create($fields + [
            'asset_id' => $asset->id,
            'assignment_id' => $assignment->id,
            'user_id' => $user->id,
            'kind' => $kind,
            'status' => 'open',
        ]);

        try {
            $what = $kind === 'return' ? 'requested a return' : 'reported an issue ('.str_replace('_', ' ', $row->issue_type).')';
            SystemLog::create([
                'user_id' => $user->id,
                'action' => $kind === 'return' ? 'Request Asset Return' : 'Report Asset Issue',
                'module' => AssetAccountabilityService::LOG_MODULE,
                'description' => "{$asset->asset_tag}: {$user->name} {$what}. Request #{$row->id}.",
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
        } catch (\Throwable) {
            // Logging must not undo the request.
        }

        return $row;
    }

    /** Opens the ticket. Without a known branch no ticket can be numbered, so the request stays in Asset Approvals. */
    public function open(AssetStaffRequest $row, Asset $asset, User $user): ?Ticket
    {
        $branchId = Branch::where('name', $asset->branch)->value('id') ?? $user->branch_id;
        if (!$branchId) {
            return null;
        }

        $label = "{$asset->asset_tag} — {$asset->name}";
        $isReturn = $row->kind === 'return';
        $ticket = app(TicketIntake::class)->submit($user, [
            'branch_id' => $branchId,
            'subject' => mb_substr(($isReturn ? 'Return' : self::ISSUES[$row->issue_type] ?? 'Issue').": {$label}", 0, 180),
            'description' => $row->description ?: 'The employee wants to return this asset.',
            'category' => $isReturn ? 'Other' : 'Hardware',
            // IT leadership sets the real urgency, as with every ticket.
            'priority' => TicketPrioritySettings::defaultKey(),
            'employee_department' => $user->department?->name,
            'affected_asset' => mb_substr($label, 0, 255),
            'operational_impact' => $isReturn ? 'Asset return request from My Assets.' : 'Asset issue reported from My Assets.',
        ]);
        $row->update(['ticket_id' => $ticket->id]);

        return $ticket;
    }

    /** The request follows its ticket, so My Assets shows the same status. Runs inside the ticket's transaction. */
    public function sync(Ticket $ticket): void
    {
        $row = AssetStaffRequest::where('ticket_id', $ticket->id)->lockForUpdate()->first();
        if (!$row) {
            return;
        }

        $status = match ($ticket->status) {
            'not_started' => 'open',
            'resolved', 'closed' => 'resolved',
            'rejected' => 'rejected',
            default => 'in_progress',
        };

        if ($row->kind === 'return') {
            // Confirming or declining closes a return. Without either, the ticket can only be resolved when the
            // asset already left the employee another way (unassigned, transferred or archived).
            if (!in_array($row->status, AssetStaffRequestController::ACTIVE_STATUSES, true)) {
                return;
            }
            if ($status === 'resolved' && $row->stillHeld()) {
                throw ValidationException::withMessages(['status' => 'Confirm or decline the asset return first. If you already confirmed it, wait for the approval in Asset Approvals.']);
            }
        }

        $closed = in_array($status, ['resolved', 'rejected'], true);
        $row->update([
            'status' => $status,
            'handled_by' => Auth::id() ?? $row->handled_by,
            'resolution_note' => $status === 'resolved' ? ($ticket->sla_state['resolution_documentation']['resolution_details'] ?? null) : null,
            'resolved_at' => $closed ? ($row->resolved_at ?? now()) : null,
        ]);
    }

    /**
     * What IT found on a reported asset: its condition and status change with the ticket. Runs inside the ticket's
     * transaction. IT staff cannot edit assets directly, so theirs waits in Asset Approvals.
     */
    public function saveFindings(Ticket $ticket, User $actor, ?string $condition, ?string $status, bool $required, Request $form): void
    {
        $row = AssetStaffRequest::where('ticket_id', $ticket->id)->where('kind', 'issue')->first();
        $asset = $row && AssetAccess::allows($actor, AssetAccess::EDIT) ? Asset::lockForUpdate()->find($row->asset_id) : null;
        if (!$asset || !AssetAccess::canSeeAsset($actor, $asset)) {
            return;
        }
        if (blank($condition) || blank($status)) {
            if ($required) {
                throw ValidationException::withMessages(['asset_condition' => 'Choose the condition and status of the asset, so its record matches this ticket.']);
            }

            return;
        }

        $options = app(AssetDropdownOptionService::class)->forForms();
        $errors = [];
        if ($condition !== $asset->condition && !$options['conditions']->contains($condition)) {
            $errors['asset_condition'] = 'Choose a condition from the list.';
        }
        if ($status !== $asset->asset_status && (!$options['statuses']->contains($status) || $status === (self::held($asset) ? 'In Storage' : 'Assigned'))) {
            $errors['asset_status'] = self::held($asset) ? 'Someone still holds this asset, so it cannot be In Storage.' : 'Choose a status from the list. Nobody holds this asset, so it cannot be Assigned.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $values = ['condition' => $condition, 'asset_status' => $status];
        $approvals = app(AssetChangeApprovalService::class);
        $waiting = AssetChangeRequest::where('action', self::UPDATE_ACTION)->where('target_id', $asset->id)->where('status', 'pending')->lockForUpdate()->get()
            ->firstWhere('payload.staff_request_id', $row->id);
        // The picture sent with an update that still waits does not have to be taken again.
        $photo = $form->file('broken_photo') ?? $approvals->restoreFiles($waiting?->files ?? [])['broken_photo'] ?? null;
        BrokenAssetPhotos::check($form, 'broken_photo', $asset, $condition, $row, $photo);

        // The newest finding counts: an older one still waiting must not be approved after it.
        $waiting?->update(['status' => 'rejected', 'reviewed_at' => now(), 'review_note' => 'Replaced by a newer update from the same ticket.']);
        if ($asset->only(array_keys($values)) === $values) {
            return;
        }
        if (AssetAccess::canDirectly($actor, AssetAccess::EDIT)) {
            $this->updateAsset($row, $asset, $values, $photo);

            return;
        }

        $request = Request::create('/', 'POST', $values + ['staff_request_id' => $row->id], [], array_filter(['broken_photo' => $photo]));
        $request->setUserResolver(fn () => $actor);
        $approvals->submit($request, self::UPDATE_ACTION, $asset->id,
            "Update {$asset->asset_tag} — {$asset->name} from ticket {$ticket->ticket_code}: {$condition}, {$status}");
        app(TicketSla::class)->activity($ticket, $actor, 'asset_update_sent', "Sent to Asset Approvals. Condition: {$asset->condition} → {$condition}. Status: {$asset->asset_status} → {$status}.");
    }

    /** @param  array{condition: string, asset_status: string}  $values */
    public function updateAsset(AssetStaffRequest $row, Asset $asset, array $values, ?UploadedFile $photo = null): void
    {
        // Lets the asset's history name this ticket.
        request()->attributes->set('asset_change_ticket_id', $row->ticket_id);
        $before = $asset->only(['condition', 'asset_status']);
        app(BrokenAssetPhotos::class)->keep($asset, $values['condition'], $photo, $row);
        $asset->forceFill($values)->save();
        $this->record($row, 'asset_updated', "Asset {$asset->asset_tag} updated. Condition: {$before['condition']} → {$values['condition']}. Status: {$before['asset_status']} → {$values['asset_status']}.");
    }

    /** Imported assets can name a holder who has no account. */
    private static function held(Asset $asset): bool
    {
        return $asset->user_id || filled($asset->assigned_personnel);
    }

    /** Writes an asset event in the ticket's history and tells the employee who sent the request. */
    public function record(AssetStaffRequest $row, string $type, string $message): void
    {
        if ($ticket = $row->ticket) {
            app(TicketSla::class)->activity($ticket, Auth::user(), $type, $message);
            app(TicketSla::class)->notify($ticket, $message);
        }
    }

    /** Adds what the ticket window shows about the asset. Takes all tickets of a page, so permissions are checked once. */
    public function attach(iterable $tickets, User $actor): void
    {
        $tickets = collect($tickets);
        $rows = $tickets->pluck('assetRequest')->filter();
        if ($rows->isNotEmpty()) {
            $leader = TicketAccess::role($actor) === 'leader';
            $visible = AssetAccess::allows($actor, AssetAccess::VIEW_LIST) ? AssetAccess::visibleIds($actor, $rows->pluck('asset_id')) : [];
            // The newest confirmation of each return decides what the ticket says.
            $confirmations = AssetChangeRequest::where('action', 'admin.assets.confirm-return')
                ->whereIn('target_id', $rows->pluck('id'))->orderBy('id')->get(['id', 'target_id', 'status', 'review_note'])->keyBy('target_id');
            // The same for the newest update of each reported asset.
            $updates = AssetChangeRequest::where('action', self::UPDATE_ACTION)->whereIn('target_id', $rows->pluck('asset_id'))->orderBy('id')
                ->get(['id', 'target_id', 'status', 'review_note', 'payload', 'files'])->keyBy('payload.staff_request_id');
            $edits = AssetAccess::allows($actor, AssetAccess::EDIT);
            $handedOff = AssetAccess::handedOffStaffRequestIds($actor);
            $handlesAll = AssetStaffRequestController::handlesAll($actor);
            $assigns = AssetAccess::allows($actor, AssetAccess::ASSIGN);
            $direct = AssetAccess::canDirectly($actor, AssetAccess::ASSIGN);
        }

        foreach ($tickets as $ticket) {
            $row = $ticket->assetRequest;
            $ticket->unsetRelation('assetRequest');
            if (!$row) {
                continue;
            }

            $asset = $row->asset;
            $open = $row->kind === 'return' && in_array($row->status, AssetStaffRequestController::ACTIVE_STATUSES, true);
            $held = $open && $row->stillHeld();
            $confirmation = $held ? $confirmations->get($row->id) : null;
            $isWaiting = $confirmation?->status === 'pending';
            $update = $row->kind === 'issue' ? $updates->get($row->id) : null;
            $handed = in_array($row->id, $handedOff, true);
            $ticket->setAttribute('asset', [
                'id' => $row->id,
                'kind' => $row->kind,
                'status' => $row->status,
                'asset_id' => $row->asset_id,
                'asset_tag' => $asset?->asset_tag,
                'asset_name' => $asset?->name,
                'condition' => $asset?->condition,
                'asset_status' => $asset?->asset_status,
                'issue_type' => $row->issue_type,
                'held' => $asset && self::held($asset),
                'can_update' => $row->kind === 'issue' && $edits && in_array((int) $row->asset_id, $visible, true),
                'updates_directly' => AssetAccess::canDirectly($actor, AssetAccess::EDIT),
                // The picture sent with the report, or with an update that still waits, can be used.
                'has_photo' => filled($row->photo_path) || ($update?->status === 'pending' && isset($update->files['broken_photo'])),
                'update_waiting' => $update?->status === 'pending' ? "{$update->payload['condition']}, {$update->payload['asset_status']}" : null,
                'update_not_approved' => $update?->status === 'rejected' ? $update->review_note : null,
                'branch' => $asset?->branch,
                'holder' => $asset?->assigned_personnel,
                'photo_url' => $row->photo_path ? Storage::disk('public')->url($row->photo_path) : null,
                'can_open' => in_array((int) $row->asset_id, $visible, true),
                'already_released' => $open && !$held,
                'waiting_approval' => $isWaiting,
                'not_approved' => $confirmation?->status === 'rejected' ? $confirmation->review_note : null,
                'can_confirm' => $held && !$isWaiting && $assigns && ($leader || (int) $ticket->assigned_to === (int) $actor->id),
                'confirms_directly' => $direct || $handed,
                'can_decline' => $open && ($handlesAll || $handed),
            ]);
        }
    }
}
