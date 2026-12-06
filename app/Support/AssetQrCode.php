<?php

namespace App\Support;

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

        return Schema::hasColumn('archived_assets', 'qr_code')
            && DB::table('archived_assets')->where('qr_code', $code)->exists();
    }
}
