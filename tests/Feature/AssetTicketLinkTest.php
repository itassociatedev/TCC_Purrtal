<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\AssetPhotoSubmission;
use App\Models\AssetStaffRequest;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Position;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** Asset issue reports and return requests are handled as IT tickets that stay linked to the asset. */
class AssetTicketLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $leader;
    private User $associate;
    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Branch::firstOrCreate(['name' => 'Alabang']);
        $makati = Branch::firstOrCreate(['name' => 'Makati']);
        $this->employee = User::factory()->create(['name' => 'Ana Cruz', 'branch_id' => $makati->id]);
        $this->leader = $this->itUser('IT Supervisor');
        $this->associate = $this->itUser('IT Associate');
        $this->asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'ALB-00001', 'branch' => 'Alabang', 'condition' => 'Good']);
        app(AssetAccountabilityService::class)->assign($this->asset, 'individual', [$this->employee->id], $this->employee->id, new AccountabilityContext(null, 'test'));
    }

    private function itUser(string $role): User
    {
        return User::factory()->create([
            'status' => 'Active',
            'department_id' => Department::firstOrCreate(['name' => 'IT'])->id,
            'role_id' => Role::firstOrCreate(['name' => $role])->id,
            'position_id' => AssetTestPositions::idFor($role),
        ]);
    }

    private function report(string $kind): array
    {
        $this->actingAs($this->employee)->postJson(...($kind === 'issue'
            ? [route('staff.assets.issues.store', $this->asset), ['issue_type' => 'needs_repair', 'description' => 'Fan is loud.']]
            : [route('staff.assets.return-requests.store', $this->asset), ['description' => 'Leaving the team.']]))->assertCreated();
        $row = AssetStaffRequest::firstOrFail();

        return [$row, $row->ticket];
    }

    private function work(Ticket $ticket, User $user, string $step, array $extra = [])
    {
        return $this->actingAs($user)->patch(route('tickets.update', $ticket), match ($step) {
            'assign' => ['assigned_to' => $this->associate->id],
            'acknowledge' => ['action' => 'acknowledge', 'assessment' => 'Checked.', 'next_steps' => 'Will fix.'],
            'resolve' => ['status' => 'resolved', 'findings' => 'Dust.', 'resolution_details' => 'Cleaned the fan.'],
            'reopen' => ['action' => 'reopen', 'note' => 'Loud again.'],
        } + $extra);
    }

    public function test_report_an_asset_on_the_ticket_form_links_a_hardware_ticket_to_the_users_own_asset(): void
    {
        $other = Asset::create(['name' => 'Printer', 'asset_tag' => 'ALB-00002', 'branch' => 'Alabang', 'condition' => 'Good']);
        $this->employee->update(['department_id' => Department::firstOrCreate(['name' => 'Marketing'])->id]);
        $listed = fn (bool $reported) => $this->get(route('tickets.create'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('myAssets', [['id' => $this->asset->id, 'name' => 'Laptop', 'asset_tag' => 'ALB-00001', 'reported' => $reported]]));
        $send = fn (Asset $asset) => $this->post(route('tickets.store'), ['asset_id' => $asset->id, 'category' => 'asset', 'branch_id' => $this->employee->branch_id,
            'subject' => 'Screen is black', 'description' => 'It will not turn on.', 'priority' => 'low', 'operational_impact' => 'Cannot work.']);

        $this->actingAs($this->employee);
        $listed(false);
        $send($other)->assertSessionHasErrors('asset_id');
        $send($this->asset)->assertSessionHasNoErrors();
        $send($this->asset)->assertSessionHasErrors('request');
        $listed(true);

        $ticket = Ticket::sole();
        $this->assertSame(['Screen is black', 'Hardware', 'ALB-00001 — Laptop'], [$ticket->subject, $ticket->category, $ticket->affected_asset]);
        $row = AssetStaffRequest::sole();
        $this->assertSame([$ticket->id, $this->asset->id, 'issue'], [$row->ticket_id, $row->asset_id, $row->kind]);
        $this->work($ticket, $this->leader, 'assign')->assertSessionHasNoErrors();
    }

    public function test_an_issue_report_opens_a_ticket_in_the_assets_branch_and_follows_it(): void
    {
        [$row, $ticket] = $this->report('issue');
        $this->assertSame(
            ['Needs repair: ALB-00001 — Laptop', 'Fan is loud.', 'Hardware', 'Alabang', $this->employee->id, null],
            [$ticket->subject, $ticket->description, $ticket->category, $ticket->branch->name, $ticket->creator_id, $ticket->assigned_to],
        );
        $this->assertSame(1, $this->leader->notifications()->count());

        // It is worked on in the ticket, not in Asset Approvals.
        $this->actingAs($this->leader)->get(route('admin.assets.approvals.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('openStaffRequestCount', 0)->etc());
        $this->getJson(route('admin.assets.staff-requests.index'))->assertJsonCount(0, 'requests');
        $this->patch(route('admin.assets.staff-requests.update', $row), ['status' => 'resolved'])->assertSessionHasErrors('request');

        $this->work($ticket, $this->leader, 'assign')->assertSessionHasNoErrors();
        $this->work($ticket, $this->associate, 'acknowledge')->assertSessionHasNoErrors();
        $this->assertSame('in_progress', $row->fresh()->status);
        $this->work($ticket, $this->associate, 'resolve')->assertSessionHasErrors('asset_condition');
        $this->work($ticket, $this->associate, 'resolve', ['asset_condition' => 'Good', 'asset_status' => 'Assigned'])->assertSessionHasNoErrors();
        $this->assertSame(['resolved', 'Cleaned the fan.', $this->associate->id], [$row->fresh()->status, $row->fresh()->resolution_note, $row->fresh()->handled_by]);
        $this->work($ticket, $this->associate, 'reopen')->assertSessionHasNoErrors();
        $this->assertSame(['in_progress', null], [$row->fresh()->status, $row->fresh()->resolved_at]);

        // The asset lists its ticket, and the ticket shows its asset.
        $this->getJson(route('admin.assets.accountability-history', $this->asset))
            ->assertJsonPath('tickets.0.code', $ticket->ticket_code)->assertJsonPath('tickets.0.can_open', true);
        $this->get(route('tickets.all', ['selected_ticket' => $ticket->id]))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedTicket.asset.asset_tag', 'ALB-00001')->where('selectedTicket.asset.can_open', true)->where('selectedTicket.asset.can_confirm', false)->etc());
    }

    public function test_what_the_supervisor_finds_on_a_reported_asset_shows_on_the_asset_and_in_its_history(): void
    {
        [, $ticket] = $this->report('issue');
        $broken = ['asset_condition' => 'Broken', 'asset_status' => 'Maintenance'];
        $this->work($ticket, $this->leader, 'acknowledge', ['asset_status' => 'In Storage'] + $broken)->assertSessionHasErrors('asset_status');
        $this->assertSame('not_started', $ticket->fresh()->status);

        // A broken asset needs a new picture, and it becomes the asset's photo.
        $this->work($ticket, $this->leader, 'acknowledge', $broken)->assertSessionHasErrors('broken_photo');
        $this->assertSame('Good', $this->asset->fresh()->condition);
        $this->work($ticket, $this->leader, 'acknowledge', $broken + ['broken_photo' => UploadedFile::fake()->image('broken.jpg')])->assertSessionHasNoErrors();
        $photo = AssetPhotoSubmission::sole();
        $this->assertSame(route('assets.photo.show', ['asset' => $this->asset->id, 'v' => $photo->id], false), $this->asset->fresh()->image_path);
        // OneDrive is off here, so it is shown from this server until it can be uploaded.
        $this->assertNull($photo->onedrive_item_id);
        $this->get($this->asset->fresh()->image_path)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(['condition' => 'Broken', 'asset_status' => 'Maintenance'], $this->asset->fresh()->only(['condition', 'asset_status']));
        $this->assertSame(1, $ticket->activities()->where('type', 'asset_updated')->count());
        // The whole IT department sees the change and the ticket it came from.
        $this->actingAs($this->associate)->get(route('admin.assets.history', ['tab' => 'changes', 'search' => 'Maintenance']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('changes.data', 1)
                ->where('changes.data.0.asset_tag', 'ALB-00001')->where('changes.data.0.ticket.ticket_code', $ticket->ticket_code)
                ->where('changes.data.0.user.name', $this->leader->name)
                ->where('changes.data.0.details', [
                    ['label' => 'Condition', 'from' => 'Good', 'to' => 'Broken'],
                    ['label' => 'Status', 'from' => 'Assigned', 'to' => 'Maintenance'],
                ])->etc());

        // One more person on the asset does not make it active again.
        $service = app(AssetAccountabilityService::class);
        $other = User::factory()->create();
        $service->assign($this->asset->fresh(), 'shared', [$this->employee->id, $other->id], $this->employee->id, new AccountabilityContext(null, 'test'));
        $this->assertSame('Maintenance', $this->asset->fresh()->asset_status);

        $this->work($ticket, $this->leader, 'resolve', ['asset_condition' => 'Good', 'asset_status' => 'Assigned'])->assertSessionHasNoErrors();
        $this->assertSame(['condition' => 'Good', 'asset_status' => 'Assigned'], $this->asset->fresh()->only(['condition', 'asset_status']));
    }

    public function test_what_it_staff_find_on_a_reported_asset_waits_for_approval(): void
    {
        [, $ticket] = $this->report('issue');
        $this->work($ticket, $this->leader, 'assign');
        $broken = ['asset_condition' => 'Broken', 'asset_status' => 'Maintenance'];
        $this->work($ticket, $this->associate, 'acknowledge', $broken)->assertSessionHasErrors('broken_photo');
        $this->work($ticket, $this->associate, 'acknowledge', $broken + ['broken_photo' => UploadedFile::fake()->image('broken.jpg')])->assertSessionHasNoErrors();
        $this->assertSame('Good', $this->asset->fresh()->condition);
        $this->get(route('tickets.all', ['selected_ticket' => $ticket->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('selectedTicket.asset.update_waiting', 'Broken, Maintenance')->etc());

        // A newer finding replaces the one that still waits, and keeps its picture.
        $this->work($ticket, $this->associate, 'resolve', ['asset_condition' => 'For Repair', 'asset_status' => 'Maintenance'])->assertSessionHasNoErrors();
        $this->assertSame(['rejected', 'pending'], AssetChangeRequest::orderBy('id')->pluck('status')->all());
        $change = AssetChangeRequest::latest('id')->first();
        $this->actingAs($this->leader)->get(route('admin.assets.approvals.index', ['tab' => 'changes']))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.ticket.code', $ticket->ticket_code)->has('requests.data.0.comparison.0.changes', 2)->etc());
        $this->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();

        $this->assertSame(['condition' => 'For Repair', 'asset_status' => 'Maintenance'], $this->asset->fresh()->only(['condition', 'asset_status']));
        $this->assertSame([$this->associate->id, $this->leader->id], [AssetPhotoSubmission::sole()->submitted_by, AssetPhotoSubmission::sole()->reviewed_by]);
        $saved = \App\Models\AssetChange::latest('id')->first();
        $this->assertSame([$this->leader->id, $this->associate->id, $ticket->id], [$saved->user_id, $saved->requested_by, $saved->ticket_id]);
    }

    public function test_an_asset_edited_to_broken_gets_the_new_photo_and_its_old_one_moves_to_old_images(): void
    {
        config(['services.onedrive' => [
            'enabled' => true, 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's', 'user_id' => 'u', 'site_id' => null,
            'folder_path' => 'Assets', 'old_images_folder' => 'Old Images', 'branch_folders' => ['ALB' => 'Alabang'],
        ]]);
        $old = AssetPhotoSubmission::create([
            'asset_id' => $this->asset->id, 'submission_type' => 'photo_update', 'submitted_by' => $this->leader->id, 'temporary_path' => '',
            'status' => 'approved', 'reviewed_at' => now()->subDay(), 'onedrive_item_id' => 'old-item',
        ]);
        $down = true;
        Http::fake(function ($request) use (&$down) {
            $url = $request->url();
            return match (true) {
                str_contains($url, 'login.microsoftonline.com') => Http::response(['access_token' => 'token']),
                $down => Http::response([], 503),
                str_ends_with($url, '/items/old-item') && $request->method() === 'GET' => Http::response(['name' => 'ALB-00001-1.jpg']),
                str_ends_with($url, 'Alabang/Old%20Images') => Http::response([], 404),
                str_ends_with($url, ':/children') => Http::response(['id' => 'old-folder'], 201),
                default => Http::response(['id' => 'new-item', 'webUrl' => 'https://example.test/new']),
            };
        });
        $edit = fn (array $extra) => $this->actingAs($this->leader)->put(route('admin.assets.update', $this->asset), $extra + [
            'name' => 'Laptop', 'asset_tag' => 'ALB-00001', 'branch' => 'Alabang', 'asset_status' => 'Maintenance', 'condition' => 'Broken', 'user_id' => $this->employee->id,
        ]);
        $edit([])->assertSessionHasErrors('image');
        $edit(['image' => UploadedFile::fake()->image('broken.jpg')])->assertSessionHasNoErrors();

        // OneDrive is down: the change is saved and the picture waits.
        $this->assertSame('Broken', $this->asset->fresh()->condition);
        $photo = AssetPhotoSubmission::latest('id')->first();
        $this->assertNull($photo->onedrive_item_id);

        $down = false;
        $this->artisan('assets:upload-held-proofs')->assertSuccessful();
        $this->assertSame(['new-item', ''], [$photo->fresh()->onedrive_item_id, $photo->fresh()->temporary_path]);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), "Assets/Alabang/ALB-00001-{$photo->id}.jpg:/content"));
        Http::assertSent(fn ($request) => $request->method() === 'PATCH' && str_ends_with($request->url(), '/items/old-item')
            && $request->data() === ['parentReference' => ['id' => 'old-folder'], 'name' => "ALB-00001-old-{$old->id}.jpg"]);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');

        // It is already broken: editing it again asks for nothing.
        $edit(['remarks' => 'Waiting for parts'])->assertSessionHasNoErrors();
    }

    public function test_a_return_confirmed_by_it_staff_still_needs_an_asset_approval(): void
    {
        [$row, $ticket] = $this->report('return');
        $this->work($ticket, $this->leader, 'assign')->assertSessionHasNoErrors();
        $this->work($ticket, $this->associate, 'acknowledge')->assertSessionHasNoErrors();
        $this->work($ticket, $this->associate, 'resolve')->assertSessionHasErrors('status');
        $this->assertSame(['in_progress', 'in_progress'], [$ticket->fresh()->status, $row->fresh()->status]);

        $this->post(route('admin.assets.confirm-return', $row), ['condition_on_return' => 'Fair'])->assertSessionHasNoErrors();
        $this->assertSame($this->employee->id, $this->asset->fresh()->user_id);
        $this->get(route('tickets.all', ['selected_ticket' => $ticket->id]))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedTicket.asset.waiting_approval', true)->where('selectedTicket.asset.can_confirm', false)->etc());

        $this->actingAs($this->leader)->post(route('admin.assets.approvals.approve', AssetChangeRequest::firstOrFail()))->assertSessionHasNoErrors();
        $asset = $this->asset->fresh();
        $this->assertSame([null, 'In Storage', 'Fair'], [$asset->user_id, $asset->asset_status, $asset->condition]);
        $this->assertTrue($ticket->activities()->where('type', 'asset_return_confirmed')->exists());

        $this->work($ticket, $this->associate, 'resolve')->assertSessionHasNoErrors();
        $this->assertSame(['resolved', 'resolved'], [$ticket->fresh()->status, $row->fresh()->status]);
    }

    public function test_a_return_the_approver_rejects_goes_back_to_the_ticket_with_the_reason(): void
    {
        [$row, $ticket] = $this->report('return');
        $this->work($ticket, $this->leader, 'assign')->assertSessionHasNoErrors();
        $this->actingAs($this->associate)->post(route('admin.assets.confirm-return', $row), ['condition_on_return' => 'Fair'])->assertSessionHasNoErrors();
        $change = AssetChangeRequest::sole();

        // The approver can open the ticket from the request.
        $this->actingAs($this->leader)->get(route('admin.assets.approvals.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('requests.data.0.ticket', ['id' => $ticket->id, 'code' => $ticket->ticket_code, 'can_open' => true])->etc());
        $this->post(route('admin.assets.approvals.reject', $change), ['note' => 'The charger is missing.'])->assertSessionHasNoErrors();

        $this->assertSame($this->employee->id, $this->asset->fresh()->user_id);
        $this->assertTrue($ticket->activities()->where('type', 'asset_return_not_approved')->where('message', 'like', '%The charger is missing.%')->exists());
        $seen = fn (?string $reason) => $this->actingAs($this->associate)->get(route('tickets.all', ['selected_ticket' => $ticket->id]))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedTicket.asset.not_approved', $reason)->where('selectedTicket.asset.can_confirm', $reason !== null)->etc());
        $seen('The charger is missing.');

        // Confirming again starts a new approval, and the old reason is gone.
        $this->post(route('admin.assets.confirm-return', $row), ['condition_on_return' => 'Good'])->assertSessionHasNoErrors();
        $seen(null);
    }

    public function test_the_supervisor_can_decline_a_return_and_staff_cannot_confirm_one(): void
    {
        [$row, $ticket] = $this->report('return');
        $this->get(route('tickets.all', ['selected_ticket' => $ticket->id]))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedTicket.asset.can_confirm', false)->where('selectedTicket.asset.can_decline', false)->where('selectedTicket.asset.can_open', false)->etc());

        $this->actingAs($this->leader)->patch(route('admin.assets.staff-requests.update', $row), ['status' => 'rejected', 'resolution_note' => 'Still needed.'])->assertSessionHasNoErrors();
        $this->assertSame(['rejected', $this->employee->id], [$row->fresh()->status, $this->asset->fresh()->user_id]);
        $this->assertTrue($ticket->activities()->where('type', 'asset_return_declined')->where('message', 'Return declined: Still needed.')->exists());
        $this->assertTrue($this->employee->notifications()->get()->contains(fn ($n) => str_contains($n->data['message'] ?? '', 'Return declined: Still needed.')));

        // Finishing the ticket afterwards does not change the decision.
        $this->work($ticket, $this->leader, 'acknowledge')->assertSessionHasNoErrors();
        $this->work($ticket, $this->leader, 'resolve')->assertSessionHasNoErrors();
        $this->assertSame('rejected', $row->fresh()->status);
    }

    public function test_the_evp_who_cannot_open_tickets_still_handles_returns_in_asset_approvals(): void
    {
        [$row] = $this->report('return');
        $this->asset = Asset::create(['name' => 'Mouse', 'asset_tag' => 'ALB-00002', 'branch' => 'Alabang', 'condition' => 'Good']);
        app(AssetAccountabilityService::class)->assign($this->asset, 'individual', [$this->employee->id], $this->employee->id, new AccountabilityContext(null, 'test'));
        $this->report('issue');
        $executive = Department::firstOrCreate(['name' => 'Executive'])->id;
        $evp = User::factory()->create(['status' => 'Active', 'department_id' => $executive,
            'position_id' => Position::firstOrCreate(['name' => 'Executive Vice President'], ['department_id' => $executive])->id]);

        // Only the return is listed; the issue report is ticket work.
        $this->actingAs($evp)->getJson(route('admin.assets.staff-requests.index'))->assertJsonCount(1, 'requests')
            ->assertJsonPath('requests.0.id', $row->id)->assertJsonPath('requests.0.ticket_code', $row->ticket->ticket_code);
        $this->get(route('admin.assets.approvals.index'))->assertInertia(fn (AssertableInertia $page) => $page->where('openStaffRequestCount', 1)->etc());
        $this->post(route('admin.assets.confirm-return', $row), ['condition_on_return' => 'Good'])->assertSessionHasNoErrors();
        $this->assertSame('resolved', $row->fresh()->status);
        $this->assertTrue($this->employee->notifications()->get()->contains(fn ($n) => str_contains($n->data['message'] ?? '', 'Return confirmed.')));
    }

    public function test_a_return_ticket_can_be_resolved_once_the_asset_left_the_employee_another_way(): void
    {
        [$row, $ticket] = $this->report('return');
        $this->work($ticket, $this->leader, 'assign')->assertSessionHasNoErrors();
        $this->post(route('admin.assets.unassign'), ['ids' => [$this->asset->id]])->assertSessionHasNoErrors();
        $this->work($ticket, $this->associate, 'acknowledge')->assertSessionHasNoErrors();
        $this->get(route('tickets.all', ['selected_ticket' => $ticket->id]))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedTicket.asset.already_released', true)->where('selectedTicket.asset.can_confirm', false)->etc());

        $this->work($ticket, $this->associate, 'resolve')->assertSessionHasNoErrors();
        $this->assertSame(['resolved', 'resolved'], [$ticket->fresh()->status, $row->fresh()->status]);
    }

    public function test_the_ticket_list_does_not_run_more_queries_for_more_asset_tickets(): void
    {
        $count = function (): int {
            $this->actingAs($this->associate->fresh());
            $this->get(route('tickets.all', ['per_page' => 'all']))->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('tickets.all', ['per_page' => 'all']))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->report('return');
        $one = $count();
        foreach (range(2, 5) as $n) {
            $this->asset = Asset::create(['name' => 'Laptop', 'asset_tag' => "ALB-0000{$n}", 'branch' => 'Alabang', 'condition' => 'Good']);
            app(AssetAccountabilityService::class)->assign($this->asset, 'individual', [$this->employee->id], $this->employee->id, new AccountabilityContext(null, 'test'));
            $this->report('return');
        }

        $this->assertSame($one, $count());
    }

    public function test_without_a_known_branch_the_request_stays_in_asset_approvals(): void
    {
        $this->asset->update(['branch' => null]);
        $this->employee->update(['branch_id' => null]);
        [$row] = $this->report('issue');

        $this->assertNull($row->ticket_id);
        $this->assertSame(0, Ticket::count());
        $this->actingAs($this->leader)->getJson(route('admin.assets.staff-requests.index'))->assertJsonPath('requests.0.id', $row->id);
    }
}
