<?php

use App\Models\Asset;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function searcher(string $position = 'IT Team Leader', string $department = 'Information Technology'): User
{
    $department = Department::firstOrCreate(['name' => $department]);
    $position = Position::firstOrCreate(['name' => $position, 'department_id' => $department->id]);

    return User::factory()->create(['department_id' => $department->id, 'position_id' => $position->id, 'status' => 'Active']);
}

function searchable(string $tag, array $more = []): Asset
{
    return Asset::create(['name' => 'Laptop', 'asset_tag' => $tag, 'branch' => 'Makati', 'condition' => 'Good', ...$more]);
}

/** The tags found, in order. */
function tagsFor(array $filters, array $more = []): array
{
    return array_column(test()->postJson(route('admin.assets.search'), ['filters' => $filters, 'limit' => 50, ...$more])->assertOk()->json('rows'), 'asset_tag');
}

beforeEach(fn () => $this->actingAs(searcher()));

it('sends one page, newest first, with the number of all matches', function () {
    foreach (range(1, 25) as $number) searchable(sprintf('MKT-%05d', $number));

    $page = $this->postJson(route('admin.assets.search'), ['offset' => 10, 'limit' => 10])->assertOk()->json();
    expect($page['total'])->toBe(25)->and(array_column($page['rows'], 'asset_tag'))->toBe(array_map(fn ($number) => sprintf('MKT-%05d', $number), range(15, 6)))
        ->and($page)->not->toHaveKeys(['ids', 'totals', 'choices']);
    $this->postJson(route('admin.assets.search'), ['limit' => 5000])->assertUnprocessable();

    $this->get(route('admin.assets.index'))->assertInertia(fn ($page) => $page->where('found.total', 25)->has('found.rows', 20)->where('found.totals.records', 25)->missing('assets'));
});

it('finds assets by name, tag, serial, sticker code, model and everyone accountable', function () {
    [$ana, $ben] = [User::factory()->create(['name' => 'Ana Cruz']), User::factory()->create(['name' => 'Ben Lim'])];
    searchable('MKT-1', ['serial_no' => 'SN-77', 'model_no' => 'T480']);
    searchable('MKT-2', ['sticker_code' => 'ST9', 'assigned_personnel' => 'Typed Cruz']);
    $shared = searchable('MKT-3', ['user_id' => $ana->id, 'assigned_personnel' => 'Ana Cruz', 'accountability_type' => 'shared']);
    $shared->accountableUsers()->sync([$ana->id, $ben->id]);
    searchable('MKT-4', ['name' => '100% Wool_rug']);

    expect(tagsFor(['search' => ' sn-77 ']))->toBe(['MKT-1'])
        ->and(tagsFor(['search' => 't480']))->toBe(['MKT-1'])
        ->and(tagsFor(['search' => 'st9']))->toBe(['MKT-2'])
        ->and(tagsFor(['search' => 'cruz']))->toBe(['MKT-3', 'MKT-2'])
        ->and(tagsFor(['search' => 'ben']))->toBe(['MKT-3'])
        ->and(tagsFor(['search' => '100%']))->toBe(['MKT-4'])
        ->and(tagsFor(['search' => 'l_r']))->toBe(['MKT-4']) // no wildcards
        ->and(tagsFor(['search' => "x' or '1'='1"]))->toBe([])
        ->and(tagsFor(['filterPersonnel' => 'Ben Lim']))->toBe(['MKT-3'])
        ->and(tagsFor(['filterPersonnel' => '__unassigned__']))->toBe(['MKT-4', 'MKT-1']);
});

it('filters by place, condition, photo, warranty and date', function () {
    searchable('MKT-1', ['image_path' => 'photo.jpg', 'warranty_expiration' => today(), 'purchase_date' => '2025-03-10', 'condition' => 'Broken']);
    searchable('MKT-2', ['branch' => null, 'image_path' => ' ', 'warranty_expiration' => today()->addDay(), 'purchase_date' => '2025-04-10']);

    expect(tagsFor(['filterPhoto' => 'with']))->toBe(['MKT-1'])
        ->and(tagsFor(['filterPhoto' => 'without']))->toBe(['MKT-2'])
        ->and(tagsFor(['filterWarranty' => 'Expired']))->toBe(['MKT-1'])
        ->and(tagsFor(['filterWarranty' => 'Valid']))->toBe(['MKT-2'])
        ->and(tagsFor(['filterBranch' => 'Unassigned']))->toBe(['MKT-2'])
        ->and(tagsFor(['filterBranch' => 'makati', 'filterCondition' => 'broken']))->toBe(['MKT-1'])
        ->and(tagsFor(['dateRangeType' => 'Custom Range', 'customStartDate' => '2025-03-10', 'customEndDate' => '2025-03-31']))->toBe(['MKT-1'])
        ->and(tagsFor(['dateRangeType' => 'Today']))->toBe([]);
    Asset::where('asset_tag', 'MKT-2')->update(['purchase_date' => null]);
    expect(tagsFor(['dateRangeType' => 'Today']))->toBe(['MKT-2']); // the day it was added
});

