<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Archive proof photos kept on this server until OneDrive can be reached again. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('held_archive_proofs', function (Blueprint $table) {
            $table->id();
            $table->string('proof_path')->unique();
            $table->unsignedBigInteger('source_asset_id');
            $table->string('asset_tag');
            $table->string('branch')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_archive_proofs');
    }
};
