<?php

use App\Models\Asset;
use App\Services\AssetStickerPdfService;
use Tests\TestCase;

uses(TestCase::class);

/** The PDF with its packed pages readable. */
function readablePdf(string $pdf): string
{
    return preg_replace_callback('/(\/Filter \/FlateDecode >>\nstream\n)(.*?)(\nendstream)/s', fn ($part) => $part[1].gzuncompress($part[2]).$part[3], $pdf);
}

/** One printed sticker: where its label and tag line are, and every line of the name with its size and place. */
function printedSticker(string $name, bool $withQr = true): array
{
    $asset = new Asset(['name' => $name, 'asset_tag' => 'GH-00001']);
    $asset->public_image_url = $withQr ? 'https://purrtal.test/a/abcdefghij' : null;
    $pdf = app(AssetStickerPdfService::class)->render([$asset]);
    $pdf = readablePdf($pdf);
    preg_match_all('/BT \/F(\d) ([\d.]+) Tf 1 0 0 1 ([\d.]+) ([\d.]+) Tm \((.*)\) Tj ET/', $pdf, $found, PREG_SET_ORDER);
    $texts = collect($found)->map(fn ($text) => [
        'size' => (float) $text[2], 'x' => (float) $text[3], 'y' => (float) $text[4], 'text' => stripslashes($text[5]),
    ]);
    $fixed = ['ASSET NAME:', 'ASSET TAG:', 'GH-00001', 'PROPERTY OF THE CAT CLINIC'];

    return [
        'label' => $texts->firstWhere('text', 'ASSET NAME:'),
        'tag' => $texts->firstWhere('text', 'ASSET TAG:'),
        'name' => $texts->reject(fn ($text) => in_array($text['text'], $fixed, true))->values(),
    ];
}

it('creates a printable asset sticker with the asset details, clinic footer, and QR modules', function () {
    $asset = new Asset(['name' => '5 Prong Extention', 'asset_tag' => 'GH-00001']);
    $asset->public_image_url = 'https://purrtal.test/assets/1/public-view?signature=valid';
    $assetWithoutImage = new Asset(['name' => 'Desk Lamp', 'asset_tag' => 'GH-00002']);
    $pdf = app(AssetStickerPdfService::class)->render([$asset, $assetWithoutImage]);
    preg_match('/startxref\n(\d+)\n%%EOF/', $pdf, $match);
    expect(substr($pdf, (int) $match[1], 5))->toBe("xref\n");
    $pdf = readablePdf($pdf);

    expect($pdf)->toStartWith('%PDF-1.4')
        ->and($pdf)->toContain('/MediaBox [0 0 595 842]')
        ->and($pdf)->not->toContain('https://purrtal.test/assets/1/public-view')
        ->and($pdf)->toContain('(ASSET NAME:)')
        ->and($pdf)->toContain('(5 Prong)')
        ->and($pdf)->toContain('(Extention)')
        ->and($pdf)->toContain('(GH-00001)')
        ->and($pdf)->toContain('(Desk Lamp)')
        ->and($pdf)->toContain('(GH-00002)')
        ->and($pdf)->toContain('(PROPERTY OF THE CAT CLINIC)')
        ->and($pdf)->toContain('/Subtype /Image')
        ->and(substr_count($pdf, ' re'))->toBeGreaterThan(100)
        ->and($pdf)->toEndWith('%%EOF');

    // The QR is printed without a box around it; only each sticker's outer frame (1.20 pt) is drawn.
    preg_match_all('/0\.020 0\.020 0\.020 RG 0\.80 w [\d.]+ [\d.]+ [\d.]+ [\d.]+ re S/', $pdf, $qrFrames);
    expect($qrFrames[0])->toBe([]);
    preg_match_all('/0\.020 0\.020 0\.020 RG 1\.20 w [\d.]+ [\d.]+ [\d.]+ [\d.]+ re S/', $pdf, $outerFrames);
    expect(count($outerFrames[0]))->toBe(2);
});

it('starts the asset name under its label, not beside it', function (string $name) {
    $sticker = printedSticker($name);
    $first = $sticker['name'][0];

    expect($first['x'])->toBe($sticker['label']['x'])
        ->and($first['y'] + $first['size'] * 0.72)->toBeLessThan($sticker['label']['y']);
})->with(['TV', 'Plastic Chair', 'Hikvision 8-Channel Network Video Recorder with 2TB Hard Drive']);

it('prints a short name large and makes it smaller only as the name gets longer', function () {
    $sizes = collect(['TV', 'Table w/ Cabinets', 'Hikvision CCTV Camera 4MP Outdoor', str_repeat('Stainless Steel Table ', 8)])
        ->map(fn ($name) => printedSticker($name)['name'][0]['size']);

    expect($sizes[0])->toBeGreaterThanOrEqual(14.0)
        ->and($sizes[1])->toBeGreaterThan(10.0)
        ->and($sizes[2])->toBeGreaterThan(7.6)
        ->and($sizes->all())->toBe($sizes->unique()->sortDesc()->values()->all());
});

it('prints the whole name above the tag line, however long it is', function (string $name, bool $withQr) {
    $sticker = printedSticker($name, $withQr);
    $last = $sticker['name']->last();

    expect(str_replace(' ', '', $sticker['name']->pluck('text')->implode('')))->toBe(str_replace(' ', '', $name))
        ->and($last['y'] - $last['size'] * 0.21)->toBeGreaterThan($sticker['tag']['y'] + $sticker['tag']['size'] * 0.72);
})->with([
    'the longest name an asset can have' => [mb_substr(str_repeat('Stainless Steel Veterinary Examination Table ', 6), 0, 254).'X'],
    'one long word' => [str_repeat('W', 60)],
])->with(['with QR' => true, 'without QR' => false]);

it('keeps the name clear of the QR code, and uses that space when there is none', function () {
    // W is the widest letter: 0.944 of the font size in Helvetica. The QR code starts 95 points after the text does.
    $widest = fn (bool $withQr) => printedSticker(str_repeat('W', 60), $withQr)['name']
        ->max(fn ($line) => strlen($line['text']) * 0.944 * $line['size']);

    expect($widest(true))->toBeLessThan(94.0)
        ->and($widest(false))->toBeGreaterThan(100.0)
        // The sticker ends 148 points after the text starts.
        ->and($widest(false))->toBeLessThan(147.0);
});

it('counts the stickers page by page', function () {
    $counted = [];
    app(AssetStickerPdfService::class)->render(array_fill(0, 70, new Asset(['name' => 'Chair', 'asset_tag' => 'GH-00001'])), function (int $done) use (&$counted) {
        $counted[] = $done;
    });

    expect($counted)->toBe([33, 66, 70]);
});
