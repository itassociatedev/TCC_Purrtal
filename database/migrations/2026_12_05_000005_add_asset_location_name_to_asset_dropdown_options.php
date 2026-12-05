<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asset_dropdown_options', function (Blueprint $table) {
            $table->string('branch_name')->nullable()->after('branch_id');
        });
    }

    public function down(): void
    {
        Schema::table('asset_dropdown_options', function (Blueprint $table) {
            $table->dropColumn('branch_name');
        });
    }
};
