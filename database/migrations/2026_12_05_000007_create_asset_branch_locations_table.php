<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_branch_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('name')->unique();
            $table->string('code', 6)->unique();
            $table->timestamps();
        });

        $makatiId = DB::table('branches')
            ->whereRaw('LOWER(name) = ?', ['makati'])
            ->value('id');

        if (! $makatiId) {
            return;
        }

        foreach ([
            ['name' => 'FPV Facility', 'code' => 'MPF'],
            ['name' => 'Back Office', 'code' => 'MBO'],
        ] as $location) {
            DB::table('asset_branch_locations')->insert([
                'branch_id' => $makatiId,
                'name' => $location['name'],
                'code' => $location['code'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_branch_locations');
    }
};
