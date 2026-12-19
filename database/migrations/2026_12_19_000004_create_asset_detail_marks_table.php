<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Answers from the Missing Details page that are not asset values: "this asset has no serial number", or
 * "keep this one individual". Not columns on assets, because archiving copies and undoing an import compares every column there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('asset_detail_marks')) {
            return;
        }

        Schema::create('asset_detail_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->string('field', 40);
            // keep_individual only: the holder it was answered for. A new holder is asked about again.
            $table->unsignedBigInteger('holder_id')->nullable();
            $table->timestamps();
            $table->unique(['asset_id', 'field']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_detail_marks');
    }
};
