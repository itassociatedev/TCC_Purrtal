<?php

use App\Exports\ArchivedAssetsExport;
use App\Exports\AssetTemplateExport;
use App\Http\Controllers\Admin\AssetArchiveController;
use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Events\AfterSheet;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Schema::dropIfExists('system_logs');
    Schema::dropIfExists('asset_set_items');
    Schema::dropIfExists('archived_assets');
    Schema::dropIfExists('asset_import_items');
    Schema::dropIfExists('asset_user');
    Schema::dropIfExists('asset_team_exclusions');
    Schema::dropIfExists('asset_assignments');
    Schema::dropIfExists('asset_photo_submissions');
    Schema::dropIfExists('assets');
    Schema::dropIfExists('asset_change_requests');
    Schema::dropIfExists('asset_staff_requests');
    Schema::create('assets', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('asset_tag')->unique();
        $table->string('category')->nullable();
        $table->string('classification')->nullable();
        $table->string('department')->nullable();
        $table->string('branch')->nullable();
        $table->string('assigned_personnel')->nullable();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('accountability_type', 20)->default('individual');
        $table->string('area')->nullable();
        $table->date('purchase_date')->nullable();
        $table->unsignedBigInteger('supplier_id')->nullable();
        $table->string('supplier_name')->nullable();
        $table->date('warranty_expiration')->nullable();
        $table->string('deviation')->nullable();
        $table->string('condition')->default('Good');
        $table->decimal('unit_value', 12, 2)->default(0);
        $table->integer('qty')->default(1);
        $table->decimal('total_value', 12, 2)->default(0);
        $table->string('asset_status')->default('New');
        $table->string('image_path')->nullable();
        $table->string('model_no')->nullable();
        $table->string('serial_no')->nullable();
        $table->string('color')->nullable();
        $table->text('remarks')->nullable();
        $table->string('photo_path')->nullable();
        $table->string('accountability_form')->nullable();
        $table->timestamp('archived_at')->nullable()->index();
        $table->timestamps();
    });
    Schema::create('system_logs', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('action');
        $table->string('module');
        $table->text('description');
        $table->string('ip_address')->nullable();
        $table->text('user_agent')->nullable();
        $table->timestamps();
    });
    Schema::create('asset_team_exclusions', function (Blueprint $table) {
        $table->unsignedBigInteger('asset_id');
        $table->unsignedBigInteger('user_id');
    });
    Schema::create('asset_user', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('asset_id');
        $table->unsignedBigInteger('user_id');
        $table->string('accountability_type', 20)->default('individual');
        $table->boolean('is_team_leader')->default(false);
        $table->timestamps();
        $table->unique(['asset_id', 'user_id']);
    });
    // Accountability history (minimal columns the service writes).
    Schema::create('asset_assignments', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('asset_id');
        $table->string('asset_tag');
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('user_name');
        $table->string('accountability_type');
        $table->boolean('is_team_leader')->default(false);
        $table->timestamp('assigned_at');
        $table->unsignedBigInteger('assigned_by')->nullable();
        $table->unsignedBigInteger('requested_by')->nullable();
        $table->unsignedBigInteger('change_request_id')->nullable();
        $table->string('source');
        $table->timestamp('released_at')->nullable();
        $table->unsignedBigInteger('released_by')->nullable();
        $table->string('release_reason')->nullable();
        $table->string('condition_on_return')->nullable();
        $table->text('remarks')->nullable();
        $table->timestamps();
    });
    Schema::create('asset_photo_submissions', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('asset_id');
        $table->string('submission_type', 30)->default('photo_update');
        $table->json('asset_data')->nullable();
        $table->unsignedBigInteger('submitted_by')->nullable();
        $table->unsignedBigInteger('reviewed_by')->nullable();
        $table->string('temporary_path');
        $table->string('status', 20)->default('pending');
        $table->text('rejection_reason')->nullable();
        $table->string('onedrive_item_id')->nullable();
        $table->string('onedrive_url')->nullable();
        $table->timestamp('reviewed_at')->nullable();
        $table->timestamps();
    });
    Schema::create('asset_staff_requests', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('asset_id');
        $table->unsignedBigInteger('assignment_id')->nullable();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('status')->default('open');
        $table->string('kind')->default('issue');
        $table->text('resolution_note')->nullable();
        $table->timestamps();
    });
    Schema::create('asset_change_requests', function (Blueprint $table) {
        $table->id();
        $table->string('action');
        $table->string('status')->default('pending');
        $table->json('payload')->nullable();
        $table->unsignedBigInteger('target_id')->nullable();
        $table->timestamps();
    });
    Schema::create('asset_set_items', function (Blueprint $table) {
        $table->unsignedBigInteger('asset_id')->primary();
        $table->unsignedBigInteger('main_asset_id');
    });
    Schema::create('asset_import_items', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('asset_id')->nullable();
        $table->unsignedBigInteger('asset_import_batch_id')->nullable();
        $table->boolean('created_by_batch')->default(false);
        $table->json('before_values')->nullable();
        $table->string('after_hash')->nullable();
        $table->timestamps();
    });

    $migration = require base_path('database/migrations/2026_12_05_000002_create_archived_assets_table.php');
    $migration->up();
    $migration = require base_path('database/migrations/2026_12_05_000003_move_archived_assets_out_of_assets_table.php');
    $migration->up();
    $migration = require base_path('database/migrations/2026_12_07_000001_add_asset_access_control_tables.php');
    $migration->up();
    $migration = require base_path('database/migrations/2026_12_16_000002_add_onedrive_references_to_archived_assets.php');
    $migration->up();
    (require base_path('database/migrations/2026_12_29_000001_add_set_snapshot_to_archived_assets.php'))->up();
    Schema::dropIfExists('held_archive_proofs');
    $migration = require base_path('database/migrations/2026_12_19_000001_create_held_archive_proofs_table.php');
    $migration->up();
    // This hand-built schema has no users table for the handoff foreign keys, and these tests do not use handoffs.
    Schema::dropIfExists('asset_approval_handoffs');
    Storage::fake('local');
    config()->set('services.onedrive', [
        'enabled' => true,
        'tenant_id' => 'tenant-test',
        'client_id' => 'client-test',
        'client_secret' => 'secret-test',
        'user_id' => 'onedrive-owner@example.test',
        'site_id' => null,
        'folder_path' => 'Asset management',
        'removed_masterlist_folder' => 'Removed Masterlists',
        'branch_folders' => ['GH' => 'Greenhills', 'MKT' => 'Makati', 'ALB' => 'Alabang'],
    ]);
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
        'https://graph.microsoft.com/v1.0/*' => Http::response([
            'id' => 'archive-proof-item',
            'webUrl' => 'https://onedrive.example.test/archive-proof',
        ]),
    ]);

    // Tiers come from the position: the EVP archives and restores directly.
    $evp = new User(['name' => 'Test EVP']);
    $evp->setRelation('position', new Position(['name' => 'Executive Vice President']));
    Auth::setUser($evp);
});

