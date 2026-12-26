<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** An old form or an old request must not silently undo what someone else saved in the meantime. */
class AssetChangedSinceTest extends TestCase
{
    use RefreshDatabase;

    private function itUser(string $role): User
    {
        return User::factory()->create(['department_id' => Department::firstOrCreate(['name' => 'IT'])->id, 'role_id' => Role::firstOrCreate(['name' => $role])->id, 'position_id' => AssetTestPositions::idFor($role)]);
    }

    private function asset(string $tag = 'MKT-00001'): Asset
    {
        return Asset::create(['name' => 'Laptop', 'asset_tag' => $tag, 'branch' => 'Makati', 'area' => 'Lobby', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 1, 'unit_value' => 100]);
    }

    /** What the edit form sends: the whole asset as it was when the form was opened. */
    private function form(Asset $asset, array $changes): array
    {
        return [...array_filter($asset->fresh()->toArray(), fn ($value) => !is_array($value)), ...$changes];
    }

    private function staleRequest(Asset $asset): AssetChangeRequest
    {
        $this->actingAs($this->itUser('IT Associate'))->put(route('admin.assets.update', $asset), $this->form($asset, ['remarks' => 'New battery']))->assertSessionHasNoErrors();
        $this->travel(10)->minutes();
        $asset->fresh()->update(['area' => 'Room 2']);

        return AssetChangeRequest::latest('id')->firstOrFail();
    }

