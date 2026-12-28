<?php

namespace App\Jobs;

use App\Models\Asset;
use App\Services\AssetStickerPdfService;
use App\Support\AssetQrCode;
use App\Support\AssetTask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Makes the sticker PDF. Every chosen asset is printed, or the message says which number is missing and why. */
class RunAssetStickers implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1700;

    /** @param array<int, int> $ids already checked against what the user may see */
    public function __construct(public int $userId, public array $ids, public string $task, public string $appUrl)
    {
        $this->onConnection('assets');
    }

    public function handle(AssetStickerPdfService $stickers): void
    {
        ini_set('memory_limit', '1G');
        // The QR codes are built from APP_URL; a worker started on its own may have another one than the web server.
        config(['app.url' => $this->appUrl]);
        $total = count($this->ids);
        $progress = fn (int $done) => AssetTask::put($this->userId, $this->task, ['state' => 'running', 'done' => $done, 'total' => $total]);
        $progress(0);

        $assets = collect($this->ids)->chunk(1000)
            ->flatMap(fn ($ids) => Asset::select(['id', 'name', 'asset_tag', 'image_path', 'qr_code'])->whereIn('id', $ids)->get())
            ->sort(fn ($a, $b) => strnatcasecmp((string) $a->asset_tag, (string) $b->asset_tag))->values()
            ->each(fn (Asset $asset) => $asset->public_image_url = filled($asset->image_path) ? AssetQrCode::url($asset) : null);
        if ($assets->isEmpty()) {
            throw new RuntimeException('None of the chosen assets are in the asset list any more.');
        }

        Storage::disk('local')->makeDirectory('asset-exports');
        $path = "asset-exports/{$this->userId}-{$this->task}.pdf";
        if (! Storage::disk('local')->put($path, $stickers->render($assets, $progress))) {
            throw new RuntimeException('The sticker file could not be saved on the server.');
        }

        $missing = $total - $assets->count();
        AssetTask::put($this->userId, $this->task, [
            'state' => 'done', 'file' => $path, 'done' => $total,
            'message' => number_format($assets->count()).' '.($assets->count() === 1 ? 'sticker is' : 'stickers are').' ready to download.'
                .($missing ? ' '.number_format($missing).' of the chosen assets '.($missing === 1 ? 'was' : 'were').' archived in the meantime and '.($missing === 1 ? 'is' : 'are').' not included.' : ''),
        ]);
    }

    public function failed(?\Throwable $e): void
    {
        AssetTask::put($this->userId, $this->task, ['state' => 'failed', 'message' => 'The stickers could not be made, so there is no file. '.($e instanceof RuntimeException && ! $e instanceof \PDOException ? $e->getMessage().' ' : '').'Try again.']);
    }
}
