<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Role;
use Tests\Support\AssetTestPositions;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Accountability plan, Phase 0: pins today's behaviour that must not change while the
 * accountability writes move into AssetAccountabilityService. Bugs A-E are tested separately
 * in AssetAccountabilityTest.
 */
class AssetAccountabilityBaselineTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role_id' => Role::create(['name' => 'Admin'])->id, 'position_id' => AssetTestPositions::idFor('Admin')]);
    }

    private function holders(Asset $asset): array
    {
        return $asset->fresh()->accountableUsers
            ->mapWithKeys(fn ($u) => [$u->id => [(bool) $u->pivot->is_team_leader, $u->pivot->accountability_type]])
            ->all();
    }

    private function holderTypes(Asset $asset): array
    {
        return $asset->fresh()->accountableUsers->mapWithKeys(fn ($u) => [$u->id => $u->pivot->accountability_type])->all();
    }

    public function test_store_personal_sets_the_holder_and_pivot(): void
    {
        $admin = $this->admin();
        $employee = User::factory()->create(['name' => 'Ana Cruz']);

        $this->actingAs($admin)->post(route('admin.assets.store'), [
            'name' => 'Laptop', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New',
            'accountability_type' => 'individual', 'user_id' => $employee->id,
        ])->assertSessionHasNoErrors();

        $asset = Asset::where('name', 'Laptop')->firstOrFail();
        $this->assertSame($employee->id, $asset->user_id);
        $this->assertSame('Ana Cruz', $asset->assigned_personnel);
        $this->assertSame('Assigned', $asset->asset_status);
        $this->assertSame([$employee->id => [false, 'individual']], $this->holders($asset));
    }

    public function test_store_without_an_employee_keeps_the_form_status(): void
    {
        $this->actingAs($this->admin())->post(route('admin.assets.store'), [
            'name' => 'Spare Mouse', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New',
        ])->assertSessionHasNoErrors();

        $asset = Asset::where('name', 'Spare Mouse')->firstOrFail();
        $this->assertNull($asset->user_id);
        $this->assertSame('New', $asset->asset_status);
        $this->assertSame([], $this->holders($asset));
    }

    public function test_store_shared_puts_leader_and_members_in_the_pivot(): void
    {
        $admin = $this->admin();
        $member = User::factory()->create(AssetTestPositions::team('Cashier', 'Makati', 'Cashier Assistant'));
        $leader = User::factory()->create(['name' => 'Leader Person', ...AssetTestPositions::team('Cashier', 'Makati', 'Cashier Team Leader')]);

        $this->actingAs($admin)->post(route('admin.assets.store'), [
            'name' => 'Printer', 'branch' => 'Makati', 'department' => 'Cashier', 'condition' => 'Good', 'asset_status' => 'New',
            'accountability_type' => 'shared', 'user_ids' => [$member->id], 'team_leader_id' => $leader->id,
        ])->assertSessionHasNoErrors();

        $asset = Asset::where('name', 'Printer')->firstOrFail();
        $this->assertSame('shared', $asset->accountability_type);
        $this->assertSame($leader->id, $asset->user_id);
        $this->assertSame('Leader Person', $asset->assigned_personnel);
        $this->assertEquals([$member->id => [false, 'shared'], $leader->id => [true, 'shared']], $this->holders($asset));
    }

    public function test_accountability_editor_sets_personal_and_shared(): void
    {
        $admin = $this->admin();
        $a = User::factory()->create(AssetTestPositions::team('Cashier', 'Makati', 'Cashier Assistant'));
        $b = User::factory()->create(AssetTestPositions::team('Cashier', 'Makati', 'Cashier Team Leader'));
        $asset = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati']);

        $this->actingAs($admin)->post(route('admin.assets.accountability', $asset), [
            'type' => 'individual', 'user_ids' => [$a->id], 'team_leader_id' => $a->id, 'department' => 'Cashier',
        ])->assertSessionHasNoErrors();
        // Personal holders: only who and the type are pinned. The editor used to set is_team_leader
        // on a personal holder while create did not; the service now always stores false for personal.
        $this->assertSame([$a->id => 'individual'], $this->holderTypes($asset));
        $this->assertSame('Cashier', $asset->fresh()->department);
        $this->assertSame('Assigned', $asset->fresh()->asset_status);

        $this->actingAs($admin)->post(route('admin.assets.accountability', $asset), [
            'type' => 'shared', 'user_ids' => [$a->id, $b->id], 'team_leader_id' => $b->id,
        ])->assertSessionHasNoErrors();
        $this->assertEquals([$a->id => [false, 'shared'], $b->id => [true, 'shared']], $this->holders($asset));
        $this->assertSame($b->id, $asset->fresh()->user_id);
        $this->assertSame('Cashier', $asset->fresh()->department);
    }

    public function test_accountability_editor_rejects_shared_without_a_department(): void
    {
        $asset = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00001']);

        $this->actingAs($this->admin())->post(route('admin.assets.accountability', $asset), [
            'type' => 'shared', 'user_ids' => [User::factory()->create()->id],
        ])->assertSessionHasErrors('user_ids');
    }

    public function test_bulk_transfer_moves_assets_to_the_new_holder(): void
    {
        $admin = $this->admin();
        $old = User::factory()->create();
        $new = User::factory()->create(['name' => 'New Holder']);
        $assets = collect([1, 2])->map(fn ($i) => Asset::create(['name' => "Chair $i", 'asset_tag' => "MKT-0000$i", 'user_id' => $old->id]));

        $this->actingAs($admin)->post(route('admin.assets.bulk-transfer'), [
            'ids' => $assets->pluck('id')->all(), 'accountability_type' => 'individual',
            'user_id' => $new->id, 'user_ids' => [$new->id], 'team_leader_id' => $new->id,
            'branch' => 'Alabang', 'department' => 'Finance',
        ])->assertSessionHasNoErrors();

        foreach ($assets as $asset) {
            $fresh = $asset->fresh();
            $this->assertSame($new->id, $fresh->user_id);
            $this->assertSame('New Holder', $fresh->assigned_personnel);
            $this->assertSame('Alabang', $fresh->branch);
            $this->assertSame('Finance', $fresh->department);
            $this->assertSame([$new->id => 'individual'], $this->holderTypes($asset));
        }
    }

    public function test_unassign_clears_holders_and_moves_to_storage(): void
    {
        $holder = User::factory()->create();
        $asset = Asset::create(['name' => 'Monitor', 'asset_tag' => 'MKT-00001', 'user_id' => $holder->id, 'asset_status' => 'Assigned']);
        $asset->accountableUsers()->sync([$holder->id => ['is_team_leader' => false, 'accountability_type' => 'individual']]);

        $this->actingAs($this->admin())->post(route('admin.assets.unassign'), ['ids' => [$asset->id]])
            ->assertSessionHasNoErrors();

        $fresh = $asset->fresh();
        $this->assertNull($fresh->user_id);
        $this->assertNull($fresh->assigned_personnel);
        $this->assertSame('In Storage', $fresh->asset_status);
        $this->assertSame([], $this->holders($asset));
    }

    public function test_my_assets_lists_personal_and_shared_assets(): void
    {
        $employee = User::factory()->create();
        $leader = User::factory()->create();
        // Phase 6: My Assets reads the accountability ledger, so holders are set through the one writer
        // (pivot-only holders can no longer exist after the Phase 2 backfill).
        $service = app(\App\Services\AssetAccountabilityService::class);
        $ctx = new \App\Support\AccountabilityContext(null, 'test');
        $personal = Asset::create(['name' => 'My Laptop', 'asset_tag' => 'MKT-00001']);
        $service->assign($personal, 'individual', [$employee->id], $employee->id, $ctx);
        $shared = Asset::create(['name' => 'Team Printer', 'asset_tag' => 'MKT-00002']);
        $service->assign($shared, 'shared', [$employee->id, $leader->id], $leader->id, $ctx);

        $this->actingAs($employee)->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Profile/Edit')
                ->has('accountability.individual', 1)
                ->where('accountability.individual.0.name', 'My Laptop')
                ->has('accountability.shared', 1)
                ->where('accountability.shared.0.name', 'Team Printer'));
    }

    public function test_staff_accountability_pdf_downloads(): void
    {
        $employee = User::factory()->create(['name' => 'Ana Cruz']);
        $asset = Asset::create(['name' => 'My Laptop', 'asset_tag' => 'MKT-00001', 'user_id' => $employee->id]);
        $asset->accountableUsers()->sync([$employee->id => ['is_team_leader' => false, 'accountability_type' => 'individual']]);

        $response = $this->actingAs($employee)->get(route('staff.assets.accountability-pdf'));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
    }

    public function test_profile_renders_with_assets(): void
    {
        $employee = User::factory()->create();
        $asset = Asset::create(['name' => 'My Laptop', 'asset_tag' => 'MKT-00001', 'user_id' => $employee->id]);
        $asset->accountableUsers()->sync([$employee->id => ['is_team_leader' => false, 'accountability_type' => 'individual']]);

        $this->actingAs($employee)->get(route('profile.edit'))->assertOk();
    }
}
