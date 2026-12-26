<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/** Where a background import or download stands. The cache is shared with the worker and ignores its database transaction. */
class AssetTask
{
    /** The worker reports in between jobs. Long enough to outlast the longest job. */
    public static function workerSeen(): void
    {
        Cache::put('asset-worker-seen', true, now()->addMinutes(30));
    }

    /** Without a worker, imports and downloads finish inside the request, as before. */
    public static function workerRunning(): bool
    {
        return Cache::has('asset-worker-seen');
    }

    public static function get(int $userId, string $id): ?array
    {
        return Cache::get("asset-task-{$userId}-{$id}");
    }

    public static function put(int $userId, string $id, array $changes): void
    {
        Cache::put("asset-task-{$userId}-{$id}", $changes + (self::get($userId, $id) ?? []), now()->addDay());
    }
}
