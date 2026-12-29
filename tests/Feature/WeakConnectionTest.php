<?php

use App\Models\Asset;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use App\Notifications\TicketNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function itSupervisor(): User
{
    $department = Department::firstOrCreate(['name' => 'Information Technology']);
    $position = Position::firstOrCreate(['name' => 'IT Team Leader', 'department_id' => $department->id]);

    return User::factory()->create(['department_id' => $department->id, 'position_id' => $position->id, 'status' => 'Active']);
}

function newAsset(array $changes = []): array
{
    return [...['name' => 'Laptop', 'asset_tag' => 'MKT-90001', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 1], ...$changes];
}

it('saves once when the answer got lost and the page sends the same save again', function () {
    $this->actingAs(itSupervisor())->from('/admin/assets');
    $key = ['X-Save-Key' => (string) Str::uuid()];

    $first = $this->post('/admin/assets', newAsset(), $key)->assertRedirect('/admin/assets')->assertSessionHas('success');
    $said = session('success');
    $this->post('/admin/assets', newAsset(), $key)->assertRedirect('/admin/assets')->assertSessionHasNoErrors()->assertSessionHas('success', $said);

    expect(Asset::where('name', 'Laptop')->count())->toBe(1);
});

it('runs a refused save again after it is corrected or sent again', function () {
    $this->actingAs(itSupervisor())->from('/admin/assets');
    $key = ['X-Save-Key' => (string) Str::uuid()];

    $this->post('/admin/assets', newAsset(['name' => '']), $key)->assertSessionHasErrors('name');
    $this->post('/admin/assets', newAsset(), $key)->assertSessionHasNoErrors();

    expect(Asset::count())->toBe(1);
});

it('keeps two different saves apart, and one person\'s key from another', function () {
    $key = ['X-Save-Key' => (string) Str::uuid()];
    $this->actingAs(itSupervisor())->post('/admin/assets', newAsset(), $key);
    $this->post('/admin/assets', newAsset(['asset_tag' => 'MKT-90002']), ['X-Save-Key' => (string) Str::uuid()]);
    $this->actingAs(itSupervisor())->post('/admin/assets', newAsset(['asset_tag' => 'MKT-90003']), $key);

    expect(Asset::count())->toBe(3);
});

it('says so when the first try is still being saved', function () {
    $key = (string) Str::uuid();
    $again = null;
    Route::middleware('web')->post('/slow-save', function () use (&$again, $key) {
        $again ??= $this->postJson('/slow-save', [], ['X-Save-Key' => $key]);

        return response()->json(['saved' => true]);
    });

    $this->actingAs(itSupervisor())->postJson('/slow-save', [], ['X-Save-Key' => $key])->assertOk();
    $again->assertStatus(409)->assertHeader('X-Still-Saving', '1');
    $this->postJson('/slow-save', [], ['X-Save-Key' => $key])->assertOk()->assertJson(['saved' => true]);
});

it('sends asset rows again only when they changed', function () {
    $asset = Asset::create(newAsset(['unit_value' => 1, 'total_value' => 1]));
    $this->actingAs(itSupervisor());

    $version = $this->postJson('/admin/assets/rows/list', ['ids' => [$asset->id]])->assertOk()->assertJsonPath('0.name', 'Laptop')->headers->get('X-Rows-Version');
    $this->postJson('/admin/assets/rows/list', ['ids' => [$asset->id], 'have' => $version])->assertNoContent();

    $asset->update(['name' => 'Laptop 2']);
    $this->postJson('/admin/assets/rows/list', ['ids' => [$asset->id], 'have' => $version])->assertOk()->assertJsonPath('0.name', 'Laptop 2');
});

it('answers the notification check with nothing when nothing is new', function () {
    $user = itSupervisor();
    $notify = fn () => DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => TicketNotification::class, 'notifiable_type' => User::class,
        'notifiable_id' => $user->id, 'data' => json_encode(['message' => 'Hi']), 'created_at' => now(), 'updated_at' => now()]);
    $notify();
    $tag = $this->actingAs($user)->getJson('/notifications/ticketing-feed')->assertOk()->headers->get('ETag');

    $this->getJson('/notifications/ticketing-feed', ['If-None-Match' => $tag])->assertStatus(304);
    $notify();
    $this->getJson('/notifications/ticketing-feed', ['If-None-Match' => $tag])->assertOk()->assertJsonPath('unread', 2);
});
