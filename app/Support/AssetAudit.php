<?php

namespace App\Support;

use App\Services\LoggerService;
use Illuminate\Support\Facades\Log;

/**
 * Writes asset access-control events (requests, approvals, rejections, handoffs, archives, restores)
 * to the system log with who did it, to whom or what, and when (the log's timestamp).
 */
class AssetAudit
{
    public const MODULE = 'Asset Management Module';

    public static function log(string $action, string $description, string $status = 'success', ?int $userId = null): void
    {
        try {
            LoggerService::log(self::MODULE, $action, $description, $status, $userId ?? auth()->id());
        } catch (\Throwable $exception) {
            Log::info('Asset audit event could not be written to the system log.', [
                'action' => $action,
                'description' => $description,
                'user_id' => $userId ?? auth()->id(),
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
