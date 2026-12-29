<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetPhotoSubmission;
use App\Models\AssetStaffRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * An asset marked as broken needs a new picture, which becomes the asset's photo at once. It goes to OneDrive after
 * the page answers, so a slow or unreachable OneDrive never blocks the change; until then it is shown from this server.
 */
class BrokenAssetPhotos
{
    /** The same list is in resources/js/Utils/assetFindings.mjs. */
    private const CONDITIONS = ['broken', 'for repair', 'defective'];

    /** Only these end a repair; an asset being checked is not fixed yet. The same list is in assetFindings.mjs. */
    private const WORKING = ['excellent', 'good', 'fair'];

    /** Only the change from working to broken; an asset already marked as broken can still be edited freely. */
    public static function becomesBroken(Asset $asset, ?string $condition): bool
    {
        $broken = fn (?string $value) => in_array(mb_strtolower(trim((string) $value)), self::CONDITIONS, true);

        return $broken($condition) && !$broken($asset->getRawOriginal('condition'));
    }

    /** Refuses a missing picture when the change is sent. The one the employee sent with the report also counts. */
    public static function check(Request $request, string $field, Asset $asset, ?string $condition, ?AssetStaffRequest $report = null, ?UploadedFile $earlier = null): void
    {
        $request->validate([$field => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240']]);
        if (self::becomesBroken($asset, $condition) && !$request->hasFile($field) && !$earlier && blank($report?->photo_path)) {
            throw ValidationException::withMessages([$field => "Add a new picture of {$asset->asset_tag} that shows it is broken."]);
        }
    }

    /** The Add form: a new asset that is broken needs its picture too, each one of a quantity or a set its own. */
    public static function checkNew(Request $request): void
    {
        $missing = [];
        $look = function (string $field, mixed $condition, string $name) use ($request, &$missing) {
            if (is_string($condition) && in_array(mb_strtolower(trim($condition)), self::CONDITIONS, true) && !$request->hasFile($field)) {
                $missing[$field] = "Add a picture of {$name} that shows it is broken.";
            }
        };
        $units = max(1, (int) $request->input('qty')) > 1 ? (array) $request->input('units', []) : [];
        if (!$units) {
            $look('image', $request->input('condition'), 'this asset');
        }
        foreach ($units as $i => $unit) {
            $look("units.{$i}.image", $unit['condition'] ?? $request->input('condition'), 'asset '.($i + 1));
        }
        foreach ((array) $request->input('parts', []) as $i => $part) {
            $look("parts.{$i}.image", $part['condition'] ?? null, $part['name'] ?? 'item '.($i + 1));
        }
        if ($missing) {
            throw ValidationException::withMessages($missing);
        }
    }

    /** Call inside the transaction, before the new condition is saved: it also sets the asset's photo. */
    public function keep(Asset $asset, string $condition, ?UploadedFile $photo, ?AssetStaffRequest $report = null): void
    {
        if (!self::becomesBroken($asset, $condition)) {
            return;
        }
        $contents = match (true) {
            $photo !== null => ImageOptimizer::compressToJpeg($photo),
            filled($report?->photo_path) => Storage::disk('public')->get($report->photo_path),
            default => null,
        };
        // Requests sent before pictures were asked have none.
        if (blank($contents)) {
            return;
        }
        $extension = match (self::mime($contents)) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $path = 'asset-photos/pending/'.Str::uuid().'.'.$extension;
        if (!Storage::disk('local')->put($path, $contents)) {
            throw new RuntimeException('The picture of the broken asset could not be stored.');
        }

        $id = AssetPhotoSubmission::create([
            'asset_id' => $asset->id,
            'submission_type' => 'broken_photo',
            'submitted_by' => $photo ? (request()->attributes->get('asset_change_requested_by') ?? auth()->id()) : $report->user_id,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
            'status' => 'approved',
            'temporary_path' => $path,
            // A photo from before photo reviews has no row of its own to go back to.
            'asset_data' => ['image_path_before' => $asset->image_path],
        ])->id;
        // The number makes browsers load the new picture instead of the one they remember.
        $url = route('assets.photo.show', ['asset' => $asset->id, 'v' => $id], false);
        $asset->fill(['image_path' => $url, 'photo_path' => $url]);

        // Read again: the change may have been undone by then.
        app()->terminating(function () use ($id) {
            if ($saved = AssetPhotoSubmission::waitingForOneDrive()->find($id)) {
                $this->upload($saved);
            }
        });
    }

    /**
     * A working asset shows its last photo from before the damage, or none if it had none. The damage photo is kept
     * as a record. Call before the asset is saved.
     */
    public function restoreAfterRepair(Asset $asset): void
    {
        $photos = AssetPhotoSubmission::current()->where('asset_id', $asset->id);
        if (!in_array(mb_strtolower(trim((string) $asset->condition)), self::WORKING, true)
            || (clone $photos)->first()?->submission_type !== 'broken_photo') {
            return;
        }

        $damage = (clone $photos)->where('submission_type', 'broken_photo')->get();
        AssetPhotoSubmission::whereKey($damage->modelKeys())->update(['status' => 'repaired']);
        $earlier = (clone $photos)->first();
        $before = $damage->last()->asset_data['image_path_before'] ?? null;
        $url = $earlier ? route('assets.photo.show', ['asset' => $asset->id, 'v' => $earlier->id], false) : $before;
        $asset->fill(['image_path' => $url, 'photo_path' => $url]);

        app()->terminating(function () use ($damage, $earlier) {
            if (!config('services.onedrive.enabled')) {
                return;
            }
            $oneDrive = app(OneDriveAssetPhotoService::class);
            // Read again: the change may have been undone by then. One not uploaded yet moves after its upload.
            foreach (AssetPhotoSubmission::with('asset')->whereKey($damage->modelKeys())->where('status', 'repaired')->whereNotNull('onedrive_item_id')->get() as $photo) {
                $oneDrive->moveToOldImages($photo->asset, $photo);
            }
            $used = $earlier ? AssetPhotoSubmission::current()->where('asset_id', $earlier->asset_id)->first() : null;
            if ($used && $used->is($earlier) && filled($used->onedrive_item_id)) {
                $oneDrive->moveBackFromOldImages($used->asset, $used);
            }
        });
    }

    /** One that fails stays in line: assets:upload-held-proofs tries again every five minutes. */
    public function upload(AssetPhotoSubmission $photo): void
    {
        if (!config('services.onedrive.enabled')) {
            return;
        }

        $oneDrive = app(OneDriveAssetPhotoService::class);
        $path = $photo->temporary_path;
        try {
            $contents = Storage::disk('local')->get($path) ?? throw new RuntimeException('The picture is no longer on this server.');
            // The same name on every try, so a retry replaces the file instead of doubling it.
            $file = $oneDrive->upload($photo->asset, $contents, self::mime($contents) ?? 'image/jpeg', pathinfo($path, PATHINFO_EXTENSION), $photo->id);
            if (blank($file['item_id'])) {
                throw new RuntimeException('OneDrive did not return an item ID for the asset photo.');
            }
        } catch (\Throwable $exception) {
            Log::warning('The picture of a broken asset could not be saved to OneDrive yet.', [
                'submission_id' => $photo->id,
                'exception' => $exception->getMessage(),
            ]);

            return;
        }

        $photo->update(['onedrive_item_id' => $file['item_id'], 'onedrive_url' => $file['url'], 'temporary_path' => '']);
        Storage::disk('local')->delete($path);

        // Repaired before the picture reached OneDrive.
        if ($photo->fresh()->status !== 'approved') {
            $oneDrive->moveToOldImages($photo->asset, $photo);

            return;
        }
        $photos = AssetPhotoSubmission::current()->where('asset_id', $photo->asset_id)->get();
        $position = $photos->search(fn (AssetPhotoSubmission $row) => $row->id === $photo->id);
        if ($older = $photos->slice($position + 1)->first(fn (AssetPhotoSubmission $row) => filled($row->onedrive_item_id))) {
            $oneDrive->moveToOldImages($photo->asset, $older);
        }
        // A newer photo was saved while this one waited.
        if ($position > 0) {
            $oneDrive->moveToOldImages($photo->asset, $photo);
        }
    }

    private static function mime(string $contents): ?string
    {
        return @getimagesizefromstring($contents)['mime'] ?? null;
    }
}
