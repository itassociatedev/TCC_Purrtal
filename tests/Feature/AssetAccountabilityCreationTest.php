<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetApprovalDelegation;
use App\Models\AssetChangeRequest;
use App\Models\AssetImportBatch;
use App\Models\AssetPhotoSubmission;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use App\Notifications\AssetReviewFeedback;
use App\Services\OneDriveAssetPhotoService;
use App\Support\AssetAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AssetAccountabilityCreationTest extends TestCase
{
    use RefreshDatabase;

    private function positionNamed(string $name): Position
    {
        $department = Department::firstOrCreate(['name' => 'Positions']);

        return Position::firstOrCreate(['name' => $name], ['department_id' => $department->id]);
    }

    private function adminUser(): User
    {
        // Asset tiers come from positions; the IT Team Leader has every asset permission.
        $position = $this->positionNamed('IT Team Leader');

        return User::factory()->create(['position_id' => $position->id]);
    }

    public function test_it_intern_can_preview_an_asset_tag(): void
    {
        $it = Department::create(['name' => 'IT']);
        $role = $this->positionNamed('IT Intern');
        $intern = User::factory()->create([
            'department_id' => $it->id,
            'position_id' => $role->id,
        ]);

        $this->actingAs($intern)
            ->getJson(route('admin.assets.next-tag', ['branch' => 'Makati', 'count' => 1]))
            ->assertOk()
            ->assertJsonPath('code', 'MKT')
            ->assertJsonPath('tags.0', 'MKT-00001');
    }

    public function test_asset_photo_selector_marks_assets_with_existing_or_pending_photos(): void
    {
        $admin = $this->adminUser();
        $available = Asset::create(['name' => 'No photo', 'asset_tag' => 'GH-00001']);
        $pending = Asset::create(['name' => 'Pending photo', 'asset_tag' => 'GH-00002']);
        $existing = Asset::create([
            'name' => 'Existing photo',
            'asset_tag' => 'GH-00003',
            'image_path' => 'asset-photos/existing.jpg',
        ]);
        $approved = Asset::create(['name' => 'Approved photo', 'asset_tag' => 'GH-00004']);

        AssetPhotoSubmission::create([
            'asset_id' => $pending->id,
            'submitted_by' => $admin->id,
            'temporary_path' => 'asset-photos/pending/pending.jpg',
            'status' => 'pending',
        ]);
        AssetPhotoSubmission::create([
            'asset_id' => $approved->id,
            'submitted_by' => $admin->id,
            'temporary_path' => '',
            'status' => 'approved',
            'onedrive_item_id' => 'approved-photo',
        ]);

        $this->actingAs($admin)->get(route('admin.assets.entry'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/AssetEntry')
                ->where('assets.0.has_pending_photo', false)
                ->where('assets.0.has_approved_photo', false)
                ->where('assets.1.has_pending_photo', true)
                ->where('assets.2.image_path', $existing->image_path)
                ->where('assets.3.has_approved_photo', true)
                ->where('assets.0.id', $available->id));
    }

    public function test_it_associate_asset_creation_waits_for_supervisor_approval(): void
    {
        $it = Department::create(['name' => 'IT']);
        $associateRole = $this->positionNamed('IT Associate');
        $supervisorRole = $this->positionNamed('IT Team Leader');
        $associate = User::factory()->create(['department_id' => $it->id, 'position_id' => $associateRole->id]);
        $supervisor = User::factory()->create(['department_id' => $it->id, 'position_id' => $supervisorRole->id]);

        $this->actingAs($associate)->post(route('admin.assets.store'), [
            'name' => 'Approval Queue Asset',
            'branch' => 'Makati',
            'condition' => 'Good',
            'asset_status' => 'New',
        ])->assertSessionHasNoErrors();

        $change = AssetChangeRequest::where('requested_by', $associate->id)->firstOrFail();
        $this->assertSame('pending', $change->status);
        $this->assertDatabaseMissing('assets', ['name' => 'Approval Queue Asset']);

        $this->actingAs($supervisor)
            ->post(route('admin.assets.approvals.approve', $change))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('assets', ['name' => 'Approval Queue Asset']);
        $this->assertDatabaseHas('asset_change_requests', [
            'id' => $change->id,
            'status' => 'approved',
            'reviewed_by' => $supervisor->id,
        ]);
    }

    public function test_rejected_asset_change_requires_feedback_and_notifies_requester(): void
    {
        $it = Department::create(['name' => 'IT']);
        $associateRole = $this->positionNamed('IT Associate');
        $supervisorRole = $this->positionNamed('IT Team Leader');
        $associate = User::factory()->create(['department_id' => $it->id, 'position_id' => $associateRole->id]);
        $supervisor = User::factory()->create(['department_id' => $it->id, 'position_id' => $supervisorRole->id]);

        $this->actingAs($associate)->post(route('admin.assets.store'), [
            'name' => 'Rejected Asset Request',
            'branch' => 'Makati',
            'condition' => 'Good',
            'asset_status' => 'New',
        ])->assertSessionHasNoErrors();
        $change = AssetChangeRequest::where('requested_by', $associate->id)->firstOrFail();

        Notification::fake();
        $this->actingAs($supervisor)
            ->post(route('admin.assets.approvals.reject', $change), ['note' => ''])
            ->assertSessionHasErrors('note');
        $this->assertSame('pending', $change->fresh()->status);

        $this->post(route('admin.assets.approvals.reject', $change), ['note' => 'Please attach the purchase record.'])
            ->assertSessionHasNoErrors();

        Notification::assertSentTo($associate, AssetReviewFeedback::class, function (AssetReviewFeedback $notification) use ($associate) {
            $data = $notification->toArray($associate);

            return str_contains($data['details'], 'Please attach the purchase record.')
                && str_contains($data['action_url'], 'view=mine');
        });
        $this->assertSame('rejected', $change->fresh()->status);

        $this->actingAs($associate)->get(route('admin.assets.approvals.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/AssetApprovals')
                ->has('requests.data', 0)
                ->where('myRequests', null)
                ->where('history', null));
        $this->get(route('admin.assets.approvals.index', ['view' => 'mine']))->assertInertia(fn ($page) => $page
            ->has('myRequests.data', 1)
            ->where('myRequests.data.0.id', $change->id)
            ->where('myRequests.data.0.status', 'rejected'));
        $this->get(route('admin.assets.approvals.index', ['view' => 'history']))->assertInertia(fn ($page) => $page
            ->has('history.data', 1)
            ->where('history.data.0.status', 'rejected'));
    }

    public function test_delegated_associate_can_approve_their_own_asset_change(): void
    {
        $it = Department::create(['name' => 'IT']);
        $associateRole = $this->positionNamed('IT Associate');
        $supervisorRole = $this->positionNamed('IT Team Leader');
        $associate = User::factory()->create(['department_id' => $it->id, 'position_id' => $associateRole->id]);
        $supervisor = User::factory()->create(['department_id' => $it->id, 'position_id' => $supervisorRole->id]);

        $this->actingAs($associate)->post(route('admin.assets.store'), [
            'name' => 'Delegated Approval Asset',
            'branch' => 'Makati',
            'condition' => 'Good',
            'asset_status' => 'New',
        ])->assertSessionHasNoErrors();
        $change = AssetChangeRequest::where('requested_by', $associate->id)->firstOrFail();

        AssetApprovalDelegation::create([
            'supervisor_id' => $supervisor->id,
            'associate_id' => $associate->id,
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addHour(),
        ]);

        $this->actingAs($associate)
            ->post(route('admin.assets.approvals.approve', $change))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('assets', ['name' => 'Delegated Approval Asset']);
        $this->assertDatabaseHas('asset_change_requests', [
            'id' => $change->id,
            'status' => 'approved',
            'reviewed_by' => $associate->id,
            'approved_for_id' => $supervisor->id,
        ]);

        $this->actingAs($supervisor)->get(route('admin.assets.approvals.index', ['view' => 'history']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/AssetApprovals')
                ->where('pendingTotal', 0)
                ->has('history.data', 1)
                ->where('history.data.0.status', 'approved'));
    }

    public function test_saved_import_reversal_approval_resolves_the_batch_not_an_asset(): void
    {
        $supervisorRole = $this->positionNamed('IT Team Leader');
        $supervisor = User::factory()->create(['position_id' => $supervisorRole->id]);
        $workbook = 'saved workbook contents';
        Storage::fake('local');
        Storage::disk('local')->put('saved-imports/masterlist.xlsx', $workbook);

        $batch = AssetImportBatch::create([
            'uploaded_by' => $supervisor->id,
            'original_filename' => 'masterlist.xlsx',
            'stored_path' => 'saved-imports/masterlist.xlsx',
            'file_hash' => hash('sha256', $workbook),
            'status' => 'completed',
        ]);
        $change = AssetChangeRequest::create([
            'requested_by' => $supervisor->id,
            'action' => 'admin.assets.import-batches.reverse',
            'target_id' => $batch->id,
            'summary' => 'Reverse saved import: masterlist.xlsx',
            'status' => 'pending',
        ]);

        $archive = \Mockery::mock(OneDriveAssetPhotoService::class);
        $archive->shouldReceive('archiveMasterlist')->once()->andReturn(['item_id' => 'archive-item']);
        $this->app->instance(OneDriveAssetPhotoService::class, $archive);

        $this->actingAs($supervisor)
            ->post(route('admin.assets.approvals.approve', $change))
            ->assertSessionHasNoErrors();

        $this->assertSame('reversed', $batch->fresh()->status);
        $this->assertSame('approved', $change->fresh()->status);
    }

    public function test_it_supervisor_manages_it_associate_and_intern_delegations_and_the_evp_cannot(): void
    {
        $it = Department::create(['name' => 'IT']);
        $associateRole = $this->positionNamed('IT Associate');
        $internRole = $this->positionNamed('IT Intern');
        $evpRole = $this->positionNamed('Executive Vice President');
        $associate = User::factory()->create([
            'name' => 'Alice Associate',
            'department_id' => $it->id,
            'position_id' => $associateRole->id,
        ]);
        $intern = User::factory()->create([
            'name' => 'Bob Intern',
            'department_id' => $it->id,
            'position_id' => $internRole->id,
        ]);
        $evp = User::factory()->create(['position_id' => $evpRole->id]);
        $this->assertTrue(AssetAccess::canApprove($evp));
        $this->assertFalse(AssetAccess::canManageAssetDelegations($evp));
        $this->actingAs($evp)->post(route('admin.assets.approvals.delegations.store'), [
            'associate_id' => $associate->id,
            'starts_at' => now()->subMinute()->format('Y-m-d H:i:s'),
            'ends_at' => now()->addHour()->format('Y-m-d H:i:s'),
        ])->assertForbidden();
        $evp = User::factory()->create(['position_id' => $this->positionNamed('IT Team Leader')->id]);

        $this->actingAs($evp)->get(route('admin.assets.approvals.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/AssetApprovals')
                ->has('associates', 2)
                ->where('associates.1.id', $intern->id));

        $this->actingAs($evp)->post(route('admin.assets.approvals.delegations.store'), [
            'associate_id' => $associate->id,
            'starts_at' => now()->subMinute()->format('Y-m-d H:i:s'),
            'ends_at' => now()->addHour()->format('Y-m-d H:i:s'),
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('asset_approval_delegations', [
            'supervisor_id' => $evp->id,
            'associate_id' => $associate->id,
        ]);

        $this->actingAs($evp)->post(route('admin.assets.approvals.delegations.store'), [
            'associate_id' => $intern->id,
            'starts_at' => now()->subMinute()->format('Y-m-d H:i:s'),
            'ends_at' => now()->addHour()->format('Y-m-d H:i:s'),
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('asset_approval_delegations', [
            'supervisor_id' => $evp->id,
            'associate_id' => $intern->id,
        ]);
    }

    public function test_non_delegated_associate_can_view_but_not_decide_photo_reviews(): void
    {
        $admin = $this->adminUser();
        $this->actingAs($admin)->post(route('admin.assets.store'), [
            'name' => 'Photo Queue Asset',
            'branch' => 'Makati',
            'condition' => 'Good',
            'asset_status' => 'New',
        ])->assertSessionHasNoErrors();
        $asset = Asset::where('name', 'Photo Queue Asset')->firstOrFail();

        $it = Department::create(['name' => 'IT']);
        $associateRole = $this->positionNamed('IT Associate');
        $associate = User::factory()->create(['department_id' => $it->id, 'position_id' => $associateRole->id]);
        $submission = AssetPhotoSubmission::create([
            'asset_id' => $asset->id,
            'submission_type' => 'photo_update',
            'submitted_by' => $associate->id,
            'temporary_path' => 'pending-photo.jpg',
        ]);

        $this->actingAs($associate)->get(route('asset-photo-review.index'))
            ->assertRedirect(route('admin.assets.approvals.index', ['tab' => 'photos']));
        $this->get(route('asset-photos.capture'))
            ->assertRedirect(route('admin.assets.entry'));
        $this->post(route('asset-photo-review.decide', $submission), [
            'decision' => 'approved',
        ])->assertForbidden();
    }

    public function test_rejected_photo_requires_feedback_and_notifies_submitter(): void
    {
        $admin = $this->adminUser();
        $this->actingAs($admin)->post(route('admin.assets.store'), [
            'name' => 'Photo Feedback Asset',
            'branch' => 'Makati',
            'condition' => 'Good',
            'asset_status' => 'New',
        ])->assertSessionHasNoErrors();
        $asset = Asset::where('name', 'Photo Feedback Asset')->firstOrFail();

        $it = Department::create(['name' => 'IT']);
        $associateRole = $this->positionNamed('IT Associate');
        $supervisorRole = $this->positionNamed('IT Team Leader');
        $associate = User::factory()->create(['department_id' => $it->id, 'position_id' => $associateRole->id]);
        $supervisor = User::factory()->create(['department_id' => $it->id, 'position_id' => $supervisorRole->id]);
        $submission = AssetPhotoSubmission::create([
            'asset_id' => $asset->id,
            'submission_type' => 'photo_update',
            'submitted_by' => $associate->id,
            'temporary_path' => '',
        ]);

        Notification::fake();
        $this->actingAs($supervisor)
            ->post(route('asset-photo-review.decide', $submission), ['decision' => 'rejected'])
            ->assertSessionHasErrors('reason');
        $this->assertSame('pending', $submission->fresh()->status);

        $this->post(route('asset-photo-review.decide', $submission), [
            'decision' => 'rejected',
            'reason' => 'Please take a clear photo of the asset tag.',
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo($associate, AssetReviewFeedback::class, function (AssetReviewFeedback $notification) use ($associate) {
            $data = $notification->toArray($associate);

            return str_contains($data['details'], 'Please take a clear photo of the asset tag.')
                && $data['action_url'] === route('admin.assets.entry');
        });
        $this->assertSame('rejected', $submission->fresh()->status);
    }

    public function test_delegated_associate_can_review_photo_on_behalf_of_supervisor(): void
    {
        Storage::fake('local');
        config(['services.onedrive.enabled' => true]);
        $admin = $this->adminUser();
        $this->actingAs($admin)->post(route('admin.assets.store'), [
            'name' => 'Delegated Photo Asset',
            'branch' => 'Makati',
            'condition' => 'Good',
            'asset_status' => 'New',
        ])->assertSessionHasNoErrors();
        $asset = Asset::where('name', 'Delegated Photo Asset')->firstOrFail();

        $it = Department::create(['name' => 'IT']);
        $associateRole = $this->positionNamed('IT Associate');
        $supervisorRole = $this->positionNamed('IT Team Leader');
        $associate = User::factory()->create(['department_id' => $it->id, 'position_id' => $associateRole->id]);
        $supervisor = User::factory()->create(['department_id' => $it->id, 'position_id' => $supervisorRole->id]);
        $upload = \Mockery::mock(OneDriveAssetPhotoService::class);
        $upload->shouldReceive('upload')->once()->andReturn([
            'item_id' => 'delegated-onedrive-item',
            'url' => 'https://example.test/delegated-asset-photo',
        ]);
        $this->app->instance(OneDriveAssetPhotoService::class, $upload);

        // Sent before the delegation starts, so it waits.
        $this->actingAs($associate)->post(route('asset-photo-review.submit'), [
            'asset_id' => $asset->id,
            'photo' => UploadedFile::fake()->image('asset.jpg', 10, 10),
        ])->assertSessionHasNoErrors();
        $submission = AssetPhotoSubmission::where('asset_id', $asset->id)->firstOrFail();

        AssetApprovalDelegation::create([
            'supervisor_id' => $supervisor->id,
            'associate_id' => $associate->id,
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addHour(),
        ]);

        // Without internet the photo stays pending and is not lost.
        $offline = \Mockery::mock(OneDriveAssetPhotoService::class);
        $offline->shouldReceive('upload')->once()->andThrow(new \Illuminate\Http\Client\ConnectionException('Could not resolve host'));
        $this->app->instance(OneDriveAssetPhotoService::class, $offline);
        $this->actingAs($associate)
            ->post(route('asset-photo-review.decide', $submission), ['decision' => 'approved'])
            ->assertSessionHasErrors(['photo' => 'OneDrive cannot be reached. The photo is safe here and stays pending. Approve it again when the internet is back.']);
        $this->assertSame('pending', $submission->fresh()->status);
        Storage::disk('local')->assertExists($submission->temporary_path);
        $this->app->instance(OneDriveAssetPhotoService::class, $upload);

        $this->actingAs($associate)
            ->post(route('asset-photo-review.decide', $submission), ['decision' => 'approved'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('asset_photo_submissions', [
            'id' => $submission->id,
            'status' => 'approved',
            'reviewed_by' => $associate->id,
            'reviewed_on_behalf_of_id' => $supervisor->id,
        ]);
        // Nobody needs a message about a photo they approved themselves.
        $this->assertSame(0, $associate->notifications()->count());
    }


    public function test_personal_asset_creation_syncs_the_primary_employee_to_the_accountability_pivot(): void
    {
        $admin = $this->adminUser();
        $employee = User::factory()->create(['name' => 'Personal Employee']);

        $this->actingAs($admin)->post(route('admin.assets.store'), [
            'name' => 'Personal Asset',
            'branch' => 'Makati',
            'condition' => 'Good',
            'asset_status' => 'New',
            'accountability_type' => 'individual',
            'user_id' => $employee->id,
        ])->assertSessionHasNoErrors();

        $asset = Asset::where('name', 'Personal Asset')->firstOrFail();
        $this->assertSame('individual', $asset->accountability_type);
        $this->assertSame($employee->id, $asset->user_id);
        $this->assertSame('Personal Employee', $asset->assigned_personnel);
        $this->assertDatabaseHas('asset_user', [
            'asset_id' => $asset->id,
            'user_id' => $employee->id,
            'accountability_type' => 'individual',
            'is_team_leader' => false,
        ]);
    }

    public function test_shared_asset_creation_syncs_the_whole_team_and_the_team_leader(): void
    {
        $admin = $this->adminUser();
        $employee = User::factory()->create(['name' => 'Shared Employee', ...\Tests\Support\AssetTestPositions::team('Cashier', 'Makati', 'Cashier Assistant')]);
        $leader = User::factory()->create(['name' => 'Shared Team Leader', ...\Tests\Support\AssetTestPositions::team('Cashier', 'Makati', 'Cashier Team Leader')]);

        $this->actingAs($admin)->post(route('admin.assets.store'), [
            'name' => 'Shared Asset',
            'branch' => 'Makati',
            'department' => 'Cashier',
            'condition' => 'Good',
            'asset_status' => 'New',
            'accountability_type' => 'shared',
            'user_ids' => [$employee->id, $leader->id],
            'team_leader_id' => $leader->id,
        ])->assertSessionHasNoErrors();

        $asset = Asset::where('name', 'Shared Asset')->firstOrFail();
        $this->assertSame('shared', $asset->accountability_type);
        $this->assertSame($leader->id, $asset->user_id);
        $this->assertSame('Shared Team Leader', $asset->assigned_personnel);
        $this->assertDatabaseHas('asset_user', [
            'asset_id' => $asset->id,
            'user_id' => $employee->id,
            'accountability_type' => 'shared',
            'is_team_leader' => false,
        ]);
        $this->assertDatabaseHas('asset_user', [
            'asset_id' => $asset->id,
            'user_id' => $leader->id,
            'accountability_type' => 'shared',
            'is_team_leader' => true,
        ]);
    }

    public function test_photo_review_creates_a_shared_asset_with_its_pending_accountability_assignments(): void
    {
        Storage::fake('local');
        config(['services.onedrive.enabled' => true]);

        $admin = $this->adminUser();
        $employee = User::factory()->create(['name' => 'Pending Shared Employee', ...\Tests\Support\AssetTestPositions::team('Cashier', 'Makati', 'Cashier Assistant')]);
        $leader = User::factory()->create(['name' => 'Pending Shared Leader', ...\Tests\Support\AssetTestPositions::team('Cashier', 'Makati', 'Cashier Team Leader')]);
        $it = Department::create(['name' => 'IT']);
        $reviewerRole = $this->positionNamed('IT Team Leader');
        $reviewer = User::factory()->create(['department_id' => $it->id, 'position_id' => $reviewerRole->id]);

        $this->actingAs($admin)->post(route('admin.assets.store'), [
            'name' => 'Photo Review Shared Asset',
            'branch' => 'Makati',
            'department' => 'Cashier',
            'condition' => 'Good',
            'asset_status' => 'New',
            'accountability_type' => 'shared',
            'user_ids' => [$employee->id, $leader->id],
            'team_leader_id' => $leader->id,
            'image' => UploadedFile::fake()->image('asset.png', 10, 10),
        ])->assertSessionHasNoErrors();

        $submission = AssetPhotoSubmission::where('submission_type', 'new_asset')->firstOrFail();
        $this->assertSame(
            [$employee->id, $leader->id],
            $submission->asset_data['_accountability']['user_ids']
        );

        $upload = \Mockery::mock(OneDriveAssetPhotoService::class);
        $upload->shouldReceive('upload')->once()->andReturn([
            'item_id' => 'onedrive-item',
            'url' => 'https://example.test/asset-photo',
        ]);
        $this->app->instance(OneDriveAssetPhotoService::class, $upload);

        $this->actingAs($reviewer)->post(route('asset-photo-review.decide', $submission), [
            'decision' => 'approved',
        ])->assertSessionHasNoErrors();

        $asset = Asset::where('name', 'Photo Review Shared Asset')->firstOrFail();
        $this->assertDatabaseHas('asset_user', [
            'asset_id' => $asset->id,
            'user_id' => $employee->id,
            'accountability_type' => 'shared',
            'is_team_leader' => false,
        ]);
        $this->assertDatabaseHas('asset_user', [
            'asset_id' => $asset->id,
            'user_id' => $leader->id,
            'accountability_type' => 'shared',
            'is_team_leader' => true,
        ]);
    }
}
