<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetApprovalDelegation;
use App\Models\AssetChangeRequest;
use App\Models\AssetPhotoSubmission;
use App\Models\Position;
use App\Models\User;
use App\Services\OneDriveAssetPhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** Photos of the IT Supervisor, and of a delegate while the delegation lasts, are saved at once. Everyone else waits. */
class AssetDirectPhotoTest extends TestCase
{
    use RefreshDatabase;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.onedrive.enabled' => true]);
        $this->asset = Asset::create(['name' => 'Chair', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 1, 'unit_value' => 0]);
    }

    private function signInAs(string $position): User
    {
        $departmentId = Position::find(AssetTestPositions::idFor('IT Supervisor'))->department_id;
        $user = User::factory()->create(['position_id' => Position::firstOrCreate(['name' => $position], ['department_id' => $departmentId])->id]);
        $this->actingAs($user);

        return $user;
    }

    private function oneDrive(int $uploads, bool $down = false): void
    {
        $drive = \Mockery::mock(OneDriveAssetPhotoService::class);
        $upload = $drive->shouldReceive('upload')->times($uploads);
        $down ? $upload->andThrow(new \RuntimeException('no answer')) : $upload->andReturnUsing(fn ($asset, $contents, $mime, $extension, $id) => ['item_id' => "item-{$id}", 'url' => 'https://example.test/photo']);
        $this->app->instance(OneDriveAssetPhotoService::class, $drive);
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->image('a.jpg', 20, 20);
    }

    private function edit()
    {
        return $this->post(route('admin.assets.update', $this->asset), [
            '_method' => 'put', 'asset_tag' => 'MKT-00001', 'name' => 'Blue Chair', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New', 'image' => $this->photo(),
        ])->assertSessionHasNoErrors();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('supervisors')]
    public function test_the_supervisor_saves_a_photo_from_the_edit_form_at_once(string $position): void
    {
        $this->oneDrive(1);
        $user = $this->signInAs($position);

        $this->edit()->assertSessionHas('success', 'Asset and photo updated successfully.');

        $photo = AssetPhotoSubmission::sole();
        $this->assertSame(['approved', $user->id, $user->id, "item-{$photo->id}"], [$photo->status, $photo->submitted_by, $photo->reviewed_by, $photo->onedrive_item_id]);
        $this->assertSame('Blue Chair', $this->asset->fresh()->name);
        $this->assertStringContainsString("v={$photo->id}", $this->asset->fresh()->image_path);
    }

    public static function supervisors(): array
    {
        return [['IT Supervisor'], ['IT Team Leader']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('executives')]
    public function test_executives_still_wait(string $position): void
    {
        $this->oneDrive(0);
        $this->signInAs($position);
        $this->edit();
        $this->assertSame('pending', AssetPhotoSubmission::sole()->status);
        $this->assertSame('Chair', $this->asset->fresh()->name);
    }

    public static function executives(): array
    {
        return [['Executive Vice President'], ['President']];
    }

    private function delegate(string $from, string $to): array
    {
        $supervisor = $this->signInAs('IT Supervisor');
        $associate = $this->signInAs('IT Associate');
        AssetApprovalDelegation::create(['supervisor_id' => $supervisor->id, 'associate_id' => $associate->id, 'starts_at' => now()->modify($from), 'ends_at' => now()->modify($to)]);

        return [$supervisor, $associate];
    }

    public function test_a_delegate_saves_a_photo_from_the_edit_form_at_once(): void
    {
        $this->oneDrive(1);
        [$supervisor, $associate] = $this->delegate('-1 hour', '+1 hour');
        $this->edit()->assertSessionHas('success', 'Asset and photo updated successfully.');
        $photo = AssetPhotoSubmission::sole();
        $this->assertSame(['approved', $associate->id, $associate->id, $supervisor->id], [$photo->status, $photo->submitted_by, $photo->reviewed_by, $photo->reviewed_on_behalf_of_id]);
        $this->assertSame([0, 'Blue Chair'], [AssetChangeRequest::count(), $this->asset->fresh()->name]);
    }

    public function test_a_delegate_adds_new_assets_with_photos_at_once(): void
    {
        $this->oneDrive(1);
        $this->delegate('-1 hour', '+1 hour');
        $this->post(route('admin.assets.store'), ['name' => 'Lamp', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New', 'image' => $this->photo()])->assertSessionHasNoErrors();
        $this->assertNotNull(Asset::firstWhere('name', 'Lamp')?->image_path);
    }

    public function test_a_delegates_change_without_a_photo_still_waits(): void
    {
        $this->oneDrive(0);
        $this->delegate('-1 hour', '+1 hour');
        $this->put(route('admin.assets.update', $this->asset), ['asset_tag' => 'MKT-00001', 'name' => 'Blue Chair', 'condition' => 'Good', 'asset_status' => 'New'])->assertSessionHasNoErrors();
        $this->assertSame([1, 'Chair'], [AssetChangeRequest::where('status', 'pending')->count(), $this->asset->fresh()->name]);
    }

    public function test_a_delegation_that_ended_no_longer_counts(): void
    {
        $this->oneDrive(0);
        $this->delegate('-2 hours', '-1 hour');
        $this->edit();
        $this->assertSame([1, 0], [AssetChangeRequest::where('status', 'pending')->count(), AssetPhotoSubmission::count()]);
    }

    public function test_it_staff_submitting_a_photo_still_wait(): void
    {
        $this->oneDrive(0);
        $this->signInAs('IT Associate');
        $this->post(route('asset-photo-review.submit'), ['asset_id' => $this->asset->id, 'photo' => $this->photo()])->assertSessionHas('success', 'Photo submitted for IT review.');
        $this->assertSame('pending', AssetPhotoSubmission::sole()->status);
    }

    public function test_submit_photo_saves_the_supervisors_photo_at_once(): void
    {
        $this->oneDrive(1);
        $this->signInAs('IT Supervisor');
        $this->post(route('asset-photo-review.submit'), ['asset_id' => $this->asset->id, 'photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk()->assertJson(['message' => 'Photo saved.']);
        $this->assertSame('approved', AssetPhotoSubmission::sole()->status);
    }

    public function test_new_assets_of_the_supervisor_are_added_with_their_photos(): void
    {
        $this->oneDrive(2);
        $this->signInAs('IT Supervisor');
        $this->post(route('admin.assets.store'), [
            'name' => 'Lamp', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 2,
            'units' => [['image' => $this->photo()], ['image' => $this->photo()]],
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'Added with photo: MKT-00002, MKT-00003.');
        $this->assertSame(2, Asset::where('name', 'Lamp')->whereNotNull('image_path')->count());
    }

    public function test_when_onedrive_does_not_answer_the_photo_is_kept_and_can_be_approved_later(): void
    {
        $this->oneDrive(1, down: true);
        $this->signInAs('IT Supervisor');
        $this->edit()->assertSessionHas('success', fn ($text) => str_contains($text, 'kept in Photo Submissions but are not on the asset yet'));
        $photo = AssetPhotoSubmission::sole();
        $this->assertSame('pending', $photo->status);
        Storage::disk('local')->assertExists($photo->temporary_path);
        $this->assertSame('Chair', $this->asset->fresh()->name);
    }

    public function test_photo_submissions_learns_which_photos_of_a_group_were_saved(): void
    {
        $this->oneDrive(1);
        $sender = $this->signInAs('IT Associate');
        $photo = function (string $tag) use ($sender) {
            $asset = Asset::firstOrCreate(['asset_tag' => $tag], ['name' => 'Desk', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 1, 'unit_value' => 0]);

            return AssetPhotoSubmission::create(['asset_id' => $asset->id, 'submission_type' => 'photo_update', 'submitted_by' => $sender->id, 'temporary_path' => $this->photo()->store('pending', 'local')]);
        };
        $good = $photo('MKT-00001');
        $gone = $photo('MKT-00002');
        $gone->asset->delete();

        $this->signInAs('IT Supervisor');
        $answer = $this->postJson(route('asset-photo-review.bulk-decide'), ['ids' => AssetPhotoSubmission::pluck('id')->all(), 'decision' => 'approved'])->assertOk()->json();
        $this->assertSame(1, $answer['processed']);
        $this->assertFalse($answer['unreachable']);
        $this->assertSame('approved', $good->fresh()->status);
    }

    public function test_photo_submissions_is_told_to_stop_when_onedrive_does_not_answer(): void
    {
        $drive = \Mockery::mock(OneDriveAssetPhotoService::class);
        $drive->shouldReceive('upload')->once()->andThrow(new \Illuminate\Http\Client\ConnectionException('no answer'));
        $this->app->instance(OneDriveAssetPhotoService::class, $drive);
        $sender = $this->signInAs('IT Associate');
        $photo = AssetPhotoSubmission::create(['asset_id' => $this->asset->id, 'submission_type' => 'photo_update', 'submitted_by' => $sender->id, 'temporary_path' => $this->photo()->store('pending', 'local')]);

        $this->signInAs('IT Supervisor');
        $this->postJson(route('asset-photo-review.bulk-decide'), ['ids' => [$photo->id], 'decision' => 'approved'])->assertOk()->assertJson(['processed' => 0, 'unreachable' => true]);
        $this->assertSame('pending', $photo->fresh()->status);
    }
}
