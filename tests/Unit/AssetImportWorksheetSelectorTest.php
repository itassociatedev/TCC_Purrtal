<?php

use App\Support\AssetImportWorksheetSelector;

it('prefers corrected worksheets while preserving workbook order otherwise', function () {
    expect(AssetImportWorksheetSelector::preferredOrder([
        'Masterlist',
        'Zone Summary',
        'Masterlist (Corrected)',
        'Review Flags',
    ], 4))->toBe([2, 0, 1, 3]);
});

it('keeps the existing order when worksheet names are unavailable', function () {
    expect(AssetImportWorksheetSelector::preferredOrder([], 3))->toBe([0, 1, 2])
        ->and(AssetImportWorksheetSelector::preferredOrder([], 0))->toBe([]);
});
