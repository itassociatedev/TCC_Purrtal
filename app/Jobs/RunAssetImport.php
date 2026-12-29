<?php

namespace App\Jobs;

use App\Http\Controllers\Admin\AssetImportController;
use App\Models\AssetImportBatch;
use App\Support\AccountabilityContext;
use App\Support\AssetTask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class RunAssetImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1700;

    public function __construct(public int $userId, public int $batchId, public string $task, public ?string $fallbackBranch, public array $options = [])
    {
        $this->onConnection('assets');
    }

    public function handle(AssetImportController $imports): void
    {
        ini_set('memory_limit', '1G');
        $batch = AssetImportBatch::findOrFail($this->batchId);
        Auth::onceUsingId($this->userId);
        $file = new UploadedFile(Storage::disk('local')->path($batch->stored_path), $batch->original_filename, null, null, true);
        AssetTask::put($this->userId, $this->task, ['state' => 'running']);

        $message = $imports->runImport($batch, $file, $this->fallbackBranch, new AccountabilityContext(Auth::user(), 'import'),
            fn (int $done, int $total) => AssetTask::put($this->userId, $this->task, compact('done', 'total')), $this->options);

        AssetTask::put($this->userId, $this->task, ['state' => 'done', 'message' => $message]);
    }

    public function failed(?\Throwable $e): void
    {
        AssetImportBatch::whereKey($this->batchId)->update(['status' => 'failed']);
        AssetTask::put($this->userId, $this->task, ['state' => 'failed', 'message' => AssetImportController::failureMessage($e)]);
    }
}
