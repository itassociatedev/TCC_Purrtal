<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('ticket_faqs', function (Blueprint $table) {
            $table->id(); $table->string('category'); $table->string('question');
            $table->text('answer'); $table->string('affected_asset')->nullable();
            $table->text('ticket_description')->nullable(); $table->boolean('published')->default(false);
            $table->timestamps(); $table->index(['published','category']);
        });
    }
    public function down(): void { Schema::dropIfExists('ticket_faqs'); }
};
