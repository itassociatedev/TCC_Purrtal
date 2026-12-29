<?php

namespace App\Support;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetDropdownOption;
use App\Services\AssetArchiver;
use App\Services\AssetTagGenerator;
use Illuminate\Support\Collection;

/** Reads the numbers of an import row, and says in plain words what must be corrected before the row can be saved. */
final class ImportRowCheck
{
    /** One row makes at most this many separate assets. */
    public const MOST_UNITS = 500;

    /** From here on the check tells how many assets a row makes: usually it is a typing mistake. */
    public const MANY_UNITS = 50;

    /** The largest price, and price times quantity, the asset list can hold. */
    public const MOST_VALUE = 9999999999.99;

    private const TAG_HEADERS = ['tag', 'asset tag', 'assettag', 'asset_tag'];

    private const TEXTS = [
        'Asset name' => ['name', 'asset name', 'asst name'], 'Asset tag' => self::TAG_HEADERS, 'Serial no.' => ['serial no.', 'serial no'],
        'Model no.' => ['model no.', 'model no'], 'Color' => ['color'], 'Category' => ['category'], 'Department' => ['department'],
        'Classification' => ['asset classification', 'classification', 'noncurrent/supplies'], 'Branch' => ['branch'], 'Area' => ['area'],
        'Supplier' => ['supplier'], 'Condition' => ['condition'], 'Status' => ['status', 'asset status'],
        'Assigned personnel' => ['assigned personnel', 'assigned personel', 'assigned_personnel', 'assigned_personel', 'personnel', 'personel'],
    ];

