<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The PC set an archived asset was in, so restoring it can bring the set back. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archived_assets', function (Blueprint $table) {
            $table->json('set_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('archived_assets', function (Blueprint $table) {
            $table->dropColumn('set_snapshot');
        });
    }
};
