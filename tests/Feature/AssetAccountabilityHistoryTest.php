<?php

namespace Tests\Feature;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\Department;
use App\Models\Role;
use Tests\Support\AssetTestPositions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakesOneDrive;
use Tests\TestCase;

/** Accountability plan, Phase 2: the asset_assignments history ledger. */
class AssetAccountabilityHistoryTest extends TestCase
{
    use FakesOneDrive;
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role_id' => Role::create(['name' => 'Admin'])->id, 'position_id' => AssetTestPositions::idFor('Admin')]);
    }

    private function itSupervisor(): User
    {
        $it = Department::create(['name' => 'IT']);

        return User::factory()->create(['department_id' => $it->id, 'role_id' => Role::create(['name' => 'IT Supervisor'])->id, 'position_id' => AssetTestPositions::idFor('IT Supervisor')]);
    }

    private function service(): AssetAccountabilityService
    {
        return app(AssetAccountabilityService::class);
    }

    private function ctx(?User $actor = null, string $source = 'test'): AccountabilityContext
    {
        return new AccountabilityContext($actor, $source);
    }

    public function test_assign_transfer_and_unassign_leave_two_closed_rows(): void
    {
        $admin = $this->admin();
        $a = User::factory()->create(['name' => 'Ana Cruz']);
        $b = User::factory()->create(['name' => 'Ben Dy']);
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'MKT-00001']);

        $this->actingAs($admin)->post(route('admin.assets.accountability', $asset), ['type' => 'individual', 'user_ids' => [$a->id]])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.assets.accountability', $asset), ['type' => 'individual', 'user_ids' => [$b->id]])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.assets.unassign'), ['ids' => [$asset->id]])->assertSessionHasNoErrors();

        $rows = AssetAssignment::where('asset_id', $asset->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['Ana Cruz', 'transferred', 'editor'], [$rows[0]->user_name, $rows[0]->release_reason, $rows[0]->source]);
        $this->assertSame(['Ben Dy', 'unassigned'], [$rows[1]->user_name, $rows[1]->release_reason]);
        $this->assertSame($admin->id, $rows[0]->assigned_by);
        $this->assertSame($admin->id, $rows[1]->released_by);
        $this->assertSame('MKT-00001', $rows[0]->asset_tag);
        $this->assertSame(0, AssetAssignment::open()->count());
    }

    public function test_shared_changes_update_kept_rows_in_place_and_close_removed_members(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create();
        $asset = Asset::create(['name' => 'Printer', 'asset_tag' => 'MKT-00002']);

        $this->service()->assign($asset, 'shared', [$a->id, $b->id], $a->id, $this->ctx());
        $rowA = AssetAssignment::where('user_id', $a->id)->firstOrFail();

        // b leaves, c joins, leadership moves from a to c.
        $this->service()->assign($asset->fresh(), 'shared', [$a->id, $c->id], $c->id, $this->ctx());

        $this->assertSame(3, AssetAssignment::count());
        $rowA->refresh();
        $this->assertNull($rowA->released_at);
        $this->assertFalse($rowA->is_team_leader);
        $this->assertSame('removed_from_group', AssetAssignment::where('user_id', $b->id)->value('release_reason'));
        $this->assertTrue(AssetAssignment::open()->where('user_id', $c->id)->value('is_team_leader'));
    }

    public function test_unchanged_holder_keeps_its_row_and_acknowledgment(): void
    {
        $a = User::factory()->create();
        $asset = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00003']);
        $this->service()->assign($asset, 'individual', [$a->id], $a->id, $this->ctx());
        AssetAssignment::query()->update(['acknowledged_at' => now(), 'acknowledgment_method' => 'paper']);

        $this->service()->assign($asset->fresh(), 'individual', [$a->id], $a->id, $this->ctx());

        $this->assertSame(1, AssetAssignment::count());
        $this->assertNotNull(AssetAssignment::first()->acknowledged_at);
    }

    public function test_approved_change_records_requester_and_change_request(): void
    {
        $it = Department::create(['name' => 'IT']);
        $associate = User::factory()->create(['department_id' => $it->id, 'role_id' => Role::create(['name' => 'IT Associate'])->id, 'position_id' => AssetTestPositions::idFor('IT Associate')]);
        $supervisor = User::factory()->create(['department_id' => $it->id, 'role_id' => Role::create(['name' => 'IT Supervisor'])->id, 'position_id' => AssetTestPositions::idFor('IT Supervisor')]);
        $employee = User::factory()->create();
        $asset = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00004']);

        $this->actingAs($associate)->post(route('admin.assets.accountability', $asset), ['type' => 'individual', 'user_ids' => [$employee->id]]);
        $change = \App\Models\AssetChangeRequest::where('requested_by', $associate->id)->firstOrFail();
        $this->actingAs($supervisor)->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();

        $row = AssetAssignment::open()->firstOrFail();
        $this->assertSame($supervisor->id, $row->assigned_by);
        $this->assertSame($associate->id, $row->requested_by);
        $this->assertSame($change->id, $row->change_request_id);
    }

    public function test_archive_and_restore_keep_history_and_open_a_new_row(): void
    {
        Storage::fake('local');
        $supervisor = $this->itSupervisor();
        $a = User::factory()->create();
        $b = User::factory()->create(['name' => 'Ben Dy']);
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'MKT-00005']);
        $this->service()->assign($asset, 'individual', [$a->id], $a->id, $this->ctx());
        $this->service()->assign($asset->fresh(), 'individual', [$b->id], $b->id, $this->ctx());

        $this->actingAs($supervisor)->post(route('admin.assets.archive', $asset), ['proof_photo' => UploadedFile::fake()->image('broken.jpg')])->assertSessionHasNoErrors();
        $this->assertSame(0, AssetAssignment::open()->count());
        $this->assertSame('archived', AssetAssignment::where('user_id', $b->id)->value('release_reason'));

        $archived = ArchivedAsset::where('asset_tag', 'MKT-00005')->firstOrFail();
        $this->assertSame($b->id, (int) $archived->user_id);

        $this->actingAs($supervisor)->post(route('admin.assets.archived.restore', $archived))->assertSessionHasNoErrors();

        $restored = Asset::where('asset_tag', 'MKT-00005')->firstOrFail();
        $this->assertNotSame($asset->id, $restored->id);
        $this->assertSame($b->id, $restored->user_id);
        $this->assertSame('Ben Dy', $restored->assigned_personnel);
        $this->assertDatabaseHas('asset_user', ['asset_id' => $restored->id, 'user_id' => $b->id]);

        $rows = AssetAssignment::where('asset_id', $restored->id)->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertSame(['transferred', 'archived', null], $rows->pluck('release_reason')->all());
        $this->assertSame('restore', $rows[2]->source);
    }

    public function test_restore_rebuilds_a_shared_group(): void
    {
        Storage::fake('local');
        $supervisor = $this->itSupervisor();
        [$a, $b] = User::factory()->count(2)->create();
        $asset = Asset::create(['name' => 'Printer', 'asset_tag' => 'MKT-00006']);
        $this->service()->assign($asset, 'shared', [$a->id, $b->id], $b->id, $this->ctx());

        $this->actingAs($supervisor)->post(route('admin.assets.archive', $asset), ['proof_photo' => UploadedFile::fake()->image('broken.jpg')])->assertSessionHasNoErrors();
        $this->actingAs($supervisor)->post(route('admin.assets.archived.restore', ArchivedAsset::firstOrFail()))->assertSessionHasNoErrors();

        $restored = Asset::where('asset_tag', 'MKT-00006')->firstOrFail();
        $this->assertSame('shared', $restored->accountability_type);
        $this->assertSame($b->id, $restored->user_id);
        $this->assertTrue((bool) AssetAssignment::open()->where('user_id', $b->id)->value('is_team_leader'));
        $this->assertSame(2, AssetAssignment::open()->where('asset_id', $restored->id)->count());
    }

    public function test_deleting_a_user_keeps_their_history_with_the_name(): void
    {
        $a = User::factory()->create(['name' => 'Gone Person']);
        $asset = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00007']);
        $this->service()->assign($asset, 'individual', [$a->id], $a->id, $this->ctx());
        $this->service()->release($asset->fresh(), 'unassigned', $this->ctx());

        // An existing user observer logs the deletion as the logged-in user.
        $this->actingAs($this->admin());
        $a->delete();

        $row = AssetAssignment::firstOrFail();
        $this->assertNull($row->user_id);
        $this->assertSame('Gone Person', $row->user_name);
    }

    public function test_backfill_is_idempotent(): void
    {
        $linked = User::factory()->create(['name' => 'Linked Only']);
        $pivoted = User::factory()->create(['name' => 'Pivot Holder']);
        $legacy = Asset::create(['name' => 'Old Import', 'asset_tag' => 'MKT-00008', 'user_id' => $linked->id]);
        $withPivot = Asset::create(['name' => 'Shared', 'asset_tag' => 'MKT-00009', 'accountability_type' => 'shared', 'user_id' => $pivoted->id]);
        DB::table('asset_user')->insert(['asset_id' => $withPivot->id, 'user_id' => $pivoted->id, 'accountability_type' => 'shared', 'is_team_leader' => true, 'created_at' => now()->subYear(), 'updated_at' => now()]);
        DB::table('asset_assignments')->delete();

        $migration = require database_path('migrations/2026_12_07_000002_backfill_asset_assignments.php');
        $migration->up();
        $migration->up();

        $this->assertSame(2, DB::table('asset_user')->count());
        $this->assertDatabaseHas('asset_user', ['asset_id' => $legacy->id, 'user_id' => $linked->id, 'accountability_type' => 'personal']);
        $this->assertSame(2, AssetAssignment::count());
        $row = AssetAssignment::where('asset_id', $withPivot->id)->firstOrFail();
        $this->assertSame(['backfill', 'shared', true, 'Pivot Holder'], [$row->source, $row->accountability_type, $row->is_team_leader, $row->user_name]);
        $this->assertNull($row->acknowledged_at);

        $migration->down();
        $this->assertSame(0, AssetAssignment::count());
        $this->assertSame(2, DB::table('asset_user')->count());
    }

    public function test_history_endpoint_is_limited_to_overview_users(): void
    {
        $a = User::factory()->create(['name' => 'Ana Cruz']);
        $asset = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00010']);
        $this->service()->assign($asset, 'individual', [$a->id], $a->id, $this->ctx());

        $this->actingAs($this->admin())->getJson(route('admin.assets.accountability-history', $asset))
            ->assertOk()
            ->assertJsonPath('history.0.user_name', 'Ana Cruz')
            ->assertJsonPath('history.0.released_at', null);

        // Staff never reach it: the admin middleware redirects them, and the controller refuses too.
        $status = $this->actingAs($a)->getJson(route('admin.assets.accountability-history', $asset))->status();
        $this->assertContains($status, [302, 403]);
    }
}
