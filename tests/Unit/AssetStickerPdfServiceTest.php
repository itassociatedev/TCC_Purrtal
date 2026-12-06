<?php

use App\Models\Asset;
use App\Services\AssetStickerPdfService;
use Tests\TestCase;

uses(TestCase::class);

it('creates a printable asset sticker with the asset details, clinic footer, and QR modules', function () {
    $asset = new Asset(['name' => '5 Prong Extention', 'asset_tag' => 'GH-00001']);
    $asset->public_image_url = 'https://purrtal.test/assets/1/public-view?signature=valid';
    $assetWithoutImage = new Asset(['name' => 'Desk Lamp', 'asset_tag' => 'GH-00002']);
    $pdf = app(AssetStickerPdfService::class)->render([$asset, $assetWithoutImage]);

    expect($pdf)->toStartWith('%PDF-1.4')
        ->and($pdf)->toContain('/MediaBox [0 0 595 842]')
        ->and($pdf)->not->toContain('https://purrtal.test/assets/1/public-view')
        ->and($pdf)->toContain('(ASSET NAME:)')
        ->and($pdf)->toContain('(5 Prong)')
        ->and($pdf)->toContain('(Extention)')
        ->and($pdf)->toContain('(GH-00001)')
        ->and($pdf)->toContain('(Desk)')
        ->and($pdf)->toContain('(Lamp)')
        ->and($pdf)->toContain('(GH-00002)')
        ->and($pdf)->toContain('(PROPERTY OF THE CAT CLINIC)')
        ->and($pdf)->toContain('/Subtype /Image')
        ->and(substr_count($pdf, ' re'))->toBeGreaterThan(100)
        ->and($pdf)->toEndWith('%%EOF');

    preg_match_all('/0\.020 0\.020 0\.020 RG 0\.80 w [\d.]+ [\d.]+ ([\d.]+) ([\d.]+) re S/', $pdf, $qrFrames, PREG_SET_ORDER);
    expect(count($qrFrames))->toBe(2);
    foreach ($qrFrames as $frame) {
        expect((float) $frame[1])->toBeGreaterThanOrEqual(50)
            ->and((float) $frame[1])->toBe((float) $frame[2]);
    }

    preg_match('/startxref\n(\d+)\n%%EOF/', $pdf, $match);
    expect(substr($pdf, (int) $match[1], 5))->toBe("xref\n");
});
