<?php

namespace Tests\Feature;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetChangeRequest;
use App\Models\AssetDropdownOption;
use App\Models\AssetImportBatch;
use App\Models\AssetPhotoSubmission;
use App\Models\AssetStaffRequest;
use App\Models\SystemLog;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Services\AssetArchiver;
use App\Services\AssetTagGenerator;
use App\Services\OneDriveAssetPhotoService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** Imports, restores, tags and settings must not lose or overwrite what is already recorded. */
class AssetRecordSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->supervisor = User::factory()->create(['position_id' => AssetTestPositions::idFor('IT Supervisor')]);
    }

    private function hold(Asset $asset, string $type, array $users, User $leader): void
    {
        app(AssetAccountabilityService::class)->assign($asset, $type, array_map(fn (User $user) => $user->id, $users), $leader->id, new AccountabilityContext(null, 'test'));
    }

    private function holders(Asset $asset): array
    {
        return app(AssetAccountabilityService::class)->holders($asset->fresh());
    }

    private function import(array $rows)
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows, null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'imp');
        (new Xlsx($book))->save($path);

        return $this->importFile($path);
    }

    private function importFile(string $path)
    {
        return $this->actingAs($this->supervisor)->post(route('admin.assets.import-workbook'), [
            'file' => new UploadedFile($path, 'assets.xlsx', null, null, true),
        ])->assertSessionHasNoErrors();
    }

    private function mockOneDrive(string $method, array $result, int $times = 1): void
    {
        $drive = \Mockery::mock(OneDriveAssetPhotoService::class);
        $drive->shouldReceive($method)->times($times)->andReturn($result);
        $this->app->instance(OneDriveAssetPhotoService::class, $drive);
    }

    private function waitingPhoto(string $tag): AssetPhotoSubmission
    {
        Storage::disk('local')->put('asset-photos/pending/a.jpg', UploadedFile::fake()->image('a.jpg', 10, 10)->getContent());

        return AssetPhotoSubmission::create([
            'submission_type' => 'new_asset', 'submitted_by' => $this->supervisor->id, 'status' => 'pending',
            'temporary_path' => 'asset-photos/pending/a.jpg',
            'asset_data' => ['name' => 'Waiting', 'asset_tag' => $tag, 'branch' => 'Greenhills', 'condition' => 'Good', 'asset_status' => 'New'],
        ]);
    }

    private function archiveWithoutProof(Asset $asset): ArchivedAsset
    {
        $this->actingAs($this->supervisor);
        app(AssetArchiver::class)->archive($asset->fresh(), $this->supervisor->id, null, AssetArchiver::REASON_IMPORT_REVERSAL);

        return ArchivedAsset::latest('id')->firstOrFail();
    }

    public function test_importing_our_own_export_changes_no_holder(): void
    {
        [$ana, $ben, $cara] = collect(['Ana Cruz', 'Ben Dy', 'Cara Uy'])->map(fn ($name) => User::factory()->create(['name' => $name]))->all();
        $shared = Asset::create(['name' => 'Printer', 'asset_tag' => 'GH-00001', 'branch' => 'Makati', 'qty' => 2, 'unit_value' => 50, 'area' => 'Lobby']);
        $single = Asset::create(['name' => 'Laptop', 'asset_tag' => 'GH-00002', 'branch' => 'Greenhills', 'qty' => 1, 'unit_value' => 900]);
        $this->hold($shared, 'shared', [$ana, $ben], $ben);
        $this->hold($single, 'individual', [$cara], $cara);
        $before = [$this->holders($shared), $this->holders($single), AssetAssignment::orderBy('id')->get()->toArray()];

        $file = $this->actingAs($this->supervisor)->post(route('admin.assets.export-excel'), ['ids' => [$shared->id, $single->id]])->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($path, $file->streamedContent());
        $this->importFile($path);

        $this->assertSame(2, AssetImportBatch::firstOrFail()->updated_count);
        $this->assertSame($before, [$this->holders($shared), $this->holders($single), AssetAssignment::orderBy('id')->get()->toArray()]);
        $this->assertSame(['Printer', 'Makati', 'Lobby', 2], [$shared->fresh()->name, $shared->fresh()->branch, $shared->fresh()->area, $shared->fresh()->qty]);
    }

    public function test_a_row_with_quantity_two_never_takes_another_assets_tag(): void
    {
        Asset::create(['name' => 'Laptop', 'asset_tag' => 'GH-00002']);
        $file = [['Asset Tag', 'Asset Name', 'Qty'], ['GH-00001', 'Chair', 2], ['GH-00004', 'Desk', 2]];

        $this->import($file);
        $tags = Asset::orderBy('asset_tag')->pluck('name', 'asset_tag')->all();
        $this->assertSame(['GH-00001' => 'Chair', 'GH-00002' => 'Laptop', 'GH-00004' => 'Desk', 'GH-00005' => 'Chair', 'GH-00006' => 'Desk'], $tags);

        $this->import($file);
        $this->assertSame($tags, Asset::orderBy('asset_tag')->pluck('name', 'asset_tag')->all());
    }

    public function test_a_tag_in_other_letters_updates_the_same_asset_and_a_repeated_row_must_be_corrected(): void
    {
        $asset = Asset::create(['name' => 'Chair', 'asset_tag' => 'mkt-00005', 'branch' => 'Makati']);
        $header = ['Asset Tag', 'Asset Name', 'Branch'];

        $this->import([$header, ['MKT-00005', 'Office chair', 'Makati'], ['MKT-00009', 'Table', 'Makati']]);
        $this->assertSame('Office chair', $asset->fresh()->name);

        $file = UploadedFile::fake()->createWithContent('twice.csv', "Asset Tag,Asset Name,Branch\nMKT-00010,Table,Makati\nmkt-00010,Long table,Makati\n");
        $this->post(route('admin.assets.import-workbook'), ['file' => $file])->assertSessionHasErrors(['file' => "Nothing was imported. Correct this row first:\nRow 3 (Long table): It is the same asset as row 2."]);
        $this->assertSame(['Table'], Asset::whereKeyNot($asset->id)->pluck('name')->all());
    }

    public function test_a_short_list_keeps_everything_it_does_not_mention(): void
    {
        $ana = User::factory()->create();
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'GH-00001', 'branch' => 'Makati', 'area' => 'Lobby', 'category' => 'IT', 'qty' => 3, 'unit_value' => 100, 'condition' => 'Damaged', 'purchase_date' => '2025-02-03']);
        $this->hold($asset, 'individual', [$ana], $ana);
        $old = $asset->fresh()->getAttributes();

        $this->import([['Asset Tag', 'Asset Name', 'Serial No.', 'Purchased Date'], ['GH-00001', null, 'SN-9', '2023']])
            ->assertSessionHas('success', fn ($text) => str_contains($text, '1 date(s) were not full dates'));

        $new = $asset->fresh()->getAttributes();
        $this->assertSame('SN-9', $new['serial_no']);
        $same = fn (array $values) => array_diff_key($values, ['serial_no' => 1, 'updated_at' => 1, 'total_value' => 1]);
        $this->assertEquals($same($old), $same($new));
        $this->assertEquals(300, $new['total_value']);
        $this->assertSame([$ana->id], $this->holders($asset)['ids']);
    }

    public function test_dates_are_read_only_when_complete(): void
    {
        $this->import([['Asset Tag', 'Asset Name', 'Purchased Date'], ['GH-00001', 'A', 2023], ['GH-00002', 'B', 45292], ['GH-00003', 'C', '2024-05-06'], ['GH-00004', 'D', 'n/a']])
            ->assertSessionHas('success', fn ($text) => str_contains($text, '1 date(s)'));

        $this->assertSame([null, '2024-01-01', '2024-05-06', null], Asset::orderBy('asset_tag')->pluck('purchase_date')->map(fn ($date) => $date ? substr($date, 0, 10) : null)->all());
    }

    public function test_undoing_an_import_gives_a_shared_asset_back_to_the_whole_group(): void
    {
        [$ana, $ben, $cara] = collect(['Ana Cruz', 'Ben Dy', 'Cara Uy'])->map(fn ($name) => User::factory()->create(['name' => $name]))->all();
        $asset = Asset::create(['name' => 'Printer', 'asset_tag' => 'GH-00001', 'branch' => 'Greenhills', 'qty' => 1]);
        $this->hold($asset, 'shared', [$ana, $ben], $ben);
        $before = $this->holders($asset);

        $this->import([['Asset Tag', 'Asset Name', 'Assigned Personnel'], ['GH-00001', 'Printer', 'Cara Uy']]);
        $this->assertSame(['individual', [$cara->id]], [$this->holders($asset)['type'], $this->holders($asset)['ids']]);

        $this->mockOneDrive('archiveMasterlist', ['item_id' => 'x']);
        $this->post(route('admin.assets.import-batches.reverse', AssetImportBatch::firstOrFail()))->assertSessionHasNoErrors();
        $this->assertSame($before, $this->holders($asset));
    }

    public function test_a_tag_waiting_for_photo_approval_cannot_be_taken(): void
    {
        $this->waitingPhoto('GH-00005');
        $form = ['name' => 'Desk', 'asset_tag' => 'gh-00005', 'branch' => 'Greenhills', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 1];

        $this->actingAs($this->supervisor)->post(route('admin.assets.store'), $form)->assertSessionHasErrors('asset_tag');
        $this->import([['Asset Tag', 'Asset Name'], ['GH-00005', 'Desk'], ['GH-00009', 'Chair']])
            ->assertSessionHas('success', fn ($text) => str_contains($text, 'waiting for photo approval: GH-00005'));

        $this->assertSame(['GH-00009'], Asset::pluck('asset_tag')->all());
    }

    public function test_approving_a_photo_whose_tag_is_taken_says_so_and_uploads_nothing(): void
    {
        config(['services.onedrive.enabled' => true]);
        $photo = $this->waitingPhoto('GH-00005');
        Asset::create(['name' => 'Other', 'asset_tag' => 'GH-00005']);
        $this->mockOneDrive('upload', [], 0);

        $this->actingAs($this->supervisor)->post(route('asset-photo-review.decide', $photo), ['decision' => 'approved'])
            ->assertSessionHasErrors(['photo' => 'Asset tag GH-00005 now belongs to another asset. Reject this photo, and add the asset again to get a new tag.']);
        $this->assertSame('pending', $photo->fresh()->status);
    }

    public function test_a_second_click_on_a_handled_photo_or_request_gets_a_message_not_an_error_page(): void
    {
        config(['services.onedrive.enabled' => true]);
        $photo = $this->waitingPhoto('GH-00005');
        $photo->update(['status' => 'approved']);
        $this->mockOneDrive('upload', [], 0);
        $request = AssetChangeRequest::create(['requested_by' => $this->supervisor->id, 'action' => 'admin.assets.update', 'summary' => 'Edit', 'payload' => [], 'status' => 'approved']);
        $this->actingAs($this->supervisor);

        $this->post(route('asset-photo-review.decide', $photo), ['decision' => 'approved'])
            ->assertRedirect()->assertSessionHasErrors(['photo' => 'This photo was already approved.']);
        $this->post(route('admin.assets.approvals.approve', $request))
            ->assertRedirect()->assertSessionHasErrors(['approval' => 'This request was already approved.']);
        $this->post(route('admin.assets.approvals.reject', $request), ['note' => 'Late'])
            ->assertRedirect()->assertSessionHasErrors(['approval' => 'This request was already approved.']);
        $this->assertSame('approved', $request->fresh()->status);
    }

    public function test_two_people_adding_at_the_same_moment_get_different_tags(): void
    {
        Asset::create(['name' => 'First', 'asset_tag' => 'GH-00001']);
        // What the second person's request saw: GH-00001 was still free.
        $this->app->instance(AssetTagGenerator::class, new class extends AssetTagGenerator
        {
            public function nextMany(string $code, int $count, bool $latest = false): array
            {
                return $latest ? parent::nextMany($code, $count, $latest) : ['GH-00001', 'GH-00002'];
            }
        });

        $this->actingAs($this->supervisor)->post(route('admin.assets.store'), [
            'name' => 'Second', 'branch' => 'Greenhills', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 2,
        ])->assertSessionHasNoErrors();

        $this->assertSame(['GH-00002', 'GH-00003'], Asset::where('name', 'Second')->orderBy('id')->pluck('asset_tag')->all());
    }

    public function test_an_asset_can_be_restored_after_its_holder_and_photo_sender_left(): void
    {
        [$gone, $stays] = User::factory()->count(2)->create();
        $asset = Asset::create(['name' => 'Printer', 'asset_tag' => 'GH-00001']);
        $this->hold($asset, 'shared', [$gone, $stays], $gone);
        AssetPhotoSubmission::create(['asset_id' => $asset->id, 'submitted_by' => $gone->id, 'reviewed_by' => $gone->id, 'temporary_path' => '', 'status' => 'approved', 'onedrive_item_id' => 'pic']);
        $archived = $this->archiveWithoutProof($asset);
        $gone->delete();

        $this->post(route('admin.assets.archived.restore', $archived))->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($text) => str_contains($text, '1 earlier holder(s)'));

        $restored = Asset::where('asset_tag', 'GH-00001')->firstOrFail();
        $this->assertSame(['type' => 'shared', 'ids' => [$stays->id], 'leader' => $stays->id, 'excluded' => []], $this->holders($restored));
        $this->assertSame([$restored->id, $this->supervisor->id, null], array_values(AssetPhotoSubmission::firstOrFail()->only(['asset_id', 'submitted_by', 'reviewed_by'])));
    }

    public function test_a_restored_asset_keeps_its_issue_and_return_requests(): void
    {
        $ana = User::factory()->create();
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'GH-00001', 'branch' => 'Greenhills', 'condition' => 'Good']);
        $this->hold($asset, 'individual', [$ana], $ana);
        $this->actingAs($ana)->postJson(route('staff.assets.return-requests.store', $asset), ['description' => 'Leaving.'])->assertCreated();

        $this->post(route('admin.assets.archived.restore', $this->archiveWithoutProof($asset)))->assertSessionHasNoErrors();

        $row = AssetStaffRequest::firstOrFail();
        $restored = Asset::where('asset_tag', 'GH-00001')->firstOrFail();
        $this->assertSame($restored->id, (int) $row->asset_id);
        $this->assertTrue($row->stillHeld());
        $this->post(route('admin.assets.confirm-return', $row), ['condition_on_return' => 'Good'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->holders($restored)['ids']);
    }

    public function test_a_second_transfer_decided_on_the_old_holder_is_refused(): void
    {
        [$ana, $ben] = User::factory()->count(2)->create();
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'GH-00001'])->fresh();
        // Two people read the asset before either saved. SQLite has no row locks, so this covers the refusal, not the waiting.
        $second = $asset->fresh();
        $this->hold($asset, 'individual', [$ana], $ana);

        try {
            $this->hold($second, 'individual', [$ben], $ben);
            $this->fail('The second transfer was saved.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('The holder of GH-00001 was just changed by someone else', $exception->getMessage());
        }
        $this->assertSame([$ana->id], $this->holders($asset)['ids']);
        $this->assertSame([$ana->id], AssetAssignment::open()->pluck('user_id')->all());

        $this->hold($asset->fresh(), 'individual', [$ben], $ben);
        $this->assertSame([$ben->id], $this->holders($asset)['ids']);
    }

    public function test_settings_changes_by_it_staff_wait_for_the_supervisor_and_are_logged(): void
    {
        $associate = User::factory()->create(['position_id' => AssetTestPositions::idFor('IT Associate')]);
        $option = AssetDropdownOption::create(['type' => 'category', 'value' => 'Old name']);
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'GH-00001', 'category' => 'Old name']);

        $this->actingAs($associate)->put(route('admin.assets.settings.options.update', $option), ['value' => 'New name'])->assertSessionHasNoErrors();
        $this->assertSame(['Old name', 'Old name'], [$option->fresh()->value, $asset->fresh()->category]);
        $change = AssetChangeRequest::firstOrFail();
        $this->assertSame('Rename category: Old name to New name', $change->summary);
        $this->actingAs($associate)->post(route('admin.assets.approvals.approve', $change))->assertForbidden();

        $this->actingAs($this->supervisor)->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();
        $this->assertSame(['New name', 'New name'], [$option->fresh()->value, $asset->fresh()->category]);

        $this->delete(route('admin.assets.settings.options.destroy', $option))->assertSessionHasNoErrors();
        $this->assertNull($option->fresh());
        $this->assertSame(2, SystemLog::where('action', 'Asset Settings')->count());
    }

    public function test_the_old_csv_export_has_no_address(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('admin.masterlist.export'));
        $this->actingAs($this->supervisor)->get('/admin/asset-masterlist/export')->assertNotFound();
    }

    public function test_the_tag_of_an_archived_asset_is_not_given_out_again_but_an_undone_import_gives_its_tags_back(): void
    {
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'MKT-00500', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'In Storage']);
        $other = Asset::create(['name' => 'Chair', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'In Storage']);
        $undone = Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00900', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'In Storage']);
        $archived = app(AssetArchiver::class)->archive($asset, $this->supervisor->id, null);
        app(AssetArchiver::class)->archive($undone, $this->supervisor->id, null, AssetArchiver::REASON_IMPORT_REVERSAL);

        $this->assertSame('MKT-00501', app(AssetTagGenerator::class)->next('MKT'));

        $new = ['name' => 'Mouse', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'In Storage'];
        $this->actingAs($this->supervisor)->post(route('admin.assets.store'), ['asset_tag' => 'MKT-00500'] + $new)->assertSessionHasErrors('asset_tag');
        $this->put(route('admin.assets.update', $other), ['asset_tag' => 'MKT-00500'] + $new)->assertSessionHasErrors('asset_tag');
        $this->post(route('admin.assets.store'), ['asset_tag' => 'MKT-00900'] + $new)->assertSessionHasNoErrors();

        $this->post(route('admin.assets.archived.restore', $archived))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assets', ['asset_tag' => 'MKT-00500', 'name' => 'Laptop']);
    }

    public function test_a_transfer_without_a_person_keeps_the_holder(): void
    {
        $holder = User::factory()->create();
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati', 'department' => 'Finance', 'condition' => 'Good', 'asset_status' => 'New']);
        $this->hold($asset, 'individual', [$holder], $holder);
        $transfer = ['ids' => [$asset->id], 'accountability_type' => 'individual', 'user_id' => '', 'user_ids' => []];

        $this->actingAs($this->supervisor)->post(route('admin.assets.bulk-transfer'), $transfer + ['branch' => 'Alabang', 'department' => ''])->assertSessionHasNoErrors();
        $asset->refresh();
        $this->assertSame(['Alabang', 'Finance', $holder->id, 'Assigned'], [$asset->branch, $asset->department, $asset->user_id, $asset->asset_status]);

        $this->post(route('admin.assets.bulk-transfer'), $transfer + ['branch' => '', 'department' => ''])->assertSessionHasErrors('user_id');

        // The approver sees only what will really change.
        $change = new AssetChangeRequest(['action' => 'admin.assets.bulk-transfer', 'payload' => $transfer + ['branch' => 'Makati']]);
        $this->assertSame(['Branch'], array_column(\App\Services\AssetChangeApprovalService::changesTo($change, $asset, collect()), 'label'));
    }

    public function test_moving_a_shared_asset_gives_it_to_the_same_department_in_the_new_branch(): void
    {
        $makati = User::factory()->create(['status' => 'Active'] + AssetTestPositions::team('Cashier', 'Makati', 'Cashier Team Leader'));
        $alabang = User::factory()->create(['status' => 'Active'] + AssetTestPositions::team('Cashier', 'Alabang', 'Cashier Team Leader'));
        $asset = Asset::create(['name' => 'Printer', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati', 'department' => 'Cashier', 'condition' => 'Good', 'asset_status' => 'New']);
        $this->hold($asset, 'shared', [$makati], $makati);

        $this->actingAs($this->supervisor)->post(route('admin.assets.bulk-transfer'), ['ids' => [$asset->id], 'accountability_type' => 'individual', 'branch' => 'Alabang'])->assertSessionHasNoErrors();

        $this->assertSame('shared', $asset->fresh()->accountability_type);
        $this->assertSame([$alabang->id], $this->holders($asset)['ids']);
    }

    public function test_approving_a_new_asset_with_a_photo_says_when_onedrive_did_not_take_it(): void
    {
        Storage::fake('public');
        $associate = User::factory()->create(['status' => 'Active'] + AssetTestPositions::team('IT', 'Makati', 'IT Associate'));
        $send = fn (string $name) => $this->actingAs($associate)->post(route('admin.assets.store'), [
            'name' => $name, 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New', 'image' => UploadedFile::fake()->image('a.jpg', 20, 20),
        ])->assertSessionHasNoErrors();

        $send('Laptop');
        $this->actingAs($this->supervisor)->post(route('admin.assets.approvals.approve', AssetChangeRequest::latest('id')->first()));
        $this->assertStringContainsString('The photo of MKT-00001 could not be saved to OneDrive yet, so it waits for IT review', session('success'));
        $this->assertStringNotContainsString('approved and applied', session('success'));
        $this->assertSame(0, Asset::count());
        $photo = AssetPhotoSubmission::firstOrFail();
        $this->assertSame(['pending', $associate->id], [$photo->status, $photo->submitted_by]);
        $this->assertTrue($this->supervisor->notifications()->get()->contains(fn ($notice) => str_contains($notice->data['message'], 'sent an asset photo for review')));

        $send('Mouse');
        $this->actingAs($this->supervisor)->post(route('admin.assets.approvals.bulk-approve'), ['ids' => [AssetChangeRequest::latest('id')->first()->id]]);
        $this->assertStringContainsString('1 of them still need the photo approved', session('success'));
    }
}
