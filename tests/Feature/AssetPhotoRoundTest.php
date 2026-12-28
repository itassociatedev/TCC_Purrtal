<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetPhotoSubmission;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The photo round sends its photos behind the page and needs plain answers instead of a redirect. */
class AssetPhotoRoundTest extends TestCase
{
    use RefreshDatabase;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $department = Department::create(['name' => 'IT']);
        $position = Position::create(['name' => 'IT Team Leader', 'department_id' => $department->id]);
        $this->actingAs(User::factory()->create(['position_id' => $position->id]));
        $this->asset = Asset::create(['name' => 'Plastic Chair', 'asset_tag' => 'ALB-00002', 'branch' => 'Alabang', 'area' => 'Lobby']);
    }

    private function send(string $key)
    {
        return $this->post(route('asset-photo-review.submit'), ['asset_id' => $this->asset->id, 'photo' => UploadedFile::fake()->image('asset.jpg', 20, 20)], ['Accept' => 'application/json', 'X-Save-Key' => $key]);
    }

    public function test_a_photo_sent_twice_after_a_lost_answer_is_saved_once(): void
    {
        $this->send('first-photo-key-1234')->assertOk()->assertJson(['message' => 'Photo submitted for IT review.']);
        $this->send('first-photo-key-1234')->assertOk();
        $this->assertSame(1, AssetPhotoSubmission::where('asset_id', $this->asset->id)->count());
    }

    public function test_a_second_photo_for_a_waiting_asset_is_refused_with_the_reason(): void
    {
        $this->send('first-photo-key-1234')->assertOk();
        $this->send('other-photo-key-1234')->assertStatus(422)->assertJsonValidationErrors(['photo' => 'This asset already has a photo waiting for IT review.']);
        $this->assertSame(1, AssetPhotoSubmission::where('asset_id', $this->asset->id)->count());
    }

    public function test_the_entry_page_gives_the_place_of_each_asset(): void
    {
        $this->get(route('admin.assets.entry'))->assertInertia(fn ($page) => $page->where('assets.0.area', 'Lobby'));
    }
}
