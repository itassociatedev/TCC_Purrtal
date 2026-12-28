<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImageOptimizer
{
    // Images larger than this (in pixels) are stored as-is to stay within PHP's memory limit
    private const MAX_PIXELS = 16_000_000;
    private const MAX_REVIEW_DIMENSION = 2200;
    private const REVIEW_JPEG_QUALITY = 82;

    /**
     * Compress a review upload without discarding JPEG orientation metadata
     * when the server cannot read and apply it.
     */
    public static function compressToJpeg(UploadedFile $file): string
    {
        $bytes = $file->get();
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return $bytes;
        }

        $info = @getimagesizefromstring($bytes);
        if (!$info || empty($info[0]) || empty($info[1])) {
            return $bytes;
        }

        $isJpeg = ($info['mime'] ?? null) === 'image/jpeg';
        if ($isJpeg && (!function_exists('exif_read_data') || !function_exists('imagerotate'))) {
            return $bytes;
        }

        $memoryLimit = self::memoryLimitBytes(ini_get('memory_limit'));
        $estimated = (int) $info[0] * (int) $info[1] * 6;
        if ($memoryLimit > 0 && memory_get_usage(true) + $estimated > (int) ($memoryLimit * 0.72)) {
            return $bytes;
        }

        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            return $bytes;
        }
        if ($isJpeg) {
            $image = self::applyExifOrientation($image, $file->getPathname());
        }

        $width = imagesx($image);
        $height = imagesy($image);
        if ($width > self::MAX_REVIEW_DIMENSION || $height > self::MAX_REVIEW_DIMENSION) {
            $scale = min(self::MAX_REVIEW_DIMENSION / $width, self::MAX_REVIEW_DIMENSION / $height);
            $targetWidth = max(1, (int) ($width * $scale));
            $targetHeight = max(1, (int) ($height * $scale));
            $targetMemory = $targetWidth * $targetHeight * 6;
            if ($memoryLimit > 0 && memory_get_usage(true) + $targetMemory > (int) ($memoryLimit * 0.82)) {
                imagedestroy($image);

                return $bytes;
            }

            $resized = imagecreatetruecolor($targetWidth, $targetHeight);
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
            imagedestroy($image);
            $image = $resized;
        }

        ob_start();
        imagejpeg($image, null, self::REVIEW_JPEG_QUALITY);
        $compressed = ob_get_clean();
        imagedestroy($image);

        return $compressed ?: $bytes;
    }

    /**
     * Store an uploaded image on the public disk as a resized WebP (max $maxWidth wide).
     * The untouched upload is kept under "{$directory}/originals". Whenever the server
     * cannot convert safely, the upload is stored exactly as before.
     */
    public static function store(UploadedFile $file, string $directory, int $maxWidth = 1920, int $quality = 85): string
    {
        $mime = $file->getMimeType();
        $converters = [
            'image/jpeg' => 'imagecreatefromjpeg',
            'image/png' => 'imagecreatefrompng',
            'image/webp' => 'imagecreatefromwebp',
        ];

        if (!function_exists('imagewebp') || !isset($converters[$mime]) || !function_exists($converters[$mime])) {
            return $file->store($directory, 'public');
        }

        // Phone photos rely on EXIF orientation; without the exif extension we cannot keep it
        if ($mime === 'image/jpeg' && (!function_exists('exif_read_data') || !function_exists('imagerotate'))) {
            return $file->store($directory, 'public');
        }

        $size = @getimagesize($file->getRealPath());
        if (!$size || $size[0] * $size[1] > self::MAX_PIXELS) {
            return $file->store($directory, 'public');
        }

        try {
            $image = $converters[$mime]($file->getRealPath());
            if (!$image) {
                return $file->store($directory, 'public');
            }

            if ($mime === 'image/jpeg') {
                $image = self::applyExifOrientation($image, $file->getRealPath());
            }

            $width = imagesx($image);
            $height = imagesy($image);

            if ($width > $maxWidth) {
                $newHeight = (int) round($height * $maxWidth / $width);
                $resized = imagecreatetruecolor($maxWidth, $newHeight);
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
                imagecopyresampled($resized, $image, 0, 0, 0, 0, $maxWidth, $newHeight, $width, $height);
                imagedestroy($image);
                $image = $resized;
            } else {
                imagepalettetotruecolor($image);
                imagealphablending($image, false);
                imagesavealpha($image, true);
            }

            ob_start();
            $encoded = imagewebp($image, null, $quality);
            $data = ob_get_clean();
            imagedestroy($image);

            if (!$encoded || !$data) {
                return $file->store($directory, 'public');
            }

            $name = Str::random(40);
            $path = "{$directory}/{$name}.webp";
            Storage::disk('public')->put($path, $data);

            // Only use the WebP when it is actually smaller than the upload
            if (strlen($data) >= $file->getSize()) {
                Storage::disk('public')->delete($path);
                return $file->store($directory, 'public');
            }

            $file->storeAs("{$directory}/originals", $name . '.' . $file->extension(), 'public');

            return $path;
        } catch (\Throwable $e) {
            Log::warning('Image optimization failed, storing original upload: ' . $e->getMessage());
            return $file->store($directory, 'public');
        }
    }

    /**
     * Delete a stored image together with its kept original, if any.
     */
    public static function delete(?string $path): void
    {
        if (!$path) {
            return;
        }

        $disk = Storage::disk('public');
        $disk->delete($path);

        $originals = dirname($path) . '/originals/' . pathinfo($path, PATHINFO_FILENAME) . '.*';
        foreach (glob($disk->path($originals)) ?: [] as $original) {
            @unlink($original);
        }
    }

    /** A JPEG with its longest side at most $side pixels, or null when it would not be smaller or cannot be made safely. */
    public static function smaller(string $bytes, int $side): ?string
    {
        $size = @getimagesizefromstring($bytes);
        if (!$size || max($size[0], $size[1]) <= $side || !function_exists('imagejpeg')) {
            return null;
        }
        $limit = self::memoryLimitBytes(ini_get('memory_limit'));
        if ($limit > 0 && memory_get_usage(true) + $size[0] * $size[1] * 6 > $limit * 0.72) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            return null;
        }

        $scale = $side / max($size[0], $size[1]);
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        $resized = imagecreatetruecolor($width, $height);
        imagefill($resized, 0, 0, imagecolorallocate($resized, 255, 255, 255));
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        unset($image);
        $angle = [3 => 180, 6 => -90, 8 => 90][self::jpegOrientation($bytes)] ?? 0;
        if ($angle !== 0) {
            $resized = imagerotate($resized, $angle, 0);
        }

        ob_start();
        imagejpeg($resized, null, 78);
        $smaller = ob_get_clean();

        return $smaller && strlen($smaller) < strlen($bytes) ? $smaller : null;
    }

    /**
     * A JPEG without what a phone writes into it beside the picture, such as where and when it was taken. The picture itself
     * is not touched, and which way up it goes is kept. Other files, and a JPEG that cannot be read, come back as they are.
     */
    public static function withoutPhotoDetails(string $bytes): string
    {
        if (!str_starts_with($bytes, "\xFF\xD8")) {
            return $bytes;
        }
        $clean = "\xFF\xD8";
        $orientation = self::jpegOrientation($bytes);
        if ($orientation !== 1) {
            $clean .= "\xFF\xE1".pack('n', 34)."Exif\0\0MM\0*".pack('NnnnNnnN', 8, 1, 0x0112, 3, 1, $orientation, 0, 0);
        }

        $at = 2;
        while ($at + 4 <= strlen($bytes) && $bytes[$at] === "\xFF") {
            $marker = $bytes[$at + 1];
            if ($marker === "\xD9") {
                break;
            }
            $end = $at + 2 + unpack('n', $bytes, $at + 2)[1];
            if ($marker === "\xDA") {
                // The picture data runs to the next marker that is not part of it.
                if (!preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $next, PREG_OFFSET_CAPTURE, $end)) {
                    return $bytes;
                }
                $end = $next[0][1];
            }
            // Details sit in APP1 (Exif, XMP), APP2 to APP15 and comments. Only the color profile and Adobe's color note belong to the picture.
            $isDetail = ($marker >= "\xE1" && $marker <= "\xEF" || $marker === "\xFE")
                && $marker !== "\xEE" && substr($bytes, $at + 4, 11) !== 'ICC_PROFILE';
            if (!$isDetail) {
                $clean .= substr($bytes, $at, $end - $at);
            }
            $at = $end;
        }

        // Stops at the end of the picture: some phones add a second one, with its own details, after it.
        return substr($bytes, $at, 2) === "\xFF\xD9" ? $clean."\xFF\xD9" : $bytes;
    }

    /** Which way up a phone held the photo (1 = upright), read from the file itself because PHP's exif extension is not on every server. */
    private static function jpegOrientation(string $bytes): int
    {
        if (!str_starts_with($bytes, "\xFF\xD8")) {
            return 1;
        }
        for ($at = 2; $at + 4 <= strlen($bytes) && $bytes[$at] === "\xFF" && $bytes[$at + 1] !== "\xDA"; $at += 2 + $length) {
            $length = unpack('n', $bytes, $at + 2)[1];
            if ($length < 2) {
                return 1;
            }
            if ($bytes[$at + 1] !== "\xE1" || substr($bytes, $at + 4, 6) !== "Exif\0\0") {
                continue;
            }
            $exif = substr($bytes, $at + 10, $length - 8);
            if (strlen($exif) < 8) {
                return 1;
            }
            [$short, $long] = str_starts_with($exif, 'II') ? ['v', 'V'] : ['n', 'N'];
            $list = unpack($long, $exif, 4)[1];
            $count = $list + 2 <= strlen($exif) ? unpack($short, $exif, $list)[1] : 0;
            for ($entry = $list + 2; $count-- > 0 && $entry + 12 <= strlen($exif); $entry += 12) {
                if (unpack($short, $exif, $entry)[1] === 0x0112) {
                    return unpack($short, $exif, $entry + 8)[1];
                }
            }

            return 1;
        }

        return 1;
    }

    private static function applyExifOrientation($image, string $filePath)
    {
        if (!function_exists('exif_read_data') || !function_exists('imagerotate')) {
            return $image;
        }

        $exif = @exif_read_data($filePath);
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = @imagerotate($image, $angle, 0);
        if (!$rotated) {
            return $image;
        }
        imagedestroy($image);

        return $rotated;
    }

    private static function memoryLimitBytes(?string $limit): int
    {
        if (!$limit || $limit === '-1') {
            return 0;
        }

        $unit = strtolower(substr($limit, -1));
        $value = (float) $limit;

        return (int) ($unit === 'g' ? $value * 1024 * 1024 * 1024 : ($unit === 'm' ? $value * 1024 * 1024 : ($unit === 'k' ? $value * 1024 : $value)));
    }
}
