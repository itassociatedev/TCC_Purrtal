<?php

namespace App\Jobs;

use App\Models\Asset;
use App\Services\AssetMasterlistWorkbook;
use App\Support\AssetTask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class RunAssetExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1700;

    /** @param array<int, int> $ids already checked against what the user may see */
    public function __construct(public int $userId, public array $ids, public string $task, public string $appUrl)
    {
        $this->onConnection('assets');
    }

    public function handle(AssetMasterlistWorkbook $workbook): void
    {
        ini_set('memory_limit', '1G');
        Auth::onceUsingId($this->userId);
        // Photo links are built from APP_URL; a worker started on its own may have another one than the web server.
        config(['app.url' => $this->appUrl]);
        AssetTask::put($this->userId, $this->task, ['state' => 'running']);

        $assets = Asset::with(['user', 'supplier', 'accountableUsers', 'photoSubmissions'])->whereIn('id', $this->ids)->get()
            ->sort(fn ($a, $b) => strnatcasecmp((string) $a->asset_tag, (string) $b->asset_tag))->values();
        Storage::disk('local')->makeDirectory('asset-exports');
        $path = "asset-exports/{$this->userId}-{$this->task}.xlsx";
        (new Xlsx($workbook->build($assets)))->save(Storage::disk('local')->path($path));

        AssetTask::put($this->userId, $this->task, ['state' => 'done', 'file' => $path, 'message' => $assets->count().' asset(s) are ready to download.']);
    }

    public function failed(?\Throwable $e): void
    {
        AssetTask::put($this->userId, $this->task, ['state' => 'failed', 'message' => 'The Excel file could not be prepared. Try again.']);
    }
}
