<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The IT Supervisor can hand an employee's issue report or return request to an IT Associate/Intern. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('asset_approval_handoffs', 'asset_staff_request_id')) {
            return;
        }

        Schema::table('asset_approval_handoffs', function (Blueprint $table) {
            $table->foreignId('asset_staff_request_id')->nullable()->after('asset_photo_submission_id')
                ->constrained('asset_staff_requests')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('asset_approval_handoffs', 'asset_staff_request_id')) {
            return;
        }

        Schema::table('asset_approval_handoffs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('asset_staff_request_id');
        });
    }
};
