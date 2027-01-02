<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetApprovalDelegation;
use App\Models\AssetChangeRequest;
use App\Models\AssetDropdownOption;
use App\Models\AssetPhotoSubmission;
use App\Models\AssetStaffRequest;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Services\AssetArchiver;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** What the asset pages refuse, and what they say about it. */
class AssetRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private User $associate;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->supervisor = User::factory()->create(['position_id' => AssetTestPositions::idFor('IT Supervisor')]);
        $this->associate = User::factory()->create(['position_id' => AssetTestPositions::idFor('IT Associate')]);
        $this->ana = User::factory()->create(['name' => 'Ana Cruz']);
        $this->actingAs($this->supervisor);
    }

    private function asset(string $tag = 'GH-00001', array $with = []): Asset
    {
        return Asset::create($with + ['name' => 'Laptop', 'asset_tag' => $tag, 'branch' => 'Greenhills', 'condition' => 'Good', 'asset_status' => 'In Storage']);
    }

    private function heldByAna(string $tag = 'GH-00001'): Asset
    {
        $asset = $this->asset($tag);
        $this->give($asset, [$this->ana]);

        return $asset->fresh();
    }

    private function give(Asset $asset, array $users, string $type = 'individual'): void
    {
        app(AssetAccountabilityService::class)->assign($asset->fresh(), $type, array_map(fn (User $user) => $user->id, $users), $users[0]->id, new AccountabilityContext($this->supervisor, 'test'));
    }

    private function edit(Asset $asset, array $change)
    {
        return $this->put(route('admin.assets.update', $asset->id), $change + [
            'name' => $asset->name, 'asset_tag' => $asset->asset_tag, 'branch' => $asset->branch, 'condition' => $asset->condition,
            'asset_status' => $asset->asset_status, 'user_id' => $asset->user_id, 'accountability_type' => $asset->accountability_type,
        ]);
    }

    private function add(array $with)
    {
        return $this->post(route('admin.assets.store'), $with + ['name' => 'Mouse', 'branch' => 'Greenhills', 'condition' => 'Good', 'asset_status' => 'In Storage', 'qty' => 1]);
    }

    private function askReturn(Asset $asset): AssetStaffRequest
    {
        $this->actingAs($this->ana)->postJson(route('staff.assets.return-requests.store', $asset), ['description' => 'Leaving.'])->assertCreated();
        $this->actingAs($this->supervisor);

        return AssetStaffRequest::latest('id')->firstOrFail();
    }

    public function test_an_asset_someone_holds_cannot_become_disposed_on_any_page(): void
    {
        $asset = $this->heldByAna();
        $this->edit($asset, ['asset_status' => 'Disposed'])->assertSessionHasErrors('asset_status');
        try {
            $asset->update(['asset_status' => 'Disposed']);
            $this->fail('A held asset became Disposed.');
        } catch (ValidationException $refused) {
            $this->assertStringContainsString('still accountable', $refused->getMessage());
        }
        $this->assertNotSame('Disposed', $asset->fresh()->asset_status);

        $free = $this->asset('GH-00002');
        $this->edit($free, ['asset_status' => 'Disposed'])->assertSessionHasNoErrors();
        $this->assertSame('Disposed', $free->fresh()->asset_status);
    }

    public function test_different_assets_can_have_the_same_serial_number(): void
    {
        $this->asset('GH-00001', ['serial_no' => 'ABC-123']);
        $this->add(['serial_no' => 'ABC-123'])->assertSessionHasNoErrors();
        $this->add(['qty' => 2, 'serial_no' => 'ABC-123'])->assertSessionHasNoErrors();
        $other = $this->asset('GH-00090', ['serial_no' => 'XYZ-9']);
        $this->edit($other, ['serial_no' => 'ABC-123'])->assertSessionHasNoErrors();

        $this->actingAs($this->associate);
        $this->add(['serial_no' => 'ABC-123'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('admin.assets.approvals.approve', AssetChangeRequest::sole()))->assertSessionHasNoErrors();

        $same = Asset::where('serial_no', 'ABC-123')->pluck('asset_tag');
        $this->assertSame([6, 6], [$same->count(), $same->unique()->count()]);
    }

    public function test_details_that_cannot_be_true_are_refused(): void
    {
        $this->add(['purchase_date' => now()->addYear()->toDateString()])->assertSessionHasErrors('purchase_date');
        $this->add(['purchase_date' => '2026-05-01', 'warranty_expiration' => '2026-04-01'])->assertSessionHasErrors('warranty_expiration');
        $this->add(['unit_value' => '99999999999999'])->assertSessionHasErrors('unit_value');
        $this->assertSame(0, Asset::count());
    }

    public function test_an_emptied_unit_value_is_saved_as_zero(): void
    {
        $asset = $this->asset('GH-00001', ['unit_value' => 500]);
        $this->edit($asset, ['unit_value' => ''])->assertSessionHasNoErrors();
        $this->assertEquals(0, $asset->fresh()->unit_value);
    }

    public function test_a_request_that_could_never_be_approved_is_refused_when_it_is_sent(): void
    {
        $this->asset('GH-00001');
        $this->actingAs($this->associate);
        $this->add(['asset_tag' => 'GH-00001'])->assertSessionHasErrors('asset_tag');
        $this->assertSame(0, AssetChangeRequest::count());

        $before = [Asset::count(), DB::table('system_logs')->where('action', 'Create')->count()];
        $this->add([])->assertSessionHasNoErrors();
        $this->assertSame(1, AssetChangeRequest::where('status', 'pending')->count());
        // Only tried, not saved.
        $this->assertSame($before, [Asset::count(), DB::table('system_logs')->where('action', 'Create')->count()]);
    }

    public function test_a_page_opened_before_the_asset_was_archived_says_so(): void
    {
        $asset = $this->asset();
        app(AssetArchiver::class)->archive($asset, $this->supervisor->id, null);
        $this->edit($asset, [])->assertSessionHasErrors(['asset' => 'GH-00001 was archived, so nothing was changed. Restore it in Archived Assets first, or leave it out.']);
        $this->post(route('admin.assets.accountability', $asset->id), ['type' => 'individual'])->assertSessionHasErrors('asset');
        $this->post(route('admin.assets.archive', $asset->id))->assertSessionHasErrors('asset');
    }

    public function test_statuses_with_rules_cannot_be_renamed_or_removed(): void
    {
        $status = AssetDropdownOption::firstOrCreate(['type' => 'status', 'value' => 'Disposed']);
        $this->delete(route('admin.assets.settings.options.destroy', $status))->assertSessionHasErrors();
        $this->assertModelExists($status);
    }

    public function test_a_return_request_closes_when_the_asset_leaves_the_employee_another_way(): void
    {
        $asset = $this->heldByAna();
        $request = $this->askReturn($asset);
        $this->give($asset, [User::factory()->create()]);

        $this->assertSame('resolved', $request->fresh()->status);
        $this->assertStringContainsString('someone else is accountable', $request->fresh()->resolution_note);
    }

    public function test_a_return_request_stays_open_when_only_the_accountability_type_changes(): void
    {
        $asset = $this->heldByAna();
        $request = $this->askReturn($asset);
        $this->give($asset, [$this->ana, User::factory()->create()], 'shared');

        $this->assertSame('open', $request->fresh()->status);
        $this->assertTrue($request->fresh()->stillHeld());
    }

    public function test_archiving_closes_the_return_request_and_restoring_opens_it_again(): void
    {
        $asset = $this->heldByAna();
        $request = $this->askReturn($asset);
        $archived = app(AssetArchiver::class)->archive($asset->fresh(), $this->supervisor->id, null);
        $this->assertSame('resolved', $request->fresh()->status);

        $this->post(route('admin.assets.archived.restore', $archived))->assertSessionHasNoErrors();
        $this->assertSame(['open', null], [$request->fresh()->status, $request->fresh()->resolution_note]);
        $this->assertTrue($request->fresh()->stillHeld());
    }

    public function test_archiving_tells_the_sender_that_their_photo_was_not_reviewed(): void
    {
        $asset = $this->asset();
        AssetPhotoSubmission::create(['asset_id' => $asset->id, 'submitted_by' => $this->ana->id, 'temporary_path' => 'x.jpg', 'status' => 'pending']);
        $this->assertStringContainsString('1 photo(s)', AssetArchiver::waitingPhotosNote([$asset->id]));
        app(AssetArchiver::class)->archive($asset, $this->supervisor->id, null);

        $this->assertTrue($this->ana->notifications()->get()->contains(fn ($note) => str_contains(json_encode($note->data), 'Your photo was not reviewed')));
    }

    public function test_one_approval_period_at_a_time_and_revoking_ends_all_access(): void
    {
        $send = fn ($from, $to) => $this->post(route('admin.assets.approvals.delegations.store'), ['associate_id' => $this->associate->id, 'starts_at' => $from->toDateTimeString(), 'ends_at' => $to->toDateTimeString()]);
        $send(now()->subDays(3), now()->subDay())->assertSessionHasErrors('ends_at');
        $send(now()->subHour(), now()->addDay())->assertSessionHasNoErrors();
        $send(now(), now()->addDays(2))->assertSessionHasErrors('associate_id');
        $send(now()->addDays(3), now()->addDays(4))->assertSessionHasNoErrors();

        // Two that overlap, from before this was refused.
        $first = AssetApprovalDelegation::oldest('id')->firstOrFail();
        $first->replicate()->save();
        $this->delete(route('admin.assets.approvals.delegations.revoke', $first))->assertSessionHasNoErrors();
        $this->assertSame(1, AssetApprovalDelegation::whereNull('revoked_at')->count());
    }

    public function test_it_prints_the_form_of_one_employee_and_others_cannot(): void
    {
        $this->heldByAna();
        $this->get(route('masterlist.pdf', ['employee' => $this->ana->id]))->assertRedirect(route('admin.assets.forms.print', $this->ana));
        $this->get(route('admin.assets.forms.print', $this->ana))->assertStatus(409);
        \App\Models\AssetAssignment::where('user_id', $this->ana->id)->update(['acknowledged_at' => now()]);
        $this->get(route('admin.assets.forms.print', $this->ana))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->ana)->get(route('masterlist.pdf', ['employee' => $this->ana->id]))->assertForbidden();
    }

    public function test_an_expired_page_can_ask_whether_the_login_still_works(): void
    {
        $this->get('/signed-in')->assertOk()->assertExactJson(['signed_in' => true]);
        auth()->logout();
        $this->get('/signed-in')->assertOk()->assertExactJson(['signed_in' => false]);
    }

    public function test_a_newer_update_from_a_ticket_removes_the_picture_of_the_one_it_replaces(): void
    {
        Storage::disk('local')->put('asset-change-requests/old/broken.jpg', UploadedFile::fake()->image('a.jpg')->getContent());
        $change = AssetChangeRequest::create(['action' => \App\Services\AssetTickets::UPDATE_ACTION, 'status' => 'pending', 'summary' => 'Fix', 'requested_by' => $this->associate->id,
            'payload' => [], 'files' => ['broken_photo' => ['path' => 'asset-change-requests/old/broken.jpg']]]);
        (fn () => $this->dropUpdate($change, 'Replaced.'))->call(app(\App\Services\AssetTickets::class));

        $this->assertSame('rejected', $change->fresh()->status);
        Storage::disk('local')->assertMissing('asset-change-requests/old/broken.jpg');
    }
}
