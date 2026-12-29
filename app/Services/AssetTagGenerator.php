<?php

namespace App\Services;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetPhotoSubmission;
use App\Models\Branch;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;

/**
 * Builds the next branch-based asset tag (for example GH-00378).
 *
 * Existing tags are not all simple: some are ranges for a batch of items
 * (GH-00004-00022, GH-00206-208, GH-00212-14). The highest number covered by any
 * tag for the branch is used, so a generated tag never lands inside a range.
 */
class AssetTagGenerator
{
    public const BRANCH_NAMES = ['greenhills' => 'GH', 'makati' => 'MKT', 'alabang' => 'ALB'];

    /** Branch name or code (as stored in assets.branch) to a tag prefix, or null if unknown. */
    public static function codeForBranch(?string $branch): ?string
    {
        $branch = trim((string) $branch);
        if ($branch === '') {
            return null;
        }
        if (str_starts_with($branch, '{')) {
            $decoded = json_decode($branch, true);
            $branch = (string) ($decoded['code'] ?? $decoded['name'] ?? '');
        }

        $assetLocationCode = AssetBranchLocationService::codeForBranch($branch);
        if ($assetLocationCode) {
            return $assetLocationCode;
        }

        // Only look up stored codes when a booted app with a database is available. A plain
        // unit test may run after a Laravel test has torn its app down but left it registered.
        if (Facade::getFacadeApplication()?->bound('db.schema')
            && self::branchesHaveCodes()) {
            $storedCode = Branch::query()
                ->whereRaw('LOWER(name) = ?', [strtolower($branch)])
                ->orWhereRaw('UPPER(code) = ?', [strtoupper($branch)])
                ->value('code');

            if ($storedCode) {
                return strtoupper($storedCode);
            }
        }

        $normalized = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $branch));
        foreach (self::BRANCH_NAMES as $name => $code) {
            if ($normalized === $name || $normalized === strtolower($code)) {
                return $code;
            }
        }

        // A sub-location not set up in Asset Settings, written "PIF (Makati)": use its parent branch,
        // so the asset still gets that branch's tags and stays visible to that branch's staff.
        if (preg_match('/\(([^()]+)\)\s*$/', $branch, $parent) && trim($parent[1]) !== '') {
            return self::codeForBranch(trim($parent[1]));
        }

        return null;
    }

    /** Remembered for the request: an import asks this for every row. */
    private static function branchesHaveCodes(): bool
    {
        return once(fn () => Schema::hasTable('branches') && Schema::hasColumn('branches', 'code'));
    }

    /** Like codeForBranch(), but a sub-location gives its main branch: FPV Facility (MPF) gives MKT. */
    public static function mainBranchCode(?string $branch): ?string
    {
        $code = self::codeForBranch($branch);
        $parent = $code ? AssetBranchLocationService::parentBranchName($code) : null;

        return $parent ? self::codeForBranch($parent) : $code;
    }

    /** Tags of new assets still waiting for photo approval. They are not in the assets table yet, but they are taken. */
    public static function waitingTags(): array
    {
        return AssetPhotoSubmission::where('submission_type', 'new_asset')
            ->where('status', 'pending')
            ->get()
            ->map(fn ($submission) => $submission->asset_data['asset_tag'] ?? null)
            ->filter()
            ->values()
            ->all();
    }

    public static function isWaiting(string $tag): bool
    {
        return in_array(strtolower($tag), array_map('strtolower', self::waitingTags()), true);
    }

    /** Tags of archived assets, kept so the asset can be restored. An undone import gives its tags back: the same list may be imported again. */
    private static function archivedTags()
    {
        return ArchivedAsset::where(fn ($query) => $query->whereNull('archive_reason')
            ->orWhere('archive_reason', '!=', AssetArchiver::REASON_IMPORT_REVERSAL));
    }

    public static function isArchived(string $tag): bool
    {
        return self::archivedTags()->where('asset_tag', $tag)->exists();
    }

    /**
     * Highest tag number in use for a branch code (saved and archived assets, and new assets still waiting for photo approval).
     * $latest also sees tags other people saved after the current transaction started.
     */
    public function highest(string $code, bool $latest = false): int
    {
        $tags = fn ($query) => $query->where('asset_tag', 'like', $code.'-%')
            ->when($latest, fn ($query) => $query->sharedLock())
            ->pluck('asset_tag')->all();

        $highest = 0;
        foreach (array_merge($tags(Asset::query()), $tags(self::archivedTags()), self::waitingTags()) as $tag) {
            $highest = max($highest, self::highestNumber($code, (string) $tag));
        }

        return $highest;
    }

    /** Next free tag for a branch code, counting saved and archived assets, and new assets still waiting for photo approval. */
    public function next(string $code): string
    {
        return self::format($code, $this->highest($code) + 1);
    }

    /** The next $count consecutive tags for a branch code (GH-00456, GH-00457, ...). */
    public function nextMany(string $code, int $count, bool $latest = false): array
    {
        $highest = $this->highest($code, $latest);

        return array_map(fn (int $i) => self::format($code, $highest + $i), range(1, max(1, $count)));
    }

    public static function format(string $code, int $number): string
    {
        return sprintf('%s-%05d', strtoupper($code), $number);
    }

    /**
     * Individual tags for a range tag: GH-00004-00022 gives GH-00004 ... GH-00022 (abbreviated ends such as
     * GH-00206-208 work too). Returns an empty array when the tag is not a range.
     *
     * @return array<int, string>
     */
    public static function expandRange(string $tag): array
    {
        if (! preg_match('/^([A-Za-z]+)-(\d+)-(\d+)$/', trim($tag), $match)) {
            return [];
        }
        $end = self::highestNumber($match[1], trim($tag));
        $start = (int) $match[2];
        if ($end <= $start || $end - $start >= 500) {
            return [];
        }

        $width = strlen($match[2]);

        return array_map(fn (int $n) => strtoupper($match[1]).'-'.str_pad((string) $n, $width, '0', STR_PAD_LEFT), range($start, $end));
    }

    public static function nextFromTags(string $code, iterable $tags): string
    {
        $highest = 0;
        foreach ($tags as $tag) {
            $highest = max($highest, self::highestNumber($code, (string) $tag));
        }

        return sprintf('%s-%05d', strtoupper($code), $highest + 1);
    }

    /**
     * Highest number a tag covers for the given prefix, or 0 if the tag does not
     * follow the PREFIX-NUMBER or PREFIX-START-END pattern.
     */
    public static function highestNumber(string $code, string $tag): int
    {
        if (! preg_match('/^'.preg_quote($code, '/').'-(\d+)(?:-(\d+))?$/i', trim($tag), $match)) {
            return 0;
        }

        $start = (int) $match[1];
        if (! isset($match[2])) {
            return $start;
        }

        // An abbreviated end keeps the leading digits of the start: 00212-14 is 214.
        $endDigits = $match[2];
        $fullEnd = strlen($endDigits) < strlen($match[1])
            ? substr($match[1], 0, strlen($match[1]) - strlen($endDigits)).$endDigits
            : $endDigits;
        $end = (int) $fullEnd;

        // Tags like ALB-2022-000042 are not ranges (the end is lower than the start).
        return $end >= $start ? $end : 0;
    }

    /** A tag made safe to use as a file name. */
    public static function fileSafe(string $tag): string
    {
        $safe = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($tag)), '-.');

        return $safe;
    }
}
