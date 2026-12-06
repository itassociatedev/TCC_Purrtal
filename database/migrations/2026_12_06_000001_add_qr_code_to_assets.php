<?php

use App\Support\AssetQrCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Permanent sticker QR code per asset. archived_assets gets the same column because archiving copies
     * every asset column into it, and restore copies it back, so the printed sticker keeps working.
     */
    public function up(): void
    {
        foreach (['assets', 'archived_assets'] as $table) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, 'qr_code')) {
                Schema::table($table, function (Blueprint $table) {
                    $table->string('qr_code', 16)->nullable()->unique();
                });
            }
        }

        foreach (['assets', 'archived_assets'] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            DB::table($table)->whereNull('qr_code')->orderBy('id')->chunkById(500, function ($rows) use ($table) {
                foreach ($rows as $row) {
                    DB::table($table)->where('id', $row->id)->update(['qr_code' => AssetQrCode::generate()]);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['assets', 'archived_assets'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'qr_code')) {
                Schema::table($table, function (Blueprint $table) {
                    $table->dropUnique(['qr_code']);
                    $table->dropColumn('qr_code');
                });
            }
        }
    }
};
