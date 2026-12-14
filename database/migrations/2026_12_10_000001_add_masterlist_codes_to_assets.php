<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The counting masterlist's own codes (Sticker Code A-1, T-Number T-1). Importing the same list again
     * finds its assets by them. archived_assets gets the columns too because archiving copies every column.
     */
    public function up(): void
    {
        foreach (['assets', 'archived_assets'] as $table) {
            foreach (['sticker_code', 't_number'] as $column) {
                if (Schema::hasTable($table) && ! Schema::hasColumn($table, $column)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($column) {
                        $blueprint->string($column, 50)->nullable()->index();
                    });
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['assets', 'archived_assets'] as $table) {
            foreach (['sticker_code', 't_number'] as $column) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($column) {
                        $blueprint->dropIndex([$column]);
                        $blueprint->dropColumn($column);
                    });
                }
            }
        }
    }
};
