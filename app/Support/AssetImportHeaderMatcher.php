<?php

namespace App\Support;

class AssetImportHeaderMatcher
{
    /** Imported field => the headers it can be read from, in priority order. */
    private const COLUMNS = [
        'name' => ['name', 'asset name', 'asst name', 'item name'],
        'tag' => ['tag', 'asset tag', 'assettag', 'property number', 'property no.', 'property no'],
        'serial no.' => ['serial no.', 'serial no', 'serial number'],
        'model no.' => ['model no.', 'model no', 'model number'],
        'color' => ['color'],
        'category' => ['category'],
        'classification' => ['asset classification', 'classification', 'noncurrent/supplies'],
        'department' => ['department'],
        'branch' => ['branch'],
        'area' => ['area', 'location'],
        'supplier' => ['supplier'],
        'purchase date' => ['date', 'purchased date', 'purchase date', 'date acquired'],
        'warranty expiration' => ['warranty expiration', 'warranty exp.', 'warranty exp', 'warranty date'],
        'condition' => ['condition'],
        'status' => ['status'],
        'qty' => ['qty', 'quantity'],
        'unit value' => ['unit value', 'value', 'unit price', 'price'],
        'assigned personnel' => ['assigned personnel', 'assigned personel', 'personnel', 'personel'],
        'sticker code' => ['sticker code'],
        't-number' => ['t-number'],
        'remarks' => ['remarks'],
    ];

    /** Fields that, next to a name, mark a row as the masterlist header. */
    private const DETAIL_FIELDS = [
        'area', 'assigned personnel', 'branch', 'classification', 'condition', 'department',
        'purchase date', 'qty', 'serial no.', 'status', 'unit value',
    ];

    /** Masterfile columns that are not imported but still identify the header row. */
    private const DETAIL_ONLY_HEADERS = ['sticker code', 't-number'];

    /** Lower-case, with underscores as spaces and without surrounding colons or asterisks. */
    public static function normalize($header): string
    {
        $header = strtolower((string) $header);

        return trim((string) preg_replace('/[\s_]+/', ' ', $header), ' :*');
    }

    public static function isMasterlist(array $headers): bool
    {
        $headers = array_map([self::class, 'normalize'], $headers);
        $has = fn (array $accepted) => count(array_intersect($accepted, $headers)) > 0;

        $details = array_merge(self::DETAIL_ONLY_HEADERS, ...array_map(fn ($field) => self::COLUMNS[$field], self::DETAIL_FIELDS));

        return $has(self::COLUMNS['name']) && ($has(self::COLUMNS['tag']) || $has($details));
    }

    /**
     * Re-keys a data row by imported field. A field is present when the sheet has a column for it, and null
     * when its cells are blank. The app's own export writes "-" for an empty cell, so that is blank too.
     */
    public static function row(array $headers, array $values): array
    {
        $headers = array_map([self::class, 'normalize'], $headers);
        $row = [];

        foreach (self::COLUMNS as $field => $accepted) {
            foreach ($accepted as $header) {
                foreach (array_keys($headers, $header, true) as $column) {
                    $value = $values[$column] ?? null;
                    $blank = in_array(trim((string) $value), ['', '-'], true);
                    $row[$field] ??= $blank ? null : $value;
                }
            }
        }

        return $row;
    }

    /** The headers, as written in the sheet, that the import does not read. */
    public static function ignored(array $headers): array
    {
        $known = array_merge(...array_values(self::COLUMNS));

        // Remarks beside a "Verification Flag" column are the checker's notes, so the import skips them.
        if (in_array('verification flag', array_map([self::class, 'normalize'], $headers), true)) {
            $known = array_diff($known, ['remarks']);
        }
        $ignored = array_filter(
            $headers,
            fn ($header) => self::normalize($header) !== '' && ! in_array(self::normalize($header), $known, true)
        );

        return array_values(array_unique(array_map(
            fn ($header) => trim((string) preg_replace('/\s+/', ' ', (string) $header)),
            $ignored
        )));
    }
}
