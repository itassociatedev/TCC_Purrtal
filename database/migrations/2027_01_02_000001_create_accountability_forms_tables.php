<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Printed accountability forms and their signed scans. Only adds tables and one nullable column, so it is safe to run
 * on existing data: every asset people already hold starts as not signed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accountability_forms', function (Blueprint $table) {
            $table->id(); // The form number on the paper comes from this (AccountabilityForm::number).
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name');
            $table->string('department')->nullable();
            $table->string('branch')->nullable();
            $table->string('status', 20)->default('printed')->index();
            $table->foreignId('printed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('printed_at')->nullable();
            $table->json('scans')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('uploaded_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_for')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('return_reason', 500)->nullable();
            $table->timestamps();
        });

        // What the paper says, kept as it was printed.
        Schema::create('accountability_form_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('accountability_forms')->cascadeOnDelete();
            $table->foreignId('assignment_id')->constrained('asset_assignments')->cascadeOnDelete();
            $table->string('asset_tag');
            $table->string('name');
            $table->string('serial_no')->nullable();
            $table->string('condition')->nullable();
            $table->text('remarks')->nullable();
            $table->string('accountability_type', 20);

            $table->unique(['form_id', 'assignment_id']);
        });

        Schema::table('asset_assignments', function (Blueprint $table) {
            $table->foreignId('signed_form_id')->nullable()->constrained('accountability_forms')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('asset_assignments', fn (Blueprint $table) => $table->dropConstrainedForeignId('signed_form_id'));
        Schema::dropIfExists('accountability_form_items');
        Schema::dropIfExists('accountability_forms');
    }
};
