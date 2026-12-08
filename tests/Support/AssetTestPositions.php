<?php

namespace Tests\Support;

use App\Models\Department;
use App\Models\Position;

/**
 * Asset access comes from positions (App\Support\AssetAccess), not roles. Tests written against the
 * old role names give their users the matching IT position through this helper.
 */
final class AssetTestPositions
{
    private const ROLE_TO_POSITION = [
        'Admin' => 'IT Team Leader',
        'IT Supervisor' => 'IT Team Leader',
        'IT Associate' => 'IT Associate',
        'IT Intern' => 'IT Intern',
    ];

    public static function idFor(string $role): ?int
    {
        $name = self::ROLE_TO_POSITION[$role] ?? null;
        if ($name === null) {
            return null;
        }
        $it = Department::firstOrCreate(['name' => 'IT']);

        return Position::firstOrCreate(['name' => $name], ['department_id' => $it->id])->id;
    }
}
