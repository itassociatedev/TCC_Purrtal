<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Asset Management access control. Only adds nullable columns and a new table, so it is safe to run
 * on production data with migrate --force.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Who added an asset, for the Asset History tab. Unknown (null) for assets that already exist.
        foreach (['assets', 'archived_assets'] as $table) {
            if (!Schema::hasColumn($table, 'created_by')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->unsignedBigInteger('created_by')->nullable()->index();
                });
            }
        }

        // Who archived, who asked for it, why, and the photo of the broken asset.
        Schema::table('archived_assets', function (Blueprint $table) {
            $table->unsignedBigInteger('archived_by')->nullable()->index();
            $table->unsignedBigInteger('archive_requested_by')->nullable()->index();
            $table->string('archive_reason', 50)->nullable();
            $table->string('archive_proof_path')->nullable();
        });

        // Per-task handoff: the IT Supervisor passes one approval task to an IT Associate or Intern.
        Schema::create('asset_approval_handoffs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_change_request_id')->nullable()->constrained('asset_change_requests')->cascadeOnDelete();
            $table->foreignId('asset_photo_submission_id')->nullable()->constrained('asset_photo_submissions')->cascadeOnDelete();
            $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('active');
            $table->timestamp('taken_back_at')->nullable();
            $table->timestamps();

            $table->index(['to_user_id', 'status'], 'asset_handoff_delegate_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_approval_handoffs');

        Schema::table('archived_assets', function (Blueprint $table) {
            $table->dropIndex(['archived_by']);
            $table->dropIndex(['archive_requested_by']);
            $table->dropColumn(['archived_by', 'archive_requested_by', 'archive_reason', 'archive_proof_path']);
        });

        foreach (['assets', 'archived_assets'] as $table) {
            if (Schema::hasColumn($table, 'created_by')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropIndex(['created_by']);
                    $blueprint->dropColumn('created_by');
                });
            }
        }
    }
};
