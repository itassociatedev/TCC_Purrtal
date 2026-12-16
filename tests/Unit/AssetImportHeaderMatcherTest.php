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
