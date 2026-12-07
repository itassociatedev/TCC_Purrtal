<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Accountability history backfill. Safe to run more than once.
 *
 * 1. Assets with a linked user (assets.user_id) but no asset_user row get a personal pivot row,
 *    so imports from before the accountability fix show their employee as a holder.
 * 2. Every asset_user row without an open asset_assignments row gets one (source "backfill",
 *    not acknowledged).
 *
 * down() removes only the backfilled history rows. Pivot rows added in step 1 are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $pivotsAdded = 0;
        DB::table('assets')
            ->select('assets.id', 'assets.user_id', 'assets.created_at', 'assets.updated_at')
            ->join('users', 'users.id', '=', 'assets.user_id')
            ->whereNotNull('assets.user_id')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('asset_user')->whereColumn('asset_user.asset_id', 'assets.id'))
            // chunkById, not chunk: each chunk's inserts remove its rows from this query, so
            // offset paging would skip rows.
            ->chunkById(500, function ($assets) use (&$pivotsAdded) {
                $rows = $assets->map(fn ($asset) => [
                    'asset_id' => $asset->id,
                    'user_id' => $asset->user_id,
                    'is_team_leader' => false,
                    'accountability_type' => 'personal',
                    'created_at' => $asset->updated_at ?? $asset->created_at,
                    'updated_at' => $asset->updated_at ?? $asset->created_at,
                ])->all();
                DB::table('asset_user')->insert($rows);
                $pivotsAdded += count($rows);
            }, 'assets.id', 'id');

        $historyAdded = 0;
        DB::table('asset_user')
            ->join('assets', 'assets.id', '=', 'asset_user.asset_id')
            ->join('users', 'users.id', '=', 'asset_user.user_id')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('asset_assignments')
                ->whereColumn('asset_assignments.asset_id', 'asset_user.asset_id')
                ->whereColumn('asset_assignments.user_id', 'asset_user.user_id')
                ->whereNull('asset_assignments.released_at'))
            ->select(
                'asset_user.id as pivot_id', 'asset_user.asset_id', 'asset_user.user_id', 'asset_user.is_team_leader',
                'asset_user.accountability_type', 'asset_user.created_at as pivot_created_at',
                'assets.asset_tag', 'assets.updated_at as asset_updated_at', 'users.name as user_name'
            )
            ->chunkById(500, function ($pivots) use (&$historyAdded, $now) {
                $rows = $pivots->map(fn ($p) => [
                    'asset_id' => $p->asset_id,
                    'asset_tag' => (string) $p->asset_tag,
                    'user_id' => $p->user_id,
                    'user_name' => (string) $p->user_name,
                    'accountability_type' => $p->accountability_type === 'shared' ? 'shared' : 'personal',
                    'is_team_leader' => (bool) $p->is_team_leader,
                    'assigned_at' => $p->pivot_created_at ?? $p->asset_updated_at ?? $now,
                    'source' => 'backfill',
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();
                DB::table('asset_assignments')->insert($rows);
                $historyAdded += count($rows);
            }, 'asset_user.id', 'pivot_id');

        Log::info("Accountability backfill: {$pivotsAdded} pivot row(s) added for linked users, {$historyAdded} history row(s) added.");
    }

    public function down(): void
    {
        DB::table('asset_assignments')->where('source', 'backfill')->delete();
    }
};
