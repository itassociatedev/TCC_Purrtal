<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetStaffRequest;
use App\Models\Department;
use App\Models\Role;
use Tests\Support\AssetTestPositions;
use App\Models\User;
use App\Notifications\AssetAssignedNotification;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Accountability plan, Phase 3: digital and paper acknowledgment, PDFs, notifications. */
class AssetAcknowledgmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Employee acknowledgment is retired by default; these tests cover the legacy flow behind its switch.
        config(['asset-accountability.acknowledgment_enabled' => true]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role_id' => Role::create(['name' => 'Admin'])->id, 'position_id' => AssetTestPositions::idFor('Admin')]);
    }

    private function itUser(string $role): User
    {
        $it = Department::firstOrCreate(['name' => 'IT']);

        return User::factory()->create(['department_id' => $it->id, 'role_id' => Role::create(['name' => $role])->id, 'position_id' => AssetTestPositions::idFor($role)]);
    }

    private function assign(User $user, string $tag = 'MKT-00001', ?User $actor = null): AssetAssignment
    {
        $asset = Asset::create(['name' => 'Laptop '.$tag, 'asset_tag' => $tag, 'condition' => 'Good']);
        app(AssetAccountabilityService::class)->assign($asset, 'individual', [$user->id], $user->id, new AccountabilityContext($actor, 'test'));

        return AssetAssignment::open()->where('asset_id', $asset->id)->firstOrFail();
    }

    // ---- Task 3.1: in-app acknowledgment ----

    public function test_employee_acknowledges_their_own_assignment(): void
    {
        $employee = User::factory()->create();
        $row = $this->assign($employee);

        $this->actingAs($employee)
            ->postJson(route('staff.assets.acknowledge', $row), ['condition' => 'good'], ['User-Agent' => 'TestBrowser'])
            ->assertOk();

        $row->refresh();
        $this->assertNotNull($row->acknowledged_at);
        $this->assertSame('in_app', $row->acknowledgment_method);
        $this->assertSame($employee->id, $row->acknowledged_by);
        $this->assertSame('good', $row->acknowledgment_condition);
        $this->assertSame('TestBrowser', $row->acknowledged_user_agent);
        $this->assertNotNull($row->acknowledged_ip);
        $this->assertSame(0, AssetStaffRequest::count());
    }

    public function test_another_users_assignment_is_forbidden(): void
    {
        $row = $this->assign(User::factory()->create());

        $this->actingAs(User::factory()->create())
            ->postJson(route('staff.assets.acknowledge', $row), ['condition' => 'good'])
            ->assertForbidden();
        $this->assertNull($row->fresh()->acknowledged_at);
    }

    public function test_second_acknowledgment_and_released_rows_are_refused(): void
    {
        $employee = User::factory()->create();
        $row = $this->assign($employee);
        $this->actingAs($employee)->postJson(route('staff.assets.acknowledge', $row), ['condition' => 'good'])->assertOk();
        $this->actingAs($employee)->postJson(route('staff.assets.acknowledge', $row), ['condition' => 'good'])->assertStatus(422);

        $released = $this->assign($employee, 'MKT-00002');
        app(AssetAccountabilityService::class)->release(Asset::findOrFail($released->asset_id), 'unassigned', new AccountabilityContext(null, 'test'));
        $this->actingAs($employee)->postJson(route('staff.assets.acknowledge', $released), ['condition' => 'good'])->assertStatus(422);
    }

    public function test_acknowledging_with_an_issue_opens_a_staff_request_with_the_photo(): void
    {
        Storage::fake('public');
        $employee = User::factory()->create();
        $row = $this->assign($employee);

        $this->actingAs($employee)->postJson(route('staff.assets.acknowledge', $row), ['condition' => 'has_issue'])
            ->assertStatus(422)->assertJsonValidationErrors('note');

        $this->actingAs($employee)->post(route('staff.assets.acknowledge', $row), [
            'condition' => 'has_issue', 'issue_type' => 'damaged', 'note' => 'Cracked screen corner.',
            'photo' => UploadedFile::fake()->image('crack.jpg', 400, 300),
        ])->assertSessionHasNoErrors();

        $request = AssetStaffRequest::firstOrFail();
        $this->assertSame(['issue', 'damaged', 'open', 'Cracked screen corner.'], [$request->kind, $request->issue_type, $request->status, $request->description]);
        $this->assertSame($row->id, $request->assignment_id);
        $this->assertNotNull($request->photo_path);
        Storage::disk('public')->assertExists($request->photo_path);
        $this->assertSame('has_issue', $row->fresh()->acknowledgment_condition);
    }

    public function test_each_shared_member_acknowledges_their_own_row(): void
    {
        [$leader, $member] = User::factory()->count(2)->create();
        $asset = Asset::create(['name' => 'Printer', 'asset_tag' => 'MKT-00003']);
        app(AssetAccountabilityService::class)->assign($asset, 'shared', [$leader->id, $member->id], $leader->id, new AccountabilityContext(null, 'test'));
        $memberRow = AssetAssignment::open()->where('user_id', $member->id)->firstOrFail();
        $leaderRow = AssetAssignment::open()->where('user_id', $leader->id)->firstOrFail();

        $this->actingAs($leader)->postJson(route('staff.assets.acknowledge', $memberRow), ['condition' => 'good'])->assertForbidden();
        $this->actingAs($member)->postJson(route('staff.assets.acknowledge', $memberRow), ['condition' => 'good'])->assertOk();

        $this->assertNotNull($memberRow->fresh()->acknowledged_at);
        $this->assertNull($leaderRow->fresh()->acknowledged_at);
    }

    // ---- Task 3.2: paper acknowledgment ----

    public function test_it_supervisor_records_a_paper_acknowledgment_with_a_date(): void
    {
        $supervisor = $this->itUser('IT Supervisor');
        $row = $this->assign(User::factory()->create());

        $this->actingAs($supervisor)
            ->post(route('admin.assets.assignments.acknowledge-paper', $row), ['acknowledged_at' => '2026-11-03'])
            ->assertSessionHasNoErrors();

        $row->refresh();
        $this->assertSame('paper', $row->acknowledgment_method);
        $this->assertSame($supervisor->id, $row->acknowledged_by);
        $this->assertSame('2026-11-03', $row->acknowledged_at->toDateString());
    }

    public function test_it_staff_can_open_the_history_panel(): void
    {
        $row = $this->assign(User::factory()->create());

        $this->actingAs($this->itUser('IT Associate'))
            ->getJson(route('admin.assets.accountability-history', $row->asset_id))
            ->assertOk()->assertJsonPath('history.0.id', $row->id);
    }

    public function test_it_intern_cannot_record_paper_acknowledgments(): void
    {
        $row = $this->assign(User::factory()->create());

        $status = $this->actingAs($this->itUser('IT Intern'))
            ->post(route('admin.assets.assignments.acknowledge-paper', $row))
            ->status();

        $this->assertContains($status, [302, 403]);
        $this->assertNull($row->fresh()->acknowledged_at);
    }

    public function test_bulk_paper_acknowledgment_keeps_existing_in_app_records(): void
    {
        $admin = $this->admin();
        $employee = User::factory()->create();
        $inApp = $this->assign($employee, 'MKT-00004');
        $pending = $this->assign($employee, 'MKT-00005');
        $this->actingAs($employee)->postJson(route('staff.assets.acknowledge', $inApp), ['condition' => 'good'])->assertOk();

        $this->actingAs($admin)
            ->post(route('admin.assets.assignments.acknowledge-paper-bulk'), ['assignment_ids' => [$inApp->id, $pending->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame('in_app', $inApp->fresh()->acknowledgment_method);
        $this->assertSame('paper', $pending->fresh()->acknowledgment_method);
    }

    // ---- Task 3.3: admin list status ----

    public function test_admin_list_shows_acknowledgment_status(): void
    {
        $admin = $this->admin();
        [$a, $b] = User::factory()->count(2)->create();
        $pending = $this->assign($a, 'MKT-00006');
        $done = $this->assign($a, 'MKT-00007');
        $done->update(['acknowledged_at' => now(), 'acknowledgment_method' => 'paper']);
        $shared = Asset::create(['name' => 'Shared', 'asset_tag' => 'MKT-00008']);
        app(AssetAccountabilityService::class)->assign($shared, 'shared', [$a->id, $b->id], $a->id, new AccountabilityContext(null, 'test'));
        AssetAssignment::open()->where('asset_id', $shared->id)->where('user_id', $a->id)->update(['acknowledged_at' => now()]);
        Asset::create(['name' => 'Spare', 'asset_tag' => 'MKT-00009']);

        $this->actingAs($admin)->get(route('admin.assets.index'))
            ->assertOk()
            ->assertInertia(function ($page) use ($pending) {
                $assets = collect($page->toArray()['props']['found']['rows'])->keyBy('asset_tag');
                $this->assertSame('pending', $assets['MKT-00006']['acknowledgment_status']);
                $this->assertSame([$pending->id], $assets['MKT-00006']['pending_assignment_ids']);
                $this->assertSame('acknowledged', $assets['MKT-00007']['acknowledgment_status']);
                $this->assertSame('mixed', $assets['MKT-00008']['acknowledgment_status']);
                $this->assertNull($assets['MKT-00009']['acknowledgment_status']);
                $this->assertArrayNotHasKey('open_assignments', $assets['MKT-00006']);
                $this->assertTrue($page->toArray()['props']['canRecordPaperAcknowledgment']);

                $props = $page->toArray()['props'];
                $this->assertArrayNotHasKey('rejectedPhotoSubmissions', $props);
                $this->assertArrayNotHasKey('role', $assets['MKT-00008']['accountable_users'][0]);
                $this->assertArrayNotHasKey('has_global_access', $assets['MKT-00008']['accountable_users'][0]);
                $this->assertArrayNotHasKey('email', $assets['MKT-00008']['accountable_users'][0]);
                $this->assertArrayNotHasKey('role', $props['users'][0]);
                $this->assertArrayNotHasKey('has_password', $props['users'][0]);
                $this->assertArrayNotHasKey('email', $props['users'][0]);
            });
    }

    public function test_backfilled_rows_follow_the_config_setting(): void
    {
        $employee = User::factory()->create();
        $row = $this->assign($employee);
        $row->update(['source' => 'backfill']);

        config(['asset-accountability.backfill_requires_acknowledgment' => true]);
        $this->assertSame(1, AssetAssignment::pendingAcknowledgment()->count());
        $this->assertTrue($row->fresh()->isPendingAcknowledgment());

        config(['asset-accountability.backfill_requires_acknowledgment' => false]);
        $this->assertSame(0, AssetAssignment::pendingAcknowledgment()->count());
        $this->assertFalse($row->fresh()->isPendingAcknowledgment());
    }

    // ---- Task 3.4: PDFs (bug E) ----

    public function test_staff_pdf_prints_the_employee_acknowledgment_form_with_blank_handwritten_dates(): void
    {
        $employee = User::factory()->create(['name' => 'Ana Cruz']);
        $row = $this->assign($employee);
        $row->update(['assigned_at' => '2026-03-14 09:00:00', 'acknowledged_at' => '2026-03-15 10:00:00', 'acknowledgment_method' => 'in_app']);

        $pdf = app(\App\Services\AccountabilityForms::class)->pdf(app(\App\Services\AccountabilityForms::class)->print($employee, $employee));

        $this->assertStringNotContainsString('March 14, 2026', $pdf);
        $this->assertStringContainsString('Acknowledgment', $pdf);
        $this->assertStringContainsString('Employee Signature:', $pdf);
        $this->assertStringContainsString('IT Dept. Representative:', $pdf);
    }

    public function test_admin_form_pdf_prints_the_issue_date_and_supervisor_approval(): void
    {
        $employee = User::factory()->create(['name' => 'Ben Dy']);
        $row = $this->assign($employee);
        $row->update(['assigned_at' => '2026-02-01 09:00:00', 'acknowledged_at' => '2026-02-02 10:00:00', 'acknowledgment_method' => 'paper']);

        $pdf = $this->actingAs($this->itUser('IT Associate'))->get(route('masterlist.pdf', ['ids' => [$row->asset_id]]))->assertOk()->getContent();

        $this->assertStringContainsString('Date issued:', $pdf);
        $this->assertStringContainsString('(2/1/26) Tj', $pdf);
        $this->assertStringNotContainsString('Acknowledg', $pdf);
        $this->assertStringContainsString('Approved by: IT Supervisor', $pdf);
    }

    // ---- Task 3.5: notification ----

    public function test_new_holder_is_notified_but_not_when_assigning_themselves(): void
    {
        Notification::fake();
        $admin = $this->admin();
        $employee = User::factory()->create();

        $this->assign($employee, 'MKT-00010', $admin);
        $this->assign($admin, 'MKT-00011', $admin);

        Notification::assertSentTo($employee, AssetAssignedNotification::class, function ($notification) use ($employee) {
            $data = $notification->toArray($employee);

            return $data['message'] === 'Accept your accountability for 1 asset' && str_contains($data['details'], 'MKT-00010') && str_contains($data['action_url'], '/my-assets');
        });
        Notification::assertNotSentTo($admin, AssetAssignedNotification::class);
    }
}
