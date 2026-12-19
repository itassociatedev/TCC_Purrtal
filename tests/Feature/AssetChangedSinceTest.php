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
}
