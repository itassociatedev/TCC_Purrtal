<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('ticket_faqs', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1);
            $table->softDeletes();
        });
        Schema::create('ticket_faq_edit_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_faq_id')->constrained('ticket_faqs')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('base_version');
            $table->json('original');
            $table->json('proposed');
            $table->string('status')->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['ticket_faq_id','status']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('ticket_faq_edit_requests');
        Schema::table('ticket_faqs', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn('version');
        });
    }
};
