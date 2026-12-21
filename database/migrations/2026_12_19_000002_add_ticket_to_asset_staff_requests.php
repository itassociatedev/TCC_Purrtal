<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Issue reports and return requests about an asset are handled as IT tickets. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asset_staff_requests', function (Blueprint $table) {
            $table->foreignId('ticket_id')->nullable()->unique()->constrained('tickets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('asset_staff_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ticket_id');
        });
    }
};
