<?php

use App\Models\AdminACL;
use App\Models\HrRequest;
use App\Models\Role;
use App\Models\User;

function hrPageUser(string $roleName, array $permissions): User
{
    $role = Role::firstOrCreate(['name' => $roleName]);
    foreach ($permissions as $module => $level) {
        AdminACL::updateOrCreate(
            ['role_id' => $role->id, 'module' => $module],
            ['permission_level' => $level],
        );
    }

    return User::factory()->create(['role_id' => $role->id]);
}

function hrPageRequest(string $type = 'COE'): HrRequest
{
    return HrRequest::create([
        'user_id' => User::factory()->create()->id,
        'type' => $type,
        'status' => 'Pending HR',
        'name' => 'Sample Person',
        'reason' => 'Bank loan',
    ]);
}

// Levels as in docs/role-access-matrix.md.
dataset('not hr', [
    'employee' => ['employee', ['documents' => 'edit']],
    'intern' => ['Intern', ['documents' => 'view']],
    'team leader' => ['Inventory TL', ['documents' => 'edit', 'approval_board_hr' => 'view']],
    'general accounting' => ['General Accounting', ['documents' => 'edit', 'form_2316_approvals' => 'full']],
]);

dataset('hr', [
    'HR' => ['HR', ['hr_overview' => 'full', 'documents' => 'full', 'form_2316_approvals' => 'full']],
    'HRBP' => ['HRBP', ['hr_overview' => 'full', 'documents' => 'full', 'form_2316_approvals' => 'full']],
    'HR Assistant' => ['HR Assistant', ['hr_overview' => 'full', 'documents' => 'full', 'form_2316_approvals' => 'full']],
    'admin without stored levels' => ['admin', []],
    'executive without the HR Overview level' => ['Executive Vice President', ['documents' => 'edit']],
]);

test('people outside HR cannot open the HR requests page', function (string $role, array $permissions) {
    hrPageRequest();

    $this->actingAs(hrPageUser($role, $permissions))->get(route('hr.admin.index'))->assertForbidden();
})->with('not hr');

test('people outside HR cannot act on a request from that page', function (string $role, array $permissions) {
    $request = hrPageRequest();

    $this->actingAs(hrPageUser($role, $permissions))
        ->patch(route('hr.admin.update-status', $request), ['action' => 'approve'])
        ->assertForbidden();

    expect($request->fresh()->status)->toBe('Pending HR');
})->with('not hr');

test('HR and top-level roles still open the HR requests page', function (string $role, array $permissions) {
    hrPageRequest();

    $this->actingAs(hrPageUser($role, $permissions))->get(route('hr.admin.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('HR/Admin/HRAdminOverview')->has('requests', 1));
})->with('hr');

test('HR can still release a COE', function () {
    $request = hrPageRequest();
    $hr = hrPageUser('HR', ['hr_overview' => 'full', 'form_2316_approvals' => 'full']);

    $this->actingAs($hr)
        ->patch(route('hr.admin.update-status', $request), ['action' => 'approve'])
        ->assertRedirect();

    expect($request->fresh()->status)->toBe('Released');
});

test('employees still send and see their own requests', function () {
    hrPageRequest();
    $employee = hrPageUser('employee', ['documents' => 'edit']);

    $this->actingAs($employee)->post(route('hr.store'), [
        'type' => 'COE', 'name' => 'My Name', 'reason' => 'Visa',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $this->actingAs($employee)->get(route('hr.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('requests', 1)->where('requests.0.user_id', $employee->id));
});

test('general accounting keeps its own Form 2316 page', function () {
    $this->actingAs(hrPageUser('General Accounting', ['documents' => 'edit', 'form_2316_approvals' => 'full']))
        ->get(route('hr.accounting.index'))
        ->assertOk();
});
