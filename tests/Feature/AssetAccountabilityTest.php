<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\Department;
use App\Models\Role;
use Tests\Support\AssetTestPositions;
use App\Models\SystemLog;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Accountability plan, Phase 1: one writer (AssetAccountabilityService) and bugs A-D. */
class AssetAccountabilityTest extends TestCase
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

    private function sharedAsset(User $leader, User $member): Asset
    {
        $asset = Asset::create([
            'name' => 'Team Printer', 'asset_tag' => 'MKT-00010', 'branch' => 'Makati', 'condition' => 'Good',
            'asset_status' => 'Assigned', 'accountability_type' => 'shared',
            'user_id' => $leader->id, 'assigned_personnel' => $leader->name,
        ]);
        $asset->accountableUsers()->sync([
            $leader->id => ['is_team_leader' => true, 'accountability_type' => 'shared'],
            $member->id => ['is_team_leader' => false, 'accountability_type' => 'shared'],
        ]);

        return $asset;
    }

    private function editPayload(Asset $asset, array $overrides = []): array
    {
        return array_merge([
            'name' => $asset->name, 'asset_tag' => $asset->asset_tag, 'condition' => $asset->condition ?? 'Good',
            'asset_status' => $asset->asset_status ?? 'Assigned', 'branch' => $asset->branch,
            'user_id' => $asset->user_id, 'assigned_personnel' => $asset->assigned_personnel,
        ], $overrides);
    }

    private function ctx(?User $actor = null): AccountabilityContext
    {
        return new AccountabilityContext($actor, 'test');
    }

    // ---- Bug A: editing a shared asset ----

    public function test_bug_a_editing_a_shared_asset_keeps_its_holders(): void
    {
        $leader = User::factory()->create();
        $member = User::factory()->create();
        $asset = $this->sharedAsset($leader, $member);

        // The edit form sends the current user_id (the leader) back unchanged.
        $this->actingAs($this->admin())
            ->put(route('admin.assets.update', $asset), $this->editPayload($asset, ['name' => 'Renamed Printer', 'condition' => 'Fair']))
            ->assertSessionHasNoErrors();

        $fresh = $asset->fresh();
        $this->assertSame('Renamed Printer', $fresh->name);
        $this->assertSame('shared', $fresh->accountability_type);
        $this->assertEquals([$leader->id => [true, 'shared'], $member->id => [false, 'shared']], $this->holders($asset));
    }

    public function test_bug_a_changing_the_holder_of_a_shared_asset_is_refused_and_saves_nothing(): void
    {
        $leader = User::factory()->create();
        $member = User::factory()->create();
        $other = User::factory()->create();
        $asset = $this->sharedAsset($leader, $member);

        $this->actingAs($this->admin())
            ->put(route('admin.assets.update', $asset), $this->editPayload($asset, ['name' => 'Should Not Save', 'user_id' => $other->id]))
            ->assertSessionHasErrors('user_id');

        $fresh = $asset->fresh();
        $this->assertSame('Team Printer', $fresh->name);
        $this->assertSame($leader->id, $fresh->user_id);
        $this->assertCount(2, $this->holders($asset));
    }

    public function test_edit_can_still_change_the_holder_of_a_personal_asset(): void
    {
        $old = User::factory()->create();
        $new = User::factory()->create(['name' => 'New Person']);
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'MKT-00011', 'condition' => 'Good', 'asset_status' => 'Assigned', 'user_id' => $old->id]);
        $asset->accountableUsers()->sync([$old->id => ['is_team_leader' => false, 'accountability_type' => 'individual']]);

        $this->actingAs($this->admin())
            ->put(route('admin.assets.update', $asset), $this->editPayload($asset, ['user_id' => $new->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame('New Person', $asset->fresh()->assigned_personnel);
        $this->assertSame([$new->id => [false, 'individual']], $this->holders($asset));
    }

    public function test_edit_keeps_free_text_personnel_of_an_imported_asset(): void
    {
        $asset = Asset::create(['name' => 'Chair', 'asset_tag' => 'MKT-00012', 'condition' => 'Good', 'asset_status' => 'Assigned', 'assigned_personnel' => 'Unknown Person']);

        $this->actingAs($this->admin())
            ->put(route('admin.assets.update', $asset), $this->editPayload($asset, ['user_id' => '', 'name' => 'Office Chair']))
            ->assertSessionHasNoErrors();

        $fresh = $asset->fresh();
        $this->assertSame('Office Chair', $fresh->name);
        $this->assertSame('Unknown Person', $fresh->assigned_personnel);
        $this->assertSame('Assigned', $fresh->asset_status);
    }

    // ---- Bug B: bulk transfer ----

    public function test_bug_b_bulk_transfer_without_branch_or_department_keeps_them(): void
    {
        $new = User::factory()->create();
        $asset = Asset::create(['name' => 'Chair', 'asset_tag' => 'GH-00001', 'branch' => 'Greenhills', 'department' => 'Finance']);

        // The form always sends both keys; empty means "not changed".
        $this->actingAs($this->admin())->post(route('admin.assets.bulk-transfer'), [
            'ids' => [$asset->id], 'accountability_type' => 'individual', 'user_id' => $new->id,
            'user_ids' => [$new->id], 'team_leader_id' => $new->id, 'branch' => '', 'department' => '',
        ])->assertSessionHasNoErrors();

        $fresh = $asset->fresh();
        $this->assertSame('Greenhills', $fresh->branch);
        $this->assertSame('Finance', $fresh->department);
        $this->assertSame($new->id, $fresh->user_id);
    }

    // ---- Bug C: unassign ----

    public function test_bug_c_unassign_logs_the_asset_and_previous_holders(): void
    {
        $holder = User::factory()->create(['name' => 'Carl Ong']);
        $asset = Asset::create(['name' => 'Monitor', 'asset_tag' => 'MKT-00020', 'user_id' => $holder->id, 'assigned_personnel' => 'Carl Ong']);
        $asset->accountableUsers()->sync([$holder->id => ['is_team_leader' => false, 'accountability_type' => 'individual']]);

        $this->actingAs($this->admin())->post(route('admin.assets.unassign'), ['ids' => [$asset->id]])->assertSessionHasNoErrors();

        $log = SystemLog::where('module', AssetAccountabilityService::LOG_MODULE)->latest('id')->firstOrFail();
        $this->assertStringContainsString('MKT-00020', $log->description);
        $this->assertStringContainsString('Carl Ong', $log->description);
        $this->assertStringContainsString('unassigned', $log->description);
    }

    // ---- Bug D: imports ----

    private function importCsv(User $actor, string $csv): void
    {
        Storage::fake('local');
        $this->actingAs($actor)->post(route('admin.assets.import-workbook'), [
            'file' => UploadedFile::fake()->createWithContent('masterlist.csv', $csv),
        ])->assertSessionHasNoErrors();
    }

    public function test_bug_d_workbook_import_with_a_matching_employee_creates_the_pivot_row(): void
    {
        $employee = User::factory()->create(['name' => 'Ana Cruz']);

        $this->importCsv($this->admin(), "Asset Tag,Asset Name,Branch,Assigned Personnel\nMKT-00100,Keyboard,Makati,Ana Cruz\n");

        $asset = Asset::where('asset_tag', 'MKT-00100')->firstOrFail();
        $this->assertSame($employee->id, $asset->user_id);
        $this->assertSame('Ana Cruz', $asset->assigned_personnel);
        $this->assertSame([$employee->id => [false, 'individual']], $this->holders($asset));
    }

    public function test_workbook_import_keeps_unmatched_personnel_as_text_without_a_pivot_row(): void
    {
        $this->importCsv($this->admin(), "Asset Tag,Asset Name,Branch,Assigned Personnel\nMKT-00101,Mouse,Makati,Nobody Known\n");

        $asset = Asset::where('asset_tag', 'MKT-00101')->firstOrFail();
        $this->assertNull($asset->user_id);
        $this->assertSame('Nobody Known', $asset->assigned_personnel);
        $this->assertSame('Assigned', $asset->asset_status);
        $this->assertSame([], $this->holders($asset));
    }

    public function test_reimporting_the_same_holder_does_not_log_a_change(): void
    {
        User::factory()->create(['name' => 'Ana Cruz']);
        $admin = $this->admin();
        $csv = "Asset Tag,Asset Name,Branch,Assigned Personnel\nMKT-00102,Keyboard,Makati,Ana Cruz\n";

        $this->importCsv($admin, $csv);
        $logs = SystemLog::where('module', AssetAccountabilityService::LOG_MODULE)->count();
        $this->importCsv($admin, $csv);

        $this->assertSame($logs, SystemLog::where('module', AssetAccountabilityService::LOG_MODULE)->count());
    }

    // ---- Approval replay ----

    public function test_queued_accountability_change_logs_the_requester(): void
    {
        $it = Department::create(['name' => 'IT']);
        $associate = User::factory()->create(['name' => 'Ivy Associate', 'department_id' => $it->id, 'role_id' => Role::create(['name' => 'IT Associate'])->id, 'position_id' => AssetTestPositions::idFor('IT Associate')]);
        $supervisor = User::factory()->create(['name' => 'Sam Supervisor', 'department_id' => $it->id, 'role_id' => Role::create(['name' => 'IT Supervisor'])->id, 'position_id' => AssetTestPositions::idFor('IT Supervisor')]);
        $employee = User::factory()->create(['name' => 'Ana Cruz']);
        $asset = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00030']);

        $this->actingAs($associate)->post(route('admin.assets.accountability', $asset), [
            'type' => 'individual', 'user_ids' => [$employee->id], 'team_leader_id' => $employee->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame([], $this->holders($asset));

        $change = AssetChangeRequest::where('requested_by', $associate->id)->firstOrFail();
        $this->actingAs($supervisor)->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();

        $this->assertSame([$employee->id => [false, 'individual']], $this->holders($asset));
        $log = SystemLog::where('module', AssetAccountabilityService::LOG_MODULE)->latest('id')->firstOrFail();
        $this->assertSame($supervisor->id, $log->user_id);
        $this->assertStringContainsString('Requested by Ivy Associate', $log->description);
        $this->assertStringContainsString("request #{$change->id}", $log->description);
    }

    // ---- Service ----

    public function test_service_rejects_two_people_on_a_personal_asset(): void
    {
        $asset = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00040']);
        [$a, $b] = User::factory()->count(2)->create();

        $this->expectException(ValidationException::class);
        app(AssetAccountabilityService::class)->assign($asset, 'individual', [$a->id, $b->id], $a->id, $this->ctx());
    }

    public function test_service_requires_a_leader_for_shared(): void
    {
        $asset = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00041']);
        $a = User::factory()->create();

        $this->expectException(ValidationException::class);
        app(AssetAccountabilityService::class)->assign($asset, 'shared', [$a->id], null, $this->ctx());
    }

    public function test_service_adds_a_missing_leader_and_writes_a_readable_log(): void
    {
        $actor = $this->admin();
        $previous = User::factory()->create(['name' => 'Carl Ong']);
        $member = User::factory()->create(['name' => 'Ben Dy']);
        $leader = User::factory()->create(['name' => 'Ana Cruz']);
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'MKT-LAP-0012', 'branch' => 'Makati', 'department' => 'Finance', 'area' => 'Lobby', 'user_id' => $previous->id]);
        $asset->accountableUsers()->sync([$previous->id => ['is_team_leader' => false, 'accountability_type' => 'individual']]);

        app(AssetAccountabilityService::class)->assign($asset, 'shared', [$member->id], $leader->id, $this->ctx($actor));

        $fresh = $asset->fresh();
        $this->assertEquals([$member->id => [false, 'shared'], $leader->id => [true, 'shared']], $this->holders($asset));
        $this->assertSame($leader->id, $fresh->user_id);
        $this->assertSame(['Makati', 'Finance', 'Lobby'], [$fresh->branch, $fresh->department, $fresh->area]);

        $log = SystemLog::where('module', AssetAccountabilityService::LOG_MODULE)->latest('id')->firstOrFail();
        $this->assertStringContainsString('MKT-LAP-0012: individual → shared. Holders: Ben Dy, Ana Cruz (leader). Previously: Carl Ong.', $log->description);
    }

    public function test_service_does_nothing_when_holders_are_unchanged(): void
    {
        $a = User::factory()->create();
        $asset = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00042']);
        $service = app(AssetAccountabilityService::class);

        $service->assign($asset, 'individual', [$a->id], $a->id, $this->ctx());
        $logs = SystemLog::count();
        $service->assign($asset->fresh(), 'individual', [$a->id], $a->id, $this->ctx());

        $this->assertSame($logs, SystemLog::count());
    }

    public function test_release_user_removes_a_shared_leader_without_picking_a_new_one(): void
    {
        $leader = User::factory()->create();
        $member = User::factory()->create();
        $asset = $this->sharedAsset($leader, $member);

        app(AssetAccountabilityService::class)->releaseUser($asset, $leader, 'offboarded', $this->ctx());

        $fresh = $asset->fresh();
        $this->assertNull($fresh->user_id);
        $this->assertSame('Assigned', $fresh->asset_status);
        $this->assertSame([$member->id => [false, 'shared']], $this->holders($asset));
    }
}
