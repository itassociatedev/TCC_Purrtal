<?php

use App\Models\AdminACL;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AccountActivation;
use App\Notifications\AdminPasswordReset;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

beforeEach(fn () => Notification::fake());

function accountLinkSender(?string $level): User
{
    $role = Role::create(['name' => 'Role '.uniqid()]);
    if ($level) {
        AdminACL::create(['role_id' => $role->id, 'module' => 'employees', 'permission_level' => $level]);
    }

    return User::factory()->create(['role_id' => $role->id]);
}

test('only people who can edit employees send account links', function (?string $level) {
    $active = User::factory()->create(['status' => 'Active']);
    $new = User::factory()->create(['status' => 'Pending Setup']);
    $this->actingAs(accountLinkSender($level));

    $this->post(route('employees.send-reset', $active))->assertForbidden();
    $this->post(route('employees.send-activation', $new))->assertForbidden();

    Notification::assertNothingSent();
    expect($active->fresh()->status)->toBe('Active');
})->with(['no access' => [null], 'view only' => ['view']]);

test('people who can edit employees still send both links', function (string $level) {
    $active = User::factory()->create(['status' => 'Active']);
    $new = User::factory()->create(['status' => 'Pending Setup']);
    $this->actingAs(accountLinkSender($level));

    $this->post(route('employees.send-reset', $active))->assertSessionHas('success');
    $this->post(route('employees.send-activation', $new))->assertSessionHas('success');

    Notification::assertSentTo($active, AdminPasswordReset::class);
    Notification::assertSentTo($new, AccountActivation::class);
    expect($active->fresh()->status)->toBe('Password Reset');
})->with(['edit', 'full']);

test('an admin without stored levels still sends a reset link', function () {
    $active = User::factory()->create(['status' => 'Active']);
    $admin = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'admin'])->id]);

    $this->actingAs($admin)->post(route('employees.send-reset', $active))->assertSessionHas('success');

    Notification::assertSentTo($active, AdminPasswordReset::class);
});

test('a reset link leaves a disabled account disabled', function () {
    $single = User::factory()->create(['status' => 'Disabled']);
    $bulk = User::factory()->create(['status' => 'Disabled']);
    $this->actingAs(accountLinkSender('edit'));

    $this->post(route('employees.send-reset', $single))->assertSessionHas('success');
    $this->post(route('admin.users.bulk-send-links'), ['ids' => [$bulk->id]])->assertSessionHas('success');

    Notification::assertSentTo([$single, $bulk], AdminPasswordReset::class);
    expect($single->fresh()->status)->toBe('Disabled')
        ->and($bulk->fresh()->status)->toBe('Disabled');
});

test('someone locked out gets back in by setting a new password from the link', function () {
    $locked = User::factory()->create(['status' => 'Disabled']);

    $this->post(route('password.reset-link.store'), [
        'token' => Password::broker()->createToken($locked),
        'email' => $locked->email,
        'password' => 'a-new-password',
        'password_confirmation' => 'a-new-password',
    ])->assertRedirect(route('login'));

    expect($locked->fresh()->status)->toBe('Active')
        ->and(Hash::check('a-new-password', $locked->fresh()->password))->toBeTrue();
});
