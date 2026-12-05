<?php

use App\Support\AssetAccess;

it('allows asset settings only for users in the IT department', function () {
    $informationTechnologyUser = (object) ['department' => (object) ['name' => 'Information Technology Department']];
    $itDepartmentUser = (object) ['department' => (object) ['name' => 'IT']];
    $namedItDepartmentUser = (object) ['department' => (object) ['name' => 'IT Department']];
    $teamLeaderOutsideIt = (object) [
        'department' => (object) ['name' => 'Operations'],
        'position' => (object) ['name' => 'IT Team Leader'],
    ];
    $executiveUser = (object) [
        'department' => (object) ['name' => 'Executive'],
        'role' => (object) ['name' => 'Executive Vice President'],
    ];

    expect(AssetAccess::canManageAssetSettings($informationTechnologyUser))->toBeTrue()
        ->and(AssetAccess::canManageAssetSettings($itDepartmentUser))->toBeTrue()
        ->and(AssetAccess::canManageAssetSettings($namedItDepartmentUser))->toBeTrue()
        ->and(AssetAccess::canManageAssetSettings($teamLeaderOutsideIt))->toBeFalse()
        ->and(AssetAccess::canManageAssetSettings($executiveUser))->toBeFalse();
});
