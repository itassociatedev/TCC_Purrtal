<?php

use App\Models\Asset;
use App\Models\User;
use App\Services\AssetMasterlistWorkbook;

uses(Tests\TestCase::class);

it('builds the asset roll sheet starting at B2 with grouped headers, text tags and a total formula', function () {
    $assets = collect([
        new Asset(['name' => 'CCTV', 'asset_tag' => 'GH-00004-00022', 'branch' => 'Greenhills', 'unit_value' => 2500, 'qty' => 19, 'condition' => 'Good', 'remarks' => 'Hallway']),
        new Asset(['name' => 'Router', 'asset_tag' => 'MKT-01140', 'branch' => 'Makati', 'unit_value' => 1000, 'qty' => 1, 'condition' => 'Good']),
    ]);

    $sheet = app(AssetMasterlistWorkbook::class)->build($assets)->getActiveSheet();

    // Column A and row 1 are an empty margin.
    foreach (['A1', 'B1', 'A2', 'A9', 'A10'] as $cell) {
        expect($sheet->getCell($cell)->getValue())->toBeNull();
    }
    expect($sheet->getDrawingCollection())->toHaveCount(1)
        ->and($sheet->getDrawingCollection()[0]->getCoordinates())->toBe('B2')
        ->and($sheet->getCell('D2')->getValue())->toBe('TCC ASSETS')
        ->and($sheet->getCell('D5')->getValue())->toBe('All Branches')
        ->and($sheet->getCell('D7')->getValue())->toBe(2)
        ->and($sheet->getCell('C8')->getValue())->toBe('Item Description')
        ->and($sheet->getCell('B9')->getValue())->toBe('#')
        ->and($sheet->getCell('D9')->getValue())->toBe('Tag')
        ->and($sheet->getCell('D10')->getValue())->toBe('GH-00004-00022')
        ->and($sheet->getCell('P10')->getValue())->toBe('=N10*O10')
        ->and($sheet->getCell('P6')->getValue())->toBe('=SUM(P10:P11)')
        ->and($sheet->getCell('X10')->getValue())->toBe('Hallway')
        ->and($sheet->getFreezePane())->toBe('A10');
});

it('freezes only the header rows, so no vertical divider cuts through the title or grouped headers', function () {
    $sheet = app(AssetMasterlistWorkbook::class)->build(collect())->getActiveSheet();

    // 'A10' freezes rows 1 to 9 and no columns.
    expect($sheet->getFreezePane())->toBe('A10')
        ->and($sheet->getMergeCells())->toHaveKey('D2:O2');
});

it('writes text cells as text so a value starting with = or + is never a formula', function () {
    $asset = new Asset(['name' => '=1+1', 'asset_tag' => 'GH-77777', 'branch' => 'Greenhills', 'unit_value' => 10, 'qty' => 1, 'condition' => 'Good',
        'remarks' => '=HYPERLINK("http://evil.test","x")', 'supplier_name' => '+SUM(1,1)', 'department' => '@cmd', 'category' => '-2+3', 'area' => '=A1', 'color' => '=1']);

    $sheet = app(AssetMasterlistWorkbook::class)->build(collect([$asset]))->getActiveSheet();

    foreach (['C10', 'F10', 'G10', 'I10', 'K10', 'U10', 'X10'] as $cell) {
        expect($sheet->getCell($cell)->getDataType())->toBe('s');
    }
    // The total column is the one place a formula is intended.
    expect($sheet->getCell('P10')->getDataType())->toBe('f');
});

it('names one person per asset: the leader when it is shared, and says which kind it is', function () {
    [$leader, $member] = [(new User)->forceFill(['name' => 'Leader Cruz']), (new User)->forceFill(['name' => 'Member Reyes'])];
    $shared = (new Asset)->forceFill(['name' => 'Towel', 'asset_tag' => 'MKT-1', 'accountability_type' => 'shared', 'sticker_code' => 'A-1']);
    $shared->setRelation('user', $leader)->setRelation('accountableUsers', collect([$member, $leader]));
    $own = (new Asset)->forceFill(['name' => 'Laptop', 'asset_tag' => 'MKT-2', 'accountability_type' => 'individual']);
    $own->setRelation('user', $member)->setRelation('accountableUsers', collect([$member]));

    $sheet = app(AssetMasterlistWorkbook::class)->build(collect([$shared, $own]))->getActiveSheet();

    expect($sheet->getCell('W9')->getValue())->toBe('Individual or Shared')
        ->and([$sheet->getCell('H10')->getValue(), $sheet->getCell('W10')->getValue(), $sheet->getCell('T10')->getValue()])->toBe(['Leader Cruz', 'Shared', 'A-1'])
        ->and([$sheet->getCell('H11')->getValue(), $sheet->getCell('W11')->getValue()])->toBe(['Member Reyes', 'Individual'])
        ->and($sheet->getCell('Y10')->getValue())->toBeNull();
});

it('links the photo for everyone', function () {
    config(['app.url' => 'https://purrtal.test']);
    $asset = (new Asset)->forceFill(['name' => 'Chair', 'asset_tag' => 'MKT-3', 'image_path' => '/storage/assets/chair.png', 'qr_code' => 'ABCDEFGHJK']);

    $cell = app(AssetMasterlistWorkbook::class)->build(collect([$asset]))->getActiveSheet()->getCell('Y10');

    expect($cell->getValue())->toBe('View photo')
        ->and($cell->getHyperlink()->getUrl())->toBe('https://purrtal.test/a/ABCDEFGHJK/photo');
});
