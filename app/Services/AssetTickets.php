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
use App\Models\TicketLocation;
use App\Models\User;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

    /** Opens the ticket, also when no branch is known: IT must still get it. */
    public function open(AssetStaffRequest $row, Asset $asset, User $user): Ticket
    {
        $branchId = self::branchId($asset, $user);

        $label = "{$asset->asset_tag} — {$asset->name}";
        $isReturn = $row->kind === 'return';
        $ticket = app(TicketIntake::class)->submit($user, [
            ...($branchId ? ['branch_id' => $branchId] : ['ticket_location_id' => TicketLocation::noBranch()->id]),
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

    /** The asset's branch, else the one its tag starts with (ALB-00001), else the employee's. */
    private static function branchId(Asset $asset, User $user): ?int
    {
        if ($id = Branch::where('name', $asset->branch)->value('id')) {
            return $id;
        }
        $branches = Branch::all(['id', 'name']);
        foreach ([$asset->branch, explode('-', (string) $asset->asset_tag)[0]] as $place) {
            $code = AssetTagGenerator::mainBranchCode($place);
            if ($code && $branch = $branches->first(fn (Branch $branch) => AssetTagGenerator::codeForBranch($branch->name) === $code)) {
                return $branch->id;
            }
        }

        return $user->branch_id ?? $user->branches()->value('branches.id');
    }

    /** IT may link an asset while they work on the ticket. An asset the employee reported or returns stays as sent. */
    public static function canLink(Ticket $ticket, User $actor): bool
    {
        $role = TicketAccess::role($actor);

        return in_array($ticket->status, ['not_started', 'in_progress'], true)
            && ($role === 'leader' || ($role === 'member' && (int) $ticket->assigned_to === (int) $actor->id))
            && AssetAccess::allows($actor, AssetAccess::VIEW_LIST)
            && (!$ticket->assetRequest || $ticket->activities->contains('type', 'asset_linked'));
    }

    /** Active assets the user may see where every word matches. */
    public function search(User $actor, string $search): Collection
    {
        $words = array_slice(preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY), 0, 8);
        if (!$words) {
            return collect();
        }
        $query = Asset::active()->visibleTo($actor);
        foreach ($words as $word) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($word)).'%';
            $query->where(function ($match) use ($like) {
                foreach (['asset_tag', 'name', 'serial_no', 'assigned_personnel'] as $column) {
                    $match->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$like]);
                }
            });
        }

        return $query->orderBy('asset_tag')->limit(20)->get(['id', 'name', 'asset_tag', 'branch', 'assigned_personnel']);
    }

    /** Links the asset a ticket is about, so it is handled like a reported one. No asset removes the link. */
    public function link(Ticket $ticket, User $actor, ?int $assetId): void
    {
        DB::transaction(function () use ($ticket, $actor, $assetId) {
            $locked = Ticket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            abort_unless(self::canLink($locked, $actor), 403, 'You can link an asset only while you work on this ticket, and not when the employee already chose one.');
            $row = $locked->assetRequest;
            if ((int) $row?->asset_id === (int) $assetId) {
                return;
            }
            $asset = $assetId ? Asset::active()->visibleTo($actor)->find($assetId) : null;
            if ($assetId && !$asset) {
                throw ValidationException::withMessages(['asset_id' => 'This asset is no longer in the asset list. Search again and pick another one.']);
            }

            if ($row) {
                $this->dropUpdate($this->waitingUpdate($row), 'The ticket is not about this asset.');
                app(TicketSla::class)->resumeWork($locked);
            }
            if (!$asset) {
                $row?->delete();
                app(TicketSla::class)->activity($locked, $actor, 'asset_unlinked', 'The asset is no longer linked to this ticket.');

                return;
            }
            AssetStaffRequest::updateOrCreate(['ticket_id' => $locked->id], [
                'asset_id' => $asset->id,
                'assignment_id' => AssetAssignment::open()->where('asset_id', $asset->id)->where('user_id', $locked->creator_id)->value('id'),
                'user_id' => $locked->creator_id,
                'kind' => 'issue',
                'issue_type' => 'other',
                'description' => $locked->description,
                'status' => self::statusOf($locked),
            ]);
            app(TicketSla::class)->activity($locked, $actor, 'asset_linked', "Linked to {$asset->asset_tag} — {$asset->name}.");
        });
    }

    /** The asset update sent from this request that still waits in Asset Approvals. */
    private function waitingUpdate(AssetStaffRequest $row): ?AssetChangeRequest
    {
        return AssetChangeRequest::where('action', self::UPDATE_ACTION)->where('target_id', $row->asset_id)->where('status', 'pending')->lockForUpdate()->get()
            ->firstWhere('payload.staff_request_id', $row->id);
    }

    /** Its picture goes too, once everything is saved: a newer update may still use it until then. */
    private function dropUpdate(?AssetChangeRequest $waiting, string $why): void
    {
        if ($waiting) {
            $waiting->update(['status' => 'rejected', 'reviewed_at' => now(), 'review_note' => $why]);
            DB::afterCommit(fn () => app(AssetChangeApprovalService::class)->cleanupAfterDecision($waiting));
        }
    }

    /** An update of an asset that was archived meanwhile can never be approved, so it holds nothing up. */
    public function updateWaiting(Ticket $ticket): bool
    {
        $row = AssetStaffRequest::where('ticket_id', $ticket->id)->where('kind', 'issue')->first();

        return $row && Asset::whereKey($row->asset_id)->exists() && $this->waitingUpdate($row) !== null;
    }

    /** Asset Approvals decided on the update of a ticket. Call inside its transaction. */
    public function updateDecided(AssetStaffRequest $row, bool $approved): void
    {
        if ($ticket = Ticket::whereKey($row->ticket_id)->lockForUpdate()->first()) {
            $approved ? app(TicketSla::class)->finishHeldResolution($ticket) : app(TicketSla::class)->resumeWork($ticket);
        }
    }

    /**
     * The return is confirmed or declined, so nothing is left to do in its ticket. It is resolved for the person it is
     * assigned to, else for the IT person who handled the return. Call inside the transaction that saved the request.
     */
    public function finishReturn(AssetStaffRequest $row, string $outcome, ?User $sentBy = null): void
    {
        $ticket = $row->ticket_id ? Ticket::whereKey($row->ticket_id)->lockForUpdate()->first() : null;
        if (!$ticket || !in_array($ticket->status, ['not_started', 'in_progress'], true)) {
            return;
        }
        // The EVP can decide on a return but does not work on tickets: without anyone from IT the ticket stays open.
        $actor = collect([$ticket->assignee, $sentBy, Auth::user()])->first(fn (?User $user) => $user && TicketAccess::role($user) !== 'employee');
        if (!$actor) {
            return;
        }
        $sla = app(TicketSla::class);
        $role = TicketAccess::role($actor);
        if ($ticket->sla_policy && empty($ticket->sla_state['acknowledged_at'])) {
            $sla->apply($ticket, $actor, $role, ['action' => 'acknowledge', 'assessment' => 'Return request received.', 'next_steps' => 'None. The return is already handled.']);
        }
        $sla->apply($ticket, $actor, $role, ['status' => 'resolved', 'findings' => 'The employee asked to return this asset.', 'resolution_details' => $outcome, 'note' => $outcome]);
    }

    private static function statusOf(Ticket $ticket): string
    {
        return match ($ticket->status) {
            'not_started' => 'open',
            'resolved', 'closed' => 'resolved',
            'rejected' => 'rejected',
            default => 'in_progress',
        };
    }

    /** The request follows its ticket, so My Assets shows the same status. Runs inside the ticket's transaction. */
    public function sync(Ticket $ticket): void
    {
        $row = AssetStaffRequest::where('ticket_id', $ticket->id)->lockForUpdate()->first();
        if (!$row) {
            return;
        }

        $status = self::statusOf($ticket);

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
            // An approval resolves the ticket for the person who did the work.
            'handled_by' => ($status === 'resolved' ? $ticket->sla_state['resolved_by'] ?? null : null) ?? Auth::id() ?? $row->handled_by,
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
        if ($status !== $asset->asset_status && (!$options['statuses']->contains($status) || in_array($status, self::held($asset) ? ['In Storage', 'Disposed'] : ['Assigned'], true))) {
            $errors['asset_status'] = self::held($asset) ? "Someone still holds this asset, so it cannot be {$status}. Return or unassign it first." : 'Choose a status from the list. Nobody holds this asset, so it cannot be Assigned.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $values = ['condition' => $condition, 'asset_status' => $status];
        $approvals = app(AssetChangeApprovalService::class);
        $waiting = $this->waitingUpdate($row);
        // The picture sent with an update that still waits does not have to be taken again.
        $photo = $form->file('broken_photo') ?? $approvals->restoreFiles($waiting?->files ?? [])['broken_photo'] ?? null;
        BrokenAssetPhotos::check($form, 'broken_photo', $asset, $condition, $row, $photo);

        // The newest finding counts: an older one still waiting must not be approved after it.
        $this->dropUpdate($waiting, 'Replaced by a newer update from the same ticket.');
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
            $ticket->setAttribute('can_link_asset', self::canLink($ticket, $actor));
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
                'resolves_when_approved' => $update?->status === 'pending' && !empty($ticket->sla_state['held_resolution']['waiting']),
                'update_not_approved' => $update?->status === 'rejected' ? $update->review_note : null,
                'branch' => $asset?->branch,
                'holder' => $asset?->assigned_personnel,
                'photo_url' => $row->photo_path ? Storage::disk('public')->url($row->photo_path) : null,
                'can_open' => in_array((int) $row->asset_id, $visible, true),
                'already_released' => ($open && !$held) || ($row->kind === 'return' && str_starts_with((string) $row->resolution_note, AssetAccountabilityService::CLOSED_BY_ITSELF)),
                'waiting_approval' => $isWaiting,
                'not_approved' => $confirmation?->status === 'rejected' ? $confirmation->review_note : null,
                'can_confirm' => $held && !$isWaiting && $assigns && ($leader || (int) $ticket->assigned_to === (int) $actor->id),
                'confirms_directly' => $direct || $handed,
                'can_decline' => $open && ($handlesAll || $handed),
            ]);
        }
    }
}