    public function test_approving_an_outdated_request_stops_until_the_approver_says_so(): void
    {
        $asset = $this->asset();
        $change = $this->staleRequest($asset);
        $this->actingAs($this->itUser('IT Supervisor'));

        $this->get(route('admin.assets.approvals.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('requests.data.0.newer_assets', 1)
            ->where('requests.data.0.newer_assets.0.changes', [
                ['label' => 'Area', 'now' => 'Room 2', 'then' => 'Lobby'],
                ['label' => 'Remarks', 'now' => '', 'then' => 'New battery'],
            ]));

        $this->post(route('admin.assets.approvals.approve', $change))->assertSessionHasErrors('approval');
        $this->post(route('admin.assets.approvals.bulk-approve'), ['ids' => [$change->id]])->assertSessionHasErrors('approval');
        $this->assertSame(['Room 2', null], [$asset->fresh()->area, $asset->fresh()->remarks]);
        $this->assertSame('pending', $change->fresh()->status);

        $this->post(route('admin.assets.approvals.approve', $change), ['approve_anyway' => true])->assertSessionHasNoErrors();
        $this->assertSame(['Lobby', 'New battery'], [$asset->fresh()->area, $asset->fresh()->remarks]);
    }

    public function test_an_up_to_date_request_is_approved_as_before(): void
    {
        $asset = $this->asset();
        $this->travel(1)->minutes();
        $this->actingAs($this->itUser('IT Associate'))->put(route('admin.assets.update', $asset), $this->form($asset, ['remarks' => 'New battery']));
        $this->travel(1)->minutes();

        $this->actingAs($this->itUser('IT Supervisor'))->post(route('admin.assets.approvals.approve', AssetChangeRequest::firstOrFail()))->assertSessionHasNoErrors();
        $this->assertSame('New battery', $asset->fresh()->remarks);
    }

    public function test_two_requests_for_one_asset_in_a_bulk_approval_do_not_undo_each_other(): void
    {
        $asset = $this->asset();
        $associate = $this->itUser('IT Associate');
        $this->actingAs($associate)->put(route('admin.assets.update', $asset), $this->form($asset, ['remarks' => 'New battery']));
        $this->put(route('admin.assets.update', $asset), $this->form($asset, ['area' => 'Room 2']));
        $this->travel(1)->minutes();

        $this->actingAs($this->itUser('IT Supervisor'))->post(route('admin.assets.approvals.bulk-approve'), ['ids' => AssetChangeRequest::pluck('id')->all()])->assertSessionHasErrors('approval');
        $this->assertSame(['Lobby', 'New battery'], [$asset->fresh()->area, $asset->fresh()->remarks]);
        $this->assertSame(1, AssetChangeRequest::where('status', 'pending')->count());
    }

    public function test_saving_or_transferring_from_an_old_form_is_refused(): void
    {
        $asset = $this->asset();
        $old = $this->form($asset, ['remarks' => 'New battery']);
        $holder = User::factory()->create();
        $this->travel(1)->minutes();
        $asset->fresh()->update(['area' => 'Room 2']);
        $this->actingAs($this->itUser('IT Supervisor'));

        $this->put(route('admin.assets.update', $asset), $old)->assertSessionHasErrors('asset');
        $this->post(route('admin.assets.accountability', $asset), ['type' => 'individual', 'user_ids' => [$holder->id], 'updated_at' => $old['updated_at']])->assertSessionHasErrors('asset');
        $this->assertSame(['Room 2', null, null], [$asset->fresh()->area, $asset->fresh()->remarks, $asset->fresh()->user_id]);

        $this->put(route('admin.assets.update', $asset), $this->form($asset, ['remarks' => 'New battery']))->assertSessionHasNoErrors();
        $this->assertSame(['Room 2', 'New battery'], [$asset->fresh()->area, $asset->fresh()->remarks]);
    }

    public function test_the_approver_sees_the_old_details_also_after_approval(): void
    {
        $asset = $this->asset();
        $this->travel(1)->minutes();
        $this->actingAs($this->itUser('IT Associate'))->put(route('admin.assets.update', $asset), $this->form($asset, ['area' => 'Room 2']));
        $this->travel(1)->minutes();
        $expected = [['id' => $asset->id, 'asset_tag' => 'MKT-00001', 'name' => 'Laptop', 'changes' => [['label' => 'Area', 'now' => 'Lobby', 'then' => 'Room 2']]]];
        $this->actingAs($this->itUser('IT Supervisor'));
        $page = fn (string $list) => $this->get(route('admin.assets.approvals.index', $list === 'history' ? ['view' => 'history'] : []))->assertInertia(fn (AssertableInertia $page) => $page->where("{$list}.data.0.comparison", $expected));

        $page('requests');
        AssetChangeRequest::query()->update(['comparison' => null]); // sent before the old details were saved
        $page('requests');
        AssetChangeRequest::firstOrFail()->update(['comparison' => $expected]);

        $this->post(route('admin.assets.approvals.approve', AssetChangeRequest::firstOrFail()))->assertSessionHasNoErrors();
        $this->assertSame('Room 2', $asset->fresh()->area);
        $page('history');
    }

    public function test_a_shared_transfer_stops_when_the_team_changed_while_it_waited(): void
    {
        $person = fn (string $name, string $position) => User::factory()->create(['name' => $name, 'status' => 'Active', ...AssetTestPositions::team('Cashier', 'Makati', $position)]);
        $ana = $person('Ana', 'Cashier Team Leader');
        $person('Ben', 'Cashier Assistant');
        $person('Cara', 'Cashier Supervisor');
        $asset = $this->asset();
        $asset->update(['department' => 'Cashier']);
        // The form names the leader only, not the team.
        $this->actingAs($this->itUser('IT Associate'))->post(route('admin.assets.bulk-transfer'), ['ids' => [$asset->id], 'accountability_type' => 'shared', 'team_leader_id' => $ana->id])->assertSessionHasNoErrors();
        $change = AssetChangeRequest::sole();
        $this->actingAs($this->itUser('IT Supervisor'));
        $people = fn (array $expected) => $this->get(route('admin.assets.approvals.index'))->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.people.changes', $expected)->missing('requests.data.0.payload.team_at_request'));
        $people([]);

        $ana->update(['status' => 'Disabled']);
        $person('Dan', 'Cashier Assistant');
        $people([
            ['label' => 'No longer in the team', 'names' => 'Ana'],
            ['label' => 'New in the team', 'names' => 'Dan'],
            ['label' => 'Team leader', 'names' => 'Ana → Cara'],
        ]);
        $this->post(route('admin.assets.approvals.approve', $change))->assertSessionHasErrors('approval');
        $this->post(route('admin.assets.approvals.bulk-approve'), ['ids' => [$change->id]])->assertSessionHasErrors('approval');
        $this->assertSame('pending', $change->fresh()->status);

        $this->post(route('admin.assets.approvals.approve', $change), ['approve_anyway' => true])->assertSessionHasNoErrors();
        $this->assertSame(['Ben', 'Cara', 'Dan'], $asset->fresh()->accountableUsers->pluck('name')->sort()->values()->all());
    }

    public function test_a_change_to_an_asset_past_the_first_fifty_still_shows(): void
    {
        $assets = collect(range(1, 60))->map(fn (int $number) => $this->asset(sprintf('MKT-%05d', $number)));
        $person = User::factory()->create(['status' => 'Active']);
        $this->actingAs($this->itUser('IT Associate'))->post(route('admin.assets.bulk-transfer'), ['ids' => $assets->pluck('id')->all(), 'user_id' => $person->id, 'user_ids' => [$person->id], 'accountability_type' => 'individual'])->assertSessionHasNoErrors();
        $this->travel(5)->minutes();
        $assets->last()->update(['area' => 'Room 9']);

        $this->actingAs($this->itUser('IT Supervisor'))->get(route('admin.assets.approvals.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('requests.data.0.newer_total', 1)
            ->where('requests.data.0.newer_assets.0.asset_tag', 'MKT-00060')
            ->where('requests.data.0.asset_total', 60)
            ->has('requests.data.0.related_assets', 50));
    }

    public function test_only_requests_that_ask_for_the_same_thing_share_a_key(): void
    {
        [$one, $two, $three] = [$this->asset('MKT-1'), $this->asset('MKT-2'), $this->asset('MKT-3')];
        $one->update(['serial_no' => 'A1']);
        $this->travel(1)->minutes();
        $associate = $this->itUser('IT Associate');
        $send = function (User $user, Asset $asset, string $area) {
            $this->actingAs($user)->put(route('admin.assets.update', $asset), $this->form($asset, ['area' => $area]))->assertSessionHasNoErrors();

            return \App\Services\AssetChangeApprovalService::sameKey(AssetChangeRequest::latest('id')->first());
        };

        $key = $send($associate, $one, 'Room 2');
        $this->assertNotNull($key);
        $this->assertSame($key, $send($associate, $two, 'Room 2'));
        $this->assertNotSame($key, $send($associate, $three, 'Room 3'));
        $this->assertNotSame($key, $send($this->itUser('IT Intern'), $three, 'Room 2'));
        $this->assertNull(\App\Services\AssetChangeApprovalService::sameKey(new AssetChangeRequest(['action' => 'admin.assets.import', 'payload' => []])));
    }

    public function test_a_transfer_request_shows_who_was_and_who_will_be_accountable(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Cruz', 'status' => 'Active', ...AssetTestPositions::team('Cashier', 'Makati', 'Cashier Team Leader')]);
        $ben = User::factory()->create(['name' => 'Ben Reyes', 'status' => 'Active', ...AssetTestPositions::team('Cashier', 'Makati', 'Cashier Assistant')]);
        $asset = $this->asset();
        app(\App\Services\AssetAccountabilityService::class)->assign($asset, 'individual', [$ben->id], $ben->id, new \App\Support\AccountabilityContext(null, 'test'));

        $this->actingAs($this->itUser('IT Associate'))->post(route('admin.assets.accountability', $asset), [
            'type' => 'shared', 'team_leader_id' => $ana->id, 'excluded_user_ids' => [$ben->id], 'branch' => 'Makati', 'department' => 'Cashier',
        ])->assertSessionHasNoErrors();

        $this->assertSame([
            ['label' => 'Department', 'now' => '', 'then' => 'Cashier'],
            ['label' => 'Individual or shared', 'now' => 'Individual', 'then' => 'Shared'],
            ['label' => 'Accountable person', 'now' => 'Ben Reyes', 'then' => 'Ana Cruz'],
            ['label' => 'Not included', 'now' => '', 'then' => 'Ben Reyes'],
        ], AssetChangeRequest::firstOrFail()->comparison[0]['changes']);

        $this->travel(1)->minutes();
        $this->actingAs($this->itUser('IT Supervisor'))->post(route('admin.assets.approvals.approve', AssetChangeRequest::firstOrFail()), ['approve_anyway' => true])->assertSessionHasNoErrors();
        $this->assertSame(['Ana Cruz'], $asset->fresh()->accountableUsers->pluck('name')->all());
    }

    public function test_removing_people_counts_as_a_change_for_whoever_opened_the_asset_before(): void
    {
        $lea = User::factory()->create(['status' => 'Active', ...AssetTestPositions::team('Cashier', 'Makati', 'Cashier Team Leader')]);
        [$mia, $nina] = User::factory()->count(2)->create(['status' => 'Active', ...AssetTestPositions::team('Cashier', 'Makati', 'Cashier Assistant')])->all();
        $asset = $this->asset();
        $asset->update(['department' => 'Cashier']);
        app(\App\Services\AssetAccountabilityService::class)->assignTeam($asset, $lea->id, new \App\Support\AccountabilityContext(null, 'test'));
        $opened = $asset->fresh()->updated_at->toJSON();
        $this->travel(5)->minutes();
        $this->actingAs($this->itUser('IT Supervisor'));
        $save = fn (User $removed) => $this->post(route('admin.assets.accountability', $asset), ['type' => 'shared', 'team_leader_id' => $lea->id, 'excluded_user_ids' => [$removed->id], 'updated_at' => $opened]);

        $save($mia)->assertSessionHasNoErrors();
        $save($nina)->assertSessionHasErrors();
        $this->assertSame([$mia->id], \App\Services\AssetAccountabilityService::excludedIds($asset));
    }

    public function test_a_typed_name_is_part_of_the_comparison(): void
    {
        $asset = $this->asset();
        $asset->update(['assigned_personnel' => 'Old Name']);
        $this->actingAs($this->itUser('IT Associate'))->put(route('admin.assets.update', $asset), $this->form($asset, ['assigned_personnel' => 'New Name']))->assertSessionHasNoErrors();
        $this->post(route('admin.assets.unassign'), ['ids' => [$asset->id]])->assertSessionHasNoErrors();

        $changes = AssetChangeRequest::orderBy('id')->get()->map(fn ($change) => $change->comparison[0]['changes'])->all();
        $this->assertSame([
            [['label' => 'Accountable person', 'now' => 'Old Name', 'then' => 'New Name']],
            [['label' => 'Accountable person', 'now' => 'Old Name', 'then' => '']],
        ], $changes);
    }

    public function test_a_large_request_sends_only_the_first_assets_to_the_page(): void
    {
        $ids = collect(range(1, 60))->map(fn ($number) => $this->asset(sprintf('MKT-%05d', $number))->id)->all();
        $this->actingAs($this->itUser('IT Associate'))->post(route('admin.assets.bulk-transfer'), ['ids' => $ids, 'department' => 'Cashier'])->assertSessionHasNoErrors();

        // Saved for what the page shows only: thousands would not fit in one database save. The request keeps all 60.
        $this->assertCount(50, AssetChangeRequest::firstOrFail()->comparison);
        $this->assertCount(60, AssetChangeRequest::firstOrFail()->payload['ids']);
        $this->actingAs($this->itUser('IT Supervisor'))->get(route('admin.assets.approvals.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('requests.data.0.comparison', 50)->has('requests.data.0.related_assets', 50)->where('requests.data.0.asset_total', 60));
    }
}