/** An archive request carrying the required photo of the broken asset. */
function archiveRequest(array $data = [], ?array $files = null): Request
{
    $request = Request::create('/admin/assets/archive', 'POST', $data, [], $files ?? [
        'proof_photo' => UploadedFile::fake()->image('broken.jpg', 20, 20),
    ]);
    $request->setUserResolver(fn () => Auth::user());

    return $request;
}

test('archiving removes the asset row and keeps a full archive snapshot', function () {
    $activeAsset = Asset::withoutEvents(fn () => Asset::create(['name' => 'Active Laptop', 'asset_tag' => 'GH-90001']));
    $archivedAsset = Asset::withoutEvents(fn () => Asset::create([
        'name' => 'Archived Laptop',
        'asset_tag' => 'GH-90002',
        'serial_no' => 'ARCHIVE-SERIAL',
        'deviation' => 'Minor casing marks',
        'remarks' => 'Keep original record details',
        'accountability_type' => 'shared',
    ]));

    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->archive(archiveRequest(), $archivedAsset));

    $this->assertDatabaseMissing('assets', ['id' => $archivedAsset->id]);
    expect(Asset::active()->pluck('id')->all())->toBe([$activeAsset->id]);

    $snapshot = ArchivedAsset::where('source_asset_id', $archivedAsset->id)->firstOrFail();
    expect($snapshot->name)->toBe('Archived Laptop');
    expect($snapshot->serial_no)->toBe('ARCHIVE-SERIAL');
    expect($snapshot->deviation)->toBe('Minor casing marks');
    expect($snapshot->remarks)->toBe('Keep original record details');
    expect($snapshot->accountability_type)->toBe('shared');
    expect($snapshot->archived_at)->not->toBeNull();
    expect($snapshot->archive_reason)->toBe('archived');
    expect($snapshot->archive_proof_path)->not->toBeNull();
    expect($snapshot->archive_proof_onedrive_item_id)->toBe('archive-proof-item');
    expect($snapshot->archive_proof_onedrive_url)->toBe('https://onedrive.example.test/archive-proof');
    Storage::disk('local')->assertExists($snapshot->archive_proof_path);
    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_contains($request->url(), 'Asset%20management/Greenhills/GH-90002-archive-proof-')
        && $request->hasHeader('Content-Type', 'image/jpeg')
        && $request->hasHeader('Authorization', 'Bearer test-token'));
});

