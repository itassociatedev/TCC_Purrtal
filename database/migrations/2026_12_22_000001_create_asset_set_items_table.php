<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Assets that belong to a set, such as the monitor and mouse of a PC tower. An asset is in one set at most. Not a
 * column on assets, because archiving copies and undoing an import compares every column there. Archiving the main
 * item ends the set; the other assets stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_set_items', function (Blueprint $table) {
            $table->foreignId('asset_id')->primary()->constrained('assets')->cascadeOnDelete();
            $table->foreignId('main_asset_id')->constrained('assets')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_set_items');
    }
};
