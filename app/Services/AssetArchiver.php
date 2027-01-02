<?php

namespace App\Services;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetPhotoSubmission;
use App\Notifications\AssetReviewFeedback;
use App\Support\AccountabilityContext;
use App\Support\AssetAudit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Archive, never delete: moves an asset into archived_assets with its accountability, photo history
 * and import links, so its tag stays reserved and it can be restored later.
 */
class AssetArchiver
{
    public const REASON_ARCHIVED = 'archived';
    public const REASON_IMPORT_REVERSAL = 'import_reversal';

    public const PROOF_RULES = ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'];

    /** Read before archiving: photos that still wait for review leave the approvals together with their asset. */
    public static function waitingPhotosNote(array $assetIds): string
    {
        $count = AssetPhotoSubmission::whereIn('asset_id', $assetIds)->where('status', 'pending')->count();

        return $count ? " {$count} photo(s) that waited for review were kept with the archive. They wait again if the asset is restored." : '';
    }

    /** Stores the broken-asset photo privately and returns its path. */
    public function storeProof(UploadedFile $photo): string
    {
        $path = 'asset-archive-proofs/'.Str::uuid().'.jpg';
        if (!Storage::disk('local')->put($path, ImageOptimizer::compressToJpeg($photo))) {
            throw new \RuntimeException('The archive photo could not be stored.');
        }

        return $path;
    }

    /** Returns ['held' => true] when OneDrive cannot be reached; archive() then keeps the photo for a later upload. */
    public function uploadProof(Asset $asset, string $proofPath): array
    {
        if (!Storage::disk('local')->exists($proofPath)) {
            throw new RuntimeException('The local archive proof could not be found.');
        }

        $contents = Storage::disk('local')->get($proofPath);
        $imageInfo = @getimagesizefromstring($contents);
        $mimeType = $imageInfo['mime'] ?? null;
        if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new RuntimeException('The archive proof is not a supported image.');
        }

        try {
            return app(OneDriveAssetPhotoService::class)->archiveProof(
                $asset,
                $contents,
                $mimeType,
                pathinfo($proofPath, PATHINFO_EXTENSION) ?: 'jpg',
                // Same name on every try, so a retry after a lost reply replaces the file instead of doubling it.
                pathinfo($proofPath, PATHINFO_FILENAME)
            );
        } catch (\Throwable $exception) {
            if (!OneDriveAssetPhotoService::isTemporaryFailure($exception)) {
                throw $exception;
            }
            Log::warning('OneDrive could not be reached; the archive proof is held on this server.', [
                'asset_tag' => $asset->asset_tag,
                'exception' => $exception->getMessage(),
            ]);

            return ['held' => true];
        }
    }

    public function deleteProofUpload(?array $upload): void
    {
        $itemId = $upload['item_id'] ?? null;
        if (blank($itemId)) {
            return;
        }

        try {
            app(OneDriveAssetPhotoService::class)->delete($itemId);
        } catch (\Throwable $exception) {
            Log::error('An uncommitted archive proof could not be removed from OneDrive.', [
                'onedrive_item_id' => $itemId,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    /** Call inside a transaction, with the asset row locked. ['held' => true] keeps the photo here until assets:upload-held-proofs uploads it. */
    public function archive(
        Asset $asset,
        ?int $archivedBy,
        ?string $proofPath,
        string $reason = self::REASON_ARCHIVED,
        ?int $requestedBy = null,
        ?array $proofUpload = null,
    ): ArchivedAsset {
        $held = $proofUpload['held'] ?? false;
        if (filled($proofPath) && !$held && blank($proofUpload['item_id'] ?? null)) {
            throw new RuntimeException('The archive proof must be saved to OneDrive before the asset can be archived.');
        }
        if ($held) {
            DB::table('held_archive_proofs')->insert([
                'proof_path' => $proofPath,
                'source_asset_id' => $asset->id,
                'asset_tag' => $asset->asset_tag,
                'branch' => $asset->branch,
                'created_at' => now(),
            ]);
        }

        $attributes = $asset->getAttributes();
        unset($attributes['id']);

        $attributes['source_asset_id'] = $asset->id;
        $attributes['archived_at'] = now();
        $attributes['archived_by'] = $archivedBy;
        $attributes['archive_requested_by'] = $requestedBy;
        $attributes['archive_reason'] = $reason;
        $attributes['archive_proof_path'] = $proofPath;
        $attributes['archive_proof_onedrive_item_id'] = $proofUpload['item_id'] ?? null;
        $attributes['archive_proof_onedrive_url'] = $proofUpload['url'] ?? null;
        $attributes['set_snapshot'] = ArchivedAssetSets::snapshot($asset);
        $excluded = AssetAccountabilityService::excludedIds($asset);
        $attributes['accountability_snapshot'] = DB::table('asset_user')
            ->where('asset_id', $asset->id)
            ->get()
            ->map(fn ($row) => (array) $row + ['excluded_user_ids' => $excluded])
            ->all();
        // Taken after the snapshot, so restore can rebuild the holders. Closes the assignment history
        // rows; the archived row keeps the holder columns as they were.
        if ($asset->user_id || $attributes['accountability_snapshot'] !== []) {
            $importReversal = $reason === self::REASON_IMPORT_REVERSAL;
            app(AssetAccountabilityService::class)->release(
                $asset,
                $importReversal ? 'import_reversed' : 'archived',
                AccountabilityContext::fromRequest(request(), $importReversal ? 'import_reversal' : 'archive')
            );
        }
        $attributes['photo_submissions_snapshot'] = DB::table('asset_photo_submissions')
            ->where('asset_id', $asset->id)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
        $attributes['import_item_ids_snapshot'] = DB::table('asset_import_items')
            ->where('asset_id', $asset->id)
            ->pluck('id')
            ->all();
        $archivedAsset = ArchivedAsset::create($attributes);

        $asset->photoSubmissions()->where('status', 'pending')->with('submitter')->get()
            ->filter(fn (AssetPhotoSubmission $photo) => (int) $photo->submitted_by !== (int) $archivedBy)
            ->each(fn (AssetPhotoSubmission $photo) => $photo->submitter?->notify(new AssetReviewFeedback(
                'The asset of your photo was archived.',
                "{$asset->asset_tag} — {$asset->name}. Your photo was not reviewed. It waits for review again if the asset is restored.",
                route('admin.assets.entry', [], false)
            )));

        DB::table('asset_user')->where('asset_id', $asset->id)->delete();
        DB::table('asset_photo_submissions')->where('asset_id', $asset->id)->delete();
        DB::table('asset_import_items')
            ->where('asset_id', $asset->id)
            ->update(['asset_id' => null]);
        // Removes only the active row; the full record now lives in archived_assets. Quietly, so the
        // audit log says "Archive" (below) instead of a misleading "Deleted asset".
        $asset->deleteQuietly();

        $by = $requestedBy && $requestedBy !== $archivedBy ? " (requested by user #{$requestedBy})" : '';
        AssetAudit::log(
            'Archive',
            "Archived asset {$asset->asset_tag} ({$asset->name})".($reason === self::REASON_IMPORT_REVERSAL ? ' by reversing its import' : '').$by.'.',
            'warning',
            $archivedBy
        );

        return $archivedAsset;
    }
}
