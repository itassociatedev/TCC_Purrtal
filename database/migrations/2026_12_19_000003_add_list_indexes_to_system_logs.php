<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The log page sorts by date and lists the module names; the table only grows.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_logs', function (Blueprint $table) {
            $table->index(['created_at', 'id'], 'system_logs_created_index');
            $table->index('module', 'system_logs_module_index');
        });
    }

    public function down(): void
    {
        Schema::table('system_logs', function (Blueprint $table) {
            $table->dropIndex('system_logs_created_index');
            $table->dropIndex('system_logs_module_index');
        });
    }
};
