<?php

namespace App\Notifications;

use App\Models\AssetAssignment;
use App\Models\User;
use Illuminate\Notifications\Notification;

/** Asks a person to accept the assets given to them or, without $toAccept, tells them of a shared asset their team leader accepts. */
class AssetAssignedNotification extends Notification
{
    public function __construct(private ?AssetAssignment $assignment, private int $toAccept = 0)
    {
    }

    /** The unread request to accept, if this person has one. */
    public static function unanswered(User $user)
    {
        return $user->unreadNotifications()->where('type', self::class)->where('data', 'like', '%"to_accept":true%')->reorder();
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        if ($this->toAccept) {
            return [
                'module' => 'assets',
                'message' => $this->toAccept === 1 ? 'Accept your accountability for 1 asset' : "Accept your accountability for {$this->toAccept} assets",
                'details' => ($this->assignment ? "{$this->assignment->asset_tag} was assigned to you. " : '').'Read the terms and accept them in My Assets.',
                'action_url' => route('staff.assets.index', ['accept' => 1], false),
                'action_label' => 'Review and accept',
                'to_accept' => true,
            ];
        }

        return [
            'module' => 'assets',
            'message' => "Asset assigned to you: {$this->assignment->asset_tag}",
            'details' => 'Accountability: shared. Your team leader accepts it. See it under My Assets.',
            'action_url' => route('staff.assets.index', ['asset' => $this->assignment->asset_id], false),
            'assignment_id' => $this->assignment->id,
        ];
    }
}
