<?php

namespace App\Notifications;

use App\Models\AssetAssignment;
use Illuminate\Notifications\Notification;

/** Tells an employee an asset was assigned to them and asks them to acknowledge it. */
class AssetAssignedNotification extends Notification
{
    public function __construct(private AssetAssignment $assignment)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        $type = $this->assignment->accountability_type === 'shared'
            ? ($this->assignment->is_team_leader ? 'shared (you are the team leader)' : 'shared')
            : 'personal';

        return [
            'module' => 'assets',
            'message' => "Asset assigned to you: {$this->assignment->asset_tag}",
            'details' => "Accountability: {$type}. Please review and acknowledge it.",
            'action_url' => route('staff.assets.index', ['asset' => $this->assignment->asset_id], false),
            'assignment_id' => $this->assignment->id,
        ];
    }
}
