<?php

use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use App\Support\LiveChanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function liveSupervisor(): User
{
    $department = Department::firstOrCreate(['name' => 'Information Technology']);
    $position = Position::firstOrCreate(['name' => 'IT Team Leader', 'department_id' => $department->id]);

    return User::factory()->create(['department_id' => $department->id, 'position_id' => $position->id, 'status' => 'Active']);
}

function liveAsset(string $tag, array $more = []): Asset
{
    return Asset::create(['name' => 'Laptop', 'asset_tag' => $tag, 'branch' => 'Makati', 'condition' => 'Good', ...$more]);
}

/** Old enough to count as unchanged, and announced. */
function settled(): string
{
    foreach (['assets', 'asset_assignments'] as $table) DB::table($table)->update(['updated_at' => now()->subDay()]);
    LiveChanges::announce();
    test()->travel(1)->minutes();

    return LiveChanges::marks()['assets'];
}

beforeEach(fn () => $this->actingAs(liveSupervisor()));

it('sends only the assets that others changed, added or took away', function () {
    [$kept, $edited, $archived] = [liveAsset('MKT-1'), liveAsset('MKT-2'), liveAsset('MKT-3')];
    $mark = settled();

    $edited->update(['name' => 'Printer']);
    $added = liveAsset('MKT-4');
    $archived->delete();
    DB::table('archived_assets')->insert(['source_asset_id' => $archived->id, 'name' => 'Laptop', 'asset_tag' => 'MKT-3', 'archived_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    LiveChanges::announce();

    $answer = $this->getJson(route('admin.assets.live', ['page' => 'missing-details', 'since' => $mark]))->assertOk()->json();
    expect($answer['full'])->toBeFalse()
        ->and(collect($answer['rows'])->pluck('name', 'id')->all())->toEqual([$edited->id => 'Printer', $added->id => 'Laptop'])
        ->and($answer['gone'])->toBe([$archived->id])
        ->and($answer['total'])->toBe(3)
        ->and($answer['mark'])->toBe(LiveChanges::marks()['assets'])->not->toBe($mark);

    // The same mark again: nothing to send.
    $this->getJson(route('admin.assets.live', ['page' => 'missing-details', 'since' => $answer['mark']]))->assertJson(['rows' => [], 'gone' => [], 'total' => 3]);
});

it('sends the same row as the page itself', function () {
    $asset = liveAsset('MKT-1');
    $mark = settled();
    $asset->touch();
    LiveChanges::announce();

    foreach (App\Support\AssetPageRows::PAGES as $page) {
        $part = $this->postJson(route('admin.assets.rows', $page), ['part' => 0])->assertOk()->json();
        $row = ['id' => $asset->id] + $part['same'] + array_map(fn ($values) => $values[0], $part['fields']);
        expect($this->getJson(route('admin.assets.live', ['page' => $page, 'since' => $mark]))->json('rows'))->toEqual([$row]);
    }
});

it('asks for the whole list when it no longer knows what was missed', function () {
    liveAsset('MKT-1');
    $mark = settled();
    $list = fn ($since) => $this->getJson(route('admin.assets.live', ['page' => 'missing-details', 'since' => $since]))->assertOk()->json('full');
    expect($list('0'))->toBeTrue()->and($list('other.1'))->toBeTrue()->and($list(''))->toBeTrue();

    Cache::flush(); // a new version of the site clears it
    liveAsset('MKT-2');
    LiveChanges::announce();
    expect($list($mark))->toBeTrue();
});

it('knows what changed first after the cache was cleared', function () {
    Cache::flush();
    $mark = LiveChanges::marks()['assets'];
    $asset = liveAsset('MKT-1');
    LiveChanges::announce();

    expect($this->getJson(route('admin.assets.live', ['page' => 'missing-details', 'since' => $mark]))->json('rows.*.id'))->toBe([$asset->id]);
});

it('announces a saved asset, also from a query, but not one that was only read', function () {
    $asset = liveAsset('MKT-1');
    $mark = settled();
    Asset::all();
    LiveChanges::announce();
    expect(LiveChanges::marks()['assets'])->toBe($mark);

    DB::table('assets')->where('id', $asset->id)->update(['remarks' => 'x']);
    LiveChanges::announce();
    expect(LiveChanges::marks()['assets'])->not->toBe($mark);
});

it('brings the marks with the notification check, also when there are no new notifications', function () {
    $first = $this->getJson(route('notifications.ticketing-feed'))->assertOk();
    $before = $first->headers->get('X-Live');
    liveAsset('MKT-1');
    LiveChanges::announce();

    $second = $this->getJson(route('notifications.ticketing-feed'), ['If-None-Match' => $first->headers->get('ETag')])->assertStatus(304);
    expect($second->headers->get('X-Live'))->toContain('assets=')->not->toBe($before);
});

it('keeps the pages it serves closed to people who may not see them', function () {
    $this->actingAs(User::factory()->create(['status' => 'Active']))->getJson(route('admin.assets.live', ['page' => 'missing-details', 'since' => '0']))->assertRedirect();
    $this->getJson(route('admin.assets.approvals.count'))->assertOk()->assertExactJson(['count' => 0, 'forms' => 0]);
});

it('counts what waits for approval for the menu', function () {
    AssetChangeRequest::create(['requested_by' => User::factory()->create()->id, 'action' => 'admin.assets.update', 'summary' => 'Edit', 'payload' => [], 'status' => 'pending']);
    $this->getJson(route('admin.assets.approvals.count'))->assertExactJson(['count' => 1, 'forms' => 0]);
});
