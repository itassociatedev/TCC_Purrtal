<?php

namespace App\Services;

use App\Models\Branch;

class AssetBranchLocationService
{
    private const ADDITIONAL_LOCATIONS = [
        ['name' => 'FPV Facility', 'code' => 'MPF', 'parent' => 'Makati'],
        ['name' => 'Back Office', 'code' => 'MBO', 'parent' => 'Makati'],
    ];

    public function all(): array
    {
        return Branch::orderBy('name')
            ->get()
            ->flatMap(function (Branch $branch) {
                $locations = [[
                    'id' => $branch->id,
                    'name' => $branch->name,
                    'code' => $branch->code,
                    'parent' => null,
                ]];

                foreach (self::ADDITIONAL_LOCATIONS as $location) {
                    if (mb_strtolower($location['parent']) !== mb_strtolower($branch->name)) {
                        continue;
                    }

                    $locations[] = [
                        'id' => $branch->id,
                        'name' => $location['name'],
                        'code' => $location['code'],
                        'parent' => $branch->name,
                    ];
                }

                return $locations;
            })
            ->values()
            ->all();
    }

    public function findByName(string $name): ?array
    {
        $name = trim($name);
        $branch = Branch::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        if ($branch) {
            return [
                'branch_id' => $branch->id,
                'branch_name' => null,
                'name' => $branch->name,
            ];
        }

        foreach (self::ADDITIONAL_LOCATIONS as $location) {
            if (mb_strtolower($location['name']) !== mb_strtolower($name)) {
                continue;
            }

            $parentExists = Branch::whereRaw('LOWER(name) = ?', [mb_strtolower($location['parent'])])->exists();
            if (! $parentExists) {
                return null;
            }

            return [
                'branch_id' => null,
                'branch_name' => $location['name'],
                'name' => $location['name'],
            ];
        }

        return null;
    }

    public static function codeForBranch(?string $name): ?string
    {
        $normalized = mb_strtolower(trim((string) $name));

        foreach (self::ADDITIONAL_LOCATIONS as $location) {
            if ($normalized === mb_strtolower($location['name']) || $normalized === mb_strtolower($location['code'])) {
                return $location['code'];
            }
        }

        return null;
    }

    public static function tagCodeNames(): array
    {
        $branches = [];

        foreach (self::ADDITIONAL_LOCATIONS as $location) {
            $branches[mb_strtolower($location['code'])] = $location['name'];
        }

        return $branches;
    }
}
