<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Every page checks "does this department or user have assets" (shared Inertia props),
// and the asset lists filter by branch; neither column had an index.
return new class extends Migration
{
    public function up(): void
    {
        foreach (['department' => 'assets_department_index', 'branch' => 'assets_branch_index'] as $column => $name) {
            if (!Schema::hasColumn('assets', $column) || Schema::hasIndex('assets', $name)) {
                continue;
            }
            Schema::table('assets', function (Blueprint $table) use ($column, $name) {
                $table->index($column, $name);
            });
        }
    }

    public function down(): void
    {
        foreach (['assets_department_index', 'assets_branch_index'] as $name) {
            if (Schema::hasIndex('assets', $name)) {
                Schema::table('assets', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }
};
