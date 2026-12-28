<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetPhotoSubmission;
use App\Models\User;
use App\Services\AssetPhotoFiles;
use App\Services\OneDriveAssetPhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AssetPhotoFilesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Asset $asset;

    private AssetPhotoSubmission $photo;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config()->set('services.onedrive', ['enabled' => true, 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's', 'site_id' => 'site'] + config('services.onedrive'));
        $this->owner = User::factory()->create();
        $this->asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'GH-1', 'branch' => 'Greenhills', 'user_id' => $this->owner->id]);
        $this->photo = AssetPhotoSubmission::create(['asset_id' => $this->asset->id, 'submission_type' => 'photo_update', 'submitted_by' => $this->owner->id,
            'temporary_path' => '', 'status' => 'approved', 'reviewed_at' => now(), 'onedrive_item_id' => 'item-1']);
    }

    private function oneDrive(int $width = 2000, int $height = 1500): void
    {
        $picture = UploadedFile::fake()->image('photo.jpg', $width, $height)->get();
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'token', 'expires_in' => 3599]),
            'https://graph.microsoft.com/*' => Http::response($picture, 200, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    private function downloads(): int
    {
        return Http::recorded(fn ($request) => str_ends_with($request->url(), '/content'))->count();
    }

    private function url(array $query = []): string
    {
        return route('assets.photo.show', ['asset' => $this->asset->id] + $query);
    }

    public function test_a_photo_is_downloaded_from_onedrive_once_for_every_size(): void
    {
        $this->oneDrive();
        $this->actingAs($this->owner);

        $small = getimagesizefromstring($this->get($this->url(['size' => 'small']))->assertOk()->getContent());
        $medium = getimagesizefromstring($this->get($this->url(['size' => 'medium']))->assertOk()->getContent());
        $full = getimagesizefromstring($this->get($this->url())->assertOk()->getContent());

        $this->assertSame([[320, 240], [1000, 750], [2000, 1500]], array_map(fn ($size) => [$size[0], $size[1]], [$small, $medium, $full]));
        $this->assertSame(1, $this->downloads());
    }

    public function test_a_kept_photo_is_still_refused_to_someone_who_may_not_see_it(): void
    {
        $this->oneDrive();
        $this->actingAs($this->owner)->get($this->url(['size' => 'small']))->assertOk();

        $this->actingAs(User::factory()->create())->get($this->url(['size' => 'small']))->assertForbidden();
    }

    public function test_everyone_who_has_the_asset_in_my_assets_can_open_its_photo_until_it_is_taken_back(): void
    {
        $this->oneDrive();
        $context = new \App\Support\AccountabilityContext(null, 'test');
        $member = User::factory()->create();
        $accountability = app(\App\Services\AssetAccountabilityService::class);
        $accountability->assign($this->asset, 'shared', [$this->owner->id, $member->id], $this->owner->id, $context);

        $this->actingAs($member)->get($this->url(['size' => 'medium']))->assertOk();

        $accountability->assign($this->asset->fresh(), 'individual', [$this->owner->id], $this->owner->id, $context);
        $this->get($this->url(['size' => 'medium']))->assertForbidden();
    }

    public function test_only_the_address_of_the_current_photo_stays_on_the_device_for_days(): void
    {
        $this->oneDrive();
        $this->actingAs($this->owner);

        $this->assertStringContainsString('max-age=604800', $this->get($this->url(['v' => $this->photo->id]))->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', $this->get($this->url(['v' => $this->photo->id + 1]))->headers->get('Cache-Control'));
        $answer = $this->get($this->url());
        $this->assertStringContainsString('max-age=300', $answer->headers->get('Cache-Control'));
        $this->get($this->url(), ['If-None-Match' => $answer->headers->get('ETag')])->assertStatus(304);
    }

    public function test_a_photo_seen_before_opens_while_onedrive_is_down(): void
    {
        $this->oneDrive();
        $this->actingAs($this->owner)->get($this->url())->assertOk();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::failedConnection()]);

        $this->get($this->url(['size' => 'medium']))->assertOk();
    }

    public function test_an_answer_that_is_not_a_photo_is_not_kept(): void
    {
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'token', 'expires_in' => 3599]),
            'https://graph.microsoft.com/*' => Http::response('<html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $this->actingAs($this->owner)->get($this->url())->assertStatus(502);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_copies_go_when_the_photo_is_deleted_or_a_month_old(): void
    {
        $this->oneDrive();
        $this->actingAs($this->owner)->get($this->url(['size' => 'small']))->assertOk();
        $this->assertCount(2, Storage::disk('local')->allFiles());

        app(OneDriveAssetPhotoService::class)->delete('item-1');
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->get($this->url(['size' => 'small']))->assertOk();
        $this->assertSame(0, AssetPhotoFiles::deleteOld());
        $this->travel(31)->days();
        $this->assertSame(2, AssetPhotoFiles::deleteOld());
    }
}
