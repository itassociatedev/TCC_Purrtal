<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetPhotoSubmission;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class OneDriveAssetPhotoService
{
    /** No internet, or OneDrive is busy or down: worth trying again later. Wrong settings are not. */
    public static function isTemporaryFailure(\Throwable $exception): bool
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof RequestException
                && ($exception->response->serverError() || in_array($exception->response->status(), [408, 429], true)));
    }

    public function upload(Asset $asset, string $contents, string $mimeType, string $extension, int $revision): array
    {
        $config = config('services.onedrive');
        $branchCode = $this->branchCode($asset);
        $branchFolder = $config['branch_folders'][$branchCode] ?? null;
        if (blank($branchFolder)) {
            throw new RuntimeException('No OneDrive folder is configured for branch '.$branchCode.'.');
        }

        $extension = strtolower(preg_replace('/[^a-z0-9]/i', '', $extension) ?: 'jpg');
        // Upload to a new, deterministic versioned name. The previous approved
        // image stays intact until the database approval commits successfully.
        $assetTag = preg_replace('/[^a-z0-9._-]+/i', '-', trim((string) $asset->asset_tag)) ?? '';
        $assetTag = trim($assetTag, '.-_');
        $filename = ($assetTag !== '' ? $assetTag : 'asset-'.$asset->id).'-'.$revision.'.'.$extension;
        $folder = trim((string) ($config['folder_path'] ?? ''), '/').'/'.trim((string) $branchFolder, '/');
        $path = $this->encodedPath([$folder, $filename]);

        $response = Http::withToken($this->token())
            ->withBody($contents, $mimeType)
            ->put($this->driveRoot($config).'/root:/'.$path.':/content')
            ->throw();

        return [
            'item_id' => $response->json('id'),
            'url' => $response->json('webUrl'),
            'filename' => $filename,
            'branch_code' => $branchCode,
        ];
    }

    public function archiveProof(Asset $asset, string $contents, string $mimeType, string $extension, ?string $uniqueName = null): array
    {
        $config = config('services.onedrive');
        if (!($config['enabled'] ?? false)) {
            throw new RuntimeException('OneDrive is not enabled for asset archive proof storage.');
        }

        $branchCode = $this->branchCode($asset);
        $branchFolder = $config['branch_folders'][$branchCode] ?? null;
        if (blank($branchFolder)) {
            throw new RuntimeException('No OneDrive folder is configured for branch '.$branchCode.'.');
        }

        $extension = strtolower(preg_replace('/[^a-z0-9]/i', '', $extension) ?: 'jpg');
        $assetTag = preg_replace('/[^a-z0-9._-]+/i', '-', trim((string) $asset->asset_tag)) ?? '';
        $assetTag = trim($assetTag, '.-_');
        $filename = ($assetTag !== '' ? $assetTag : 'asset-'.$asset->id).'-archive-proof-'.($uniqueName ?? Str::uuid()).'.'.$extension;
        $folder = trim((string) ($config['folder_path'] ?? ''), '/').'/'.trim((string) $branchFolder, '/');
        $path = $this->encodedPath([$folder, $filename]);

        $response = Http::withToken($this->token())
            ->withBody($contents, $mimeType)
            ->put($this->driveRoot($config).'/root:/'.$path.':/content')
            ->throw();

        $itemId = $response->json('id');
        if (blank($itemId)) {
            throw new RuntimeException('OneDrive did not return an item ID for the archived asset proof.');
        }

        return [
            'item_id' => $itemId,
            'url' => $response->json('webUrl'),
            'filename' => $filename,
            'branch_code' => $branchCode,
        ];
    }

    public function archiveMasterlist(string $contents, string $filename, string $mimeType): array
    {
        $config = config('services.onedrive');
        if (!($config['enabled'] ?? false)) {
            throw new RuntimeException('OneDrive is not enabled for masterlist archiving.');
        }

        $folder = trim((string) ($config['folder_path'] ?? ''), '/');
        $archiveFolder = trim((string) ($config['removed_masterlist_folder'] ?? ''), '/');
        $filename = basename(str_replace('\\', '/', $filename));
        if (blank($folder) || blank($archiveFolder) || blank($filename) || \in_array($filename, ['.', '..'], true)) {
            throw new RuntimeException('The OneDrive masterlist archive folder or filename is incomplete.');
        }

        $path = $this->encodedPath([$folder, $archiveFolder, $filename]);
        $response = Http::withToken($this->token())
            ->withBody($contents, $mimeType)
            ->put($this->driveRoot($config).'/root:/'.$path.':/content')
            ->throw();

        $itemId = $response->json('id');
        if (blank($itemId)) {
            throw new RuntimeException('OneDrive did not return an item ID for the archived masterlist.');
        }

        return [
            'item_id' => $itemId,
            'url' => $response->json('webUrl'),
            'filename' => $filename,
        ];
    }

    public function download(string $itemId): array
    {
        $config = config('services.onedrive');
        if ((blank($config['site_id'] ?? null) && blank($config['user_id'] ?? null)) || blank($itemId)) {
            throw new RuntimeException('The approved OneDrive photo reference is incomplete.');
        }

        try {
            $response = Http::withToken($this->token())
                ->get($this->driveRoot($config).'/items/'.rawurlencode($itemId).'/content')
                ->throw();
        } catch (ConnectionException) {
            abort(503, 'The photo cannot be shown because OneDrive cannot be reached. Try again later.');
        }

        return ['contents' => $response->body(), 'content_type' => $response->header('Content-Type') ?: 'image/jpeg'];
    }

    /**
     * A replaced photo is kept in the Old Images folder of its branch as TAG-old-<number>, so several old ones can stay.
     * The new photo is already in use, so a failure is logged and the old photo stays where it was.
     */
    public function moveToOldImages(Asset $asset, AssetPhotoSubmission $photo): void
    {
        $this->move($asset, $photo, config('services.onedrive.old_images_folder'), 'old-'.$photo->id);
    }

    /** A photo in use again after a repair goes back to the folder of its branch, under its first name. */
    public function moveBackFromOldImages(Asset $asset, AssetPhotoSubmission $photo): void
    {
        $this->move($asset, $photo, null, (string) $photo->id);
    }

    /** Moves a photo to a folder inside its branch folder, or to the branch folder itself. */
    private function move(Asset $asset, AssetPhotoSubmission $photo, ?string $subfolder, string $suffix): void
    {
        try {
            $config = config('services.onedrive');
            $parent = $this->encodedPath([$config['folder_path'] ?? '', $config['branch_folders'][$this->branchCode($asset)] ?? '']);
            $root = $this->driveRoot($config);
            $graph = Http::withToken($this->token());

            $folder = $graph->get($root.'/root:/'.$parent.($subfolder === null ? '' : '/'.rawurlencode($subfolder)));
            if ($subfolder !== null && $folder->notFound()) {
                $folder = $graph->post($root.'/root:/'.$parent.':/children', ['name' => $subfolder, 'folder' => (object) [], '@microsoft.graph.conflictBehavior' => 'fail']);
            }
            $folderId = $folder->throw()->json('id');
            $item = $root.'/items/'.rawurlencode($photo->onedrive_item_id);
            $extension = pathinfo((string) $graph->get($item)->throw()->json('name'), PATHINFO_EXTENSION) ?: 'jpg';
            $tag = trim(preg_replace('/[^a-z0-9._-]+/i', '-', (string) $asset->asset_tag) ?? '', '.-_') ?: 'asset-'.$asset->id;

            $graph->patch($item, ['parentReference' => ['id' => $folderId], 'name' => $tag.'-'.$suffix.'.'.$extension])->throw();
        } catch (\Throwable $exception) {
            Log::warning('An asset photo could not be moved to its folder in OneDrive.', [
                'submission_id' => $photo->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    public function delete(string $itemId): void
    {
        AssetPhotoFiles::forget($itemId);
        $config = config('services.onedrive');
        if ((blank($config['site_id'] ?? null) && blank($config['user_id'] ?? null)) || blank($itemId)) {
            return;
        }

        Http::withToken($this->token())
            ->delete($this->driveRoot($config).'/items/'.rawurlencode($itemId))
            ->throw();
    }

    /**
     * The server's own app sign-in (no person signs in), reused until shortly before Microsoft ends it.
     * shortcut: a permission changed in Microsoft can take up to an hour to apply, run `php artisan cache:clear` to apply it now.
     */
    private function token(): string
    {
        $config = config('services.onedrive');
        foreach (['tenant_id', 'client_id', 'client_secret'] as $key) {
            if (blank($config[$key] ?? null)) {
                throw new RuntimeException('OneDrive is not configured: missing ONEDRIVE_'.strtoupper($key).'.');
            }
        }
        if (blank($config['site_id'] ?? null) && blank($config['user_id'] ?? null)) {
            throw new RuntimeException('OneDrive is not configured: set ONEDRIVE_SITE_ID or ONEDRIVE_USER_ID.');
        }

        // Other settings give another key, so a changed secret never uses the old sign-in.
        $key = 'onedrive-token:'.hash_hmac('sha256', json_encode([$config['tenant_id'], $config['client_id'], $config['client_secret']]), (string) config('app.key'));
        if ($cached = Cache::get($key)) {
            return Crypt::decryptString($cached);
        }

        $response = Http::asForm()->post(
            'https://login.microsoftonline.com/'.rawurlencode($config['tenant_id']).'/oauth2/v2.0/token',
            [
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'scope' => 'https://graph.microsoft.com/.default',
                'grant_type' => 'client_credentials',
            ]
        )->throw();
        $token = $response->json('access_token');
        $seconds = (int) $response->json('expires_in') - 300;
        if ($seconds > 0) {
            Cache::put($key, Crypt::encryptString($token), $seconds);
        }

        return $token;
    }

    private function driveRoot(array $config): string
    {
        if (filled($config['site_id'] ?? null)) {
            return 'https://graph.microsoft.com/v1.0/sites/'.rawurlencode($config['site_id']).'/drive';
        }

        return 'https://graph.microsoft.com/v1.0/users/'.rawurlencode($config['user_id']).'/drive';
    }

    private function encodedPath(array $parts): string
    {
        return collect(array_filter($parts, fn ($part) => filled($part)))
            ->flatMap(fn (string $part) => explode('/', trim($part, '/')))
            ->filter(fn (string $part) => $part !== '')
            ->map(fn (string $part) => rawurlencode($part))
            ->implode('/');
    }

    private function branchCode(Asset $asset): string
    {
        $branch = trim((string) $asset->branch);
        if (str_starts_with($branch, '{')) {
            $branch = (string) (json_decode($branch, true)['code'] ?? json_decode($branch, true)['name'] ?? '');
        }
        $normalized = strtoupper(preg_replace('/[^a-z0-9]/i', '', $branch));
        $known = [
            'GH' => ['GH', 'GREENHILLS'],
            'MKT' => ['MKT', 'MAKATI'],
            'ALB' => ['ALB', 'ALABANG'],
        ];
        foreach ($known as $code => $names) {
            if (in_array($normalized, $names, true)) {
                return $code;
            }
        }

        // Sub-locations (FPV Facility, Back Office) use the folder of their main branch.
        if ($code = AssetTagGenerator::mainBranchCode($branch)) {
            return $code;
        }

        if (preg_match('/^([a-z]+)(?:[-_\s]|\d|$)/i', trim($asset->asset_tag), $match)
            && ($code = AssetTagGenerator::mainBranchCode($match[1]))) {
            return $code;
        }

        throw new RuntimeException('The asset branch could not be matched to a configured OneDrive branch folder.');
    }
}
