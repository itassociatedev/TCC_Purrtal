<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What changed on an asset, from what to what. No foreign key to assets: the history stays after an asset is archived. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('asset_changes')) {
            return;
        }

        Schema::create('asset_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('asset_id')->index();
            $table->string('asset_tag')->nullable();
            $table->string('asset_name')->nullable();
            $table->json('details');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_changes');
    }
};