test('archived proof is served from OneDrive when its local copy is missing', function () {
    $asset = Asset::withoutEvents(fn () => Asset::create(['name' => 'Proof Fallback Laptop', 'asset_tag' => 'GH-90021']));
    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->archive(archiveRequest(), $asset));
    $snapshot = ArchivedAsset::where('source_asset_id', $asset->id)->firstOrFail();
    Storage::disk('local')->delete($snapshot->archive_proof_path);
    // The setup's OneDrive fake answers first; start fresh so the download gets the photo bytes.
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
        'https://graph.microsoft.com/v1.0/*' => Http::response('onedrive-proof-bytes', 200, ['Content-Type' => 'image/jpeg']),
    ]);

    $response = app(AssetArchiveController::class)->archivedProof(archiveRequest([], []), $snapshot);

    expect($response->getContent())->toBe('onedrive-proof-bytes')
        ->and($response->headers->get('Content-Type'))->toBe('image/jpeg');
    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && str_ends_with($request->url(), '/items/archive-proof-item/content')
        && $request->hasHeader('Authorization', 'Bearer test-token'));
});

/** Replaces the OneDrive fake with one where every request gets this answer. */
function oneDriveAnswers(callable $answer): void
{
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']), '*' => $answer]);
}

function archiveOffline(string $tag): ArchivedAsset
{
    oneDriveAnswers(fn () => throw new \Illuminate\Http\Client\ConnectionException('Could not resolve host'));
    $asset = Asset::withoutEvents(fn () => Asset::create(['name' => 'Offline Laptop', 'asset_tag' => $tag]));
    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->archive(archiveRequest(), $asset));

    return ArchivedAsset::where('source_asset_id', $asset->id)->firstOrFail();
}

test('archiving without internet holds the photo and uploads it once when OneDrive is back', function () {
    $snapshot = archiveOffline('GH-90030');

    expect(session('success'))->toContain('will upload by itself')
        ->and($snapshot->archive_proof_onedrive_item_id)->toBeNull();
    Storage::disk('local')->assertExists($snapshot->archive_proof_path);

    // Still offline: nothing is lost.
    $this->artisan('assets:upload-held-proofs')->assertSuccessful();
    expect(DB::table('held_archive_proofs')->count())->toBe(1);

    oneDriveAnswers(fn () => Http::response(['id' => 'late-item', 'webUrl' => 'https://onedrive.example.test/late']));
    $this->artisan('assets:upload-held-proofs')->assertSuccessful();
    $this->artisan('assets:upload-held-proofs')->assertSuccessful();

    expect($snapshot->fresh()->archive_proof_onedrive_item_id)->toBe('late-item')
        ->and(DB::table('held_archive_proofs')->count())->toBe(0);
    Storage::disk('local')->assertExists($snapshot->archive_proof_path);
    $name = pathinfo($snapshot->archive_proof_path, PATHINFO_FILENAME);
    $uploads = Http::recorded(fn ($request) => $request->method() === 'PUT');
    expect($uploads)->toHaveCount(1)
        ->and($uploads->first()[0]->url())->toContain("Greenhills/GH-90030-archive-proof-{$name}.jpg");
});

test('a photo held while its asset is restored still reaches OneDrive', function () {
    $snapshot = archiveOffline('GH-90031');
    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->restore(archiveRequest([], []), $snapshot));
    Storage::disk('local')->assertExists($snapshot->archive_proof_path);

    oneDriveAnswers(fn () => Http::response(['id' => 'late-item', 'webUrl' => null]));
    $this->artisan('assets:upload-held-proofs')->assertSuccessful();

    Http::assertSent(fn ($request) => $request->method() === 'PUT');
    Storage::disk('local')->assertMissing($snapshot->archive_proof_path);
    expect(DB::table('held_archive_proofs')->count())->toBe(0);
});

