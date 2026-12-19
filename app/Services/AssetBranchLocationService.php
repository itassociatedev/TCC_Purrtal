<?php

namespace App\Services;

use App\Models\AssetBranchLocation;
use App\Models\Branch;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;

class AssetBranchLocationService
{
    private const DEFAULT_LOCATIONS = [
        ['name' => 'FPV Facility', 'code' => 'MPF', 'parent' => 'Makati'],
        ['name' => 'Back Office', 'code' => 'MBO', 'parent' => 'Makati'],
    ];

    public function all(): array
    {
        $hasLocationTable = self::hasLocationTable();
        $locationsByBranch = $hasLocationTable
            ? AssetBranchLocation::with('parent:id,name')->orderBy('name')->get()->groupBy('branch_id')
            : collect();

        return Branch::orderBy('name')
            ->get()
            ->flatMap(function (Branch $branch) use ($locationsByBranch, $hasLocationTable) {
                $locations = [[
                    'id' => $branch->id,
                    'name' => $branch->name,
                    'code' => $branch->code,
                    'parent' => null,
                ]];

                foreach ($locationsByBranch->get($branch->id, []) as $location) {
                    $locations[] = [
                        'id' => $location->id,
                        'name' => $location['name'],
                        'code' => $location['code'],
                        'parent' => $branch->name,
                    ];
                }

                if (! $hasLocationTable) {
                    foreach (self::DEFAULT_LOCATIONS as $location) {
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

        $hasLocationTable = self::hasLocationTable();
        $location = $hasLocationTable
            ? AssetBranchLocation::with('parent:id,name')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
            : null;
        if ($location) {
            return [
                'branch_id' => null,
                'branch_name' => $location['name'],
                'name' => $location['name'],
                'parent' => $location->parent?->name,
            ];
        }

        if (! $hasLocationTable) {
            foreach (self::DEFAULT_LOCATIONS as $default) {
                if (mb_strtolower($default['name']) === mb_strtolower($name)
                    && Branch::whereRaw('LOWER(name) = ?', [mb_strtolower($default['parent'])])->exists()) {
                    return [
                        'branch_id' => null,
                        'branch_name' => $default['name'],
                        'name' => $default['name'],
                        'parent' => $default['parent'],
                    ];
                }
            }
        }

        return null;
    }

    public static function codeForBranch(?string $name): ?string
    {
        $normalized = mb_strtolower(trim((string) $name));

        if ($normalized === '') {
            return null;
        }

        // Workbooks and the branch picker label a sub-location "Back Office (Makati)": match on "Back Office".
        $plain = trim((string) preg_replace('/\s*\([^)]*\)\s*$/', '', $normalized));
        if ($plain !== '' && $plain !== $normalized) {
            $code = self::codeForBranch($plain);
            if ($code) {
                return $code;
            }
        }

        $hasLocationTable = self::hasLocationTable();
        $location = $hasLocationTable
            ? AssetBranchLocation::query()
                ->whereRaw('LOWER(name) = ?', [$normalized])
                ->orWhereRaw('LOWER(code) = ?', [$normalized])
                ->first()
            : null;

        if ($location) {
            return $location->code;
        }

        if (! $hasLocationTable) {
            foreach (self::DEFAULT_LOCATIONS as $default) {
                if ($normalized === mb_strtolower($default['name']) || $normalized === mb_strtolower($default['code'])) {
                    return $default['code'];
                }
            }
        }

        return null;
    }

    /** Name of the main branch a sub-location code (MPF, MBO) belongs to, or null if the code is not a sub-location. */
    public static function parentBranchName(string $code): ?string
    {
        if (self::hasLocationTable()) {
            return AssetBranchLocation::with('parent:id,name')->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])->first()?->parent?->name;
        }

        return collect(self::DEFAULT_LOCATIONS)->firstWhere('code', strtoupper($code))['parent'] ?? null;
    }

    public static function tagCodeNames(): array
    {
        if (self::hasLocationTable()) {
            return AssetBranchLocation::query()
                ->orderBy('name')
                ->get(['name', 'code'])
                ->mapWithKeys(fn (AssetBranchLocation $location) => [mb_strtolower($location->code) => $location->name])
                ->all();
        }

        return collect(self::DEFAULT_LOCATIONS)
            ->mapWithKeys(fn (array $location) => [mb_strtolower($location['code']) => $location['name']])
            ->all();
    }

    private static function hasLocationTable(): bool
    {
        // A torn-down test app can stay registered with facades; require a usable database.
        return (bool) Facade::getFacadeApplication()?->bound('db.schema')
            && Schema::hasTable('asset_branch_locations');
    }
}
