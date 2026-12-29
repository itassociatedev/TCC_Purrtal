<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetChangeRequest;
use App\Models\AssetStaffRequest;
use App\Models\Department;
use App\Models\Role;
use Tests\Support\AssetTestPositions;
use App\Models\SystemLog;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Accountability plan, Phase 4: staff issue reports and return requests, and IT's queue. */
class AssetStaffRequestTest extends TestCase
{
    use RefreshDatabase;

    private function itUser(string $role): User
    {
        $it = Department::firstOrCreate(['name' => 'IT']);

        return User::factory()->create(['department_id' => $it->id, 'role_id' => Role::firstOrCreate(['name' => $role])->id, 'position_id' => AssetTestPositions::idFor($role)]);
    }

    private function personal(User $user, string $tag = 'MKT-00001'): Asset
    {
        $asset = Asset::create(['name' => 'Laptop '.$tag, 'asset_tag' => $tag, 'condition' => 'Good']);
        app(AssetAccountabilityService::class)->assign($asset, 'individual', [$user->id], $user->id, new AccountabilityContext(null, 'test'));

        return $asset->fresh();
    }

    private function shared(User $leader, User $member, string $tag = 'MKT-00002'): Asset
    {
        $asset = Asset::create(['name' => 'Printer '.$tag, 'asset_tag' => $tag, 'condition' => 'Good']);
        app(AssetAccountabilityService::class)->assign($asset, 'shared', [$leader->id, $member->id], $leader->id, new AccountabilityContext(null, 'test'));

        return $asset->fresh();
    }

    private function returnRequest(User $user, Asset $asset): AssetStaffRequest
    {
        $this->actingAs($user)->postJson(route('staff.assets.return-requests.store', $asset), ['description' => 'Leaving the team.'])->assertCreated();

        return AssetStaffRequest::where('kind', 'return')->latest('id')->firstOrFail();
    }

    /** Requests from before every request got a ticket are still handled in Asset Approvals. */
    private function withoutTickets(): void
    {
        AssetStaffRequest::query()->update(['ticket_id' => null]);
    }

    // ---- Task 4.2: staff routes ----

    public function test_holder_reports_an_issue_with_a_photo_and_it_sees_it(): void
    {
        Storage::fake('public');
        $employee = User::factory()->create(['name' => 'Ana Cruz']);
        $asset = $this->personal($employee);

        $this->actingAs($employee)->post(route('staff.assets.issues.store', $asset), [
            'issue_type' => 'needs_repair', 'description' => 'Fan is loud.',
            'photo' => UploadedFile::fake()->image('fan.jpg', 300, 200),
        ])->assertSessionHasNoErrors();

        $request = AssetStaffRequest::firstOrFail();
        $this->assertSame(['issue', 'needs_repair', 'open', $employee->id], [$request->kind, $request->issue_type, $request->status, $request->user_id]);
        Storage::disk('public')->assertExists($request->photo_path);
        $this->assertTrue(SystemLog::where('action', 'Report Asset Issue')->exists());
        $this->withoutTickets();

        $this->actingAs($this->itUser('IT Supervisor'))
            ->getJson(route('admin.assets.staff-requests.index'))
            ->assertOk()
            ->assertJsonPath('requests.0.id', $request->id)
            ->assertJsonPath('requests.0.employee', 'Ana Cruz')
            ->assertJsonPath('requests.0.asset_tag', 'MKT-00001')
            ->assertJsonPath('requests.0.photo_url', Storage::disk('public')->url($request->photo_path));
    }

    public function test_non_holder_is_forbidden_from_both_routes(): void
    {
        $asset = $this->personal(User::factory()->create());
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->postJson(route('staff.assets.issues.store', $asset), ['issue_type' => 'damaged', 'description' => 'x'])->assertForbidden();
        $this->actingAs($stranger)->postJson(route('staff.assets.return-requests.store', $asset))->assertForbidden();
        $this->assertSame(0, AssetStaffRequest::count());
    }

    public function test_former_holder_is_forbidden(): void
    {
        $employee = User::factory()->create();
        $asset = $this->personal($employee);
        app(AssetAccountabilityService::class)->release($asset, 'unassigned', new AccountabilityContext(null, 'test'));

        $this->actingAs($employee)->postJson(route('staff.assets.issues.store', $asset), ['issue_type' => 'damaged', 'description' => 'x'])->assertForbidden();
    }

