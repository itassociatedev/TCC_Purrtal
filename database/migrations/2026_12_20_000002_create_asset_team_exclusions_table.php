<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People IT removed from a shared asset. The team is filled again whenever staff change, so without this they would
 * come back. Not a column on assets, because archiving copies and undoing an import compares every column there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('asset_team_exclusions')) {
            return;
        }

        Schema::create('asset_team_exclusions', function (Blueprint $table) {
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['asset_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_team_exclusions');
    }
};
