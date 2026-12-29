<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetPhotoSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** A sticker is printed before its asset has a photo. Whoever may submit photos adds it right after the scan. */
class QrPhotoUploadTest extends TestCase
{
    use RefreshDatabase;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        $this->asset = Asset::create(['name' => 'Chair', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati']);
    }

    private function signInAs(string $position, string $department = 'IT'): User
    {
        AssetTestPositions::idFor('IT Supervisor');
        $user = User::factory()->create(AssetTestPositions::team($department, 'Makati', $position));
        $this->actingAs($user);

        return $user;
    }

    private function page(): array
    {
        return $this->get('/a/'.$this->asset->qr_code)->assertOk()->viewData('page')['props'];
    }

    public function test_the_page_opens_without_a_photo(): void
    {
        $page = $this->page();

        $this->assertNull($page['asset']['imageUrl']);
        $this->assertNull($page['asset']['fullImageUrl']);
        $this->assertSame(['signInUrl' => "/a/{$this->asset->qr_code}?upload=1"], $page['upload']);
        $this->get("/a/{$this->asset->qr_code}/photo")->assertNotFound();
    }

    public function test_one_sticker_downloads_without_a_photo(): void
    {
        $this->signInAs('IT Team Leader');
        $this->get(route('admin.assets.sticker', $this->asset))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_signing_in_to_upload_comes_back_to_the_same_asset(): void
    {
        $url = "/a/{$this->asset->qr_code}?upload=1";
        $this->get($url)->assertRedirect(route('login'));
        $this->assertStringEndsWith($url, session('url.intended'));
        $this->signInAs('IT Associate');
        $this->get($url)->assertOk();
    }

    public function test_only_who_may_submit_photos_can_upload(): void
    {
        $this->signInAs('IT Associate');
        $this->assertSame(['assetId' => $this->asset->id, 'waiting' => false, 'on' => true], $this->page()['upload']);

        $this->signInAs('Bookkeeper', 'Accounting');
        $this->assertNull($this->page()['upload']['assetId']);
    }

    public function test_a_photo_sent_from_the_page_waits_for_review(): void
    {
        Storage::fake('local');
        $this->signInAs('IT Associate');
        $this->postJson(route('asset-photos.submit'), ['asset_id' => $this->page()['upload']['assetId'], 'photo' => UploadedFile::fake()->image('a.jpg', 20, 20)])
            ->assertOk()->assertJsonPath('message', 'Photo submitted for IT review.');

        $this->assertSame('pending', AssetPhotoSubmission::sole()->status);
        $this->assertTrue($this->page()['upload']['waiting']);
    }

    public function test_the_supervisor_and_the_it_admin_switch_it_off_and_on(): void
    {
        foreach (['IT Team Leader', 'IT Admin'] as $position) {
            $this->signInAs($position);
            foreach ([false, false, true, true] as $on) {
                $this->put(route('admin.assets.settings.qr-upload'), ['on' => $on])->assertSessionHasNoErrors()->assertRedirect();
                $upload = $this->page()['upload'];
                $this->assertSame([$on, $on ? $this->asset->id : null], [$upload['on'], $upload['assetId']]);
            }
        }

        $this->put(route('admin.assets.settings.qr-upload'), ['on' => false]);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->assertSame(['signInUrl' => null], $this->page()['upload']);
    }

    public function test_nobody_else_can_switch_it(): void
    {
        foreach (['IT Associate' => 'IT', 'IT Intern' => 'IT', 'Executive Vice President' => 'Executive'] as $position => $department) {
            $this->signInAs($position, $department);
            $this->put(route('admin.assets.settings.qr-upload'), ['on' => false])->assertForbidden();
        }
        $this->assertTrue($this->page()['upload']['on']);
    }
}
