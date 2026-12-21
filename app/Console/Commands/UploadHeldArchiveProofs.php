<?php

namespace App\Console\Commands;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetPhotoSubmission;
use App\Services\AssetArchiver;
use App\Services\BrokenAssetPhotos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class UploadHeldArchiveProofs extends Command
{
    protected $signature = 'assets:upload-held-proofs';
    protected $description = 'Upload archive proof and broken asset photos that wait on this server: from an approval, or because OneDrive could not be reached';

    public function handle(AssetArchiver $archiver, BrokenAssetPhotos $brokenPhotos): int
    {
        AssetPhotoSubmission::waitingForOneDrive()->orderBy('id')->limit(50)->get()->each($brokenPhotos->upload(...));

        foreach (DB::table('held_archive_proofs')->orderBy('id')->get() as $held) {
            $asset = (new Asset)->forceFill([
                'id' => $held->source_asset_id,
                'asset_tag' => $held->asset_tag,
                'branch' => $held->branch,
            ]);

            try {
                $upload = $archiver->uploadProof($asset, $held->proof_path);
            } catch (\Throwable $exception) {
                // Kept for the next run; one bad photo must not block the others.
                Log::error('A held archive proof could not be uploaded to OneDrive.', [
                    'asset_tag' => $held->asset_tag,
                    'proof_path' => $held->proof_path,
                    'exception' => $exception->getMessage(),
                ]);
                continue;
            }
            if ($upload['held'] ?? false) {
                $this->warn('OneDrive still cannot be reached. The photos stay held.');
                break;
            }

            $stillArchived = DB::transaction(function () use ($held, $upload) {
                $updated = ArchivedAsset::where('archive_proof_path', $held->proof_path)->update([
                    'archive_proof_onedrive_item_id' => $upload['item_id'],
                    'archive_proof_onedrive_url' => $upload['url'],
                ]);
                DB::table('held_archive_proofs')->where('id', $held->id)->delete();

                return $updated > 0;
            });
            // The asset was restored while its photo was held, so nothing shows the local copy any more.
            if (!$stillArchived) {
                Storage::disk('local')->delete($held->proof_path);
            }
            $this->info("Uploaded the archive proof of {$held->asset_tag}.");
        }

        return self::SUCCESS;
    }
}
