<?php

namespace Tests\Feature;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetApprovalHandoff;
use App\Models\AssetChangeRequest;
use App\Models\AssetImportBatch;
use App\Models\AssetImportItem;
use App\Models\AssetPhotoSubmission;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use App\Services\OneDriveAssetPhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakesOneDrive;
use Tests\TestCase;

/**
 * Asset Management access control (Developer Handoff, 26 Nov 2026): tiers come from positions,
 * every action is checked on the server, and branch-limited tiers only touch their own branch.
 */
class AssetAccessControlTest extends TestCase
{
    use FakesOneDrive;
    use RefreshDatabase;

    private Branch $makati;
    private Branch $alabang;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->makati = Branch::firstOrCreate(['name' => 'Makati'], ['code' => 'MKT']);
        $this->alabang = Branch::firstOrCreate(['name' => 'Alabang'], ['code' => 'ALB']);
    }

    private function userWithPosition(string $position, string $department = 'Operations', ?Branch $branch = null): User
    {
        $department = Department::firstOrCreate(['name' => $department]);
        $position = Position::firstOrCreate(['name' => $position], ['department_id' => $department->id]);

        return User::factory()->create([
            'position_id' => $position->id,
            'department_id' => $department->id,
            'branch_id' => ($branch ?? $this->makati)->id,
        ]);
    }

    private function asset(string $tag, array $attributes = []): Asset
    {
        return Asset::create(['name' => "Asset {$tag}", 'asset_tag' => $tag] + $attributes);
    }

    private function newAssetPayload(string $branch = 'Makati'): array
    {
        return ['name' => 'Access Test Asset', 'branch' => $branch, 'condition' => 'Good', 'asset_status' => 'New'];
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->image('broken.jpg', 20, 20);
    }

    public function test_operations_manager_sees_their_branch_read_only(): void
    {
        $manager = $this->userWithPosition('Clinic Operations Manager - Makati');
        $mine = $this->asset('MKT-00001', ['branch' => 'Makati']);
        $this->asset('ALB-00001', ['branch' => 'Alabang']);

        $this->actingAs($manager)->get(route('admin.assets.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Assets')
                ->where('found.total', 1)
                ->has('found.rows', 1)
                ->where('found.rows.0.id', $mine->id)
                ->where('access.readOnly', true));

        $this->post(route('admin.assets.store'), $this->newAssetPayload())->assertForbidden();
        $this->put(route('admin.assets.update', $mine), ['name' => 'Renamed'] + $this->newAssetPayload())->assertForbidden();
        $this->post(route('admin.assets.archive', $mine), ['proof_photo' => $this->photo()])->assertForbidden();
        $this->assertDatabaseMissing('asset_change_requests', ['requested_by' => $manager->id]);
        $this->assertDatabaseHas('assets', ['id' => $mine->id]);
    }

    public function test_a_long_list_opens_with_its_first_assets_and_the_rest_follows_the_same_access(): void
    {
        $row = fn (int $number, string $branch, string $code) => ['name' => 'Chair', 'asset_tag' => sprintf('%s-%05d', $code, $number), 'branch' => $branch,
            'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)];
        foreach (array_chunk(array_map(fn ($number) => $row($number, 'Makati', 'MKT'), range(1, 1200)), 200) as $rows) {
            Asset::insert($rows);
        }
        Asset::insert($row(1, 'Alabang', 'ALB'));
        $hidden = Asset::where('asset_tag', 'ALB-00001')->value('id');
        $changed = Asset::where('asset_tag', 'MKT-00700')->first();
        $changed->update(['name' => 'Just renamed']);

        $props = null;
        $this->actingAs($this->userWithPosition('Inventory Assistant - Makati', 'Inventory'))->get(route('admin.assets.entry'))->assertOk()
            ->assertInertia(function ($page) use (&$props) {
                $props = $page->toArray()['props'];

                return $page;
            });
        $this->assertCount(101, $props['assets']); // the first 100, and what was just changed
        $this->assertContains('Just renamed', array_column($props['assets'], 'name'));
        $ids = $this->idsFrom($props['assetIds']);
        $this->assertCount(1200, $ids);
        $this->assertNotContains($hidden, $ids);

        $parts = array_unique(array_map(fn ($id) => intdiv($id, 2000), $ids));
        $sent = array_merge(...array_map(fn ($part) => $this->idsFrom($this->postJson(route('admin.assets.rows', 'entry'), ['part' => $part])->assertOk()->json('ids')), $parts));
        $this->assertEqualsCanonicalizing($ids, $sent); // everything, and nothing of another branch
        $this->postJson(route('admin.assets.rows', 'entry'), ['part' => -1])->assertUnprocessable();
        $this->actingAs($this->userWithPosition('Clinic Operations Manager - Makati'));
        $this->postJson(route('admin.assets.rows', 'missing-details'), ['part' => 0])->assertForbidden();

        $this->actingAs($this->userWithPosition('Cashier Assistant'));
        foreach (['entry', 'missing-details', 'stickers'] as $page) {
            $this->postJson(route('admin.assets.rows', $page), ['part' => 0])->assertForbidden();
        }
    }

    public function test_details_of_one_asset_come_with_its_set_and_follow_the_access_of_the_asset_list(): void
    {
        $main = $this->asset('MKT-00051', ['branch' => 'Makati', 'serial_no' => 'SN-51']);
        $part = $this->asset('MKT-00052', ['branch' => 'Makati']);
        $moved = $this->asset('ALB-00053', ['branch' => 'Alabang']);
        $other = $this->asset('MKT-00054', ['branch' => 'Makati']);
        foreach ([$part, $moved] as $item) {
            \Illuminate\Support\Facades\DB::table('asset_set_items')->insert(['asset_id' => $item->id, 'main_asset_id' => $main->id]);
        }

        $this->actingAs($this->userWithPosition('Inventory Assistant - Makati', 'Inventory'));
        foreach ([$main, $part] as $asset) {
            $rows = $this->getJson(route('admin.assets.details', $asset))->assertOk()->json();
            $this->assertEqualsCanonicalizing([$main->id, $part->id], array_column($rows, 'id')); // not the one in another branch
        }
        // The same row the asset list gets.
        $row = $this->postJson(route('admin.assets.search'), ['only' => (string) $main->id, 'limit' => 1])->assertOk()->json('rows.0');
        $this->assertSame(2, $row['set_size']);
        $this->assertEquals($row, collect($rows)->firstWhere('id', $main->id));
        $this->assertSame([$other->id], array_column($this->getJson(route('admin.assets.details', $other))->json(), 'id'));
        $this->getJson(route('admin.assets.details', $moved))->assertForbidden();

        $this->actingAs($this->userWithPosition('Cashier Assistant'))->getJson(route('admin.assets.details', $main))->assertRedirect();
    }

    public function test_team_leader_sees_only_their_team_in_their_branch(): void
    {
        $leader = $this->userWithPosition('Cashier Team Leader', 'Cashier');
        $team = $this->asset('MKT-00011', ['branch' => 'Makati', 'department' => 'Cashier']);
        $this->asset('MKT-00012', ['branch' => 'Makati', 'department' => 'IT']);
        $this->asset('ALB-00011', ['branch' => 'Alabang', 'department' => 'Cashier']);

        $this->assertSame([$team->id], Asset::query()->visibleTo($leader)->pluck('id')->all());
        $this->actingAs($leader)->post(route('admin.assets.store'), $this->newAssetPayload())->assertForbidden();
    }

    public function test_finance_can_view_and_export_but_not_change_assets(): void
    {
        $accountant = $this->userWithPosition('Accountant', 'Finance');
        $asset = $this->asset('MKT-00021', ['branch' => 'Makati']);

        $this->actingAs($accountant)->get(route('admin.assets.index'))->assertOk();
        $this->get(route('admin.assets.export-excel', ['ids' => [$asset->id]]))->assertOk();
        // The page sends every ticked asset in one field.
        $this->post(route('admin.assets.export-excel'), ['ids' => "{$asset->id},{$asset->id}"])->assertOk();
        $this->post(route('admin.assets.export-excel'), ['ids' => "{$asset->id},999999"])->assertForbidden();
        $this->post(route('admin.assets.store'), $this->newAssetPayload())->assertForbidden();
        // Pages someone cannot open send them back instead of showing an error.
        $this->get(route('admin.assets.history'))->assertRedirect();
    }

    public function test_staff_without_a_tier_are_sent_to_my_assets_and_cannot_change_anything(): void
    {
        $staff = $this->userWithPosition('Veterinarian', 'Clinic');
        $asset = $this->asset('MKT-00031', ['branch' => 'Makati']);

        $this->actingAs($staff)->get(route('admin.assets.index'))->assertRedirect();
        $this->post(route('admin.assets.store'), $this->newAssetPayload())->assertForbidden();
        $this->post(route('admin.assets.archive', $asset), ['proof_photo' => $this->photo()])->assertForbidden();
    }

    public function test_inventory_changes_are_queued_and_limited_to_their_branch(): void
    {
        $inventory = $this->userWithPosition('Inventory Assistant - Makati', 'Inventory');
        $alabangAsset = $this->asset('ALB-00041', ['branch' => 'Alabang']);

        $this->actingAs($inventory)->post(route('admin.assets.store'), $this->newAssetPayload())
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('asset_change_requests', [
            'requested_by' => $inventory->id,
            'action' => 'admin.assets.store',
            'status' => 'pending',
        ]);
        $this->assertDatabaseMissing('assets', ['name' => 'Access Test Asset']);

        // Another branch is refused before anything is queued.
        $this->post(route('admin.assets.store'), $this->newAssetPayload('Alabang'))->assertForbidden();
        $this->post(route('admin.assets.archive', $alabangAsset), ['proof_photo' => $this->photo()])->assertForbidden();
        $this->assertSame(1, AssetChangeRequest::where('requested_by', $inventory->id)->count());

        // An incomplete request is refused at once instead of failing later in the approver's queue.
        $this->post(route('admin.assets.store'), ['name' => 'Missing fields', 'branch' => 'Makati'])
            ->assertSessionHasErrors(['condition', 'asset_status']);
        $makatiAsset = $this->asset('MKT-00041', ['branch' => 'Makati']);
        $this->put(route('admin.assets.update', $makatiAsset), ['name' => 'No tag', 'condition' => 'Good', 'asset_status' => 'In Use'])
            ->assertSessionHasErrors(['asset_tag']);
        $this->assertSame(1, AssetChangeRequest::where('requested_by', $inventory->id)->count());

        // Inventory cannot assign or import, and cannot approve.
        $change = AssetChangeRequest::firstOrFail();
        $this->post(route('admin.assets.approvals.approve', $change))->assertForbidden();
    }

    public function test_it_associate_archive_is_queued_with_the_photo_and_approved_by_the_supervisor(): void
    {
        $associate = $this->userWithPosition('IT Associate', 'IT');
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        $asset = $this->asset('MKT-00051', ['branch' => 'Makati']);

        // No photo, no request.
        $this->actingAs($associate)->post(route('admin.assets.archive', $asset), [])
            ->assertSessionHasErrors('proof_photo');
        $this->assertSame(0, AssetChangeRequest::count());

        $this->post(route('admin.assets.archive', $asset), ['proof_photo' => $this->photo()])
            ->assertSessionHasNoErrors();
        $change = AssetChangeRequest::where('action', 'admin.assets.archive')->firstOrFail();
        $this->assertNotEmpty($change->files);
        $this->assertDatabaseHas('assets', ['id' => $asset->id]);

        $this->actingAs($supervisor)->post(route('admin.assets.approvals.approve', $change))
            ->assertSessionHasNoErrors();

        $snapshot = ArchivedAsset::where('asset_tag', 'MKT-00051')->firstOrFail();
        $this->assertSame($supervisor->id, (int) $snapshot->archived_by);
        $this->assertSame($associate->id, (int) $snapshot->archive_requested_by);
        $this->assertNotNull($snapshot->archive_proof_path);
        $this->assertDatabaseMissing('assets', ['id' => $asset->id]);
    }

    public function test_only_executives_and_the_it_supervisor_archive_an_import_and_it_archives_instead_of_deleting(): void
    {
        $associate = $this->userWithPosition('IT Associate', 'IT');
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        $workbook = 'saved workbook contents';
        Storage::disk('local')->put('saved-imports/masterlist.xlsx', $workbook);
        $batch = AssetImportBatch::create([
            'uploaded_by' => $supervisor->id,
            'original_filename' => 'masterlist.xlsx',
            'stored_path' => 'saved-imports/masterlist.xlsx',
            'file_hash' => hash('sha256', $workbook),
            'status' => 'completed',
        ]);
        $asset = $this->asset('MKT-00061', ['branch' => 'Makati'])->fresh();
        AssetImportItem::create([
            'asset_import_batch_id' => $batch->id,
            'asset_id' => $asset->id,
            'created_by_batch' => true,
            'after_hash' => hash('sha256', json_encode($asset->getAttributes(), JSON_UNESCAPED_UNICODE)),
        ]);

        $this->actingAs($associate)->post(route('admin.assets.import-batches.reverse', $batch))->assertForbidden();

        $offline = \Mockery::mock(OneDriveAssetPhotoService::class);
        $offline->shouldReceive('archiveMasterlist')->once()->andThrow(new \Illuminate\Http\Client\ConnectionException('Could not resolve host'));
        $this->app->instance(OneDriveAssetPhotoService::class, $offline);
        $this->actingAs($supervisor)->post(route('admin.assets.import-batches.reverse', $batch))->assertSessionHasErrors('batch');
        $this->assertSame('completed', $batch->fresh()->status);

        $archive = \Mockery::mock(OneDriveAssetPhotoService::class);
        $archive->shouldReceive('archiveMasterlist')->once()->andReturn(['item_id' => 'archive-item']);
        $this->app->instance(OneDriveAssetPhotoService::class, $archive);

        $this->actingAs($supervisor)->post(route('admin.assets.import-batches.reverse', $batch))
            ->assertSessionHasNoErrors();

        $this->assertSame('reversed', $batch->fresh()->status);
        $this->assertDatabaseMissing('assets', ['id' => $asset->id]);
        $this->assertDatabaseHas('archived_assets', ['asset_tag' => 'MKT-00061', 'archive_reason' => 'import_reversal']);
    }

    public function test_restore_is_direct_for_the_supervisor_and_queued_for_it_staff(): void
    {
        $associate = $this->userWithPosition('IT Associate', 'IT');
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        $asset = $this->asset('MKT-00071', ['branch' => 'Makati']);
        $this->actingAs($supervisor)->post(route('admin.assets.archive', $asset), ['proof_photo' => $this->photo()])
            ->assertSessionHasNoErrors();
        $snapshot = ArchivedAsset::where('asset_tag', 'MKT-00071')->firstOrFail();

        $this->actingAs($associate)->post(route('admin.assets.archived.restore', $snapshot))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('asset_change_requests', ['action' => 'admin.assets.archived.restore', 'target_id' => $snapshot->id]);
        $this->assertDatabaseMissing('assets', ['asset_tag' => 'MKT-00071']);

        $this->actingAs($supervisor)->post(route('admin.assets.archived.restore', $snapshot))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assets', ['asset_tag' => 'MKT-00071']);
    }

    public function test_inventory_cannot_request_a_restore_for_another_branch(): void
    {
        $inventory = $this->userWithPosition('Inventory Team Leader', 'Inventory');
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        $asset = $this->asset('ALB-00081', ['branch' => 'Alabang']);
        $this->actingAs($supervisor)->post(route('admin.assets.archive', $asset), ['proof_photo' => $this->photo()]);
        $snapshot = ArchivedAsset::where('asset_tag', 'ALB-00081')->firstOrFail();

        $this->actingAs($inventory)->post(route('admin.assets.archived.restore', $snapshot))->assertForbidden();
        $this->get(route('admin.assets.archived'))->assertRedirect();
    }

    public function test_the_supervisor_hands_one_task_to_an_associate_and_can_take_it_back(): void
    {
        $associate = $this->userWithPosition('IT Associate', 'IT');
        $intern = $this->userWithPosition('IT Intern', 'IT');
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        $evp = $this->userWithPosition('Executive Vice President', 'Executive');

        $this->actingAs($intern)->post(route('admin.assets.store'), $this->newAssetPayload());
        $this->post(route('admin.assets.store'), ['name' => 'Second Asset'] + $this->newAssetPayload());
        [$first, $second] = AssetChangeRequest::orderBy('id')->get()->all();

        // The associate cannot decide anything before a handoff, and the EVP cannot hand off.
        $this->actingAs($associate)->post(route('admin.assets.approvals.approve', $first))->assertForbidden();
        $this->actingAs($evp)->post(route('admin.assets.approvals.handoffs.store'), [
            'type' => 'change', 'id' => $first->id, 'to_user_id' => $associate->id,
        ])->assertForbidden();

        $this->actingAs($supervisor)->post(route('admin.assets.approvals.handoffs.store'), [
            'type' => 'change', 'id' => $first->id, 'to_user_id' => $associate->id,
        ])->assertSessionHasNoErrors();
        $this->actingAs($supervisor)->post(route('admin.assets.approvals.handoffs.store'), [
            'type' => 'change', 'id' => $second->id, 'to_user_id' => $associate->id,
        ])->assertSessionHasNoErrors();

        // Only the handed-off tasks show in the associate's queue.
        $this->actingAs($associate)->get(route('admin.assets.approvals.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('requests.data', 2));

        $this->post(route('admin.assets.approvals.approve', $first))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('asset_change_requests', [
            'id' => $first->id,
            'status' => 'approved',
            'reviewed_by' => $associate->id,
            'approved_for_id' => $supervisor->id,
        ]);
        $this->assertDatabaseHas('asset_approval_handoffs', ['asset_change_request_id' => $first->id, 'status' => AssetApprovalHandoff::COMPLETED]);

        $handoff = AssetApprovalHandoff::where('asset_change_request_id', $second->id)->firstOrFail();
        $this->actingAs($supervisor)->post(route('admin.assets.approvals.handoffs.take-back', $handoff))->assertSessionHasNoErrors();
        $this->actingAs($associate)->post(route('admin.assets.approvals.approve', $second))->assertForbidden();
        $this->assertSame('pending', $second->fresh()->status);
    }

    public function test_the_supervisor_hands_several_ticked_tasks_to_one_person(): void
    {
        $associate = $this->userWithPosition('IT Associate', 'IT');
        $intern = $this->userWithPosition('IT Intern', 'IT');
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        $store = route('admin.assets.approvals.handoffs.store');
        $photos = collect(range(1, 5))->map(fn ($number) => \App\Models\AssetPhotoSubmission::create([
            'asset_id' => $this->asset("MKT-0060{$number}")->id, 'submission_type' => 'photo', 'submitted_by' => $intern->id,
            'temporary_path' => "photos/{$number}.jpg", 'status' => $number === 4 ? 'rejected' : 'pending',
        ]));
        $ids = $photos->pluck('id')->all();
        $holders = fn () => AssetApprovalHandoff::where('status', AssetApprovalHandoff::ACTIVE)->pluck('to_user_id', 'asset_photo_submission_id')->all();

        $this->actingAs($associate)->post($store, ['type' => 'photo', 'ids' => $ids, 'to_user_id' => $associate->id])->assertForbidden();
        $this->actingAs($supervisor)->post($store, ['type' => 'photo', 'ids' => $ids, 'to_user_id' => $this->userWithPosition('Cashier Assistant')->id])->assertStatus(422);
        $this->post($store, ['type' => 'staff', 'ids' => [1], 'to_user_id' => $associate->id])->assertSessionHasErrors('ids');
        $this->assertSame([], $holders());

        $this->post($store, ['type' => 'photo', 'ids' => [$ids[0], $ids[1]], 'to_user_id' => $associate->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success', "Handed off 2 photos to {$associate->name}.");
        // The first is with the associate already and the fourth was rejected: both stay as they are, and are named.
        $this->post($store, ['type' => 'photo', 'ids' => [$ids[0], $ids[2], $ids[3]], 'to_user_id' => $intern->id])
            ->assertSessionHas('error', "Handed off 1 of 3 to {$intern->name}. Not handed off: Asset MKT-00601 (already with {$associate->name}), Asset MKT-00604 (already handled).");
        $this->assertSame([$ids[0] => $associate->id, $ids[1] => $associate->id, $ids[2] => $intern->id], $holders());

        $this->actingAs($intern)->post(route('admin.assets.store'), $this->newAssetPayload());
        $this->post(route('admin.assets.store'), ['name' => 'Second Asset'] + $this->newAssetPayload());
        $changes = AssetChangeRequest::pluck('id')->all();
        $this->actingAs($supervisor)->post($store, ['type' => 'change', 'ids' => $changes, 'to_user_id' => $associate->id])
            ->assertSessionHas('success', "Handed off 2 requests to {$associate->name}.");
        $this->assertSame(2, AssetApprovalHandoff::whereIn('asset_change_request_id', $changes)->where('to_user_id', $associate->id)->count());
    }

    public function test_history_shows_your_own_activity_and_everyone_for_the_supervisor(): void
    {
        $associate = $this->userWithPosition('IT Associate', 'IT');
        $other = $this->userWithPosition('IT Intern', 'IT');
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');

        $this->actingAs($associate)->post(route('admin.assets.store'), $this->newAssetPayload());
        $this->actingAs($other)->post(route('admin.assets.store'), ['name' => 'Intern Asset'] + $this->newAssetPayload());
        $this->actingAs($supervisor)->post(route('admin.assets.store'), ['name' => 'Supervisor Asset'] + $this->newAssetPayload());

        $this->actingAs($associate)->get(route('admin.assets.history'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/AssetHistory')
                ->where('seesEverything', false)
                ->where('counts.requests', 1)
                ->where('counts.added', 0)
                ->where('requests', null));
        $this->get(route('admin.assets.history', ['tab' => 'requests']))->assertInertia(fn ($page) => $page->has('requests.data', 1)->where('added', null));

        $this->actingAs($supervisor)->get(route('admin.assets.history', ['tab' => 'added']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('seesEverything', true)
                ->where('counts.requests', 2)
                ->has('added.data', 1)
                ->where('added.data.0.created_by', $supervisor->id));
    }

    public function test_history_rejected_tab_holds_every_rejected_approval_and_follows_who_sent_it(): void
    {
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        $inventory = $this->userWithPosition('Inventory Assistant - Makati', 'Inventory');
        $otherInventory = $this->userWithPosition('Inventory Assistant - Alabang', 'Inventory', $this->alabang);
        $asset = $this->asset('MKT-00077', ['branch' => 'Makati']);

        // An asset request and a photo from the same person, plus one request from someone else, all rejected;
        // a pending request must not appear.
        AssetChangeRequest::create(['requested_by' => $inventory->id, 'action' => 'admin.assets.update', 'summary' => 'Edit MKT-00077', 'payload' => [], 'status' => 'rejected', 'reviewed_by' => $supervisor->id, 'reviewed_at' => now()->subDay(), 'review_note' => 'Wrong serial number']);
        AssetChangeRequest::create(['requested_by' => $otherInventory->id, 'action' => 'admin.assets.archive', 'summary' => 'Archive ALB-1', 'payload' => [], 'status' => 'rejected', 'reviewed_by' => $supervisor->id, 'reviewed_at' => now()->subDays(2), 'review_note' => 'Still in use']);
        AssetChangeRequest::create(['requested_by' => $inventory->id, 'action' => 'admin.assets.update', 'summary' => 'Still waiting', 'payload' => [], 'status' => 'pending']);
        AssetPhotoSubmission::create(['asset_id' => $asset->id, 'submission_type' => 'existing_asset', 'submitted_by' => $inventory->id, 'reviewed_by' => $supervisor->id, 'temporary_path' => 'x.jpg', 'status' => 'rejected', 'rejection_reason' => 'Photo is blurry', 'reviewed_at' => now()]);

        $this->actingAs($inventory)->get(route('admin.assets.history', ['tab' => 'rejected']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/AssetHistory')
                ->has('rejected.data', 2)
                ->where('rejected.data.0.kind', 'photo')
                ->where('rejected.data.0.reason', 'Photo is blurry')
                ->where('rejected.data.0.asset_tag', 'MKT-00077')
                ->where('rejected.data.1.action', 'admin.assets.update')
                ->where('rejected.data.1.reason', 'Wrong serial number'));

        $this->actingAs($otherInventory)->get(route('admin.assets.history', ['tab' => 'rejected']))
            ->assertInertia(fn ($page) => $page->has('rejected.data', 1)->where('rejected.data.0.action', 'admin.assets.archive'));

        $this->actingAs($supervisor)->get(route('admin.assets.history', ['tab' => 'rejected']))
            ->assertInertia(fn ($page) => $page->has('rejected.data', 3));

        $this->actingAs($supervisor)->get(route('admin.assets.history', ['tab' => 'rejected', 'search' => 'blurry']))
            ->assertInertia(fn ($page) => $page->has('rejected.data', 1)->where('rejected.data.0.kind', 'photo'));
    }

    public function test_rejected_pages_mix_photos_and_requests_newest_first(): void
    {
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        foreach (range(1, 20) as $minute) {
            $common = ['status' => 'rejected', 'reviewed_by' => $supervisor->id, 'reviewed_at' => now()->subMinutes($minute)];
            $minute % 2
                ? AssetChangeRequest::create($common + ['requested_by' => $supervisor->id, 'action' => 'admin.assets.update', 'summary' => 'x', 'payload' => [], 'review_note' => "No {$minute}"])
                : AssetPhotoSubmission::create($common + ['submission_type' => 'new_asset', 'submitted_by' => $supervisor->id, 'temporary_path' => 'x.jpg', 'rejection_reason' => "No {$minute}"]);
        }

        $reasons = function (int $number) use ($supervisor) {
            $response = $this->actingAs($supervisor)->get(route('admin.assets.history', ['tab' => 'rejected', 'rejected_page' => $number]))
                ->assertInertia(fn ($page) => $page->where('counts.rejected', 20)->where('rejected.total', 20)->etc());

            return array_column($response->viewData('page')['props']['rejected']['data'], 'reason');
        };
        $this->assertSame(array_map(fn ($minute) => "No {$minute}", range(1, 20)), [...$reasons(1), ...$reasons(2)]);
    }

    public function test_approvals_filters_also_limit_what_select_all_approves(): void
    {
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        $associate = $this->userWithPosition('IT Associate', 'IT');
        $make = fn (array $data) => AssetChangeRequest::create($data + ['requested_by' => $associate->id, 'action' => 'admin.assets.update', 'summary' => 'Edit asset: MKT-00077', 'payload' => [], 'status' => 'pending']);
        $edit = $make([]);
        $archive = $make(['action' => 'admin.assets.archive', 'summary' => 'Archive asset: MKT-00088']);
        $archive->forceFill(['created_at' => now()->subDays(10)])->save();
        $make(['status' => 'rejected', 'review_note' => 'Wrong serial', 'reviewed_by' => $supervisor->id, 'reviewed_at' => now()]);
        $make(['status' => 'approved', 'reviewed_by' => $supervisor->id, 'reviewed_at' => now()]);

        $this->actingAs($supervisor);
        $pending = fn (array $filters, array $ids) => $this->get(route('admin.assets.approvals.index', $filters))
            ->assertInertia(fn ($page) => $page->where('pendingChangeIds', $ids)->has('requests.data', count($ids))->where('pendingTotal', 2));
        $pending([], [$edit->id, $archive->id]);
        $pending(['search' => '00088'], [$archive->id]);
        $pending(['search' => $associate->name], [$edit->id, $archive->id]);
        $pending(['action' => 'admin.assets.update'], [$edit->id]);
        $pending(['from' => now()->toDateString(), 'to' => now()->toDateString()], [$edit->id]);
        $pending(['to' => now()->subDays(10)->toDateString()], [$archive->id]);

        $this->get(route('admin.assets.approvals.index', ['view' => 'history', 'status' => 'rejected', 'search' => 'serial']))
            ->assertInertia(fn ($page) => $page->has('history.data', 1)->where('history.data.0.review_note', 'Wrong serial'));
    }

    public function test_rejected_tab_scope_it_staff_switch_while_approvers_and_inventory_do_not(): void
    {
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        $associate = $this->userWithPosition('IT Associate', 'IT');
        $inventory = $this->userWithPosition('Inventory Assistant - Makati', 'Inventory');

        foreach ([[$associate, 'Associate edit'], [$inventory, 'Inventory edit']] as [$sender, $summary]) {
            AssetChangeRequest::create(['requested_by' => $sender->id, 'action' => 'admin.assets.update', 'summary' => $summary, 'payload' => [], 'status' => 'rejected', 'reviewed_by' => $supervisor->id, 'reviewed_at' => now(), 'review_note' => 'No']);
        }

        // IT staff start on their own rejections and can switch to everyone's.
        $this->actingAs($associate)->get(route('admin.assets.history', ['tab' => 'rejected']))
            ->assertInertia(fn ($page) => $page->where('canSwitchRejectedScope', true)->where('rejectedScope', 'mine')->has('rejected.data', 1)->where('rejected.data.0.summary', 'Associate edit'));
        $this->actingAs($associate)->get(route('admin.assets.history', ['tab' => 'rejected', 'scope' => 'all']))
            ->assertInertia(fn ($page) => $page->where('rejectedScope', 'all')->has('rejected.data', 2));

        // The IT Supervisor acts directly, so there is nothing of theirs to filter: everyone's, no switch.
        $this->actingAs($supervisor)->get(route('admin.assets.history', ['tab' => 'rejected', 'scope' => 'mine']))
            ->assertInertia(fn ($page) => $page->where('canSwitchRejectedScope', false)->where('rejectedScope', 'all')->has('rejected.data', 2));

        // Inventory only ever sees their own, even if they ask for everyone's.
        $this->actingAs($inventory)->get(route('admin.assets.history', ['tab' => 'rejected', 'scope' => 'all']))
            ->assertInertia(fn ($page) => $page->where('canSwitchRejectedScope', false)->where('rejectedScope', 'mine')->has('rejected.data', 1)->where('rejected.data.0.summary', 'Inventory edit'));
    }
    public function test_my_assets_downloads_my_accountable_assets_as_excel(): void
    {
        $staff = $this->userWithPosition('Veterinarian', 'Clinic');
        $this->asset('MKT-00091', ['branch' => 'Makati', 'user_id' => $staff->id]);

        $response = $this->actingAs($staff)->get(route('staff.assets.export-excel'));

        $response->assertOk();
        $this->assertStringContainsString('my-assets-', (string) $response->headers->get('content-disposition'));
    }

    public function test_the_old_csv_import_is_gone_and_an_old_request_for_it_is_refused_cleanly(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('admin.assets.import'));
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('admin.assets.import-workbook'));

        $associate = $this->userWithPosition('IT Associate', 'IT');
        $supervisor = $this->userWithPosition('IT Team Leader', 'IT');
        $change = AssetChangeRequest::create([
            'requested_by' => $associate->id, 'action' => 'admin.assets.import', 'summary' => 'Import asset CSV',
            'payload' => [], 'status' => 'pending',
        ]);

        $this->actingAs($supervisor)->post(route('admin.assets.approvals.approve', $change))
            ->assertSessionHasErrors('approval');
        $this->assertSame('pending', $change->fresh()->status);
    }

    /** As the browser reads them: the first id, then the difference to the one before. */
    private function idsFrom(array $steps): array
    {
        return array_map(function ($step) use (&$id) {
            return $id += $step;
        }, $steps);
    }
}
