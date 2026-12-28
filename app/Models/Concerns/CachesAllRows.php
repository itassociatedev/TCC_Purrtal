<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * For small lookup tables (departments, branches, positions) that dropdowns
 * read on many pages and that rarely change. Saving or deleting a row clears
 * the copy; a bulk query-builder update clears itself within the TTL.
 */
trait CachesAllRows
{
    public static function cachedAll(): Collection
    {
        return Cache::remember(static::allRowsCacheKey(), 300, fn () => static::all());
    }

    protected static function allRowsCacheKey(): string
    {
        return 'all-rows:'.static::class;
    }

    protected static function bootCachesAllRows(): void
    {
        $forget = fn () => Cache::forget(static::allRowsCacheKey());
        static::saved($forget);
        static::deleted($forget);
    }
}
