<?php

namespace Tests\Feature;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Approving an archive leaves its photo for the scheduled upload, and the Archived Assets page is paged on the server. */
class ArchivedAssetsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Branch::firstOrCreate(['name' => 'Makati'], ['code' => 'MKT']);
    }

    private function user(string $position, array $attributes = []): User
    {
        $department = Department::firstOrCreate(['name' => 'IT']);

        return User::factory()->create($attributes + [
            'position_id' => Position::firstOrCreate(['name' => $position], ['department_id' => $department->id])->id,
            'department_id' => $department->id,
            'branch_id' => Branch::where('name', 'Makati')->value('id'),
        ]);
    }

    private function archived(string $tag, array $attributes = []): ArchivedAsset
    {
        return ArchivedAsset::create($attributes + ['source_asset_id' => (int) ArchivedAsset::max('source_asset_id') + 1, 'name' => "Asset {$tag}", 'asset_tag' => $tag, 'archived_at' => now(), 'archive_reason' => 'archived', 'accountability_snapshot' => []]);
    }

    /** @return list<string> */
    private function tags(array $query): array
    {
        $tags = [];
        $this->get(route('admin.assets.archived', $query))->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$tags) {
                $tags = array_column($page->toArray()['props']['assets']['data'], 'asset_tag');
            });

        return $tags;
    }

    public static function archives(): array
    {
        return ['one asset' => [false], 'several assets' => [true]];
    }

    #[DataProvider('archives')]
    public function test_approving_an_archive_never_waits_for_onedrive_and_the_photo_uploads_later(bool $bulk): void
    {
        config()->set('services.onedrive', [
            'enabled' => true, 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's', 'user_id' => 'owner@example.test', 'site_id' => null,
            'folder_path' => 'Asset management', 'removed_masterlist_folder' => 'Removed Masterlists', 'branch_folders' => ['MKT' => 'Makati'],
        ]);
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
            '*' => Http::response(['id' => 'late-item', 'webUrl' => 'https://onedrive.example.test/late']),
        ]);
        $assets = collect($bulk ? ['MKT-00001', 'MKT-00002'] : ['MKT-00001'])
            ->map(fn ($tag) => Asset::create(['name' => 'Broken', 'asset_tag' => $tag, 'branch' => 'Makati']));
        $photo = fn () => UploadedFile::fake()->image('broken.jpg', 20, 20);

        $this->actingAs($this->user('IT Associate'));
        $response = $bulk
            ? $this->post(route('admin.assets.bulk-archive'), ['ids' => $assets->pluck('id')->all(), 'proof_photos' => $assets->mapWithKeys(fn ($asset) => [$asset->id => $photo()])->all()])
            : $this->post(route('admin.assets.archive', $assets[0]), ['proof_photo' => $photo()]);
        $response->assertSessionHasNoErrors();
        $change = AssetChangeRequest::firstOrFail();

        $this->actingAs($this->user('IT Team Leader'))->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();

        Http::assertNothingSent();
        $this->assertSame('approved', $change->fresh()->status);
        $this->assertSame($assets->count(), DB::table('held_archive_proofs')->count());
        $this->assertSame(0, Asset::whereIn('id', $assets->pluck('id'))->count());
        // The approval's own temporary copies are gone, the archive photos are not.
        collect($change->files)->each(fn ($file) => Storage::disk('local')->assertMissing($file['path']));
        ArchivedAsset::all()->each(fn ($row) => Storage::disk('local')->assertExists($row->archive_proof_path));

        $this->artisan('assets:upload-held-proofs')->assertSuccessful();

        $this->assertSame(0, DB::table('held_archive_proofs')->count());
        $this->assertSame($assets->count(), ArchivedAsset::where('archive_proof_onedrive_item_id', 'late-item')->count());
    }

    public function test_the_page_sends_ten_rows_at_a_time_and_never_an_empty_last_page(): void
    {
        $this->actingAs($this->user('IT Team Leader'));
        foreach (range(1, 12) as $number) {
            $this->archived(sprintf('MKT-%05d', $number), ['archived_at' => now()->subMinutes($number)]);
        }

        $this->assertCount(10, $this->tags([]));
        $this->assertSame(['MKT-00011', 'MKT-00012'], $this->tags(['page' => 2]));
        $this->assertSame(['MKT-00011', 'MKT-00012'], $this->tags(['page' => 9]));
        $this->get(route('admin.assets.archived', ['search' => 'MKT-00003']))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('total', 12)
            ->where('assets.total', 1)
            ->where('filters.search', 'MKT-00003')
            ->missing('assets.data.0.accountability_snapshot'));
    }

    public function test_search_and_sort_run_on_the_server(): void
    {
        $this->actingAs($this->user('IT Team Leader'));
        $ana = $this->user('IT Associate', ['name' => 'Ana']);
        $zed = $this->user('IT Associate', ['name' => 'Zed']);
        $this->archived('MKT-1', ['category' => 'Laptop', 'archived_by' => $zed->id]);
        $this->archived('MKT-2', ['department' => 'Laptop Team', 'archived_by' => $ana->id]);
        $this->archived('ALB-3', ['branch' => 'Alabang', 'category' => 'Chair']);

        $this->assertEqualsCanonicalizing(['MKT-1', 'MKT-2'], $this->tags(['search' => 'laptop']));
        $this->assertSame(['ALB-3'], $this->tags(['search' => 'alabang']));
        $this->assertSame(['MKT-2', 'MKT-1', 'ALB-3'], $this->tags(['sort' => 'archiver', 'direction' => 'asc']));
        $this->assertSame(['MKT-1', 'MKT-2', 'ALB-3'], $this->tags(['sort' => 'archiver', 'direction' => 'desc']));
        foreach (['name', 'asset_tag', 'category', 'department', 'branch', 'archived_at', 'archive_reason'] as $sort) {
            $this->assertCount(3, $this->tags(['sort' => $sort]));
        }

        // Anything else falls back to the newest first.
        $this->assertCount(3, $this->tags(['sort' => 'id; drop table users', 'direction' => 'sideways']));
        $this->assertCount(3, $this->tags(['sort' => ['name']]));
    }
}