    /** The first filled cell of the row under one of these headers. */
    public static function cell(array $row, array $headers): string
    {
        foreach ($headers as $header) {
            $value = trim((string) ($row[$header] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /** Null: not a whole number. An empty cell, or a word such as "set", is one. */
    public static function quantity(string $value): ?int
    {
        if (! preg_match('/\d/', $value)) {
            return 1;
        }
        // 3, 3.0, 1,000 and "3 pcs".
        if (! preg_match('/^(\d{1,3}(?:,\d{3})+|\d+)(?:\.0+)?\s*[a-z.()]*$/i', $value, $match)) {
            return null;
        }

        return max(1, (int) str_replace(',', '', $match[1]));
    }

    /** Words people write for "nothing here yet". "Included" is the price of a part of a set. */
    public static function saysNothing(string $value): bool
    {
        return (bool) preg_match('/^(?:|[-–—.]+|n\s*\/?\s*a|not applicable|none|nil|tba|tbd|unknown|included|no (?:date|price))\.?$/iu', trim($value));
    }

    /** Null: not a price. An empty cell, or "TBA", is 0. */
    public static function price(string $value): ?float
    {
        if (self::saysNothing($value)) {
            return 0.0;
        }
        if (! preg_match('/\d/', $value)) {
            return null;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        $number = preg_replace('/^(?:₱|PHP|P|\s)+|(?:₱|PHP|\s)+$/iu', '', $value);
        $negative = str_starts_with($number, '-');
        $number = ltrim($number, "- \u{A0}₱");
        $amount = match (true) {
            (bool) preg_match('/^\d{1,3}(,\d{3})+(\.\d*)?$/', $number), (bool) preg_match('/^\d+(\.\d*)?$/', $number) => str_replace(',', '', $number),
            // 1.250,50 and 1250,50: the comma is the decimal point.
            (bool) preg_match('/^\d{1,3}(\.\d{3})+,\d{1,2}$/', $number), (bool) preg_match('/^\d+,\d{1,2}$/', $number) => str_replace(['.', ','], ['', '.'], $number),
            default => null,
        };

        return $amount === null ? null : (float) $amount * ($negative ? -1 : 1);
    }

    /** The option as Asset Settings writes it ("good" is Good). Null: no such option. Without any options everything is accepted. */
    public static function option(Collection $options, string $value): ?string
    {
        return $options->isEmpty() ? $value : $options->first(fn ($option) => mb_strtolower(trim($option)) === mb_strtolower($value));
    }

    public static function statuses(): Collection
    {
        return AssetDropdownOption::where('type', 'status')->pluck('value');
    }

    public static function conditions(): Collection
    {
        return AssetDropdownOption::where('type', 'condition')->pluck('value');
    }

    /**
     * What is wrong with each row, by its row number in the file. A row that is not listed can be saved.
     *
     * @param  array<int, array<string, mixed>>  $rows  by lower-case header, with __row, and their tag already filled from their codes
     * @param  callable(string): ?string  $date  reads a date cell, null when it is not a full date
     * @param  callable(string): ?string  $tagBranch  the branch a tag such as GH-00001 belongs to
     * @return array<int, array{row: int, name: string, problems: list<string>}>
     */
    public static function problems(array $rows, ?string $defaultBranch, callable $date, callable $tagBranch): array
    {
        $conditions = self::conditions();
        $savedTags = Asset::toBase()->pluck('asset_tag')->mapWithKeys(fn ($tag) => [mb_strtolower(trim($tag)) => true])->all();
        [$archivedTags, $archivedCodes] = self::archived();
        $today = now('Asia/Manila')->toDateString();
        $branches = [];
        $seen = [];
        $found = [];
        foreach ($rows as $row) {
            $problems = [];
            foreach (self::TEXTS as $label => $headers) {
                if (mb_strlen(self::cell($row, $headers)) > 255) {
                    $problems[] = "{$label} is longer than 255 characters.";
                }
            }
            foreach (['Sticker code' => 'sticker code', 'T-number' => 't-number'] as $label => $header) {
                if (mb_strlen(self::cell($row, [$header])) > 50) {
                    $problems[] = "{$label} is longer than 50 characters.";
                }
            }

            $typedQuantity = self::cell($row, ['qty', 'quantity']);
            $quantity = self::quantity($typedQuantity);
            if ($quantity === null) {
                $problems[] = "Quantity \"{$typedQuantity}\" is not a whole number.";
            } elseif ($quantity > self::MOST_UNITS) {
                $problems[] = 'Quantity '.number_format($quantity).' is too many for one row. The most is '.self::MOST_UNITS.'.';
            }
            $typedPrice = self::cell($row, isset($row['unit value']) ? ['unit value'] : ['value']);
            $price = self::price($typedPrice);
            if ($price === null) {
                $problems[] = "Unit value \"{$typedPrice}\" is not a price.";
            } elseif ($price < 0) {
                $problems[] = 'Unit value cannot be below 0.';
            } elseif ($price * ($quantity ?? 1) > self::MOST_VALUE) {
                $problems[] = 'Unit value is too large.';
            }

            $condition = self::cell($row, ['condition']);
            if ($condition !== '' && self::option($conditions, $condition) === null) {
                $problems[] = "Condition \"{$condition}\" is not in Asset Settings. Correct it, or add it there first.";
            }

            $bought = $date(self::cell($row, ['date', 'purchased date', 'purchase date', 'purchase_date']));
            $warranty = $date(self::cell($row, ['warranty expiration', 'warranty exp.', 'warranty exp', 'warranty date']));
            if ($bought !== null && ($bought > $today || $bought < '1950-01-01')) {
                $problems[] = "Purchase date {$bought} ".($bought > $today ? 'is in the future.' : 'is too long ago.');
            } elseif ($bought !== null && $warranty !== null && $warranty < $bought) {
                $problems[] = "The warranty ends ({$warranty}) before the purchase date ({$bought}).";
            }

            $tag = mb_strtolower(self::cell($row, self::TAG_HEADERS));
            $branch = self::cell($row, ['branch']) ?: (string) $defaultBranch;
            $code = $branches[$branch] ??= AssetTagGenerator::codeForBranch($branch) ?? '';
            if ($branch !== '' && $code === '') {
                $problems[] = "Branch \"{$branch}\" is not in Purrtal.";
            } elseif ($branch === '' && ! isset($savedTags[$tag]) && ! $tagBranch($tag)) {
                $problems[] = 'The branch is missing.';
            }

            // Codes only name an asset when they have a number in them, unlike "N/A".
            $codes = implode('|', array_map(fn ($header) => mb_strtolower(self::cell($row, [$header])), ['sticker code', 't-number']));
            $codes = preg_match('/\d/', $codes) ? ($code ?: mb_strtolower($branch)).'|'.$codes : null;
            if (! isset($savedTags[$tag]) && ($archivedTag = $archivedTags[$tag] ?? $archivedCodes[$codes] ?? null)) {
                $problems[] = "This asset is archived as {$archivedTag}. Restore it in Archived Assets instead.";
            }
            foreach (array_filter([$tag, $codes]) as $key) {
                if (isset($seen[$key])) {
                    $problems[] = "It is the same asset as row {$seen[$key]}.";
                    break;
                }
            }
            foreach (array_filter([$tag, $codes]) as $key) {
                $seen[$key] ??= $row['__row'];
            }

            if ($problems) {
                $found[$row['__row']] = ['row' => $row['__row'], 'name' => self::cell($row, self::TEXTS['Asset name']) ?: strtoupper($tag), 'problems' => $problems];
            }
        }

        return $found;
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} tags of archived assets, by tag and by branch and codes */
    private static function archived(): array
    {
        $tags = $codes = [];
        // An undone import may be imported again.
        ArchivedAsset::where(fn ($query) => $query->whereNull('archive_reason')->orWhere('archive_reason', '!=', AssetArchiver::REASON_IMPORT_REVERSAL))
            ->toBase()->get(['asset_tag', 'branch', 'sticker_code', 't_number'])
            ->each(function ($asset) use (&$tags, &$codes) {
                $tags[mb_strtolower(trim((string) $asset->asset_tag))] = $asset->asset_tag;
                $key = mb_strtolower(trim((string) $asset->sticker_code).'|'.trim((string) $asset->t_number));
                if (preg_match('/\d/', $key)) {
                    $codes[(AssetTagGenerator::codeForBranch($asset->branch) ?? mb_strtolower((string) $asset->branch)).'|'.$key] = $asset->asset_tag;
                }
            });

        return [$tags, $codes];
    }

    /** @param array<int, array{row: int, name: string, problems: list<string>}> $problems */
    public static function message(array $problems, int $shown = 10): string
    {
        $lines = array_map(fn ($found) => "Row {$found['row']} ({$found['name']}): ".implode(' ', $found['problems']), array_slice(array_values($problems), 0, $shown));

        return implode("\n", $lines).(count($problems) > $shown ? "\nand ".number_format(count($problems) - $shown).' more row(s).' : '');
    }
}
