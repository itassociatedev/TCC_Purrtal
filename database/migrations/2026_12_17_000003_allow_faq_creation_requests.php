<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::table('ticket_faq_edit_requests',function(Blueprint $table){$table->unsignedBigInteger('ticket_faq_id')->nullable()->change();$table->string('request_type')->default('edit');});
 }
 public function down(): void {
  if (\Illuminate\Support\Facades\DB::table('ticket_faq_edit_requests')->whereNull('ticket_faq_id')->exists()) throw new \RuntimeException('Creation requests must be retained before rollback.');
  Schema::table('ticket_faq_edit_requests',function(Blueprint $table){$table->dropColumn('request_type');$table->unsignedBigInteger('ticket_faq_id')->nullable(false)->change();});
 }
};
