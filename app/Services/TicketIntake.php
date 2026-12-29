<?php

namespace App\Services;

use App\Models\{Ticket, TicketLocation, User};
use App\Notifications\TicketNotification;
use Illuminate\Support\Facades\{DB, Notification};
use Illuminate\Validation\ValidationException;

/** Creates a ticket, starts its SLA and tells the IT team. Used by the ticket form and by My Assets. */
class TicketIntake
{
    /** $data is validated by the caller. */
    public function submit(User $actor, array $data, bool $preview = false): Ticket
    {
        // Creation and SLA receipt use the same server timestamp. User-supplied
        // issue/emergency times and removed intake fields are not accepted.
        $received = now()->utc();
        // Derive identity fields on the server. Commit ticket and database notifications together.
        return DB::transaction(function () use ($actor, $preview, $data, $received) {
            $location = isset($data['ticket_location_id']) ? TicketLocation::withTrashed()->lockForUpdate()->find($data['ticket_location_id']) : null;
            if (isset($data['ticket_location_id']) && (!$location || ($location->trashed() && !$location->isNoBranch()))) {
                throw ValidationException::withMessages(['ticket_location_id' => 'That location was removed. Select another location.']);
            }
            $ticket = Ticket::create($data + ['creator_id' => $actor->id, 'employee_name' => $actor->name, 'is_preview' => $preview,
                'created_at' => $received, 'assigned_to' => TicketAccess::role($actor) !== 'employee' ? $actor->id : null]);
            app(TicketSla::class)->enroll($ticket, $actor, $received);
            // Test tickets persist for testing but must not notify real staff.
            if ($preview) return $ticket;
            $team = User::with(['role','position','department'])->where('status','Active')->get()->filter(fn ($user) => TicketAccess::notificationRole($user) !== 'employee');
            Notification::send($team, new TicketNotification($ticket->id, "New ticket #{$ticket->ticket_code}: {$ticket->subject}"));
            return $ticket;
        });
    }
}
