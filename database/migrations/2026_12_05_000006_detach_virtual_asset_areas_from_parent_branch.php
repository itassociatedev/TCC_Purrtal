<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const VIRTUAL_LOCATIONS = ['FPV Facility', 'Back Office'];

    public function up(): void
    {
        DB::table('asset_dropdown_options')
            ->where('type', 'area')
            ->whereIn('branch_name', self::VIRTUAL_LOCATIONS)
            ->whereNotNull('branch_id')
            ->update(['branch_id' => null]);
    }

    public function down(): void
    {
        $makatiBranchId = DB::table('branches')
            ->whereRaw('LOWER(name) = ?', ['makati'])
            ->value('id');

        if ($makatiBranchId) {
            DB::table('asset_dropdown_options')
                ->where('type', 'area')
                ->whereIn('branch_name', self::VIRTUAL_LOCATIONS)
                ->whereNull('branch_id')
                ->update(['branch_id' => $makatiBranchId]);
        }
    }
};
