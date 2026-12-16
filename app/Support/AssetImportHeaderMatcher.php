<?php

namespace App\Support;

class AssetImportHeaderMatcher
{
    private const NAME_HEADERS = ['name', 'asset name'];

    private const TAG_HEADERS = ['tag', 'asset tag', 'asset_tag'];

    private const ASSET_DETAIL_HEADERS = [
        'area',
        'assigned personnel',
        'assigned personel',
        'branch',
        'classification',
        'condition',
        'department',
        'noncurrent/supplies',
        'purchased date',
        'qty',
        'quantity',
        'serial no',
        'serial no.',
        'sticker code',
        'status',
        't-number',
        'unit value',
    ];

    public static function isMasterlist(array $headers): bool
    {
        $hasName = count(array_intersect(self::NAME_HEADERS, $headers)) > 0;
        $hasTag = count(array_intersect(self::TAG_HEADERS, $headers)) > 0;
        $hasAssetDetails = count(array_intersect(self::ASSET_DETAIL_HEADERS, $headers)) > 0;

        return $hasName && ($hasTag || $hasAssetDetails);
    }
}
