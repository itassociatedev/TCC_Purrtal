<?php

use App\Models\{Branch, Role, Ticket, User};
use App\Notifications\TicketNotification;
use Illuminate\Support\Facades\Notification;

// Shared fixtures keep each scenario focused on permissions and workflow behavior.
function ticketUser(string $role): User
{
    // Positions determine ticket access; every account also needs a real department.
    $title = ['IT TL' => 'IT Team Leader', 'IT Member' => 'IT Associate', 'IT Intern' => 'IT Intern', 'IT Staff' => 'IT Support'][$role] ?? null;
    $department = \App\Models\Department::firstOrCreate(['name' => $title ? 'IT' : 'Operations']);
    return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $title ? 'employee' : $role])->id,
        'position_id' => $title ? \App\Models\Position::firstOrCreate(['name' => $title], ['department_id' => $department->id])->id : null,
        'department_id' => $department->id, 'status' => 'Active',
        'branch_id' => Branch::firstOrCreate(['name' => 'Makati'])->id]);
}

function ticketIntakeFields(): array
{
    return ['employee_department' => 'Operations', 'priority' => 'medium',
        'affected_asset' => 'Workstation',
        'operational_impact' => 'Work is delayed'];
}

function sampleTicket(User $creator, array $extra = []): Ticket
{
    $ticket = Ticket::create(array_merge(['creator_id' => $creator->id, 'employee_name' => $creator->name,
        'branch_id' => $creator->branch_id, 'subject' => 'Network problem', 'description' => 'Cannot connect',
        'category' => 'Network', 'priority' => 'medium'], $extra));
    app(\App\Services\TicketSla::class)->enroll($ticket, $creator, now()->utc());
    return $ticket->fresh();
}

test('legacy ticket preview routes are not registered', function () {
    expect(app('router')->getRoutes()->getByName('tickets.preview.index'))->toBeNull();
    expect(app('router')->getRoutes()->getByName('tickets.preview.store'))->toBeNull();
    expect(app('router')->getRoutes()->getByName('tickets.preview.update'))->toBeNull();
});

test('legacy ticket preview URLs do not provide role simulation', function () {
    $this->actingAs(ticketUser('IT TL'))->get('/tickets/preview/dashboard')->assertNotFound();
    $this->actingAs(ticketUser('Employee'))->get('/tickets/preview/dashboard')->assertNotFound();
});

test('employees submit authenticated identity and notify only IT staff', function () {
    Notification::fake();
    $employee = ticketUser('Employee');
    $leader = ticketUser('IT TL');
    $member = ticketUser('IT Member');
    $admin = ticketUser('Admin');
    $this->actingAs($employee)->post(route('tickets.store'), [
        'branch_id' => $employee->branch_id, 'subject' => 'Help', 'description' => 'Broken laptop',
        'category' => 'Hardware', ...ticketIntakeFields(), 'creator_id' => $admin->id, 'priority' => 'critical', 'status' => 'closed',
    ])->assertRedirect(route('tickets.dashboard'));
    $this->assertDatabaseHas('tickets', ['creator_id' => $employee->id, 'status' => 'not_started', 'priority' => 'critical']);
    Notification::assertSentTo([$leader, $member], TicketNotification::class);
    Notification::assertNotSentTo($admin, TicketNotification::class);
});

test('employees can choose assigned branches only and cannot change tickets', function () {
    Notification::fake();
    $employee = ticketUser('Employee');
    $branch = Branch::create(['name' => 'Other clinic']);
    $ticket = sampleTicket($employee);
    $this->actingAs($employee)->post(route('tickets.store'), ['branch_id' => $branch->id,
        'subject' => 'Help', 'description' => 'Issue', 'category' => 'Hardware', ...ticketIntakeFields()])->assertSessionHasErrors('branch_id');
    $employee->branches()->attach($branch->id);
    $this->post(route('tickets.store'), ['branch_id' => $branch->id,
        'subject' => 'Help', 'description' => 'Issue', 'category' => 'Hardware', ...ticketIntakeFields()])->assertSessionHasNoErrors();
    $this->post(route('tickets.store'), ['branch_id' => Branch::max('id') + 1,
        'subject' => 'Invalid branch', 'description' => 'Issue', 'category' => 'Hardware', ...ticketIntakeFields()])->assertSessionHasErrors('branch_id');
    $this->patch(route('tickets.update', $ticket), ['status' => 'closed'])->assertForbidden();
    $this->actingAs(ticketUser('Admin'))->patch(route('tickets.update', $ticket), ['priority' => 'critical'])->assertForbidden();
});

