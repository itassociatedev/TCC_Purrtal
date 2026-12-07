<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accountability history: one row per person holding an asset for a period. An open row
 * (released_at null) is a current holder. Rows are closed, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_assignments', function (Blueprint $table) {
            $table->id();
            // No foreign key: archiving deletes the asset row, and the history must survive it.
            $table->unsignedBigInteger('asset_id')->index();
            $table->string('asset_tag');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name');
            $table->enum('accountability_type', ['personal', 'shared']);
            $table->boolean('is_team_leader')->default(false);
            $table->timestamp('assigned_at');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('change_request_id')->nullable()->constrained('asset_change_requests')->nullOnDelete();
            $table->string('source');
            $table->timestamp('released_at')->nullable()->index();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('release_reason')->nullable();
            $table->string('condition_on_return')->nullable();
            $table->text('remarks')->nullable();
            // Acknowledgment (Phase 3).
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('acknowledgment_method')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('acknowledged_ip')->nullable();
            $table->string('acknowledged_user_agent')->nullable();
            $table->string('acknowledgment_condition')->nullable();
            $table->text('acknowledgment_note')->nullable();
            $table->timestamps();

            $table->index(['asset_id', 'released_at']);
            $table->index(['user_id', 'released_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_assignments');
    }
};
