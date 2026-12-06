<?php

use App\Models\AssetBranchLocation;
use App\Models\AssetDropdownOption;
use App\Models\Branch;
use App\Services\AssetBranchLocationService;
use App\Services\AssetDropdownOptionService;
use App\Services\AssetTagGenerator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Schema::dropIfExists('asset_dropdown_options');
    Schema::dropIfExists('asset_branch_locations');
    Schema::dropIfExists('branches');

    Schema::create('branches', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('code')->nullable();
        $table->timestamps();
    });

    Branch::create(['name' => 'Makati', 'code' => 'MKT']);
    Branch::create(['name' => 'Alabang', 'code' => 'ALB']);

    $migration = require base_path('database/migrations/2026_12_05_000007_create_asset_branch_locations_table.php');
    $migration->up();

    Schema::create('asset_dropdown_options', function (Blueprint $table) {
        $table->id();
        $table->string('type', 32);
        $table->string('value');
        $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
        $table->string('branch_name')->nullable();
        $table->timestamps();
    });
});

test('asset sub-locations can be added under any existing branch without changing shared branches', function () {
    $makati = Branch::where('name', 'Makati')->firstOrFail();
    $alabang = Branch::where('name', 'Alabang')->firstOrFail();
    $location = AssetBranchLocation::create([
        'branch_id' => $alabang->id,
        'name' => 'Alabang Annex',
        'code' => 'AAN',
    ]);

    $allLocations = collect(app(AssetBranchLocationService::class)->all());
    $added = $allLocations->firstWhere('name', 'Alabang Annex');

    expect($added)->toMatchArray([
        'id' => $location->id,
        'name' => 'Alabang Annex',
        'code' => 'AAN',
        'parent' => 'Alabang',
    ])
        ->and(app(AssetBranchLocationService::class)->findByName('Alabang Annex')['branch_name'])->toBe('Alabang Annex')
        ->and(AssetTagGenerator::codeForBranch('Alabang Annex'))->toBe('AAN')
        ->and(Branch::count())->toBe(2)
        ->and($makati->name)->toBe('Makati');
});

test('sub-location tag prefixes and branch-specific area choices follow saved locations', function () {
    $makati = Branch::where('name', 'Makati')->firstOrFail();
    AssetBranchLocation::create([
        'branch_id' => $makati->id,
        'name' => 'Makati Training Room',
        'code' => 'MTR',
    ]);

    AssetDropdownOption::create([
        'type' => 'area',
        'value' => 'Training Area',
        'branch_name' => 'Makati Training Room',
    ]);
    AssetDropdownOption::create([
        'type' => 'area',
        'value' => 'Main Lobby',
        'branch_id' => $makati->id,
    ]);

    $options = app(AssetDropdownOptionService::class)->forForms();
    $tagNames = AssetBranchLocationService::tagCodeNames();

    expect(AssetTagGenerator::codeForBranch('MTR'))->toBe('MTR')
        ->and($tagNames['mtr'])->toBe('Makati Training Room')
        ->and($options['areasByBranch']['Makati Training Room']->all())->toBe(['Training Area'])
        ->and($options['areasByBranch']['Makati']->all())->toBe(['Main Lobby']);
});

test('removed built-in locations are no longer available as asset locations', function () {
    AssetBranchLocation::where('name', 'FPV Facility')->delete();

    expect(app(AssetBranchLocationService::class)->findByName('FPV Facility'))->toBeNull()
        ->and(AssetTagGenerator::codeForBranch('FPV Facility'))->toBeNull()
        ->and(AssetBranchLocationService::tagCodeNames())->not->toHaveKey('mpf');
});
