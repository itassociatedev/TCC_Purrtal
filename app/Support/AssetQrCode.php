<?php

namespace App\Support;

use App\Models\Asset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permanent per-asset code printed in sticker QR codes (https://<APP_URL>/a/<code>).
 *
 * The code never changes for the life of the asset: not on edit, transfer, archive or restore, and not when
 * APP_KEY changes. It is random (not the asset id or tag), so nobody can step through other assets by
 * editing the link. Letters/digits that look alike (0/O, 1/I/L) are left out so a code can be read aloud.
 */
class AssetQrCode
{
    public const LENGTH = 10;

    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function generate(): string
    {
        do {
            $code = self::random();
        } while (self::exists($code));

        return $code;
    }

    public static function normalize(string $code): string
    {
        return strtoupper(trim($code));
    }

    /**
     * Link printed in a sticker QR code: <APP_URL>/a/<permanent code>. It survives edits, transfers,
     * archive + restore and APP_KEY changes; only a change of APP_URL (the domain) needs a reprint.
     * Built from APP_URL, not from the address the browser used: a sticker printed or a list exported while
     * browsing http://localhost would send others to their own "localhost". APP_URL must be an address they
     * can reach (this PC's Wi-Fi IP while testing, the real domain once deployed).
     */
    public static function url(Asset $asset, string $route = 'assets.qr'): string
    {
        if (blank($asset->qr_code)) {
            // Safety net for rows created without model events (e.g. raw inserts).
            $asset->qr_code = self::generate();
            Asset::whereKey($asset->id)->whereNull('qr_code')->update(['qr_code' => $asset->qr_code]);
            $asset->qr_code = Asset::whereKey($asset->id)->value('qr_code') ?? $asset->qr_code;
        }

        $appUrl = rtrim((string) config('app.url'), '/');

        // Scheme, host and port all come from APP_URL (an https domain stays https even if printed over http).
        return $appUrl === ''
            ? route($route, ['code' => $asset->qr_code])
            : $appUrl.route($route, ['code' => $asset->qr_code], false);
    }

    private static function random(): string
    {
        $alphabet = self::ALPHABET;
        $max = strlen($alphabet) - 1;
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= $alphabet[random_int(0, $max)];
        }

        return $code;
    }

    private static function exists(string $code): bool
    {
        if (DB::table('assets')->where('qr_code', $code)->exists()) {
            return true;
        }

        static $archiveHasCodes = false; // asked once: an import makes thousands of codes

        return ($archiveHasCodes = $archiveHasCodes ?: Schema::hasColumn('archived_assets', 'qr_code'))
            && DB::table('archived_assets')->where('qr_code', $code)->exists();
    }
}