test('bulk archiving without internet holds every photo after one failed try', function () {
    $tries = 0;
    oneDriveAnswers(function () use (&$tries) {
        $tries++;
        throw new \Illuminate\Http\Client\ConnectionException('Could not resolve host');
    });
    $assets = collect(['GH-90032', 'GH-90033'])->map(fn ($tag) => Asset::withoutEvents(fn () => Asset::create(['name' => 'Laptop', 'asset_tag' => $tag])));

    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->bulkArchive(archiveRequest(['ids' => $assets->pluck('id')->all()], [
        'proof_photos' => $assets->mapWithKeys(fn ($asset) => [$asset->id => UploadedFile::fake()->image('x.jpg', 20, 20)])->all(),
    ])));

    expect(ArchivedAsset::count())->toBe(2)
        ->and(DB::table('held_archive_proofs')->count())->toBe(2)
        ->and($tries)->toBe(1);
});

test('a busy OneDrive holds the photo but a refused request still stops the archive', function (int $status, int $archived) {
    oneDriveAnswers(fn () => Http::response([], $status));
    $asset = Asset::withoutEvents(fn () => Asset::create(['name' => 'Laptop', 'asset_tag' => 'GH-90034']));

    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->archive(archiveRequest(), $asset));

    expect(ArchivedAsset::count())->toBe($archived)
        ->and(DB::table('held_archive_proofs')->count())->toBe($archived);
})->with(['busy' => [429, 1], 'down' => [503, 1], 'refused' => [403, 0]]);

test('archiving without a photo of the asset is rejected', function () {
    $asset = Asset::withoutEvents(fn () => Asset::create(['name' => 'No Photo Laptop', 'asset_tag' => 'GH-90020']));

    expect(fn () => app(AssetArchiveController::class)->archive(archiveRequest([], []), $asset))->toThrow(ValidationException::class);
    $this->assertDatabaseHas('assets', ['id' => $asset->id]);
    expect(ArchivedAsset::count())->toBe(0);
});

test('restoring recreates the active asset and reconnects import history', function () {
    $asset = Asset::withoutEvents(fn () => Asset::create([
        'name' => 'Archived Desktop',
        'asset_tag' => 'GH-90003',
        'remarks' => 'Original details',
    ]));
    $importItemId = DB::table('asset_import_items')->insertGetId([
        'asset_id' => $asset->id,
        'asset_import_batch_id' => 1,
        'created_by_batch' => true,
        'after_hash' => 'test-hash',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->archive(archiveRequest(), $asset));
    $snapshot = ArchivedAsset::where('source_asset_id', $asset->id)->firstOrFail();
    $this->assertDatabaseMissing('assets', ['id' => $asset->id]);
    $this->assertDatabaseHas('asset_import_items', ['id' => $importItemId, 'asset_id' => null]);

    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->restore(archiveRequest([], []), $snapshot));

    $restoredAsset = Asset::where('asset_tag', 'GH-90003')->firstOrFail();
    expect($restoredAsset->name)->toBe('Archived Desktop');
    expect($restoredAsset->remarks)->toBe('Original details');
    expect($restoredAsset->archived_at)->toBeNull();
    expect(ArchivedAsset::where('source_asset_id', $asset->id)->exists())->toBeFalse();
    $this->assertDatabaseHas('asset_import_items', ['id' => $importItemId, 'asset_id' => $restoredAsset->id]);
    expect(Asset::active()->pluck('id')->all())->toBe([$restoredAsset->id]);
});

test('an IT supervisor can archive and restore assets', function () {
    $supervisor = new User(['name' => 'Test IT Supervisor']);
    $supervisor->setRelation('role', new Role(['name' => 'Employee']));
    $supervisor->setRelation('department', (object) ['name' => 'Information Technology']);
    $supervisor->setRelation('position', (object) ['name' => 'IT Supervisor']);
    Auth::setUser($supervisor);

    $asset = Asset::withoutEvents(fn () => Asset::create(['name' => 'Supervisor Laptop', 'asset_tag' => 'GH-90010']));

    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->archive(archiveRequest(), $asset));
    $snapshot = ArchivedAsset::where('source_asset_id', $asset->id)->firstOrFail();

    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->restore(archiveRequest([], []), $snapshot));

    expect(Asset::where('asset_tag', 'GH-90010')->exists())->toBeTrue()
        ->and(ArchivedAsset::count())->toBe(0);
});

