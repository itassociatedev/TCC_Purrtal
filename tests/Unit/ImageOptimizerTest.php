<?php

use App\Services\ImageOptimizer;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

uses(TestCase::class);

it('preserves or applies a JPEG EXIF rotation when compressing asset photos', function () {
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) {
        $this->markTestSkipped('GD is required to create the JPEG fixture.');
    }

    $path = tempnam(sys_get_temp_dir(), 'asset-photo-');
    $image = imagecreatetruecolor(2, 1);
    imagejpeg($image, $path, 100);
    imagedestroy($image);

    $jpeg = file_get_contents($path);
    $tiff = "II".pack('vV', 42, 8)
        .pack('v', 1)
        .pack('vvV', 0x0112, 3, 1)
        .pack('vv', 6, 0)
        .pack('V', 0);
    $exif = "Exif\0\0".$tiff;
    $orientedJpeg = substr($jpeg, 0, 2)
        ."\xFF\xE1".pack('n', strlen($exif) + 2).$exif
        .substr($jpeg, 2);
    file_put_contents($path, $orientedJpeg);

    try {
        $upload = new UploadedFile($path, 'rotated.jpg', 'image/jpeg', null, true);
        $compressed = ImageOptimizer::compressToJpeg($upload);

        if (!function_exists('exif_read_data') || !function_exists('imagerotate')) {
            expect($compressed)->toBe($orientedJpeg);
        } else {
            $dimensions = getimagesizefromstring($compressed);
            expect([$dimensions[0], $dimensions[1]])->toBe([1, 2]);
        }
    } finally {
        @unlink($path);
    }
});
