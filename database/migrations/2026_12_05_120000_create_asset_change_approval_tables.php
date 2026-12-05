<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 100);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->text('summary');
            $table->json('payload')->nullable();
            $table->json('files')->nullable();
            $table->string('status', 30)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_for_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('asset_approval_delegations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supervisor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('associate_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['associate_id', 'starts_at', 'ends_at', 'revoked_at'], 'asset_delegation_active_lookup');
        });

        Schema::table('asset_photo_submissions', function (Blueprint $table) {
            $table->foreignId('reviewed_on_behalf_of_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('asset_photo_submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_on_behalf_of_id');
        });

        Schema::dropIfExists('asset_approval_delegations');
        Schema::dropIfExists('asset_change_requests');
    }
};
