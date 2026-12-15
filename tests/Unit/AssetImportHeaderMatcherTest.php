<?php

use App\Support\AssetImportHeaderMatcher;

it('recognizes the supplied masterlist headers without requiring a tag column', function () {
    $headers = [
        'index',
        'unnamed: 0',
        'sticker code',
        't-number',
        'asset name',
        'serial no.',
        'noncurrent/supplies',
        'branch',
        'department',
        'area',
        'assigned personnel',
    ];

    expect(AssetImportHeaderMatcher::isMasterlist($headers))->toBeTrue();
});

it('continues to accept a name and tag header and rejects unrelated name-only sheets', function () {
    expect(AssetImportHeaderMatcher::isMasterlist(['name', 'tag']))->toBeTrue()
        ->and(AssetImportHeaderMatcher::isMasterlist(['name']))->toBeFalse();
});

it('matches decorated and synonym headers', function () {
    expect(AssetImportHeaderMatcher::isMasterlist(['Item Name:', 'Property_Number *']))->toBeTrue()
        ->and(AssetImportHeaderMatcher::row(['*Serial_Number:', 'Location'], ['SN-1', 'Lobby']))
        ->toMatchArray(['serial no.' => 'SN-1', 'area' => 'Lobby']);
});

it('takes the first filled column when two headers mean the same field', function () {
    expect(AssetImportHeaderMatcher::row(['Value', 'Unit Value'], ['100', '']))->toBe(['unit value' => '100'])
        ->and(AssetImportHeaderMatcher::row(['Value', 'Unit Value'], ['100', '200']))->toBe(['unit value' => '200']);
});
