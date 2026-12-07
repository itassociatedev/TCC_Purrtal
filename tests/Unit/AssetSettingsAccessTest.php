<?php

use App\Support\AssetAccess;

it('allows asset settings for IT positions and the IT department', function () {
    $informationTechnologyUser = (object) ['department' => (object) ['name' => 'Information Technology Department']];
    $itDepartmentUser = (object) ['department' => (object) ['name' => 'IT']];
    $namedItDepartmentUser = (object) ['department' => (object) ['name' => 'IT Department']];
    $itTeamLeaderOutsideIt = (object) [
        'department' => (object) ['name' => 'Operations'],
        'position' => (object) ['name' => 'IT Team Leader'],
    ];
    $executiveUser = (object) [
        'department' => (object) ['name' => 'Executive'],
        'position' => (object) ['name' => 'Executive Vice President'],
    ];
    $inventoryUser = (object) [
        'department' => (object) ['name' => 'Inventory'],
        'position' => (object) ['name' => 'Inventory Team Leader'],
    ];

    expect(AssetAccess::canManageAssetSettings($informationTechnologyUser))->toBeTrue()
        ->and(AssetAccess::canManageAssetSettings($itDepartmentUser))->toBeTrue()
        ->and(AssetAccess::canManageAssetSettings($namedItDepartmentUser))->toBeTrue()
        // Tiers come from the position, so the IT Team Leader manages settings wherever HR filed them.
        ->and(AssetAccess::canManageAssetSettings($itTeamLeaderOutsideIt))->toBeTrue()
        ->and(AssetAccess::canManageAssetSettings($executiveUser))->toBeFalse()
        ->and(AssetAccess::canManageAssetSettings($inventoryUser))->toBeFalse();
});
