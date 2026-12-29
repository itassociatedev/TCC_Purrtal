<?php

use App\Http\Controllers\Admin\AssetApprovalController;
use App\Jobs\RunAssetApproval;
use App\Jobs\RunAssetExport;
use App\Jobs\RunAssetImport;
use App\Jobs\RunAssetStickers;
use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Services\AssetChangeApprovalService;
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

function importRequest(string $csv): array
{
    Storage::fake('local');
    $it = fn (string $role) => User::factory()->create(['department_id' => Department::firstOrCreate(['name' => 'IT'])->id, 'role_id' => Role::firstOrCreate(['name' => $role])->id, 'position_id' => AssetTestPositions::idFor($role), 'status' => 'Active']);
    [$associate, $supervisor] = [$it('IT Associate'), $it('IT Supervisor')];
    test()->actingAs($associate)->post(route('admin.assets.import-workbook'), ['file' => UploadedFile::fake()->createWithContent('list.csv', $csv)])->assertSessionHasNoErrors();

    return [AssetChangeRequest::firstOrFail(), $associate, $supervisor];
}

it('approves an import in the background and tells the approver and the sender', function () {
    [$change, $associate, $supervisor] = importRequest("Asset Tag,Asset Name,Branch\nMKT-00100,Keyboard,Makati\n");
    Queue::fake();
    AssetTask::workerSeen();

    $this->actingAs($supervisor)->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();
    $task = session('started_asset_tasks')[0];
    expect($change->fresh()->status)->toBe('pending')->and(Asset::count())->toBe(0);

    // Nobody can decide it a second time meanwhile.
    $this->post(route('admin.assets.approvals.approve', $change))->assertSessionHasErrors('approval');
    $this->post(route('admin.assets.approvals.reject', $change), ['note' => 'No'])->assertSessionHasErrors('approval');
    $this->get(route('admin.assets.approvals.index'))->assertInertia(fn ($page) => $page->where('requests.data.0.applying', true));
    Queue::assertPushed(RunAssetApproval::class, 1);

    auth()->logout(); // the worker has nobody signed in
    Queue::assertPushed(RunAssetApproval::class, fn ($job) => (bool) app()->call([$job, 'handle']) || true);

    $state = AssetTask::get($supervisor->id, $task);
    expect($state['state'])->toBe('done')->and($state['message'])->toContain('1 created')->and($state['total'])->toBe(1)
        ->and($change->fresh()->only(['status', 'reviewed_by']))->toBe(['status' => 'approved', 'reviewed_by' => $supervisor->id])
        ->and(Asset::where('asset_tag', 'MKT-00100')->exists())->toBeTrue()
        ->and(cache()->has(AssetApprovalController::applyingKey($change->id)))->toBeFalse()
        ->and($associate->notifications()->sole()->data)->toMatchArray(['message' => 'Your asset change request was approved.'])
        ->and($associate->notifications()->sole()->data['details'])->toContain('1 created');
});

it('shows files uploaded together as one group and starts all of them with one approval', function () {
    [, $associate, $supervisor] = importRequest("Asset Tag,Asset Name,Branch\nMKT-00100,Keyboard,Makati\n");
    $this->actingAs($associate)->post(route('admin.assets.import-workbook'), ['file' => UploadedFile::fake()->createWithContent('second.csv', "Asset Tag,Asset Name,Branch\nGH-00100,Mouse,Greenhills\n"), 'fallback_branch' => 'Greenhills']);
    Queue::fake();
    AssetTask::workerSeen();

    $this->actingAs($supervisor)->get(route('admin.assets.approvals.index'))->assertInertia(fn ($page) => $page
        ->where('requests.data.0.same_key', fn ($key) => filled($key))
        ->where('requests.data.1.same_key', AssetChangeApprovalService::sameKey(AssetChangeRequest::firstOrFail())));
    $this->post(route('admin.assets.approvals.bulk-approve'), ['ids' => AssetChangeRequest::pluck('id')->all()])->assertSessionHasNoErrors();

    Queue::assertPushed(RunAssetApproval::class, 2);
    $tasks = session('started_asset_tasks');
    expect($tasks)->toHaveCount(2);

    // The page still knows them after the one-time message is gone, but not for somebody else.
    session()->forget('started_asset_tasks');
    $this->get(route('admin.assets.approvals.index'))->assertInertia(fn ($page) => $page->where('startedTasks', $tasks));
    $other = User::factory()->create($supervisor->only(['department_id', 'role_id', 'position_id', 'status']));
    $this->actingAs($other)->get(route('admin.assets.approvals.index'))->assertInertia(fn ($page) => $page->where('startedTasks', [])->where('requests.data.0.applying', true));
});

it('reports a failed background approval and leaves the request pending', function () {
    [$change, $associate, $supervisor] = importRequest("Nothing,Useful\n1,2\n");
    Queue::fake();
    AssetTask::workerSeen();

    $this->actingAs($supervisor)->post(route('admin.assets.approvals.bulk-approve'), ['ids' => [$change->id]])->assertSessionHasNoErrors();
    $task = session('started_asset_tasks')[0];
    Queue::assertPushed(RunAssetApproval::class, fn ($job) => (bool) app()->call([$job, 'handle']) || true);

    expect(AssetTask::get($supervisor->id, $task))->toMatchArray(['state' => 'failed'])
        ->and($change->fresh()->status)->toBe('pending')
        ->and($change->fresh()->failure_message)->not->toBeNull()
        ->and(cache()->has(AssetApprovalController::applyingKey($change->id)))->toBeFalse()
        ->and($associate->notifications()->count())->toBe(0);
});

