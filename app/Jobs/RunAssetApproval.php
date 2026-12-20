<?php

namespace App\Jobs;

use App\Http\Controllers\Admin\AssetApprovalController;
use App\Models\AssetChangeRequest;
use App\Services\AssetChangeApprovalService;
use App\Support\AssetAccess;
use App\Support\AssetTask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/** Approves an import request. The page stays usable meanwhile, and the progress box shows the result. */
class RunAssetApproval implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1700;

    public function __construct(public int $userId, public int $changeId, public string $task, public ?string $note)
    {
        $this->onConnection('assets');
    }

    public function handle(AssetApprovalController $approvals, AssetChangeApprovalService $service): void
    {
        ini_set('memory_limit', '1G');
        $actor = Auth::onceUsingId($this->userId) ? Auth::user() : null;
        $change = AssetChangeRequest::findOrFail($this->changeId);
        // Their access may have ended while this waited in line.
        abort_unless($actor && AssetAccess::canDecide($actor, $change), 403, 'You can no longer approve this request.');
        AssetTask::put($this->userId, $this->task, ['state' => 'running']);

        $error = $approvals->approveOne($actor, $change, $service, $this->note, false,
            fn (int $done, int $total) => AssetTask::put($this->userId, $this->task, compact('done', 'total')), $result);

        Cache::forget(AssetApprovalController::applyingKey($this->changeId));
        AssetTask::put($this->userId, $this->task, $error === null
            ? ['state' => 'done', 'message' => 'Approved. '.$result]
            : ['state' => 'failed', 'message' => 'Not approved. '.$error]);
    }

    public function failed(?\Throwable $e): void
    {
        $message = $e?->getMessage() ?: 'The import stopped before it finished.';
        AssetChangeRequest::whereKey($this->changeId)->where('status', 'pending')->update(['failure_message' => $message]);
        Cache::forget(AssetApprovalController::applyingKey($this->changeId));
        AssetTask::put($this->userId, $this->task, ['state' => 'failed', 'message' => 'Not approved. '.$message]);
    }
}
