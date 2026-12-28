<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Department;
use App\Models\OrgChartMember;
use App\Models\User;
use App\Services\AssetTagGenerator;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Who holds a shared asset: the whole department, in the asset's branch only. Departments that move between
 * branches (config asset-accountability.roving_departments) count in full for every branch.
 *
 * IT can leave people out of a single asset (asset_team_exclusions), but never the one who leads the team.
 *
 * This is the only place the rule is written. The forms ask for it through admin.assets.shared-team.
 */
final class SharedTeam
{
    /**
     * Active employees of the team, in the order of the Organizational Directory (people not in it come last, by name).
     *
     * @return Collection<int, User>
     */
    public static function members(?string $branch, ?string $department): Collection
    {
        $key = AssetAccess::canonicalDepartment((string) $department);
        if ($key === '') {
            throw ValidationException::withMessages(['user_ids' => 'Choose a department. A shared asset belongs to the whole department.']);
        }

        $roving = array_map(AssetAccess::canonicalDepartment(...), config('asset-accountability.roving_departments', []));
        $branchId = null;
        if (!in_array($key, $roving, true)) {
            $branchId = self::branchId($branch);
            if (!$branchId) {
                throw ValidationException::withMessages(['user_ids' => 'Choose a branch. A shared asset belongs to the department in one branch.']);
            }
        }

        $departmentIds = Department::all(['id', 'name'])
            ->filter(fn (Department $row) => AssetAccess::canonicalDepartment((string) $row->name) === $key)
            ->pluck('id');

        $members = User::notDisabled()->without('role')->with('position:id,name')
            ->whereIn('department_id', $departmentIds)
            ->when($branchId, fn ($query) => $query->where(fn ($inner) => $inner
                ->where('branch_id', $branchId)
                ->orWhereHas('branches', fn ($branches) => $branches->where('branches.id', $branchId))))
            ->orderBy('name')
            ->get();

        return self::inDirectoryOrder($members);
    }

    /** The team without the people IT left out of one asset. Somebody must stay accountable. */
    public static function without(Collection $members, array $excludedIds): Collection
    {
        $left = self::staying($members, $excludedIds);
        if ($members->isNotEmpty() && $left->isEmpty()) {
            throw ValidationException::withMessages(['user_ids' => 'Keep at least one person accountable for this asset.']);
        }

        return $left;
    }

    /** The people who are left. Whoever leads the team stays, also when an older choice left them out. */
    public static function staying(Collection $members, array $excludedIds): Collection
    {
        return $excludedIds === [] ? $members : $members->whereNotIn('id', array_diff($excludedIds, self::fixedIds($members)))->values();
    }

    /**
     * Who cannot be left out: the team leaders. A team without one keeps its supervisors, and without those its
     * managers and heads. In a team with none of them, anyone can be left out.
     *
     * @return list<int>
     */
    public static function fixedIds(Collection $members): array
    {
        $ranks = $members->mapWithKeys(fn (User $user) => [$user->id => self::leaderRank($user)])->reject(fn ($rank) => $rank === null);

        return $ranks->filter(fn ($rank) => $rank === $ranks->min())->keys()->all();
    }

    /**
     * Who may lead the team: team leaders, then supervisors, then managers and heads. With none of those,
     * only the first person in the Organizational Directory.
     *
     * @param  Collection<int, User>  $members  from members()
     * @return Collection<int, User>
     */
    public static function leaders(Collection $members): Collection
    {
        $leaders = $members->filter(fn (User $user) => self::leaderRank($user) !== null)
            ->sortBy(fn (User $user) => self::leaderRank($user))
            ->values();

        return $leaders->isNotEmpty() ? $leaders : $members->take(1)->values();
    }

    /** The chosen leader if they may lead this team, otherwise the first one who may. */
    public static function leaderId(Collection $members, ?int $chosenId): ?int
    {
        $leaders = self::leaders($members);

        return ($leaders->firstWhere('id', $chosenId) ?? $leaders->first())?->id;
    }

    private static function leaderRank(User $user): ?int
    {
        $position = strtolower($user->position?->name ?? '');

        return match (true) {
            (bool) preg_match('/\basst\.?\s+(tl|team leader)\b/', $position) => 2,
            (bool) preg_match('/team leader|\btl\b|chief veterinarian/', $position) => 0,
            str_contains($position, 'supervisor') => 1,
            (bool) preg_match('/manager|\bhead\b|\blead\b|director|chairman|president|business partner/', $position) => 2,
            default => null,
        };
    }

    /** The directory has names only, not accounts, so people are matched by first and last name. */
    private static function inDirectoryOrder(Collection $members): Collection
    {
        $order = [];
        foreach (OrgChartMember::orderBy('sort_order')->latest()->pluck('name') as $name) {
            $user = ImportedPersonnelMatcher::match((string) preg_replace('/^\s*dr\.?\s+/i', '', (string) $name), $members);
            if ($user && !isset($order[$user->id])) {
                $order[$user->id] = count($order);
            }
        }

        return $members->sortBy(fn (User $user) => $order[$user->id] ?? PHP_INT_MAX)->values();
    }

    /** Sub-locations (FPV Facility, Back Office) use their main branch. */
    private static function branchId(?string $branch): ?int
    {
        $code = AssetTagGenerator::mainBranchCode($branch);

        return $code === null ? null : Branch::all()
            ->first(fn (Branch $row) => AssetTagGenerator::codeForBranch($row->name) === $code)?->id;
    }
}
