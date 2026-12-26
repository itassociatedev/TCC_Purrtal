<?php

use App\Imports\UsersImport;
use App\Models\AdminACL;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->department = Department::create(['name' => 'Test Department']);
    $this->branch = Branch::create(['name' => 'Test Branch']);
    $this->staffPosition = Position::create(['department_id' => $this->department->id, 'name' => 'Test Staff']);
    $this->itSupervisor = Position::create(['department_id' => $this->department->id, 'name' => 'IT Supervisor']);
    $this->adminRole = Role::firstOrCreate(['name' => 'Admin']);
    $this->staffRole = Role::create(['name' => 'Test Staff Role']);
});

function userWithAcl(array $acl): User
{
    $role = Role::create(['name' => 'Role '.uniqid()]);
    foreach ($acl as $module => $level) {
        AdminACL::create(['role_id' => $role->id, 'module' => $module, 'permission_level' => $level]);
    }

    return User::factory()->create(['role_id' => $role->id, 'position_id' => test()->staffPosition->id]);
}

function employeeForm(User $user, array $changes = []): array
{
    return [
        'name' => $user->name,
        'email' => $user->email,
        'role_id' => $user->role_id,
        'department_id' => test()->department->id,
        'position_id' => $user->position_id,
        'branch_ids' => [test()->branch->id],
        ...$changes,
    ];
}

test('view access can open the employees page but not change or delete anyone', function () {
    $victim = User::factory()->create(['status' => 'Active']);
    $this->actingAs(userWithAcl(['employees' => 'view']));

    $this->get(route('admin.employees'))->assertOk();
    $this->patch(route('admin.users.toggle-status', $victim))->assertRedirect(route('dashboard'));
    $this->post(route('admin.employees.import'))->assertRedirect(route('dashboard'));
    $this->delete(route('admin.users.bulk-destroy'), ['ids' => [$victim->id]])->assertRedirect(route('dashboard'));

    expect($victim->fresh()?->status)->toBe('Active');
});

test('edit access can change employees but only full access can delete them', function () {
    $victim = User::factory()->create(['status' => 'Active']);

    $this->actingAs(userWithAcl(['employees' => 'edit']));
    $this->patch(route('admin.users.toggle-status', $victim))->assertSessionHas('success');
    expect($victim->fresh()->status)->toBe('Disabled');
    $this->delete(route('admin.users.bulk-destroy'), ['ids' => [$victim->id]]);
    expect($victim->fresh())->not->toBeNull();

    $this->actingAs(userWithAcl(['employees' => 'full']));
    $this->delete(route('admin.users.bulk-destroy'), ['ids' => [$victim->id]]);
    expect($victim->fresh())->toBeNull();
});

test('nobody can change their own role or position', function () {
    $editor = userWithAcl(['employees' => 'edit']);
    $admin = User::factory()->create(['role_id' => $this->adminRole->id, 'position_id' => $this->staffPosition->id]);

    foreach ([$editor, $admin] as $user) {
        $this->actingAs($user);
        $this->put(route('admin.users.update', $user), employeeForm($user, ['role_id' => $this->staffRole->id]))->assertSessionHasErrors('role_id');
        $this->put(route('admin.users.update', $user), employeeForm($user, ['position_id' => $this->itSupervisor->id]))->assertSessionHasErrors('position_id');
        expect($user->fresh()->only('role_id', 'position_id'))->toBe($user->only('role_id', 'position_id'));

        $this->put(route('admin.users.update', $user), employeeForm($user, ['name' => 'New Name']))->assertSessionHasNoErrors();
        expect($user->fresh()->name)->toBe('New Name');
    }
});

test('an employee editor cannot give out or edit accounts that control access', function () {
    $editor = userWithAcl(['employees' => 'edit']);
    $accessRole = userWithAcl(['access_control' => 'edit'])->role;
    $staff = User::factory()->create(['role_id' => $this->staffRole->id, 'position_id' => $this->staffPosition->id]);
    $admin = User::factory()->create(['role_id' => $this->adminRole->id, 'position_id' => $this->staffPosition->id]);
    $this->actingAs($editor);

    foreach ([$this->adminRole, $accessRole] as $role) {
        $this->put(route('admin.users.update', $staff), employeeForm($staff, ['role_id' => $role->id]))->assertSessionHasErrors('role_id');
        $this->post(route('admin.users.store'), employeeForm($staff, ['email' => 'new@example.com', 'role_id' => $role->id]))->assertSessionHasErrors('role_id');
    }
    $this->put(route('admin.users.update', $admin), employeeForm($admin, ['email' => 'mine@example.com']))->assertSessionHasErrors('role_id');

    expect($staff->fresh()->role_id)->toBe($this->staffRole->id)
        ->and($admin->fresh()->email)->toBe($admin->email)
        ->and(User::where('email', 'new@example.com')->exists())->toBeFalse();

    // Ordinary work still goes through.
    $this->put(route('admin.users.update', $staff), employeeForm($staff, ['position_id' => $this->itSupervisor->id]))->assertSessionHasNoErrors();
    expect($staff->fresh()->position_id)->toBe($this->itSupervisor->id);
    $this->post(route('admin.users.store'), employeeForm($staff, ['email' => 'new@example.com']))->assertSessionHasNoErrors();
    expect(User::where('email', 'new@example.com')->exists())->toBeTrue();
});

test('an admin can give the admin role to someone else', function () {
    $staff = User::factory()->create(['role_id' => $this->staffRole->id, 'position_id' => $this->staffPosition->id]);

    $this->actingAs(User::factory()->create(['role_id' => $this->adminRole->id]));
    $this->put(route('admin.users.update', $staff), employeeForm($staff, ['role_id' => $this->adminRole->id]))->assertSessionHasNoErrors();

    expect($staff->fresh()->role_id)->toBe($this->adminRole->id);
});

test('an import cannot change the position of the person importing', function () {
    $editor = userWithAcl(['employees' => 'edit']);
    $this->actingAs($editor);
    $row = ['name' => $editor->name, 'department' => 'Test Department', 'branch' => 'Test Branch'];

    expect(fn () => (new UsersImport)->model([...$row, 'email' => strtoupper($editor->email), 'position' => 'IT Supervisor']))->toThrow(ValidationException::class);
    expect($editor->fresh()->position_id)->toBe($this->staffPosition->id);

    (new UsersImport)->model([...$row, 'email' => $editor->email, 'position' => 'Test Staff']);
    expect($editor->fresh()->branch_id)->toBe($this->branch->id);
});