it('approves an import at once with its result when no worker is running', function () {
    [$change, $associate, $supervisor] = importRequest("Asset Tag,Asset Name,Branch\nMKT-00100,Keyboard,Makati\n");

    $this->actingAs($supervisor)->post(route('admin.assets.approvals.approve', $change))->assertSessionHas('success', fn ($message) => str_contains($message, '1 created'));
    expect($change->fresh()->status)->toBe('approved')->and($associate->notifications()->count())->toBe(1);
});

it('tells the IT Supervisor about a new request, in the feed the open page checks', function () {
    $supervisor = assetAdmin();
    $evp = User::factory()->create(['position_id' => \App\Models\Position::firstOrCreate(['name' => 'Executive Vice President'], ['department_id' => Department::firstOrCreate(['name' => 'Executive'])->id])->id]);
    $intern = User::factory()->create(['position_id' => AssetTestPositions::idFor('IT Intern')]);
    $otherIntern = User::factory()->create(['position_id' => AssetTestPositions::idFor('IT Intern')]);

    $this->actingAs($intern)->post(route('admin.assets.store'), ['name' => 'Laptop', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New'])->assertSessionHasNoErrors();

    expect(AssetChangeRequest::count())->toBe(1)
        ->and([$intern->notifications()->count(), $otherIntern->notifications()->count(), $evp->notifications()->count()])->toBe([0, 0, 0]);
    $this->actingAs($supervisor)->getJson(route('notifications.ticketing-feed'))->assertOk()
        ->assertJsonPath('portal.unread', 1)
        ->assertJsonPath('portal.total', 1)
        ->assertJsonPath('portal.notifications.0.data.message', "{$intern->name} asked for your approval.")
        ->assertJsonCount(0, 'notifications');
});

it('makes a sticker for every chosen asset, counts them, and lets only the maker download the file', function () {
    Storage::fake('local');
    Queue::fake();
    $admin = assetAdmin();
    AssetTask::workerSeen();
    // More than PHP reads from a form with one field per asset (max_input_vars, 1,000).
    $rows = collect(range(1, 1150))->map(fn ($n) => ['name' => "Chair {$n}", 'asset_tag' => sprintf('MKT-%05d', $n), 'branch' => 'Makati']);
    $rows->chunk(100)->each(fn ($part) => Asset::insert($part->all()));
    $ids = Asset::pluck('id');

    $this->actingAs($admin)->postJson(route('admin.assets.tasks.stickers'), ['task' => 'task000000005', 'ids' => $ids->implode(','), 'count' => 1150])->assertOk();
    Asset::whereKey($ids->last())->delete();
    Queue::assertPushed(RunAssetStickers::class, fn ($job) => (bool) app()->call([$job, 'handle']) || true);

    expect(AssetTask::get($admin->id, 'task000000005'))->toMatchArray(['state' => 'done', 'type' => 'stickers', 'done' => 1150, 'total' => 1150])
        ->and(AssetTask::get($admin->id, 'task000000005')['message'])->toContain('1,149 stickers are ready')->toContain('1 of the chosen assets was archived');
    $file = $this->get(route('admin.assets.tasks.download', 'task000000005'))->assertOk()->assertDownload('asset-stickers-'.now()->format('Y-m-d').'.pdf')->streamedContent();
    expect(substr_count(preg_replace_callback('/FlateDecode >>\nstream\n(.*?)\nendstream/s', fn ($part) => gzuncompress($part[1]), $file), '(ASSET NAME:)'))->toBe(1149)
        // None of them has a photo; each still gets a QR code, hundreds of small bars.
        ->and(substr_count(preg_replace_callback('/FlateDecode >>\nstream\n(.*?)\nendstream/s', fn ($part) => gzuncompress($part[1]), $file), ' re'))->toBeGreaterThan(1149 * 100);
    $this->actingAs(assetAdmin())->get(route('admin.assets.tasks.download', 'task000000005'))->assertNotFound();
});

it('refuses to start stickers when part of the selection is lost, and says so when they fail', function () {
    Storage::fake('local');
    $admin = assetAdmin();
    $id = Asset::create(['name' => 'Chair', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati'])->id;

    $this->actingAs($admin)->postJson(route('admin.assets.tasks.stickers'), ['task' => 'task000000006', 'ids' => (string) $id, 'count' => 2])->assertStatus(422);
    expect(AssetTask::get($admin->id, 'task000000006'))->toBeNull();

    (new RunAssetStickers($admin->id, [$id], 'task000000006', 'https://purrtal.test'))->failed(new RuntimeException('Disk full.'));
    expect(AssetTask::get($admin->id, 'task000000006'))->toMatchArray(['state' => 'failed'])
        ->and(AssetTask::get($admin->id, 'task000000006')['message'])->toContain('there is no file');

    $intern = User::factory()->create(['position_id' => AssetTestPositions::idFor('Employee') ?? null]);
    $this->actingAs($intern)->postJson(route('admin.assets.tasks.stickers'), ['task' => 'task000000007', 'ids' => (string) $id])->assertForbidden();
});
