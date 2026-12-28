<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetBranchLocation;
use App\Models\AssetPhotoSubmission;
use App\Models\Branch;
use App\Models\OrgChartMember;
use App\Models\Role;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Services\OneDriveAssetPhotoService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** Shared assets belong to the whole department in the asset's branch, and follow staff who move. */
class SharedTeamTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'Admin'])->id, 'position_id' => AssetTestPositions::idFor('Admin')]);
    }

    private function staff(string $name, string $position = 'Cashier Assistant', string $department = 'Cashier', string $branch = 'Makati'): User
    {
        return User::factory()->create(['name' => $name, 'status' => 'Active', ...AssetTestPositions::team($department, $branch, $position)]);
    }

    private function asset(string $tag = 'MKT-00001', string $branch = 'Makati', string $department = 'Cashier'): Asset
    {
        return Asset::create(['name' => 'Printer', 'asset_tag' => $tag, 'branch' => $branch, 'department' => $department, 'condition' => 'Good', 'asset_status' => 'New']);
    }

    private function subLocation(string $branch, string $name, string $code): void
    {
        AssetBranchLocation::firstOrCreate(['code' => $code], ['branch_id' => Branch::firstOrCreate(['name' => $branch])->id, 'name' => $name]);
    }

    private function ctx(): AccountabilityContext
    {
        return new AccountabilityContext(null, 'test');
    }

    private function holderNames(Asset $asset): array
    {
        return $asset->fresh()->accountableUsers->pluck('name')->sort()->values()->all();
    }

    private function share(Asset $asset, ?User $leader = null): Asset
    {
        app(AssetAccountabilityService::class)->assignTeam($asset, $leader?->id, $this->ctx());

        return $asset->fresh();
    }

    private function moveStaff(User $person, array $changes): void
    {
        $person->load('branches');
        $this->actingAs($this->admin())->put(route('admin.users.update', $person), array_merge([
            'name' => $person->name, 'email' => $person->email,
            'role_id' => Role::firstOrCreate(['name' => 'Staff'])->id,
            'department_id' => $person->department_id, 'position_id' => $person->position_id,
            'branch_ids' => [$person->branch_id],
        ], $changes))->assertSessionHasNoErrors()->assertSessionMissing('error');
    }

    public function test_the_transfer_form_shares_with_the_whole_team_whatever_people_it_sends(): void
    {
        $leader = $this->staff('Lea Leader', 'Cashier Team Leader');
        $this->staff('Mia Member');
        $this->staff('Dan Disabled')->update(['status' => 'Disabled']);
        $this->staff('Al Alabang', branch: 'Alabang');
        $outsider = $this->staff('Otto Outsider', department: 'Marketing');
        $asset = $this->asset();

        $this->actingAs($this->admin())->post(route('admin.assets.accountability', $asset), [
            'type' => 'shared', 'user_ids' => [$outsider->id], 'team_leader_id' => $outsider->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Lea Leader', 'Mia Member'], $this->holderNames($asset));
        $this->assertSame($leader->id, $asset->fresh()->user_id);
    }

    public function test_bulk_transfer_gives_each_asset_the_team_of_its_own_branch(): void
    {
        $this->staff('Mia Makati');
        $this->staff('Al Alabang', branch: 'Alabang');
        $makati = $this->asset();
        $alabang = $this->asset('ALB-00001', 'Alabang');

        $this->actingAs($this->admin())->post(route('admin.assets.bulk-transfer'), [
            'ids' => [$makati->id, $alabang->id], 'accountability_type' => 'shared',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Mia Makati'], $this->holderNames($makati));
        $this->assertSame(['Al Alabang'], $this->holderNames($alabang));
    }

    public function test_it_and_audit_count_in_every_branch_and_sub_locations_use_their_main_branch(): void
    {
        $this->staff('Ivy It', 'IT Associate', 'Information Technology', 'Greenhills');
        $this->staff('Mia Makati');
        $this->subLocation('Makati', 'FPV Facility', 'MPF');

        // "IT" is how assets write the Information Technology department.
        $this->assertSame(['Ivy It'], $this->holderNames($this->share($this->asset('ALB-00002', 'Alabang', 'IT'))));
        $this->assertSame(['Mia Makati'], $this->holderNames($this->share($this->asset('MPF-00001', 'FPV Facility'))));
    }

    public function test_sharing_needs_a_department_and_a_team(): void
    {
        foreach ([['department' => null], ['department' => 'Marketing']] as $i => $change) {
            $asset = $this->asset("MKT-0010{$i}");
            $asset->update($change);
            try {
                $this->share($asset);
                $this->fail('Expected a validation error.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('user_ids', $exception->errors());
            }
            $this->assertSame([], $this->holderNames($asset));
        }
    }

    public function test_without_a_leader_the_first_person_in_the_directory_is_shown(): void
    {
        $this->staff('Ana Alpha');
        $second = $this->staff('Zoe Maria Zed');
        // The directory leaves out the middle name.
        OrgChartMember::create(['name' => 'Zoe Zed', 'position' => 'Cashier', 'branch' => 'Makati Team', 'sort_order' => 1]);
        OrgChartMember::create(['name' => 'Ana Alpha', 'position' => 'Cashier', 'branch' => 'Makati Team', 'sort_order' => 2]);

        $this->assertSame($second->id, $this->share($this->asset())->user_id);
    }

    public function test_a_chosen_member_who_is_not_a_leader_is_not_shown_as_accountable(): void
    {
        $member = $this->staff('Ana Alpha');
        $supervisor = $this->staff('Sue Supervisor', 'Cashier Supervisor');
        $leader = $this->staff('Zed Leader', 'Cashier Team Leader');

        $this->assertSame($leader->id, $this->share($this->asset(), $member)->user_id);
        $this->assertSame($supervisor->id, $this->share($this->asset('MKT-00002'), $supervisor)->user_id);
    }

    public function test_shared_team_endpoint_returns_the_team_and_is_closed_to_regular_staff(): void
    {
        $leader = $this->staff('Lea Leader', 'Cashier Team Leader');
        $member = $this->staff('Mia Member');
        $url = route('admin.assets.shared-team', ['branch' => 'Makati', 'department' => 'Cashier']);

        $this->actingAs($this->admin())->getJson($url)->assertOk()
            ->assertJsonCount(2, 'members')->assertJsonPath('leader_ids', [$leader->id]);
        $this->getJson(route('admin.assets.shared-team', ['branch' => 'Makati']))->assertUnprocessable();
        $this->assertNotSame(200, $this->actingAs($member)->getJson($url)->status());
    }

    public function test_shared_assets_follow_staff_who_move_join_and_come_back(): void
    {
        $leader = $this->staff('Lea Leader', 'Cashier Team Leader');
        $mover = $this->staff('Mo Mover');
        $this->staff('Al Alabang', branch: 'Alabang');
        $makati = $this->share($this->asset());
        $alabang = $this->share($this->asset('ALB-00001', 'Alabang'));

        $this->moveStaff($mover, ['branch_ids' => [Branch::where('name', 'Alabang')->value('id')]]);
        $this->assertSame(['Lea Leader'], $this->holderNames($makati));
        $this->assertSame(['Al Alabang', 'Mo Mover'], $this->holderNames($alabang));
        $this->assertSame('removed_from_group', AssetAssignment::where('asset_id', $makati->id)->where('user_id', $mover->id)->value('release_reason'));

        $returning = $this->staff('Rae Returns');
        $returning->update(['status' => 'Disabled']);
        $this->patch(route('admin.users.toggle-status', $returning))->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader', 'Rae Returns'], $this->holderNames($makati));

        // The last people leave: nobody is accountable, so it goes back to storage.
        $marketing = AssetTestPositions::team('Marketing', 'Makati', 'Marketing Assistant');
        $this->moveStaff($returning->fresh(), ['department_id' => $marketing['department_id']]);
        $this->moveStaff($leader, ['department_id' => $marketing['department_id']]);
        $this->assertSame([], $this->holderNames($makati));
        $this->assertSame('In Storage', $makati->fresh()->asset_status);
    }

    public function test_a_disabled_holder_stays_until_it_clears_the_asset(): void
    {
        $this->staff('Lea Leader', 'Cashier Team Leader');
        $gone = $this->staff('Dan Disabled');
        $asset = $this->share($this->asset());
        $gone->update(['status' => 'Disabled']);

        app(AssetAccountabilityService::class)->refreshTeams(['Cashier'], $this->ctx());

        $this->assertSame(['Dan Disabled', 'Lea Leader'], $this->holderNames($asset));
    }

    public function test_a_team_check_leaves_correct_assets_alone_and_repairs_the_others(): void
    {
        $leader = $this->staff('Lea Leader', 'Cashier Team Leader');
        $member = $this->staff('Mia Member');
        $assets = collect(range(1, 4))->map(fn ($number) => $this->share($this->asset("MKT-0000{$number}")));
        $service = app(AssetAccountabilityService::class);
        $logs = \App\Models\SystemLog::where('action', 'Assign Accountability')->count();

        \DB::enableQueryLog();
        $service->refreshTeams(null, $this->ctx());
        $this->assertLessThan(30, count(\DB::getQueryLog())); // not several per asset
        $this->assertSame($logs, \App\Models\SystemLog::where('action', 'Assign Accountability')->count());

        // Each kind of difference is noticed: a missing person, an old name, a shown person who is not the leader.
        $assets[0]->accountableUsers()->detach($member->id);
        $assets[1]->forceFill(['assigned_personnel' => 'Old Name'])->save();
        \DB::table('asset_user')->where('asset_id', $assets[2]->id)->update(['is_team_leader' => false]);
        $kept = \DB::table('asset_user')->where('asset_id', $assets[0]->id)->where('user_id', $leader->id)->value('id');
        $service->refreshTeams(['Cashier'], $this->ctx());

        $this->assertSame(['Lea Leader', 'Mia Member'], $this->holderNames($assets[0]));
        $this->assertSame($kept, \DB::table('asset_user')->where('asset_id', $assets[0]->id)->where('user_id', $leader->id)->value('id'));
        $this->assertSame('Lea Leader', $assets[1]->fresh()->assigned_personnel);
        $this->assertSame($leader->id, (int) \DB::table('asset_user')->where('asset_id', $assets[2]->id)->where('is_team_leader', true)->value('user_id'));
        $this->assertSame($logs + 3, \App\Models\SystemLog::where('action', 'Assign Accountability')->count());
    }

    public function test_moving_a_shared_asset_to_another_branch_gives_it_to_that_team(): void
    {
        $this->staff('Mia Makati');
        $this->staff('Al Alabang', branch: 'Alabang');
        $asset = $this->share($this->asset());

        $this->actingAs($this->admin())->put(route('admin.assets.update', $asset), [
            'name' => 'Printer', 'asset_tag' => $asset->asset_tag, 'condition' => 'Good', 'asset_status' => 'Assigned',
            'branch' => 'Alabang', 'department' => 'Cashier', 'user_id' => $asset->user_id,
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Al Alabang'], $this->holderNames($asset));
    }

    public function test_changing_individual_to_shared_keeps_both_in_the_history(): void
    {
        $person = $this->staff('Ana Cruz');
        $asset = $this->asset();
        app(AssetAccountabilityService::class)->assign($asset, 'individual', [$person->id], $person->id, $this->ctx());
        $this->share($asset);

        $rows = AssetAssignment::where('asset_id', $asset->id)->orderBy('id')->get();
        $this->assertSame([['individual', 'type_changed'], ['shared', null]], $rows->map(fn ($row) => [$row->accountability_type, $row->release_reason])->all());
    }

    public function test_an_open_row_of_someone_who_no_longer_holds_the_asset_is_closed(): void
    {
        $holder = $this->staff('Ana Cruz');
        $stale = $this->staff('Old Holder');
        $asset = $this->asset();
        $service = app(AssetAccountabilityService::class);
        $service->assign($asset, 'individual', [$holder->id], $holder->id, $this->ctx());
        AssetAssignment::create(['asset_id' => $asset->id, 'asset_tag' => $asset->asset_tag, 'user_id' => $stale->id, 'user_name' => $stale->name, 'accountability_type' => 'individual', 'is_team_leader' => false, 'assigned_at' => now(), 'source' => 'test']);

        $service->assign($asset->fresh(), 'individual', [$holder->id], $holder->id, $this->ctx());

        $this->assertSame([$holder->id], AssetAssignment::open()->where('asset_id', $asset->id)->pluck('user_id')->all());
    }

    public function test_approving_a_waiting_photo_keeps_the_new_holder_and_other_newer_changes(): void
    {
        Storage::fake('local');
        config(['services.onedrive.enabled' => true]);
        $upload = \Mockery::mock(OneDriveAssetPhotoService::class);
        $upload->shouldReceive('upload')->andReturn(['item_id' => 'item', 'url' => 'https://example.test/photo']);
        $this->app->instance(OneDriveAssetPhotoService::class, $upload);

        $old = $this->staff('Old Holder');
        $new = $this->staff('New Holder');
        $service = app(AssetAccountabilityService::class);
        $admin = $this->admin();

        // 'full copy' is how submissions were saved before this fix.
        foreach (['changes only', 'full copy'] as $i => $kind) {
            $asset = $this->asset("MKT-0020{$i}");
            $service->assign($asset, 'individual', [$old->id], $old->id, $this->ctx());
            $asset = $asset->fresh();
            // The President may edit but not approve photos, so this one waits.
            $this->actingAs($this->staff('Pres', 'President', 'Executive'))->put(route('admin.assets.update', $asset), [
                'name' => 'Renamed', 'asset_tag' => $asset->asset_tag, 'condition' => 'Good', 'asset_status' => 'Assigned',
                'branch' => 'Makati', 'department' => 'Cashier', 'user_id' => $old->id, 'image' => UploadedFile::fake()->image('a.png', 10, 10),
            ])->assertSessionHasNoErrors();

            $submission = AssetPhotoSubmission::where('asset_id', $asset->id)->firstOrFail();
            if ($kind === 'full copy') {
                $submission->update(['asset_data' => [...$asset->getAttributes(), 'name' => 'Renamed']]);
            } else {
                $this->assertSame('Renamed', $submission->asset_data['name']);
                $this->assertArrayNotHasKey('user_id', $submission->asset_data);
            }

            $this->travel(1)->minutes();
            $service->assign($asset, 'individual', [$new->id], $new->id, $this->ctx());
            $asset->forceFill(['area' => 'Lobby'])->save();
            $submission->update(['submitted_by' => $old->id]);
            $this->actingAs($admin)->post(route('asset-photo-review.decide', $submission), ['decision' => 'approved'])->assertSessionHasNoErrors();
            $this->assertSame('Your asset photo submission was approved.', $old->notifications()->latest()->first()?->data['message']);

            $fresh = $asset->fresh();
            $this->assertSame(['Renamed', $new->id, 'New Holder', 'Lobby'], [$fresh->name, $fresh->user_id, $fresh->assigned_personnel, $fresh->area], $kind);
        }
    }

    public function test_editing_ignores_fields_the_form_does_not_have_and_refuses_storage_while_held(): void
    {
        $holder = $this->staff('Ana Cruz');
        $asset = $this->asset();
        app(AssetAccountabilityService::class)->assign($asset, 'individual', [$holder->id], $holder->id, $this->ctx());
        $payload = ['name' => 'Renamed', 'asset_tag' => $asset->asset_tag, 'condition' => 'Good', 'asset_status' => 'Assigned', 'branch' => 'Makati', 'department' => 'Cashier', 'user_id' => $holder->id];

        $this->actingAs($this->admin())->put(route('admin.assets.update', $asset), [...$payload, 'archived_at' => '2020-01-01', 'sticker_code' => 'HACK'])->assertSessionHasNoErrors();
        $fresh = $asset->fresh();
        $this->assertSame(['Renamed', null, null], [$fresh->name, $fresh->archived_at, $fresh->sticker_code]);

        $this->put(route('admin.assets.update', $asset), [...$payload, 'asset_status' => 'In Storage'])->assertSessionHasErrors('asset_status');
        $this->assertSame('Assigned', $asset->fresh()->asset_status);
    }

    public function test_sub_location_photos_go_to_the_main_branch_folder(): void
    {
        config(['services.onedrive' => [
            'enabled' => true, 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's', 'user_id' => 'u', 'site_id' => null,
            'folder_path' => 'Asset management', 'branch_folders' => ['GH' => 'Greenhills', 'MKT' => 'Makati', 'ALB' => 'Alabang'],
        ]]);
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'token']),
            'https://graph.microsoft.com/*' => Http::response(['id' => 'item', 'webUrl' => 'https://example.test']),
        ]);
        $this->subLocation('Alabang', 'Annex', 'AAN');
        $this->subLocation('Makati', 'FPV Facility', 'MPF');
        $this->subLocation('Makati', 'Back Office', 'MBO');

        foreach ([['FPV Facility', 'MPF-00001', 'MKT'], [null, 'AAN-00001', 'ALB'], ['Back Office (Makati)', 'X1', 'MKT']] as [$name, $tag, $code]) {
            $asset = new Asset(['branch' => $name, 'asset_tag' => $tag]);
            $asset->id = 1;
            $this->assertSame($code, app(OneDriveAssetPhotoService::class)->upload($asset, 'x', 'image/jpeg', 'jpg', 1)['branch_code']);
        }
    }

    public function test_people_removed_from_a_shared_asset_stay_out_when_staff_change(): void
    {
        $leader = $this->staff('Lea Leader', 'Cashier Team Leader');
        $mia = $this->staff('Mia Member');
        $nina = $this->staff('Nina New', branch: 'Alabang');
        $outsider = $this->staff('Otto Outsider', department: 'Marketing');
        $asset = $this->asset();
        $this->actingAs($this->admin());

        $this->post(route('admin.assets.accountability', $asset), ['type' => 'shared', 'team_leader_id' => $leader->id, 'excluded_user_ids' => [$mia->id, $outsider->id]])->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader'], $this->holderNames($asset));
        $this->assertSame([$mia->id], AssetAccountabilityService::excludedIds($asset));

        $this->moveStaff($nina, ['branch_ids' => [$leader->branch_id]]);
        $this->assertSame(['Lea Leader', 'Nina New'], $this->holderNames($asset));

        // The form opens with the saved list, and an update without a list keeps it.
        $query = ['branch' => 'Makati', 'department' => 'Cashier'];
        $this->getJson(route('admin.assets.shared-team', $query + ['asset_id' => $asset->id]))->assertJsonPath('excluded_ids', [$mia->id]);
        $this->getJson(route('admin.assets.shared-team', $query + ['excluded' => [$leader->id]]))->assertJson(['leader_ids' => [$leader->id], 'fixed_ids' => [$leader->id], 'excluded_ids' => []]);
        $this->share($asset->fresh());
        $this->assertSame(['Lea Leader', 'Nina New'], $this->holderNames($asset));

        $this->post(route('admin.assets.accountability', $asset), ['type' => 'shared', 'excluded_user_ids' => []])->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader', 'Mia Member', 'Nina New'], $this->holderNames($asset));
    }

    public function test_somebody_must_stay_accountable(): void
    {
        $only = $this->staff('Mia Member');
        $asset = $this->asset();

        $this->actingAs($this->admin())->post(route('admin.assets.accountability', $asset), ['type' => 'shared', 'excluded_user_ids' => [$only->id]])->assertSessionHasErrors('user_ids');
        $this->assertSame([], $this->holderNames($asset));
    }

    public function test_the_team_leader_cannot_be_left_out_of_a_shared_asset(): void
    {
        $leader = $this->staff('Lea Leader', 'Cashier Team Leader');
        $supervisor = $this->staff('Sue Supervisor', 'Cashier Supervisor');
        $mia = $this->staff('Mia Member');
        $asset = $this->asset();
        $this->actingAs($this->admin());

        // Transfer, bulk transfer and a new asset: the leader stays, the others can be left out.
        $out = ['excluded_user_ids' => [$leader->id, $supervisor->id, $mia->id]];
        $this->post(route('admin.assets.accountability', $asset), ['type' => 'shared', 'team_leader_id' => $supervisor->id] + $out)->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader'], $this->holderNames($asset));
        $this->assertSame([$supervisor->id, $mia->id], AssetAccountabilityService::excludedIds($asset));

        $bulk = $this->asset('MKT-00002');
        $this->post(route('admin.assets.bulk-transfer'), ['ids' => [$bulk->id], 'accountability_type' => 'shared'] + $out)->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader'], $this->holderNames($bulk));

        $this->post(route('admin.assets.store'), ['name' => 'New printer', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 1, 'branch' => 'Makati', 'department' => 'Cashier', 'accountability_type' => 'shared'] + $out)->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader'], $this->holderNames(Asset::where('name', 'New printer')->sole()));

        // A leader left out before this rule comes back with the next change of staff.
        \DB::table('asset_team_exclusions')->insert(['asset_id' => $bulk->id, 'user_id' => $leader->id]);
        $bulk->accountableUsers()->sync([$mia->id]);
        app(AssetAccountabilityService::class)->refreshTeams(['Cashier'], $this->ctx());
        $this->assertContains('Lea Leader', $this->holderNames($bulk));

        // The shown person can still be changed, and the whole asset can still go to one person.
        $this->post(route('admin.assets.accountability', $asset), ['type' => 'shared', 'team_leader_id' => $supervisor->id, 'excluded_user_ids' => []])->assertSessionHasNoErrors();
        $this->assertSame($supervisor->id, (int) $asset->fresh()->user_id);
        $this->post(route('admin.assets.accountability', $asset), ['type' => 'individual', 'user_ids' => [$mia->id], 'updated_at' => null])->assertSessionHasNoErrors();
        $this->assertSame(['Mia Member'], $this->holderNames($asset));
    }

    public function test_without_a_team_leader_everyone_can_be_changed(): void
    {
        $supervisor = $this->staff('Sue Supervisor', 'Cashier Supervisor');
        $mia = $this->staff('Mia Member');
        $noel = $this->staff('Noel Member');
        $asset = $this->asset();
        $this->actingAs($this->admin());

        // The supervisor is only the suggestion: anyone can be shown, and the supervisor can be left out.
        $this->getJson(route('admin.assets.shared-team', ['branch' => 'Makati', 'department' => 'Cashier']))
            ->assertJsonPath('fixed_ids', [])->assertJsonPath('leader_ids', [$supervisor->id, $mia->id, $noel->id]);
        $this->post(route('admin.assets.accountability', $asset), ['type' => 'shared', 'team_leader_id' => $noel->id, 'excluded_user_ids' => [$supervisor->id]])->assertSessionHasNoErrors();
        $this->assertSame(['Mia Member', 'Noel Member'], $this->holderNames($asset));
        $this->assertSame($noel->id, (int) $asset->fresh()->user_id);

        // The choice stays when staff change, until the team gets a team leader.
        app(AssetAccountabilityService::class)->refreshTeams(['Cashier'], $this->ctx());
        $this->assertSame($noel->id, (int) $asset->fresh()->user_id);
        $leader = $this->staff('Lea Leader', 'Cashier Team Leader');
        app(AssetAccountabilityService::class)->refreshTeams(['Cashier'], $this->ctx());
        $this->assertSame($leader->id, (int) $asset->fresh()->user_id);
    }

    public function test_removed_people_stay_out_after_archive_and_restore_and_are_forgotten_once_unassigned(): void
    {
        $leader = $this->staff('Lea Leader', 'Cashier Team Leader');
        $mia = $this->staff('Mia Member');
        $asset = $this->asset();
        $service = app(AssetAccountabilityService::class);
        $service->assignTeam($asset, $leader->id, $this->ctx(), [$mia->id]);
        $this->actingAs($this->admin());

        $archived = app(\App\Services\AssetArchiver::class)->archive($asset->fresh(), auth()->id(), null, \App\Services\AssetArchiver::REASON_IMPORT_REVERSAL);
        $this->post(route('admin.assets.archived.restore', \App\Models\ArchivedAsset::latest('id')->firstOrFail()))->assertSessionHasNoErrors();
        $restored = Asset::where('asset_tag', $asset->asset_tag)->firstOrFail();
        $service->refreshTeams(null, $this->ctx());
        $this->assertSame(['Lea Leader'], $this->holderNames($restored));

        $service->release($restored->fresh(), 'unassigned', $this->ctx());
        $this->assertSame([], AssetAccountabilityService::excludedIds($restored));
    }

    public function test_a_new_asset_can_be_shared_without_some_people(): void
    {
        $this->staff('Lea Leader', 'Cashier Team Leader');
        $mia = $this->staff('Mia Member');

        $this->actingAs($this->admin())->post(route('admin.assets.store'), [
            'name' => 'Scanner', 'branch' => 'Makati', 'department' => 'Cashier', 'condition' => 'Good', 'asset_status' => 'New',
            'accountability_type' => 'shared', 'excluded_user_ids' => [$mia->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Lea Leader'], $this->holderNames(Asset::where('name', 'Scanner')->firstOrFail()));
    }

    public function test_bulk_transfer_and_missing_details_keep_removed_people_out(): void
    {
        $leader = $this->staff('Lea Leader', 'Cashier Team Leader');
        $mia = $this->staff('Mia Member');
        [$first, $second] = [$this->asset(), $this->asset('MKT-00002')];
        $this->actingAs($this->admin());

        $this->post(route('admin.assets.bulk-transfer'), ['ids' => [$first->id], 'accountability_type' => 'shared', 'excluded_user_ids' => [$mia->id]])->assertSessionHasNoErrors();
        $this->postJson(route(\App\Http\Controllers\Admin\AssetMissingDetailsController::FILL_ACTION), ['entries' => [[
            'ids' => [$second->id], 'field' => 'accountability', 'type' => 'shared', 'department' => 'Cashier', 'leader_id' => $leader->id, 'excluded_user_ids' => [$mia->id],
        ]]])->assertOk();

        $this->assertSame(['Lea Leader'], $this->holderNames($first));
        $this->assertSame(['Lea Leader'], $this->holderNames($second));
    }
}