    public function test_a_second_open_request_of_the_same_kind_is_refused(): void
    {
        $employee = User::factory()->create();
        $asset = $this->personal($employee);
        $issue = ['issue_type' => 'damaged', 'description' => 'Cracked.'];

        $this->actingAs($employee)->postJson(route('staff.assets.issues.store', $asset), $issue)->assertCreated();
        $this->actingAs($employee)->postJson(route('staff.assets.issues.store', $asset), $issue)->assertStatus(422);
        // A different kind is fine.
        $this->actingAs($employee)->postJson(route('staff.assets.return-requests.store', $asset))->assertCreated();

        // Once IT closes the issue, a new one can be filed.
        AssetStaffRequest::where('kind', 'issue')->update(['status' => 'resolved']);
        $this->actingAs($employee)->postJson(route('staff.assets.issues.store', $asset), $issue)->assertCreated();
    }

    public function test_issue_needs_a_type_and_description(): void
    {
        $employee = User::factory()->create();
        $asset = $this->personal($employee);

        $this->actingAs($employee)->postJson(route('staff.assets.issues.store', $asset), ['issue_type' => 'exploded'])
            ->assertStatus(422)->assertJsonValidationErrors(['issue_type', 'description']);
    }

    public function test_shared_member_can_report_but_only_the_leader_requests_a_return(): void
    {
        [$leader, $member] = User::factory()->count(2)->create();
        $asset = $this->shared($leader, $member);

        $this->actingAs($member)->postJson(route('staff.assets.issues.store', $asset), ['issue_type' => 'damaged', 'description' => 'Paper jam.'])->assertCreated();
        $this->actingAs($member)->postJson(route('staff.assets.return-requests.store', $asset))
            ->assertForbidden()->assertJsonPath('message', 'Only the team leader can request a return of a shared asset. Ask your team leader, or report an issue instead.');
        $this->actingAs($leader)->postJson(route('staff.assets.return-requests.store', $asset))->assertCreated();
    }

    // ---- Task 4.3: IT queue ----

    public function test_it_moves_an_issue_through_its_statuses_with_logs(): void
    {
        $employee = User::factory()->create();
        $asset = $this->personal($employee);
        $this->actingAs($employee)->postJson(route('staff.assets.issues.store', $asset), ['issue_type' => 'damaged', 'description' => 'Cracked.'])->assertCreated();
        $this->withoutTickets();
        $request = AssetStaffRequest::firstOrFail();
        $associate = $this->itUser('IT Supervisor');
        // IT associates/interns cannot handle staff requests; only the supervisor, EVP or a delegate.
        $this->actingAs($this->itUser('IT Associate'))->patch(route('admin.assets.staff-requests.update', $request), ['status' => 'in_progress'])->assertForbidden();

        $this->actingAs($associate)->patch(route('admin.assets.staff-requests.update', $request), ['status' => 'in_progress'])->assertSessionHasNoErrors();
        $this->assertSame('in_progress', $request->fresh()->status);
        $this->assertNull($request->fresh()->resolved_at);

        $this->actingAs($associate)->patch(route('admin.assets.staff-requests.update', $request), ['status' => 'resolved', 'resolution_note' => 'Screen replaced.'])->assertSessionHasNoErrors();
        $request->refresh();
        $this->assertSame(['resolved', $associate->id, 'Screen replaced.'], [$request->status, $request->handled_by, $request->resolution_note]);
        $this->assertNotNull($request->resolved_at);
        $this->assertSame(2, SystemLog::where('action', 'Handle Asset Staff Request')->count());

        // Closed requests can't be changed again, and the holder is untouched.
        $this->actingAs($associate)->patch(route('admin.assets.staff-requests.update', $request), ['status' => 'rejected', 'resolution_note' => 'x'])->assertSessionHasErrors('request');
        $this->assertSame($employee->id, $asset->fresh()->user_id);
    }

    public function test_rejecting_needs_a_reason_and_returns_cannot_be_resolved_by_status(): void
    {
        $employee = User::factory()->create();
        $asset = $this->personal($employee);
        $request = $this->returnRequest($employee, $asset);
        $supervisor = $this->itUser('IT Supervisor');

        $this->actingAs($supervisor)->patch(route('admin.assets.staff-requests.update', $request), ['status' => 'resolved'])->assertSessionHasErrors('status');
        $this->actingAs($supervisor)->patch(route('admin.assets.staff-requests.update', $request), ['status' => 'rejected'])->assertSessionHasErrors('resolution_note');
        $this->actingAs($supervisor)->patch(route('admin.assets.staff-requests.update', $request), ['status' => 'rejected', 'resolution_note' => 'Still needed at the branch.'])->assertSessionHasNoErrors();

        $this->assertSame('rejected', $request->fresh()->status);
        $this->assertSame($employee->id, $asset->fresh()->user_id);
    }