test('leaders assign only IT members and members update only their assignments', function () {
    Notification::fake();
    $employee = ticketUser('Employee');
    $leader = ticketUser('IT TL');
    $member = ticketUser('IT Member');
    $other = ticketUser('IT Staff');
    $ticket = sampleTicket($employee);
    $this->actingAs($leader)->patch(route('tickets.update', $ticket), ['assigned_to' => $employee->id])->assertSessionHasErrors('assigned_to');
    $this->patch(route('tickets.update', $ticket), ['assigned_to' => $member->id, 'priority' => 'high', 'priority_reason' => 'Operational disruption'])->assertSessionHasNoErrors();
    Notification::assertSentTo($member, TicketNotification::class);
    $this->actingAs($other)->patch(route('tickets.update', $ticket), ['status' => 'resolved'])->assertForbidden();
    $this->actingAs($member)->patch(route('tickets.update', $ticket), ['priority' => 'critical'])->assertSessionHasErrors('priority');
    $this->patch(route('tickets.update', $ticket), ['action' => 'acknowledge', 'assessment' => 'Issue verified', 'next_steps' => 'Repair workstation'])->assertSessionHasNoErrors();
    $this->patch(route('tickets.update', $ticket), ['status' => 'resolved', 'findings' => 'Faulty configuration', 'resolution_details' => 'Corrected and tested'])->assertSessionHasNoErrors();
    Notification::assertSentTo($employee, TicketNotification::class);
    $this->patch(route('tickets.update', $ticket), ['status' => 'closed'])->assertForbidden();
    $this->actingAs($leader)->patch(route('tickets.update', $ticket), ['status' => 'closed', 'note' => 'Confirmed with requester'])->assertSessionHasNoErrors();
    expect($ticket->fresh()->closed_at)->not->toBeNull();
    $this->actingAs($employee)->patch(route('tickets.update', $ticket), ['status' => 'in_progress'])->assertForbidden();
    $this->actingAs($other)->patch(route('tickets.update', $ticket), ['status' => 'in_progress'])->assertForbidden();
    $this->actingAs($member)->patch(route('tickets.update', $ticket), ['action' => 'reopen', 'note' => 'Issue recurred after closure'])->assertSessionHasNoErrors();
    expect($ticket->fresh()->status)->toBe('in_progress');
    expect($ticket->fresh()->closed_at)->toBeNull();
    expect($ticket->fresh()->assigned_to)->toBe($member->id);
});

test('ticket views isolate employee data and leader reports', function () {
    $this->withoutVite();
    $employee = ticketUser('Employee');
    $other = ticketUser('Employee');
    sampleTicket($employee);
    sampleTicket($other);
    $this->actingAs($employee)->get(route('tickets.index'))->assertOk()->assertInertia(fn ($page) => $page
        ->component('Tickets/Index')->has('tickets.data', 1)->where('reports', null));
    $this->get(route('tickets.index', ['view' => 'reports']))->assertForbidden();
    $this->actingAs(ticketUser('IT Member'))->get(route('tickets.index', ['view' => 'reports']))->assertForbidden();
    $this->actingAs(ticketUser('IT TL'))->get(route('tickets.index', ['view' => 'reports']))->assertOk()
        ->assertInertia(fn ($page) => $page->where('reports.Not started', 2));
});

// Removed timer actions must fail before state, history or notifications can change.
test('pause and legacy resume actions are rejected for every ticket access level', function () {
    Notification::fake();
    $employee=ticketUser('Employee');
    $ticket=sampleTicket($employee);
    $sla=app(\App\Services\TicketSla::class);
    expect($ticket->sla_state)->not->toHaveKey('paused_at');
    expect($sla->snapshot($ticket))->not->toHaveKey('paused');
    expect(config('ticket-sla'))->not->toHaveKey('pause_reasons');
    foreach (['IT TL'=>'leader','IT Member'=>'member','Employee'=>'employee'] as $position=>$role) {
        $actor=ticketUser($position);
        $ticket->assigned_to=$actor->id;
        $ticket->save();
        foreach (['pause','resume'] as $action) {
            $before=$ticket->fresh()->getAttributes();
            $history=$ticket->activities()->count();
            try {
                $sla->apply($ticket,$actor,$role,['action'=>$action,'note'=>'Retired action']);
                $this->fail('Service accepted a retired timer action.');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $this->assertArrayHasKey('action',$error->errors());
            }
            $response=$this->actingAs($actor)->patch(route('tickets.update',$ticket),['action'=>$action,'note'=>'Retired action']);
            if ($role==='employee') $response->assertForbidden();
            else $response->assertSessionHasErrors('action');
            $this->assertSame($before,$ticket->fresh()->getAttributes());
            $this->assertSame($history,$ticket->activities()->count());
        }
    }
    Notification::assertNothingSent();
});
