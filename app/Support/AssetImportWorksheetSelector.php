<?php

namespace App\Support;

class AssetImportWorksheetSelector
{
    public static function preferredOrder(array $worksheetNames, int $sheetCount): array
    {
        if ($sheetCount === 0) {
            return [];
        }

        $indexes = range(0, $sheetCount - 1);
        $corrected = array_filter(
            $indexes,
            fn ($index) => str_contains(strtolower((string) ($worksheetNames[$index] ?? '')), 'corrected')
        );

        return array_values(array_merge($corrected, array_diff($indexes, $corrected)));
    }
}
