<?php

use App\Support\AssetAccess;

function archiveAccessUser(string $department, string $role = '', string $position = '', string $name = ''): object
{
    return (object) [
        'name' => $name,
        'department' => (object) ['name' => $department],
        'role' => (object) ['name' => $role],
        'position' => (object) ['name' => $position],
    ];
}

it('lets executives, the IT Supervisor, IT staff, Inventory and Procurement archive, by position only', function () {
    $direct = [
        archiveAccessUser('IT', 'Employee', 'IT Team Leader'),
        archiveAccessUser('Information Technology', 'Employee', 'IT Supervisor'),
        archiveAccessUser('Executive', 'Employee', 'Executive Vice President'),
        archiveAccessUser('Operations', 'Employee', 'Director of Corporate Services and Operations'),
    ];
    $queued = [
        archiveAccessUser('IT', 'Employee', 'IT Associate'),
        archiveAccessUser('IT', 'Intern', 'IT Intern'),
        archiveAccessUser('Inventory', 'Employee', 'Inventory Assistant - Makati'),
        archiveAccessUser('Procurement', 'Employee', 'Procurement Team Leader'),
    ];
    $blocked = [
        // The old role and name shortcuts no longer grant anything.
        archiveAccessUser('Administration', 'Super Admin'),
        archiveAccessUser('Executive', 'Executive Vice President', 'Staff'),
        archiveAccessUser('Finance', 'Employee', 'Staff', 'Robert Liton'),
        archiveAccessUser('Finance', 'Employee', 'Accountant'),
        archiveAccessUser('Operations', 'Employee', 'Operations Manager'),
        archiveAccessUser('Clinic', 'Employee', 'Chief Veterinarian'),
    ];

    foreach ($direct as $user) {
        expect(AssetAccess::canDirectly($user, AssetAccess::ARCHIVE))->toBeTrue($user->position->name);
    }
    foreach ($queued as $user) {
        expect(AssetAccess::allows($user, AssetAccess::ARCHIVE))->toBeTrue($user->position->name)
            ->and(AssetAccess::needsApproval($user, AssetAccess::ARCHIVE))->toBeTrue($user->position->name);
    }
    foreach ($blocked as $user) {
        expect(AssetAccess::allows($user, AssetAccess::ARCHIVE))->toBeFalse($user->position->name ?: $user->role->name);
    }
});

it('queues every change from IT associates and interns', function () {
    $associate = archiveAccessUser('IT', 'Employee', 'IT Associate');

    foreach ([AssetAccess::ADD, AssetAccess::EDIT, AssetAccess::ASSIGN, AssetAccess::IMPORT, AssetAccess::ARCHIVE, AssetAccess::RESTORE] as $action) {
        expect(AssetAccess::needsApproval($associate, $action))->toBeTrue($action);
    }
    expect(AssetAccess::allows($associate, AssetAccess::REVERSE_IMPORT))->toBeFalse()
        ->and(AssetAccess::needsApproval(archiveAccessUser('IT', 'Employee', 'IT Team Leader'), AssetAccess::ARCHIVE))->toBeFalse();
});

it('gives each tier the matrix permissions', function () {
    $evp = archiveAccessUser('Executive', '', 'Executive Vice President');
    $president = archiveAccessUser('Executive', '', 'President');
    $supervisor = archiveAccessUser('IT', '', 'IT Team Leader');
    $opsManager = archiveAccessUser('Operations', '', 'Clinic Operations Manager - Makati');
    $teamLeader = archiveAccessUser('Clinic', '', 'Cashier Team Leader');
    $finance = archiveAccessUser('Finance', '', 'Bookkeeper');
    $inventory = archiveAccessUser('Inventory', '', 'Inventory Team Leader');
    $staff = archiveAccessUser('Clinic', '', 'Veterinarian');

    // Read-only tiers see and export the list but change nothing.
    foreach ([$opsManager, $teamLeader, $finance] as $reader) {
        expect(AssetAccess::allows($reader, AssetAccess::VIEW_LIST))->toBeTrue()
            ->and(AssetAccess::allows($reader, AssetAccess::EXPORT))->toBeTrue()
            ->and(AssetAccess::allows($reader, AssetAccess::ADD))->toBeFalse()
            ->and(AssetAccess::allows($reader, AssetAccess::EDIT))->toBeFalse()
            ->and(AssetAccess::capabilities($reader)['readOnly'])->toBeTrue();
    }

    expect(AssetAccess::allows($staff, AssetAccess::VIEW_LIST))->toBeFalse()
        ->and(AssetAccess::allows($inventory, AssetAccess::ASSIGN))->toBeFalse()
        ->and(AssetAccess::allows($inventory, AssetAccess::IMPORT))->toBeFalse()
        ->and(AssetAccess::needsApproval($inventory, AssetAccess::ADD))->toBeTrue()
        ->and(AssetAccess::isBranchLimited($inventory))->toBeTrue()
        ->and(AssetAccess::allows($president, AssetAccess::REVERSE_IMPORT))->toBeTrue()
        ->and(AssetAccess::allows($supervisor, AssetAccess::REVERSE_IMPORT))->toBeTrue()
        ->and(AssetAccess::canApprove($evp))->toBeTrue()
        ->and(AssetAccess::canApprove($supervisor))->toBeTrue()
        ->and(AssetAccess::canApprove($president))->toBeFalse()
        // Only the IT Supervisor hands off tasks; the EVP does not.
        ->and(AssetAccess::canManageAssetDelegations($supervisor))->toBeTrue()
        ->and(AssetAccess::canManageAssetDelegations($evp))->toBeFalse()
        ->and(AssetAccess::seesEverything($evp))->toBeTrue()
        ->and(AssetAccess::seesEverything($inventory))->toBeFalse();
});
