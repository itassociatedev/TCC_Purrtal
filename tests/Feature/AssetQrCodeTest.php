<?php

namespace Tests\Feature;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use App\Support\AssetQrCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakesOneDrive;
use Tests\TestCase;

class AssetQrCodeTest extends TestCase
{
    use FakesOneDrive;
    use RefreshDatabase;

    private function stickerQrUrl(Asset $asset): string
    {
        return AssetQrCode::url($asset);
    }

    private function signInAsEvp(): void
    {
        $department = Department::firstOrCreate(['name' => 'Executive']);
        $position = Position::firstOrCreate(['name' => 'Executive Vice President'], ['department_id' => $department->id]);
        $this->actingAs(User::factory()->create(['position_id' => $position->id]));
    }

    public function test_every_new_asset_gets_a_permanent_code_that_edits_do_not_change(): void
    {
        $first = Asset::create(['name' => 'Laptop', 'asset_tag' => 'GH-91001']);
        $second = Asset::create(['name' => 'Monitor', 'asset_tag' => 'GH-91002']);

        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{10}$/', $first->qr_code);
        $this->assertNotSame($first->qr_code, $second->qr_code);

        $code = $first->qr_code;
        $first->update(['name' => 'Renamed Laptop', 'branch' => 'Makati', 'assigned_personnel' => 'Someone Else']);
        // Not fillable: a form cannot overwrite it.
        $first->fill(['qr_code' => 'HACKED1234'])->save();

        $this->assertSame($code, $first->fresh()->qr_code);
    }

    public function test_the_code_survives_archive_and_restore_even_though_the_asset_id_changes(): void
    {
        $this->signInAsEvp();
        $asset = Asset::create(['name' => 'Printer', 'asset_tag' => 'GH-91003']);
        $code = $asset->qr_code;
        $oldId = $asset->id;

        Storage::fake('local');
        $this->post(route('admin.assets.archive', $asset), [
            'proof_photo' => UploadedFile::fake()->image('broken.jpg', 20, 20),
        ])->assertSessionHasNoErrors();
        $snapshot = ArchivedAsset::where('source_asset_id', $oldId)->firstOrFail();
        $this->assertSame($code, $snapshot->qr_code);

        $this->post(route('admin.assets.archived.restore', $snapshot))->assertSessionHasNoErrors();
        $restored = Asset::where('asset_tag', 'GH-91003')->firstOrFail();

        $this->assertNotSame($oldId, $restored->id);
        $this->assertSame($code, $restored->qr_code);
    }

    public function test_scanning_the_short_link_opens_the_public_asset_page(): void
    {
        $asset = Asset::create(['name' => 'Router', 'asset_tag' => 'GH-91004', 'image_path' => 'assets/router.jpg']);

        $this->get('/a/'.$asset->qr_code)->assertOk()->assertSee('PublicAssetImage');
        // Typed by hand in lower case still works.
        $this->get('/a/'.strtolower($asset->qr_code))->assertOk();
        $this->get('/a/ZZZZZZZZZZ')->assertNotFound();
    }

    public function test_stickers_use_app_url_and_the_permanent_code(): void
    {
        config(['app.url' => 'https://tccpurrtal.example']);
        app('url')->setRequest(Request::create('http://localhost:8000/admin/assets/stickers'));
        $asset = Asset::create(['name' => 'Switch', 'asset_tag' => 'GH-91005']);

        $this->assertSame('https://tccpurrtal.example/a/'.$asset->qr_code, $this->stickerQrUrl($asset));
        $this->assertSame('http://localhost:8000/admin/assets', url('/admin/assets'));
    }

    public function test_assets_without_a_code_get_one_from_the_migration_and_at_print_time(): void
    {
        $id = DB::table('assets')->insertGetId(['name' => 'Old Desk', 'asset_tag' => 'GH-91006', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(DB::table('assets')->where('id', $id)->value('qr_code'));

        $migration = require base_path('database/migrations/2026_12_06_000001_add_qr_code_to_assets.php');
        $migration->up();
        $backfilled = DB::table('assets')->where('id', $id)->value('qr_code');
        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{10}$/', $backfilled);

        DB::table('assets')->where('id', $id)->update(['qr_code' => null]);
        $url = $this->stickerQrUrl(Asset::findOrFail($id));
        $saved = DB::table('assets')->where('id', $id)->value('qr_code');
        $this->assertNotNull($saved);
        $this->assertStringEndsWith('/a/'.$saved, $url);
    }

    public function test_generated_codes_avoid_look_alike_characters(): void
    {
        foreach (range(1, 200) as $_) {
            $this->assertDoesNotMatchRegularExpression('/[01OIL]/', AssetQrCode::generate());
        }
    }

    public function test_the_masterlist_photo_link_shows_only_the_picture_without_a_login(): void
    {
        Storage::fake('public');
        $photo = UploadedFile::fake()->image('chair.png', 20, 20);
        Storage::disk('public')->put('assets/chair.png', $photo->getContent());
        $asset = Asset::create(['name' => 'Chair', 'asset_tag' => 'GH-91020', 'image_path' => 'assets/chair.png']);

        $url = parse_url(AssetQrCode::url($asset, 'assets.qr.photo'), PHP_URL_PATH);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertGuest();

        $this->get('/a/ZZZZZZZZZZ/photo')->assertNotFound();
    }
}
