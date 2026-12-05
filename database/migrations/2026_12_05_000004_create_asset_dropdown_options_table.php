<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_dropdown_options', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32);
            $table->string('value');
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->index(['type', 'branch_id']);
        });

        $defaults = [
            'category' => ['Office Equipment', 'Furniture', 'Electronics', 'Vehicles', 'Tools', 'Kitchenware', 'Clothing', 'Software Licenses', 'Other'],
            'status' => ['New', 'Assigned', 'In Storage', 'Maintenance', 'Disposed'],
            'condition' => ['Excellent', 'Good', 'Fair', 'Poor', 'Broken', 'For Repair', 'Defective', 'For checking', 'Missing'],
        ];

        foreach (['category' => 'category', 'status' => 'asset_status', 'condition' => 'condition'] as $type => $column) {
            $values = collect($defaults[$type]);

            foreach (['assets', 'archived_assets'] as $table) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                    continue;
                }

                $values = $values->merge(DB::table($table)->whereNotNull($column)->distinct()->pluck($column));
            }

            foreach ($values->map(fn ($value) => trim((string) $value))->filter()->unique() as $value) {
                $this->createOptionIfMissing($type, $value);
            }
        }

        $branchIds = DB::table('branches')->get(['id', 'name'])
            ->mapWithKeys(fn ($branch) => [mb_strtolower(trim($branch->name)) => $branch->id]);
        $areaRows = collect();

        foreach (['assets', 'archived_assets'] as $table) {
            if (Schema::hasTable($table)) {
                $areaRows = $areaRows->merge(
                    DB::table($table)->whereNotNull('area')->whereNotNull('branch')->get(['area', 'branch'])
                );
            }
        }

        foreach ($areaRows as $row) {
            $branchName = trim((string) $row->branch);
            if (str_starts_with($branchName, '{')) {
                $branchName = (string) (json_decode($branchName, true)['name'] ?? '');
            }
            $branchId = $branchIds[mb_strtolower($branchName)] ?? null;
            $area = trim((string) $row->area);

            if ($branchId && $area !== '') {
                $this->createOptionIfMissing('area', $area, $branchId);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_dropdown_options');
    }

    private function createOptionIfMissing(string $type, string $value, ?int $branchId = null): void
    {
        $query = DB::table('asset_dropdown_options')
            ->where('type', $type)
            ->whereRaw('LOWER(value) = ?', [mb_strtolower($value)]);
        $branchId === null ? $query->whereNull('branch_id') : $query->where('branch_id', $branchId);

        if (! $query->exists()) {
            DB::table('asset_dropdown_options')->insert([
                'type' => $type,
                'value' => $value,
                'branch_id' => $branchId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
};
