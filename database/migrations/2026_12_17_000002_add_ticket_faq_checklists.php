<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('ticket_faqs', function (Blueprint $table) {
            $table->boolean('checklist_enabled')->default(false);
            $table->json('troubleshooting_steps')->nullable();
        });
        \Illuminate\Support\Facades\DB::table('ticket_faqs')->update(['troubleshooting_steps'=>'[]']);
    }
    public function down(): void {
        Schema::table('ticket_faqs', fn (Blueprint $table) => $table->dropColumn(['checklist_enabled','troubleshooting_steps']));
    }
};
