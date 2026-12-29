<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asset photos as the site shows them. The server keeps a copy of what it reads from OneDrive, so each photo is
 * downloaded once, and makes smaller versions so a phone on mobile data never loads a full photo for a small box.
 * Callers check who may see the photo first: this class does not.
 */
class AssetPhotoFiles
{
    private const FOLDER = 'asset-photo-copies';

    /** Longest side in pixels, by the name used in ?size=. */
    private const SIZES = ['small' => 320, 'medium' => 1000];

    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** After this a copy is read from OneDrive again, in case someone changed the photo there. */
    private const KEEP_DAYS = 30;

    public static function fromOneDrive(Request $request, string $itemId, string $unsupported, array $headers): Response
    {
        return self::respond($request, 'onedrive:'.$itemId, function () use ($itemId, $unsupported) {
            $file = app(OneDriveAssetPhotoService::class)->download($itemId);
            $type = strtolower(trim(explode(';', $file['content_type'])[0]));
            abort_unless(in_array($type, self::TYPES, true), 502, $unsupported);

            return [$file['contents'], $type];
        }, $headers, true);
    }

    /** A photo still on this server. Only its smaller versions are kept as copies. */
    public static function fromServer(Request $request, string $path, array $headers): Response
    {
        return self::respond($request, 'server:'.$path, function () use ($path) {
            $contents = Storage::disk('local')->get($path) ?? abort(404);
            $type = @getimagesizefromstring($contents)['mime'] ?? '';
            abort_unless(in_array($type, self::TYPES, true), 502, 'The photo file cannot be shown.');

            return [$contents, $type];
        }, $headers, false);
    }

    public static function forget(string $itemId): void
    {
        $name = self::name('onedrive:'.$itemId);
        Storage::disk('local')->delete([$name, ...array_map(fn ($size) => $name.'-'.$size, array_keys(self::SIZES))]);
    }

    public static function deleteOld(): int
    {
        $disk = Storage::disk('local');
        $old = array_filter($disk->files(self::FOLDER), fn ($file) => $disk->lastModified($file) < now()->subDays(self::KEEP_DAYS)->timestamp);
        $disk->delete($old);

        return count($old);
    }

    private static function respond(Request $request, string $key, \Closure $read, array $headers, bool $keepOriginal): Response
    {
        $size = $request->query('size');
        $size = is_string($size) && isset(self::SIZES[$size]) ? $size : null;
        $name = self::name($key);

        [$contents, $type] = self::copy($name.($size ? '-'.$size : '')) ?? self::make($name, $size, $read, $keepOriginal);

        $response = response($contents, 200, ['Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff'] + $headers);
        $response->setEtag(md5($contents));
        $response->isNotModified($request);

        return $response;
    }

    private static function make(string $name, ?string $size, \Closure $read, bool $keepOriginal): array
    {
        $original = $keepOriginal ? self::copy($name) : null;
        if (! $original) {
            $original = $read();
            if ($keepOriginal) {
                self::keep($name, $original[0]);
            }
        }
        if (! $size) {
            return $original;
        }

        $smaller = ImageOptimizer::smaller($original[0], self::SIZES[$size]);
        if ($smaller === null) {
            return $original;
        }
        self::keep($name.'-'.$size, $smaller);

        return [$smaller, 'image/jpeg'];
    }

    /** The kept copy with its type, or null when there is none, it is too old, or it is not a whole picture. */
    private static function copy(string $name): ?array
    {
        $disk = Storage::disk('local');
        if (! $disk->exists($name) || $disk->lastModified($name) < now()->subDays(self::KEEP_DAYS)->timestamp) {
            return null;
        }
        $contents = $disk->get($name);
        $type = $contents ? (@getimagesizefromstring($contents)['mime'] ?? '') : '';

        return in_array($type, self::TYPES, true) ? [$contents, $type] : null;
    }

    /** Written under another name first, so nobody is sent half a photo. A full disk only means no copy. */
    private static function keep(string $name, string $contents): void
    {
        $disk = Storage::disk('local');
        $part = $name.'.'.Str::random(8);
        if (! $disk->put($part, $contents) || ! $disk->move($part, $name)) {
            $disk->delete($part);
        }
    }

    private static function name(string $key): string
    {
        return self::FOLDER.'/'.hash('sha256', $key);
    }
}
