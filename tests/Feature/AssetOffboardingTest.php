<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Role;
use Tests\Support\AssetTestPositions;
use App\Models\SystemLog;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Accountability plan, Phase 5: offboarding employees who hold assets. */
class AssetOffboardingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'Admin'])->id, 'position_id' => AssetTestPositions::idFor('Admin')]);
    }

    private function give(User $user, string $tag = 'MKT-00001', string $name = 'Laptop'): Asset
    {
        $asset = Asset::create(['name' => $name, 'asset_tag' => $tag]);
        app(AssetAccountabilityService::class)->assign($asset, 'individual', [$user->id], $user->id, new AccountabilityContext(null, 'test'));

        return $asset;
    }

    private function share(User $leader, User $member, string $tag = 'MKT-00009'): Asset
    {
        $asset = Asset::create(['name' => 'Printer', 'asset_tag' => $tag]);
        app(AssetAccountabilityService::class)->assign($asset, 'shared', [$leader->id, $member->id], $leader->id, new AccountabilityContext(null, 'test'));

        return $asset;
    }

    // ---- Task 5.1: disable needs a confirm ----

    public function test_disabling_a_holder_without_confirm_lists_the_assets_and_keeps_them_active(): void
    {
        $holder = User::factory()->create(['name' => 'Ana Cruz', 'status' => 'Active']);
        $this->give($holder, 'MKT-00001', 'Laptop');
        $this->share($holder, User::factory()->create());

        $this->actingAs($this->admin())->patch(route('admin.users.toggle-status', $holder))
            ->assertSessionHasErrors('assets');

        $message = session('errors')->first('assets');
        $this->assertStringContainsString('Ana Cruz', $message);
        $this->assertStringContainsString('MKT-00001 Laptop (individual)', $message);
        $this->assertStringContainsString('MKT-00009 Printer (shared, team leader)', $message);
        $this->assertSame('Active', $holder->fresh()->status);
    }

    public function test_disabling_with_confirm_works_and_is_logged(): void
    {
        $holder = User::factory()->create(['status' => 'Active']);
        $asset = $this->give($holder);

        $this->actingAs($this->admin())->patch(route('admin.users.toggle-status', $holder), ['confirm_assets' => 1])
            ->assertSessionHasNoErrors();

        $this->assertSame('Disabled', $holder->fresh()->status);
        $this->assertSame($holder->id, $asset->fresh()->user_id, 'Assets stay assigned until IT clears them.');
        $this->assertTrue(SystemLog::where('action', 'Disable Asset Holder')->where('description', 'like', '%MKT-00001%')->exists());
    }

    public function test_non_holders_and_re_enabling_are_unchanged(): void
    {
        $admin = $this->admin();
        $plain = User::factory()->create(['status' => 'Active']);
        $this->actingAs($admin)->patch(route('admin.users.toggle-status', $plain))->assertSessionHasNoErrors();
        $this->assertSame('Disabled', $plain->fresh()->status);

        $holder = User::factory()->create(['status' => 'Active']);
        $this->give($holder);
        $holder->update(['status' => 'Disabled']);
        $this->actingAs($admin)->patch(route('admin.users.toggle-status', $holder))->assertSessionHasNoErrors();
        $this->assertSame('Active', $holder->fresh()->status);
    }

    public function test_bulk_disable_needs_a_confirm_when_any_selected_user_holds_assets(): void
    {
        $admin = $this->admin();
        $holder = User::factory()->create(['status' => 'Active']);
        $plain = User::factory()->create(['status' => 'Active']);
        $this->give($holder);

        $this->actingAs($admin)->patch(route('admin.users.bulk-toggle-status'), ['ids' => [$holder->id, $plain->id]])
            ->assertSessionHasErrors('assets');
        $this->assertSame(['Active', 'Active'], [$holder->fresh()->status, $plain->fresh()->status]);

        $this->actingAs($admin)->patch(route('admin.users.bulk-toggle-status'), ['ids' => [$holder->id, $plain->id], 'confirm_assets' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame(['Disabled', 'Disabled'], [$holder->fresh()->status, $plain->fresh()->status]);
    }

    // ---- Task 5.2: delete is refused ----

    public function test_deleting_a_holder_is_refused(): void
    {
        $holder = User::factory()->create();
        $this->give($holder);

        $this->actingAs($this->admin())->delete(route('admin.users.destroy', $holder))->assertSessionHasErrors('assets');

        $this->assertNotNull($holder->fresh());
    }

    public function test_bulk_delete_with_one_holder_deletes_nothing(): void
    {
        $holder = User::factory()->create();
        $plain = User::factory()->create();
        $this->give($holder);

        $this->actingAs($this->admin())->delete(route('admin.users.bulk-destroy'), ['ids' => [$holder->id, $plain->id]])
            ->assertSessionHasErrors('assets');

        $this->assertNotNull($holder->fresh());
        $this->assertNotNull($plain->fresh());
    }

    public function test_deleting_after_the_assets_are_released_works(): void
    {
        $holder = User::factory()->create();
        $asset = $this->give($holder);
        app(AssetAccountabilityService::class)->release($asset, 'unassigned', new AccountabilityContext(null, 'test'));

        $this->actingAs($this->admin())->delete(route('admin.users.destroy', $holder))->assertSessionHasNoErrors();

        $this->assertNull($holder->fresh());
    }

    // ---- Tasks 5.3 + 5.5: clearance view ----

    public function test_clearance_flags_disabled_holders_and_missing_leaders(): void
    {
        [$leader, $member, $other] = User::factory()->count(3)->create(['status' => 'Active']);
        $this->give($member, 'MKT-00001');
        $this->share($leader, $other, 'MKT-00002');
        $this->give($other, 'MKT-00003');
        $leader->update(['status' => 'Disabled']);
        $member->update(['status' => 'Disabled']);

        $this->actingAs($this->admin())->get(route('admin.assets.index'))
            ->assertOk()
            ->assertInertia(function ($page) use ($member, $leader) {
                $assets = collect($page->toArray()['props']['found']['rows'])->keyBy('asset_tag');
                $this->assertSame([$member->name], $assets['MKT-00001']['disabled_holders']);
                $this->assertFalse($assets['MKT-00001']['needs_new_leader']);
                $this->assertSame([$leader->name], $assets['MKT-00002']['disabled_holders']);
                $this->assertTrue($assets['MKT-00002']['needs_new_leader']);
                $this->assertSame([], $assets['MKT-00003']['disabled_holders']);
                $this->assertFalse($assets['MKT-00003']['needs_new_leader']);
            });
    }

    // ---- Task 5.4: pickers and the service ----

    public function test_disabled_users_are_missing_from_the_pickers(): void
    {
        $active = User::factory()->create(['status' => 'Active']);
        $disabled = User::factory()->create(['status' => 'Disabled']);

        $this->actingAs($this->admin())->get(route('admin.assets.index'))
            ->assertInertia(function ($page) use ($active, $disabled) {
                $ids = collect($page->toArray()['props']['users'])->pluck('id');
                $this->assertTrue($ids->contains($active->id));
                $this->assertFalse($ids->contains($disabled->id));
            });
    }

    public function test_disabled_users_cannot_be_given_assets_but_keep_what_they_hold(): void
    {
        [$leader, $member, $newcomer] = User::factory()->count(3)->create(['status' => 'Active']);
        $asset = $this->share($leader, $member);
        $member->update(['status' => 'Disabled']);
        $service = app(AssetAccountabilityService::class);

        // Changing the leader keeps the disabled member: allowed.
        $service->assign($asset, 'shared', [$leader->id, $member->id, $newcomer->id], $newcomer->id, new AccountabilityContext(null, 'test'));
        $this->assertSame($newcomer->id, $asset->fresh()->user_id);

        // Giving a disabled employee a new asset: refused.
        $other = Asset::create(['name' => 'Mouse', 'asset_tag' => 'MKT-00010']);
        try {
            $service->assign($other, 'individual', [$member->id], $member->id, new AccountabilityContext(null, 'test'));
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($member->name, $exception->errors()['user_ids'][0]);
        }
        $this->assertNull($other->fresh()->user_id);
    }

    public function test_editor_can_hand_a_disabled_holders_asset_to_someone_else(): void
    {
        $holder = User::factory()->create(['status' => 'Active']);
        $successor = User::factory()->create(['status' => 'Active']);
        $asset = $this->give($holder);
        $holder->update(['status' => 'Disabled']);

        $this->actingAs($this->admin())->post(route('admin.assets.accountability', $asset), [
            'type' => 'individual', 'user_ids' => [$successor->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame($successor->id, $asset->fresh()->user_id);
    }
}