    public function test_regular_staff_cannot_open_the_it_queue(): void
    {
        $status = $this->actingAs(User::factory()->create())->get(route('admin.assets.staff-requests.index'))->status();

        $this->assertContains($status, [302, 403]);
    }

    public function test_supervisor_confirms_a_leaders_return(): void
    {
        [$leader, $member] = User::factory()->count(2)->create();
        $asset = $this->shared($leader, $member);
        $request = $this->returnRequest($leader, $asset);
        $supervisor = $this->itUser('IT Supervisor');

        $this->actingAs($supervisor)->post(route('admin.assets.confirm-return', $request), ['condition_on_return' => 'Fair', 'resolution_note' => 'Received at Makati.'])
            ->assertSessionHasNoErrors();

        $asset->refresh();
        $this->assertSame('In Storage', $asset->asset_status);
        $this->assertNull($asset->user_id);
        $this->assertSame('Fair', $asset->condition);
        $this->assertSame(0, $asset->accountableUsers()->count());
        $rows = AssetAssignment::where('asset_id', $asset->id)->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertNotNull($row->released_at);
            $this->assertSame('returned', $row->release_reason);
            $this->assertSame('Fair', $row->condition_on_return);
            $this->assertSame($supervisor->id, $row->released_by);
        }
        $request->refresh();
        $this->assertSame(['resolved', $supervisor->id], [$request->status, $request->handled_by]);
        $this->assertTrue(SystemLog::where('action', 'Release Accountability')->where('description', 'like', '%returned%Fair%')->exists());
    }

    public function test_confirming_a_return_needs_a_condition(): void
    {
        $employee = User::factory()->create();
        $asset = $this->personal($employee);
        $request = $this->returnRequest($employee, $asset);

        $this->actingAs($this->itUser('IT Supervisor'))->post(route('admin.assets.confirm-return', $request), [])
            ->assertSessionHasErrors('condition_on_return');
        $this->assertSame($employee->id, $asset->fresh()->user_id);
    }

    public function test_associate_confirm_is_queued_and_applies_on_approval(): void
    {
        $employee = User::factory()->create(['name' => 'Ben Dy']);
        $asset = $this->personal($employee);
        $request = $this->returnRequest($employee, $asset);
        $associate = $this->itUser('IT Associate');

        $this->actingAs($associate)->post(route('admin.assets.confirm-return', $request), ['condition_on_return' => 'Good']);

        $this->assertSame($employee->id, $asset->fresh()->user_id);
        $this->assertSame('open', $request->fresh()->status);
        $change = AssetChangeRequest::where('requested_by', $associate->id)->firstOrFail();
        $this->assertSame('admin.assets.confirm-return', $change->action);
        $this->assertSame($request->id, $change->target_id);
        $this->assertStringContainsString('MKT-00001', $change->summary);
        $this->assertStringContainsString('Ben Dy', $change->summary);

        $supervisor = $this->itUser('IT Supervisor');
        $this->actingAs($supervisor)->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();

        $this->assertSame('approved', $change->fresh()->status);
        $this->assertNull($asset->fresh()->user_id);
        $row = AssetAssignment::where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame(['returned', $supervisor->id, 'Good'], [$row->release_reason, $row->released_by, $row->condition_on_return]);
        // Who asked and which approval it was are on the release log line.
        $this->assertTrue(SystemLog::where('action', 'Release Accountability')->where('description', 'like', "%request #{$change->id}%")->exists());
        $this->assertSame('resolved', $request->fresh()->status);
    }

    public function test_return_is_refused_if_the_employee_no_longer_holds_the_asset(): void
    {
        $employee = User::factory()->create();
        $asset = $this->personal($employee);
        $request = $this->returnRequest($employee, $asset);
        app(AssetAccountabilityService::class)->assign($asset, 'individual', [User::factory()->create()->id], null, new AccountabilityContext(null, 'test'));

        $this->actingAs($this->itUser('IT Supervisor'))->post(route('admin.assets.confirm-return', $request), ['condition_on_return' => 'Good'])
            ->assertSessionHasErrors('request');
        $this->assertNotNull($asset->fresh()->user_id);
    }

    public function test_an_old_return_request_does_not_release_a_newer_assignment(): void
    {
        $ana = User::factory()->create();
        $asset = $this->personal($ana);
        $request = $this->returnRequest($ana, $asset);
        $service = app(AssetAccountabilityService::class);
        $ctx = new AccountabilityContext(null, 'test');
        $service->assign($asset, 'individual', [User::factory()->create()->id], null, $ctx);
        $service->assign($asset->fresh(), 'individual', [$ana->id], $ana->id, $ctx);

        $this->actingAs($this->itUser('IT Supervisor'))->post(route('admin.assets.confirm-return', $request), ['condition_on_return' => 'Good'])
            ->assertSessionHasErrors('request');
        $this->assertSame($ana->id, $asset->fresh()->user_id);
        // It closed by itself when the asset went to someone else.
        $this->assertSame('resolved', $request->fresh()->status);
    }

    public function test_asset_approvals_page_shows_the_staff_requests_tab_and_open_count(): void
    {
        $employee = User::factory()->create();
        $asset = $this->personal($employee);
        $this->returnRequest($employee, $asset);
        $this->withoutTickets();

        $this->actingAs($this->itUser('IT Supervisor'))->get(route('admin.assets.approvals.index', ['tab' => 'staff-requests']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('canHandleStaffRequests', true)
                ->where('openStaffRequestCount', 1)
                ->where('initialTab', 'changes')
                ->etc());

        $this->actingAs($this->itUser('IT Supervisor'))->get(route('admin.assets.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->missing('canHandleStaffRequests')->etc());
    }

    public function test_supervisor_hands_a_staff_request_to_an_it_associate_who_handles_only_that_one(): void
    {
        $employee = User::factory()->create();
        $supervisor = $this->itUser('IT Supervisor');
        $associate = $this->itUser('IT Associate');
        $handed = $this->returnRequest($employee, $this->personal($employee, 'MKT-00011'));
        $other = $this->returnRequest($employee, $this->personal($employee, 'MKT-00012'));
        $this->withoutTickets();

        // Without a hand-off the associate cannot open or update staff requests.
        $this->actingAs($associate)->getJson(route('admin.assets.staff-requests.index'))->assertRedirect(route('dashboard'));

        $this->actingAs($supervisor)->post(route('admin.assets.approvals.handoffs.store'), ['type' => 'staff', 'id' => $handed->id, 'to_user_id' => $associate->id])
            ->assertSessionHasNoErrors();
        $this->actingAs($supervisor)->getJson(route('admin.assets.staff-requests.index'))
            ->assertOk()
            ->assertJsonPath('requests.0.handoff.to.id', $associate->id);

        // The associate sees and updates only the handed-off request.
        $this->actingAs($associate)->getJson(route('admin.assets.staff-requests.index'))
            ->assertOk()
            ->assertJsonCount(1, 'requests')
            ->assertJsonPath('requests.0.id', $handed->id)
            ->assertJsonPath('requests.0.can_confirm_directly', true);
        $this->actingAs($associate)->patch(route('admin.assets.staff-requests.update', $other), ['status' => 'in_progress'])->assertForbidden();
        $this->actingAs($associate)->patch(route('admin.assets.staff-requests.update', $handed), ['status' => 'in_progress'])->assertSessionHasNoErrors();

        // Confirming the return is direct (no approval request) and closes the hand-off.
        $this->actingAs($associate)->post(route('admin.assets.confirm-return', $handed), ['condition_on_return' => 'Good'])->assertSessionHasNoErrors();
        $this->assertSame('resolved', $handed->fresh()->status);
        $this->assertSame(0, AssetChangeRequest::count());
        $this->assertDatabaseHas('asset_approval_handoffs', ['asset_staff_request_id' => $handed->id, 'status' => 'completed']);
        $this->actingAs($associate)->getJson(route('admin.assets.staff-requests.index'))->assertRedirect(route('dashboard'));

        // Taken back: the associate loses it again.
        $this->actingAs($supervisor)->post(route('admin.assets.approvals.handoffs.store'), ['type' => 'staff', 'id' => $other->id, 'to_user_id' => $associate->id]);
        $handoff = \App\Models\AssetApprovalHandoff::where('asset_staff_request_id', $other->id)->firstOrFail();
        $this->actingAs($supervisor)->post(route('admin.assets.approvals.handoffs.take-back', $handoff))->assertSessionHasNoErrors();
        $this->actingAs($associate)->patch(route('admin.assets.staff-requests.update', $other), ['status' => 'in_progress'])->assertForbidden();
    }
}
