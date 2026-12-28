<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\AssetPhotoSubmission;
use App\Models\Role;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Services\AssetChangeApprovalService;
use App\Services\OneDriveAssetPhotoService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** The Accountability Type field of the Edit Asset form. */
class AssetEditAccountabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $leader;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->leader = $this->staff('Lea Leader', 'Cashier Team Leader');
        $this->member = $this->staff('Mia Member');
    }

    private function staff(string $name, string $position = 'Cashier Assistant', string $department = 'Cashier'): User
    {
        return User::factory()->create(['name' => $name, 'status' => 'Active', ...AssetTestPositions::team($department, 'Makati', $position)]);
    }

    private function as(string $position): User
    {
        $user = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'Admin'])->id, 'position_id' => AssetTestPositions::idFor($position)]);
        $this->actingAs($user);

        return $user;
    }

    private function asset(array $values = []): Asset
    {
        return Asset::create($values + ['name' => 'Rug', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati', 'department' => 'Cashier', 'condition' => 'Good', 'asset_status' => 'Assigned', 'qty' => 1]);
    }

    private function share(Asset $asset, array $excluded = []): Asset
    {
        app(AssetAccountabilityService::class)->assignTeam($asset, null, new AccountabilityContext(null, 'test'), $excluded);

        return $asset->fresh();
    }

    private function edit(Asset $asset, array $changes)
    {
        return $this->put(route('admin.assets.update', $asset), $changes + [
            ...$asset->only(['name', 'asset_tag', 'condition', 'asset_status', 'branch', 'department', 'user_id', 'accountability_type', 'qty']),
        ]);
    }

    private function holders(Asset $asset): array
    {
        return $asset->fresh()->accountableUsers->pluck('name')->sort()->values()->all();
    }

    public function test_an_asset_nobody_holds_can_be_shared_from_the_edit_form(): void
    {
        $this->as('Admin');
        $asset = $this->asset();

        $this->edit($asset, ['changes_accountability' => true, 'accountability_type' => 'shared', 'team_leader_id' => $this->leader->id, 'color' => 'Red'])->assertSessionHasNoErrors();

        $this->assertSame(['Lea Leader', 'Mia Member'], $this->holders($asset));
        $this->assertSame(['shared', $this->leader->id, 'Red'], array_values($asset->fresh()->only(['accountability_type', 'user_id', 'color'])));
    }

    public function test_other_edits_leave_the_holder_and_status_alone(): void
    {
        $this->as('Admin');
        $asset = $this->asset(['assigned_personnel' => 'Old Name']);
        $this->edit($asset, ['color' => 'Red', 'accountability_type' => 'shared'])->assertSessionHasNoErrors();
        $this->assertSame(['Assigned', 'Old Name', null], array_values($asset->fresh()->only(['asset_status', 'assigned_personnel', 'user_id'])));
        $this->assertSame('individual', $asset->fresh()->accountability_type ?: 'individual');

        // A disabled person stays on a shared asset until IT clears it.
        $shared = $this->share($this->asset(['asset_tag' => 'MKT-00002']));
        $this->member->update(['status' => 'Disabled']);
        $this->edit($shared, ['color' => 'Red'])->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader', 'Mia Member'], $this->holders($shared));
    }

    public function test_a_shared_asset_can_go_to_one_person_but_not_to_nobody(): void
    {
        $this->as('Admin');
        $asset = $this->share($this->asset());

        $this->edit($asset, ['changes_accountability' => true, 'accountability_type' => 'individual', 'user_id' => ''])->assertSessionHasErrors('user_id');
        $this->assertCount(2, $this->holders($asset));

        // The person already shown on the shared asset counts too.
        $this->edit($asset, ['changes_accountability' => true, 'accountability_type' => 'individual', 'user_id' => $this->leader->id])->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader'], $this->holders($asset));
        $this->assertSame('individual', $asset->fresh()->accountability_type);
    }

    public function test_a_department_without_staff_is_refused_and_nothing_is_saved(): void
    {
        $this->as('Admin');
        $asset = $this->asset(['department' => 'Shared']);

        $this->edit($asset, ['changes_accountability' => true, 'accountability_type' => 'shared', 'color' => 'Red'])->assertSessionHasErrors('user_ids');

        $this->assertNull($asset->fresh()->color);
        $this->assertSame([], $this->holders($asset));
    }

    public function test_people_left_out_are_kept_until_the_list_was_loaded(): void
    {
        $this->as('Admin');
        $asset = $this->share($this->asset(), [$this->member->id]);
        $change = ['changes_accountability' => true, 'accountability_type' => 'shared', 'team_leader_id' => $this->leader->id];

        $this->edit($asset, $change + ['excluded_user_ids' => null])->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader'], $this->holders($asset));

        // A form with files leaves an empty list out.
        $this->edit($asset->fresh(), $change)->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader', 'Mia Member'], $this->holders($asset));
    }

    public function test_changing_the_type_needs_the_right_to_assign(): void
    {
        $this->actingAs($this->staff('Ivy Inventory', 'Inventory Assistant', 'Inventory'));
        $asset = $this->asset();

        $this->edit($asset, ['changes_accountability' => true, 'accountability_type' => 'shared'])->assertForbidden();
        $this->edit($asset, ['color' => 'Red'])->assertSessionHasNoErrors();
        $this->assertSame(1, AssetChangeRequest::count());
    }

    public function test_the_approver_sees_the_change_and_approving_shares_the_asset(): void
    {
        $this->as('IT Associate');
        $asset = $this->asset();
        $this->edit($asset, ['changes_accountability' => true, 'accountability_type' => 'shared', 'team_leader_id' => $this->leader->id])->assertSessionHasNoErrors();

        $change = AssetChangeRequest::sole();
        $this->assertSame([], $this->holders($asset));
        $this->assertSame(['Individual or shared', 'Accountable person'], array_column($change->comparison[0]['changes'], 'label'));
        $this->assertSame(['Lea Leader', 'Mia Member'], collect(AssetChangeApprovalService::people($change)['team'])->sort()->values()->all());

        app(AssetChangeApprovalService::class)->apply($change, $this->as('Admin'));
        $this->assertSame(['Lea Leader', 'Mia Member'], $this->holders($asset));
    }

    public function test_a_photo_sent_with_the_change_applies_it_when_the_photo_is_approved(): void
    {
        Storage::fake('local');
        config(['services.onedrive.enabled' => true]);
        $this->mock(OneDriveAssetPhotoService::class)->shouldReceive('upload')->andReturn(['item_id' => 'x', 'url' => 'https://example.test/x']);
        // May edit but not approve photos, so this one waits.
        $this->actingAs($this->staff('Pres', 'President', 'Executive'));
        $asset = $this->asset();

        $this->edit($asset, [
            'changes_accountability' => true, 'accountability_type' => 'shared', 'team_leader_id' => $this->leader->id,
            'color' => 'Red', 'image' => UploadedFile::fake()->image('rug.jpg'),
        ])->assertSessionHasNoErrors();
        $this->assertSame([], $this->holders($asset));

        $this->as('Admin');
        $this->patch(route('asset-photos.decide', AssetPhotoSubmission::sole()), ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame(['Lea Leader', 'Mia Member'], $this->holders($asset));
        $this->assertSame('Red', $asset->fresh()->color);
    }

    public function test_someone_who_may_edit_and_assign_can_load_the_team(): void
    {
        $this->as('IT Associate');
        $this->getJson(route('admin.assets.shared-team', ['branch' => 'Makati', 'department' => 'Cashier']))->assertOk()->assertJsonCount(2, 'members');
    }
}
