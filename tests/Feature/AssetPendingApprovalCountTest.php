<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetApprovalDelegation;
use App\Models\AssetChangeRequest;
use App\Models\AssetPhotoSubmission;
use App\Models\AssetStaffRequest;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** The number beside Asset Approvals in the menu: what the signed-in person can approve right now. */
class AssetPendingApprovalCountTest extends TestCase
{
    use RefreshDatabase;

    private function itUser(string $role): User
    {
        return User::factory()->create([
            'department_id' => Department::firstOrCreate(['name' => 'IT'])->id,
            'role_id' => Role::firstOrCreate(['name' => $role])->id,
            'position_id' => AssetTestPositions::idFor($role),
        ]);
    }

    private function change(User $requester, string $status = 'pending'): AssetChangeRequest
    {
        return AssetChangeRequest::create(['requested_by' => $requester->id, 'action' => 'admin.assets.update', 'summary' => 'Edit asset', 'payload' => [], 'status' => $status]);
    }

    private function photo(User $submitter, string $status = 'pending'): AssetPhotoSubmission
    {
        return AssetPhotoSubmission::create(['submission_type' => 'new_asset', 'submitted_by' => $submitter->id, 'temporary_path' => 'x.jpg', 'status' => $status]);
    }

    private function staffRequest(string $status = 'open'): AssetStaffRequest
    {
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'MKT-'.uniqid(), 'condition' => 'Good']);

        return AssetStaffRequest::create(['asset_id' => $asset->id, 'user_id' => User::factory()->create()->id, 'kind' => 'issue', 'description' => 'Broken', 'status' => $status]);
    }

    private function assertMenuCount(int $expected, User $user, string $route = 'admin.assets.approvals.index'): void
    {
        $this->actingAs($user->fresh())->get(route($route))->assertOk()
            ->assertInertia(fn ($page) => $page->where('pendingAssetApprovals', $expected)->etc());
    }

    public function test_the_supervisor_sees_every_waiting_change_photo_and_staff_request(): void
    {
        $supervisor = $this->itUser('IT Supervisor');
        $associate = $this->itUser('IT Associate');
        $this->change($associate);
        $this->change($associate);
        $this->change($associate, 'approved');
        $this->photo($associate);
        $this->photo($associate, 'rejected');
        $this->staffRequest();
        $this->staffRequest('resolved');

        $this->assertMenuCount(4, $supervisor);
        $this->assertMenuCount(4, $supervisor, 'admin.assets.history');
    }

    public function test_the_count_drops_once_a_request_is_decided(): void
    {
        $supervisor = $this->itUser('IT Supervisor');
        $change = $this->change($this->itUser('IT Associate'));
        $this->assertMenuCount(1, $supervisor);

        $this->actingAs($supervisor)->post(route('admin.assets.approvals.reject', $change), ['note' => 'Not needed'])->assertSessionHasNoErrors();

        $this->assertMenuCount(0, $supervisor);
    }

    public function test_an_associate_sees_only_what_was_handed_to_them_not_their_own_requests(): void
    {
        $supervisor = $this->itUser('IT Supervisor');
        $associate = $this->itUser('IT Associate');
        $this->change($associate);
        $this->photo($associate);
        $this->staffRequest();
        $this->assertMenuCount(0, $associate);

        foreach (['change' => $this->change($supervisor), 'photo' => $this->photo($supervisor), 'staff' => $this->staffRequest()] as $type => $task) {
            $this->actingAs($supervisor)->post(route('admin.assets.approvals.handoffs.store'), ['type' => $type, 'id' => $task->id, 'to_user_id' => $associate->id])->assertSessionHasNoErrors();
        }

        $this->assertMenuCount(3, $associate);
    }

    public function test_a_temporary_delegate_sees_the_whole_queue(): void
    {
        $supervisor = $this->itUser('IT Supervisor');
        $associate = $this->itUser('IT Associate');
        $this->change($supervisor);
        $this->photo($supervisor);
        AssetApprovalDelegation::create(['supervisor_id' => $supervisor->id, 'associate_id' => $associate->id, 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);

        $this->assertMenuCount(2, $associate);
    }

    public function test_nothing_is_counted_outside_asset_pages(): void
    {
        $supervisor = $this->itUser('IT Supervisor');
        $this->change($supervisor);

        $this->actingAs($supervisor)->get(route('profile.edit'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('pendingAssetApprovals', 0)->etc());
    }
}