test('a super admin role without an asset position cannot archive, list or restore archived assets', function () {
    $asset = Asset::withoutEvents(fn () => Asset::create(['name' => 'Admin Laptop', 'asset_tag' => 'GH-90011']));
    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->archive(archiveRequest(), $asset));
    $snapshot = ArchivedAsset::where('source_asset_id', $asset->id)->firstOrFail();

    $superAdmin = new User(['name' => 'Test Super Admin']);
    $superAdmin->setRelation('role', new Role(['name' => 'Super Admin']));
    Auth::setUser($superAdmin);

    $other = Asset::withoutEvents(fn () => Asset::create(['name' => 'Other Laptop', 'asset_tag' => 'GH-90012']));
    $controller = app(AssetArchiveController::class);

    expect(fn () => $controller->archive(archiveRequest(), $other))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class)
        ->and(fn () => $controller->archived(archiveRequest()))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class)
        ->and(fn () => $controller->restore(archiveRequest([], []), $snapshot))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

test('bulk archive removes selected assets from the overview', function () {
    $firstAsset = Asset::withoutEvents(fn () => Asset::create(['name' => 'Laptop One', 'asset_tag' => 'GH-90004']));
    $secondAsset = Asset::withoutEvents(fn () => Asset::create(['name' => 'Laptop Two', 'asset_tag' => 'GH-90005']));

    Asset::withoutEvents(fn () => app(AssetArchiveController::class)->bulkArchive(archiveRequest([
        'ids' => [$firstAsset->id, $secondAsset->id],
    ], [
        'proof_photos' => [
            $firstAsset->id => UploadedFile::fake()->image('one.jpg', 20, 20),
            $secondAsset->id => UploadedFile::fake()->image('two.jpg', 20, 20),
        ],
    ])));

    expect(ArchivedAsset::count())->toBe(2);
    expect(Asset::active()->count())->toBe(0);
    expect(Asset::count())->toBe(0);
});

test('the move migration backfills archived assets and removes their source rows', function () {
    $asset = Asset::withoutEvents(fn () => Asset::create([
        'name' => 'Existing Archive',
        'asset_tag' => 'GH-90006',
        'deviation' => 'Legacy note',
        'remarks' => 'Preserve this snapshot',
        'archived_at' => now(),
    ]));

    // Replay the migrations in production order: assets.created_by arrives after the move.
    Schema::dropIfExists('archived_assets');
    Schema::table('assets', function (Blueprint $table) {
        $table->dropIndex(['created_by']);
        $table->dropColumn('created_by');
    });
    $migration = require base_path('database/migrations/2026_12_05_000002_create_archived_assets_table.php');
    $migration->up();
    $migration = require base_path('database/migrations/2026_12_05_000003_move_archived_assets_out_of_assets_table.php');
    $migration->up();
    $migration = require base_path('database/migrations/2026_12_16_000002_add_onedrive_references_to_archived_assets.php');
    $migration->up();

    $snapshot = ArchivedAsset::where('source_asset_id', $asset->id)->firstOrFail();
    expect($snapshot->name)->toBe('Existing Archive');
    expect($snapshot->deviation)->toBe('Legacy note');
    expect($snapshot->remarks)->toBe('Preserve this snapshot');
    $this->assertDatabaseMissing('assets', ['id' => $asset->id]);
});

test('archived export uses the import template headings and asset columns', function () {
    $asset = new ArchivedAsset([
        'name' => 'Export Laptop',
        'asset_tag' => 'GH-90007',
        'serial_no' => 'EXPORT-SERIAL',
        'deviation' => 'Battery issue',
    ]);

    $export = new ArchivedAssetsExport;

    expect($export->headings())->toBe((new AssetTemplateExport)->headings());
    expect($export->map($asset))->toHaveCount(count($export->headings()));
    expect($export->map($asset)[0])->toBe('Export Laptop');
    expect($export->map($asset)[1])->toBe('GH-90007');
    expect($export->map($asset)[17])->toBe('Battery issue');
    expect(array_key_exists(AfterSheet::class, $export->registerEvents()))->toBeTrue();
});