it('sorts numbers inside words as people do, with blanks last both ways', function () {
    foreach (['Chair 10', 'chair 2', 'Aircon'] as $index => $name) searchable("MKT-{$index}", ['name' => $name, 'model_no' => $index ? "M{$index}" : null]);

    expect(tagsFor([], ['sort' => ['col' => 'name', 'direction' => 'asc']]))->toBe(['MKT-2', 'MKT-1', 'MKT-0'])
        ->and(tagsFor([], ['sort' => ['col' => 'model_no', 'direction' => 'desc']]))->toBe(['MKT-2', 'MKT-1', 'MKT-0'])
        ->and(tagsFor([], ['sort' => ['col' => 'model_no', 'direction' => 'asc']]))->toBe(['MKT-1', 'MKT-2', 'MKT-0'])
        ->and(tagsFor([], ['sort' => ['col' => 'password', 'direction' => 'asc']]))->toBe(['MKT-2', 'MKT-1', 'MKT-0']); // unknown: the usual order
});

it('adds up every match, not only the page', function () {
    $ana = User::factory()->create();
    searchable('MKT-1', ['unit_value' => 6000, 'qty' => 2, 'total_value' => 12000, 'purchase_date' => today()->subDays(905), 'user_id' => $ana->id]);
    searchable('MKT-2', ['unit_value' => 100, 'total_value' => 100, 'condition' => 'Broken', 'branch' => 'Alabang', 'assigned_personnel' => 'Typed Name']);

    $totals = $this->postJson(route('admin.assets.search'), ['totals' => true])->assertOk()->assertJsonMissingPath('rows')->json('totals');
    expect($totals)->toMatchArray(['records' => 2, 'units' => 3, 'value' => 12100, 'current' => 6100, 'people' => 2, 'needs_action' => 1, 'assigned' => 2])
        ->and($totals['branches']['Alabang']['value'])->toBe(100)
        ->and($totals['conditions']['Good']['units'])->toBe(2);
});

it('keeps another branch out of every answer', function () {
    $mine = searchable('MKT-1');
    $hidden = searchable('ALB-1', ['branch' => 'Alabang', 'category' => 'Secret', 'assigned_personnel' => 'Hidden Person']);
    $main = searchable('MKT-2');
    DB::table('asset_set_items')->insert(['asset_id' => $hidden->id, 'main_asset_id' => $main->id]);

    $manager = searcher('Clinic Operations Manager - Makati', 'Operations');
    $manager->update(['branch_id' => Branch::firstOrCreate(['name' => 'Makati'], ['code' => 'MKT'])->id]);
    $this->actingAs($manager->fresh());
    $answer = $this->postJson(route('admin.assets.search'), ['only' => "{$mine->id},{$main->id},{$hidden->id}", 'limit' => 50, 'ids' => true, 'totals' => true, 'choices' => true])->assertOk();
    $answer->assertJsonPath('total', 2)->assertJsonPath('totals.records', 2)->assertJsonPath('rows.0.set_size', 0)->assertDontSee('Secret')->assertDontSee('Hidden Person')->assertDontSee('ALB-1');
    expect(tagsFor(['search' => 'ALB']))->toBe([]);
    $this->getJson(route('admin.assets.pick', ['search' => 'laptop', 'as' => 'main']))->assertOk()->assertJsonPath('total', 2)->assertDontSee('ALB-1');

    $this->actingAs(searcher('Cashier Assistant', 'Cashier'));
    $this->postJson(route('admin.assets.search'), ['limit' => 10])->assertForbidden();
    $this->getJson(route('admin.assets.pick', ['search' => 'laptop', 'as' => 'main']))->assertRedirect();
});

it('offers only assets that can go in the set', function () {
    [$main, $part, $free, $away] = [searchable('MKT-1'), searchable('MKT-2'), searchable('MKT-3', ['name' => 'Free Laptop']), searchable('ALB-4', ['branch' => 'Alabang'])];
    DB::table('asset_set_items')->insert(['asset_id' => $part->id, 'main_asset_id' => $main->id]);
    $tags = fn (array $asked) => array_column($this->getJson(route('admin.assets.pick', $asked))->assertOk()->json('rows'), 'asset_tag');

    expect($tags(['search' => 'laptop', 'as' => 'main']))->toBe(['ALB-4', 'MKT-3', 'MKT-1'])
        ->and($tags(['search' => 'laptop', 'as' => 'main', 'branch' => 'Makati', 'except' => $free->id]))->toBe(['MKT-1'])
        ->and($tags(['search' => 'laptop', 'as' => 'part', 'branch' => 'Makati']))->toBe(['MKT-3'])
        ->and($tags(['search' => 'mkt free', 'as' => 'part']))->toBe(['MKT-3']);
    $sizes = array_column($this->postJson(route('admin.assets.search'), ['limit' => 10])->json('rows'), 'set_size', 'asset_tag');
    expect($sizes)->toBe(['ALB-4' => 0, 'MKT-3' => 0, 'MKT-2' => 2, 'MKT-1' => 2]);
    expect(tagsFor(['filterSet' => 'in']))->toBe(['MKT-2', 'MKT-1'])->and(tagsFor(['filterSet' => 'out']))->toBe(['ALB-4', 'MKT-3']);
});
