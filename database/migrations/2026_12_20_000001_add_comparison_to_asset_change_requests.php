<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The old and new details of each asset, saved when a request is sent. After approval the asset no longer has the old ones. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('asset_change_requests', 'comparison')) {
            Schema::table('asset_change_requests', fn (Blueprint $table) => $table->json('comparison')->nullable()->after('payload'));
        }
    }

    public function down(): void
    {
        Schema::table('asset_change_requests', fn (Blueprint $table) => $table->dropColumn('comparison'));
    }
};
