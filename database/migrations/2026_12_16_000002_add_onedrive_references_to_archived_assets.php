<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archived_assets', function (Blueprint $table) {
            $table->text('archive_proof_onedrive_item_id')->nullable();
            $table->text('archive_proof_onedrive_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('archived_assets', function (Blueprint $table) {
            $table->dropColumn(['archive_proof_onedrive_item_id', 'archive_proof_onedrive_url']);
        });
    }
};
