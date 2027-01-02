<?php

namespace App\Notifications;

use App\Models\TaskModuleRecord;
use App\Models\User;
use App\Services\TaskModuleAccess;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Sender;

/** A task alert in the notification panel, on every page of the site. */
class TaskNotification extends Notification
{
    public function __construct(private array $task, private string $action, private string $details) {}

    /** Tells everyone concerned except the person who did it. */
    public static function tell(iterable $ids, TaskModuleRecord $record, string $action, string $details, ?User $actor = null): void
    {
        $access = app(TaskModuleAccess::class);
        $people = User::whereIn('id', collect($ids)->filter()->unique()->reject(fn ($id) => (int) $id === (int) $actor?->id))
            ->get()->filter(fn ($user) => $access->active($user));
        Sender::send($people, new self($record->payload, $action, $details));
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return [
            'module' => 'tasks',
            'action' => $this->action,
            'message' => $this->task['title'],
            'details' => \Illuminate\Support\Str::limit($this->details, 200),
            'action_url' => route('tasks.index', [
                'view' => in_array($this->task['status'], ['Pending Approval', 'Pending Review']) ? 'Review Queue' : 'My Tasks',
                'task' => $this->task['id'],
            ], false),
        ];
    }
}
