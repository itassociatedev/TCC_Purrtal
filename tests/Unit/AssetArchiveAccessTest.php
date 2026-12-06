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

it('lets only IT supervisors and the EVP archive assets', function () {
    $itSupervisor = archiveAccessUser('Information Technology', 'Employee', 'IT Supervisor');
    $itTeamLeader = archiveAccessUser('IT', 'Employee', 'Team Leader');
    $evp = archiveAccessUser('Executive', 'Executive Vice President');

    $itAssociate = archiveAccessUser('IT', 'Employee', 'IT Associate');
    $itIntern = archiveAccessUser('IT', 'Intern', 'IT Intern');
    $superAdmin = archiveAccessUser('Administration', 'Super Admin');
    $director = archiveAccessUser('Operations', 'Director of Corporate Services and Operations');
    $namedFullManager = archiveAccessUser('Finance', 'Employee', 'Staff', 'Robert Liton');
    $inventory = archiveAccessUser('Inventory', 'Employee', 'Inventory Clerk');

    expect(AssetAccess::canArchiveAssets($itSupervisor))->toBeTrue()
        ->and(AssetAccess::canArchiveAssets($itTeamLeader))->toBeTrue()
        ->and(AssetAccess::canArchiveAssets($evp))->toBeTrue()
        ->and(AssetAccess::canArchiveAssets($itAssociate))->toBeFalse()
        ->and(AssetAccess::canArchiveAssets($itIntern))->toBeFalse()
        ->and(AssetAccess::canArchiveAssets($superAdmin))->toBeFalse()
        ->and(AssetAccess::canArchiveAssets($director))->toBeFalse()
        ->and(AssetAccess::canArchiveAssets($namedFullManager))->toBeFalse()
        ->and(AssetAccess::canArchiveAssets($inventory))->toBeFalse();
});

it('queues archives from IT associates and interns instead of blocking them', function () {
    expect(AssetAccess::requiresAssetApproval(archiveAccessUser('IT', 'Employee', 'IT Associate')))->toBeTrue()
        ->and(AssetAccess::requiresAssetApproval(archiveAccessUser('IT', 'Intern', 'IT Intern')))->toBeTrue()
        ->and(AssetAccess::requiresAssetApproval(archiveAccessUser('IT', 'Employee', 'IT Supervisor')))->toBeFalse();
});
