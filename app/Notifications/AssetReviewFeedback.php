<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class AssetReviewFeedback extends Notification
{
    public function __construct(
        private string $message,
        private string $details,
        private string $actionUrl,
        private ?string $actionLabel = null
    ) {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return [
            'module' => 'assets',
            'message' => $this->message,
            'details' => $this->details,
            'action_url' => $this->actionUrl,
            ...($this->actionLabel ? ['action_label' => $this->actionLabel] : []),
        ];
    }
}
