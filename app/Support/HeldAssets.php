<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\AssetAssignment;
use Illuminate\Support\Collection;

/** What employees still hold, from the open rows of the accountability ledger. Used when offboarding. */
final class HeldAssets
{
    /**
     * @param  array<int>  $userIds
     * @return Collection<int, Collection<int, array{asset_id:int, asset_tag:string, name:?string, type:string, is_team_leader:bool}>>
     *         keyed by user id; users holding nothing are left out
     */
    public static function forUsers(array $userIds): Collection
    {
        if ($userIds === []) {
            return collect();
        }

        $rows = AssetAssignment::open()
            ->whereIn('user_id', $userIds)
            ->orderBy('asset_tag')
            ->get(['id', 'asset_id', 'asset_tag', 'user_id', 'accountability_type', 'is_team_leader']);
        $names = Asset::whereIn('id', $rows->pluck('asset_id')->unique())->pluck('name', 'id');

        return $rows->groupBy('user_id')->map(fn (Collection $held) => $held->map(fn (AssetAssignment $row) => [
            'asset_id' => (int) $row->asset_id,
            'asset_tag' => $row->asset_tag,
            'name' => $names->get($row->asset_id),
            'type' => $row->accountability_type,
            'is_team_leader' => (bool) $row->is_team_leader,
        ])->values());
    }

    /** "GH-00001 Aircon (shared, team leader); MKT-00002 Laptop (individual)" */
    public static function describe(Collection $held): string
    {
        return $held->map(function (array $item) {
            $kind = $item['type'] === 'shared' ? ($item['is_team_leader'] ? 'shared, team leader' : 'shared') : 'individual';

            return trim($item['asset_tag'].' '.($item['name'] ?? '')).' ('.$kind.')';
        })->implode('; ');
    }
}
