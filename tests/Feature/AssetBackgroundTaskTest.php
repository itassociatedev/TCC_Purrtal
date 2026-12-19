<?php

use App\Jobs\RunAssetExport;
use App\Jobs\RunAssetImport;
use App\Models\Asset;
use App\Models\Role;
use App\Models\User;
use App\Support\AssetTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AssetTestPositions;

uses(RefreshDatabase::class);

function assetAdmin(): User
{
    return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'Admin'])->id, 'position_id' => AssetTestPositions::idFor('Admin'), 'status' => 'Active']);
}

it('imports in the background and reports the result to its owner only', function () {
    Storage::fake('local');
    Queue::fake();
    $admin = assetAdmin();
    AssetTask::workerSeen();

    $this->actingAs($admin)->post(route('admin.assets.import-workbook'), [
        'file' => UploadedFile::fake()->createWithContent('list.csv', "Asset Tag,Asset Name,Branch\nMKT-00100,Keyboard,Makati\n"),
        'background' => 'task000000001',
    ])->assertSessionHasNoErrors();

    expect(Asset::count())->toBe(0);
    Queue::assertPushed(RunAssetImport::class, fn ($job) => (bool) app()->call([$job, 'handle']) || true);
    expect(Asset::where('asset_tag', 'MKT-00100')->exists())->toBeTrue()
        ->and(AssetTask::get($admin->id, 'task000000001')['state'])->toBe('done');

    $this->getJson(route('admin.assets.tasks.show', 'task000000001'))->assertOk()->assertJsonPath('state', 'done');
    $this->actingAs(assetAdmin())->getJson(route('admin.assets.tasks.show', 'task000000001'))->assertNotFound();
});

it('builds the Excel file in the background for every selected id', function () {
    Storage::fake('local');
    Queue::fake();
    $admin = assetAdmin();
    AssetTask::workerSeen();
    config(['app.url' => 'https://purrtal.test']);
    $ids = collect(['MKT-00001', 'MKT-00002'])->map(fn ($tag) => Asset::create(['name' => 'Laptop', 'asset_tag' => $tag, 'branch' => 'Makati'])->id);

    $this->actingAs($admin)->postJson(route('admin.assets.tasks.export'), ['task' => 'task000000002', 'ids' => $ids->implode(',')])->assertOk();
    Queue::assertPushed(RunAssetExport::class, fn ($job) => $job->ids === $ids->all() && $job->appUrl === 'https://purrtal.test' && ((bool) app()->call([$job, 'handle']) || true));

    $this->get(route('admin.assets.tasks.download', 'task000000002'))->assertOk()->assertDownload();
    $this->actingAs(assetAdmin())->get(route('admin.assets.tasks.download', 'task000000002'))->assertNotFound();
});

it('still imports and builds the file at once when no worker is running', function () {
    Storage::fake('local');
    $admin = assetAdmin();

    $this->actingAs($admin)->post(route('admin.assets.import-workbook'), [
        'file' => UploadedFile::fake()->createWithContent('list.csv', "Asset Tag,Asset Name,Branch\nMKT-00100,Keyboard,Makati\n"),
        'background' => 'task000000003',
    ])->assertSessionHas('success');
    $this->postJson(route('admin.assets.tasks.export'), ['task' => 'task000000004', 'ids' => (string) Asset::value('id')])->assertOk();

    expect(\Illuminate\Support\Facades\DB::table('jobs')->count())->toBe(0);
    $this->get(route('admin.assets.tasks.download', 'task000000004'))->assertOk()->assertDownload();
});
