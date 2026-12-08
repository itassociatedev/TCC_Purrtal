<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Issues and return requests raised by employees about assets they hold. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_staff_requests', function (Blueprint $table) {
            $table->id();
            // No foreign key: archiving deletes the asset row, and the request must survive it.
            $table->unsignedBigInteger('asset_id')->index();
            $table->foreignId('assignment_id')->nullable()->constrained('asset_assignments')->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind'); // issue | return
            $table->string('issue_type')->nullable(); // damaged | needs_repair | lost | stolen | other
            $table->text('description');
            $table->string('photo_path')->nullable();
            $table->string('status')->default('open'); // open | in_progress | resolved | rejected
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'asset_id', 'kind', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_staff_requests');
    }
};
