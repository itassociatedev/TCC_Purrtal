<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetApprovalHandoff;
use App\Models\AssetAssignment;
use App\Models\AssetChange;
use App\Models\AssetStaffRequest;
use App\Models\SystemLog;
use App\Models\User;
use App\Notifications\AssetAssignedNotification;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use App\Support\SharedTeam;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of an asset's accountability: assets.user_id, assets.assigned_personnel,
 * assets.accountability_type, assets.asset_status (Assigned / In Storage) and the asset_user pivot.
 *
 * It never touches branch, department or area; callers that move an asset do that themselves.
 */
class AssetAccountabilityService
{
    public const LOG_MODULE = 'Accountability Management Module';

    /** A broken or retired asset keeps its status when only some of its people change. */
    private const OUT_OF_USE = ['Maintenance', 'Inactive', 'Disposed'];

    /** Source of assets shared from the Missing Details page, often hundreds at a time. */
    public const SHARED_IN_BULK = 'missing_details_shared';

    /** True while the assets of a set are given the holder of their main item. */
    private bool $following = false;

    /**
     * Share the asset with its whole team (see SharedTeam). The people come from the asset's branch and department,
     * never from the form; a leader who may not lead that team is replaced by the one who should.
     *
     * @param  list<int>|null  $excludedIds  team members left out of this asset; null keeps the ones left out before
     */
    public function assignTeam(Asset $asset, ?int $leaderId, AccountabilityContext $ctx, ?array $excludedIds = null): void
    {
        $team = SharedTeam::members($asset->branch, $asset->department);
        if ($team->isEmpty()) {
            throw ValidationException::withMessages(['user_ids' => "{$asset->asset_tag} cannot be shared: {$asset->department} has no active employees in this branch."]);
        }

        $members = SharedTeam::without($team, $excludedIds ?? self::excludedIds($asset));
        DB::transaction(function () use ($asset, $team, $members, $leaderId, $ctx, $excludedIds) {
            $this->lockHolders($asset);
            $excluded = $excludedIds === null ? self::excludedIds($asset) : $team->pluck('id')->intersect($excludedIds)->all();
            $this->saveExcluded($asset, array_diff($excluded, SharedTeam::fixedIds($team)));
            $this->assign($asset, 'shared', $members->pluck('id')->all(), SharedTeam::leaderId($members, $leaderId), $ctx);
        });
    }

    /** @return list<int> people removed from this shared asset */
    public static function excludedIds(Asset $asset): array
    {
        return DB::table('asset_team_exclusions')->where('asset_id', $asset->id)->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    private function saveExcluded(Asset $asset, array $userIds): void
    {
        $userIds = array_map('intval', $userIds);
        sort($userIds);
        if ($userIds === self::excludedIds($asset)) {
            return;
        }
        $asset->unsetRelation('excludedUsers');
        // The holder may stay the same: forms and requests opened before this must still see that the asset changed.
        $asset->touch();
        DB::table('asset_team_exclusions')->where('asset_id', $asset->id)->delete();
        DB::table('asset_team_exclusions')->insert(array_map(fn ($id) => ['asset_id' => $asset->id, 'user_id' => $id], array_values($userIds)));
    }

    /**
     * Bring shared assets back in line after staff changed department, branch, position or status.
     * Disabled people who still hold one stay on it until IT clears it.
     *
     * @param  array<int, ?string>|null  $departments  names of the departments that changed; null checks every shared asset
     */
    public function refreshTeams(?array $departments, AccountabilityContext $ctx): void
    {
        $keys = $departments === null ? null : array_map(fn ($name) => AssetAccess::canonicalDepartment((string) $name), $departments);
        $teams = [];
        $shared = fn () => Asset::active()->where('accountability_type', 'shared')->whereNotNull('department');
        $departments = $shared()->distinct()->pluck('department')
            ->filter(fn ($name) => $keys === null || in_array(AssetAccess::canonicalDepartment($name), $keys, true));
        $assets = $shared()->whereIn('department', $departments)->get();

        // Read once for every asset. Most assets already have the right people, and those are left alone below.
        $ids = $shared()->whereIn('department', $departments)->select('id');
        $holdersOf = DB::table('asset_user')->whereIn('asset_id', $ids)->get(['asset_id', 'user_id', 'is_team_leader', 'accountability_type'])->groupBy('asset_id');
        $excludedOf = DB::table('asset_team_exclusions')->whereIn('asset_id', $ids)->get()->groupBy('asset_id');
        $openOf = AssetAssignment::open()->whereIn('asset_id', $ids)->toBase()->get(['asset_id', 'user_id'])->groupBy('asset_id');
        $people = User::query()->toBase()->get(['id', 'name', 'status'])->keyBy('id');

        foreach ($assets as $asset) {
            $before = self::holderMap($holdersOf->get($asset->id) ?? collect());
            if ($before === []) {
                continue;
            }

            try {
                $members = $teams[$asset->branch.'|'.$asset->department] ??= SharedTeam::members($asset->branch, $asset->department);
            } catch (ValidationException) {
                continue; // Old asset without a usable branch: nobody can tell which team it belongs to.
            }

            $disabled = array_values(array_filter(array_keys($before), fn ($id) => $people->get($id)?->status === 'Disabled'));
            $staying = SharedTeam::staying($members, ($excludedOf->get($asset->id) ?? collect())->pluck('user_id')->all());
            $leader = $staying->isEmpty() ? null : SharedTeam::leaderId($staying, $asset->user_id);
            $after = [];
            foreach ([...$staying->pluck('id')->all(), ...$disabled] as $id) {
                $after[$id] = [$id === $leader, 'shared'];
            }
            // The same test assign() makes before it changes anything.
            if ($leader && $leader === (int) $asset->user_id && $asset->assigned_personnel === $people->get($leader)?->name
                && $this->sameHolders($before, $after)
                && ($openOf->get($asset->id) ?? collect())->pluck('user_id')->diff(array_keys($after))->isEmpty()) {
                continue;
            }

            DB::transaction(function () use ($asset, $members, $disabled, $ctx) {
                // HR's save must not be refused because IT transfers this asset right now: use its latest holder.
                $asset = Asset::whereKey($asset->id)->lockForUpdate()->first();
                if ($asset?->accountability_type !== 'shared') {
                    return;
                }
                $members = SharedTeam::staying($members, self::excludedIds($asset));
                if ($members->isNotEmpty()) {
                    $this->assign($asset, 'shared', [...$members->pluck('id')->all(), ...$disabled], SharedTeam::leaderId($members, $asset->user_id), $ctx);
                } elseif ($disabled === []) {
                    $this->release($asset, 'removed_from_group', $ctx);
                }
            });
        }
    }

    /**
     * One holder change at a time per asset: a second one waits here for the first. If the first changed the
     * holder, the second was decided on old information, so it is refused and nothing of it is saved.
     */
    private function lockHolders(Asset $asset): void
    {
        if (!$asset->exists) {
            return;
        }

        // Its main item may have changed it a moment ago, in this same save.
        if ($asset->setMain()->exists()) {
            $asset->refresh();
        }

        $holder = fn (?Asset $row) => $row ? [(int) $row->getOriginal('user_id'), $row->getOriginal('accountability_type') ?: 'individual'] : null;
        if ($holder(Asset::whereKey($asset->id)->lockForUpdate()->first(['id', 'user_id', 'accountability_type'])) !== $holder($asset)) {
            throw ValidationException::withMessages(['asset' => "The holder of {$asset->asset_tag} was just changed by someone else, so nothing was saved. Refresh the page to see who has it now, then try again."]);
        }
    }

    /**
     * Replace the asset's current holders. Anything that shares an asset must call assignTeam() instead, so the
     * whole-department rule applies; only giveBack() sets a shared group directly.
     * Individual: 0 or 1 user. Shared: at least 1 user and a leader (added to the users if missing).
     *
     * @param  array<int|string>  $userIds
     */
    public function assign(Asset $asset, string $type, array $userIds, ?int $leaderId, AccountabilityContext $ctx): void
    {
        [$type, $userIds, $leaderId] = $this->normalise($type, $userIds, $leaderId);

        DB::transaction(function () use ($asset, $type, $userIds, $leaderId, $ctx) {
            $this->lockHolders($asset);
            $this->refuseOwnHolder($asset, $type, $userIds, $leaderId, $ctx);
            $users = $userIds ? User::whereIn('id', $userIds)->get(['id', 'name', 'status'])->keyBy('id') : collect();
            if ($users->count() !== count($userIds)) {
                throw ValidationException::withMessages(['user_ids' => 'One of the selected employees no longer exists.']);
            }

            $before = $this->currentHolders($asset, lock: true);
            // Disabled employees can keep what they hold until IT clears it, but can't be given more.
            // Restoring an asset or undoing an import brings back its holders as they were; it then shows in the clearance view.
            if (!in_array($ctx->source, ['restore', 'import_reversal'], true)) {
                $disabledNew = $users->filter(fn (User $user) => $user->status === 'Disabled' && !array_key_exists($user->id, $before));
                if ($disabledNew->isNotEmpty()) {
                    throw ValidationException::withMessages([
                        'user_ids' => 'Disabled employees cannot be given assets: '.$disabledNew->pluck('name')->implode(', ').'.',
                    ]);
                }
            }

            $beforeType = $asset->accountability_type ?: 'individual';
            $beforeUserId = $asset->user_id ? (int) $asset->user_id : null;

            $pivot = [];
            foreach ($userIds as $id) {
                $pivot[$id] = [
                    'is_team_leader' => $type === 'shared' && $id === $leaderId,
                    'accountability_type' => $type,
                ];
            }

            $after = collect($pivot)->map(fn ($row) => [(bool) $row['is_team_leader'], $row['accountability_type']])->all();
            $unchanged = $this->sameHolders($before, $after)
                && $beforeType === $type
                && $beforeUserId === $leaderId
                && ($leaderId === null || $asset->assigned_personnel === $users[$leaderId]->name)
                && !AssetAssignment::open()->where('asset_id', $asset->id)->whereNotIn('user_id', $userIds)->exists();
            if ($unchanged) {
                return;
            }

            $previousNames = $this->describeHolders($before, $beforeType, $asset);

            $keepsStatus = array_intersect_key($before, $pivot) && in_array($asset->asset_status, self::OUT_OF_USE, true);
            $asset->forceFill([
                'accountability_type' => $type,
                'user_id' => $leaderId,
                'assigned_personnel' => $leaderId ? $users[$leaderId]->name : null,
                'asset_status' => $keepsStatus ? $asset->asset_status : ($userIds ? 'Assigned' : 'In Storage'),
            ])->save();
            // Only what changed: sync() would rewrite every person of a shared asset when one of them leaves.
            $asset->accountableUsers()->detach(array_keys(array_diff_key($before, $pivot)));
            $asset->accountableUsers()->syncWithoutDetaching(array_filter($pivot, fn ($id) => ($before[$id] ?? null) !== $after[$id], ARRAY_FILTER_USE_KEY));
            if ($type === 'individual') {
                $this->saveExcluded($asset, []);
            }
            $asset->unsetRelation('accountableUsers');
            $this->syncLedger($asset, $before, $after, $users, $type, $ctx);

            $holders = $userIds
                ? collect($userIds)->map(fn ($id) => $users[$id]->name.($type === 'shared' && $id === $leaderId ? ' (leader)' : ''))->implode(', ')
                : 'none';
            $typeText = $beforeType === $type ? $type : "{$beforeType} → {$type}";

            $this->log(
                $userIds ? 'Assign Accountability' : 'Release Accountability',
                "{$asset->asset_tag}: {$typeText}. Holders: {$holders}. Previously: {$previousNames}.",
                $ctx
            );
            $this->followMain($asset, 'transferred', $ctx);
        });
    }

    /**
     * Put assets under a main item. They move to its area and department, and get its holder.
     *
     * @param  list<int>  $ids
     */
    public function addToSet(Asset $main, array $ids, AccountabilityContext $ctx): void
    {
        DB::transaction(function () use ($main, $ids, $ctx) {
            // Locked in one order, so two people saving sets at once wait for each other.
            $assets = Asset::active()->whereIn('id', [...$ids, $main->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $main = $assets->pull($main->id);
            $refuse = fn (string $message) => throw ValidationException::withMessages(['asset' => $message]);
            if (!$main || $assets->isEmpty()) {
                $refuse('Choose a main item and at least one other asset.');
            }
            if ($main->setMain()->exists()) {
                $refuse("{$main->name} ({$main->asset_tag}) is already part of another set, so it cannot be a main item.");
            }
            foreach ($assets as $part) {
                $label = "{$part->name} ({$part->asset_tag})";
                $current = $part->setMain()->first();
                if ($current?->id === $main->id) {
                    continue;
                }
                match (true) {
                    $current !== null => $refuse("{$label} is already in the set of {$current->name} ({$current->asset_tag}). Remove it from that set first."),
                    $part->setParts()->exists() => $refuse("{$label} is the main item of another set."),
                    $part->branch !== $main->branch => $refuse("{$label} is in another branch. Transfer it to {$main->branch} first."),
                    default => null,
                };
                $part->update($main->only(['department', 'area']));
                DB::table('asset_set_items')->insert(['asset_id' => $part->id, 'main_asset_id' => $main->id]);
                // Open asset lists reload only what changed lately.
                $part->touch();
                AssetChange::store($part, [['label' => 'Part of set', 'from' => '', 'to' => "{$main->name} ({$main->asset_tag})"]]);
            }
            $this->followMain($main, 'transferred', $ctx);
        });
    }

    /** @param  list<int>  $ids */
    public function removeFromSet(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            foreach (Asset::whereIn('id', $ids)->whereHas('setMain')->lockForUpdate()->get() as $part) {
                $main = $part->setMain()->first();
                DB::table('asset_set_items')->where('asset_id', $part->id)->delete();
                $part->touch();
                AssetChange::store($part, [['label' => 'Part of set', 'from' => "{$main->name} ({$main->asset_tag})", 'to' => '']]);
            }
        });
    }

    /** An asset in a set changes holder only together with its main item. */
    private function refuseOwnHolder(Asset $asset, string $type, array $userIds, ?int $leaderId, AccountabilityContext $ctx): void
    {
        // Staff changes and undoing an import handle every asset of the set themselves.
        if ($this->following || in_array($ctx->source, ['staff_change', 'import_reversal'], true) || !$main = $asset->setMain()->first()) {
            return;
        }
        sort($userIds);
        $holders = $this->holders($main);
        if ([$type, $userIds, $leaderId] !== [$holders['type'], $holders['ids'], $holders['leader']]) {
            throw ValidationException::withMessages(['asset' => "{$asset->name} ({$asset->asset_tag}) is part of the set of {$main->name} ({$main->asset_tag}). Transfer the main item, or remove this one from the set first."]);
        }
    }

    /** Give every asset of the set the holder its main item has now. */
    private function followMain(Asset $main, string $reason, AccountabilityContext $ctx): void
    {
        $parts = $this->following ? collect() : $main->setParts()->orderBy('assets.id')->get();
        if ($parts->isEmpty()) {
            return;
        }
        $holders = $this->holders($main);
        $this->following = true;
        try {
            foreach ($parts as $part) {
                if ($holders['ids']) {
                    $this->giveBack($part, $holders, $ctx);
                } elseif ($this->holders($part)['ids']) {
                    $this->release($part, $reason, $ctx);
                }
                // An imported name without an account.
                if (!$holders['ids'] && $part->assigned_personnel !== $main->assigned_personnel) {
                    $part->update(['assigned_personnel' => $main->assigned_personnel]);
                }
            }
        } finally {
            $this->following = false;
        }
    }

    /**
     * The current holders, in the form giveBack() takes.
     *
     * @return array{type: string, ids: list<int>, leader: ?int, excluded: list<int>}
     */
    public function holders(Asset $asset): array
    {
        $leader = $asset->user_id ? (int) $asset->user_id : null;
        $ids = array_keys($this->currentHolders($asset)) ?: array_filter([$leader]);
        sort($ids);

        return ['type' => $asset->accountability_type ?: 'individual', 'ids' => $ids, 'leader' => $leader, 'excluded' => self::excludedIds($asset)];
    }

    /**
     * Put back the holders an asset had before it was archived or changed by an import. People whose account
     * no longer exists are left out; if the leader is one of them, the next person who may lead takes over.
     *
     * @param  array{type: string, ids: list<int>, leader: ?int, excluded?: list<int>}  $holders
     * @return int how many people were put back; with 0 the asset is In Storage
     */
    public function giveBack(Asset $asset, array $holders, AccountabilityContext $ctx): int
    {
        $users = User::with('position:id,name')->whereIn('id', $holders['ids'])->orderBy('id')->get();
        if ($users->isEmpty()) {
            $this->release($asset, 'account_deleted', $ctx);

            return 0;
        }

        $leader = $users->contains('id', $holders['leader']) ? $holders['leader'] : SharedTeam::leaderId($users, null);
        $this->assign($asset, $holders['type'], $users->pluck('id')->all(), $leader, $ctx);
        if ($holders['type'] === 'shared') {
            $this->saveExcluded($asset, User::whereIn('id', $holders['excluded'] ?? [])->pluck('id')->all());
        }

        return $users->count();
    }

    /** Remove all current holders (unassign, return, archive, offboard, import reversal). */
    public function release(Asset $asset, string $reason, AccountabilityContext $ctx, ?string $conditionOnReturn = null): void
    {
        DB::transaction(function () use ($asset, $reason, $ctx, $conditionOnReturn) {
            $this->lockHolders($asset);
            $before = $this->currentHolders($asset, lock: true);
            $previousNames = $this->describeHolders($before, $asset->accountability_type ?: 'individual', $asset);
            // Returned or unassigned on its own, so it is no longer with its set.
            if (!$this->following && $ctx->source !== 'staff_change' && ($before || $asset->user_id)) {
                $this->removeFromSet([$asset->id]);
            }

            $asset->forceFill([
                'user_id' => null,
                'assigned_personnel' => null,
                'asset_status' => 'In Storage',
            ])->save();
            $asset->accountableUsers()->detach();
            $this->saveExcluded($asset, []);
            $asset->unsetRelation('accountableUsers');
            $this->closeRows(
                AssetAssignment::where('asset_id', $asset->id)->whereNull('released_at')->lockForUpdate()->get(),
                $reason,
                $ctx,
                $conditionOnReturn
            );

            $condition = $conditionOnReturn ? " Condition on return: {$conditionOnReturn}." : '';
            $this->log(
                'Release Accountability',
                "{$asset->asset_tag}: released ({$reason}). Previously: {$previousNames}.{$condition}",
                $ctx
            );
            // An archived main item leaves its set behind; the others stay with their holder.
            if (!in_array($reason, ['archived', 'import_reversed'], true)) {
                $this->followMain($asset, $reason, $ctx);
            }
        });
    }

    /**
     * Remove one person. An individual holder (or the last member of a shared asset) releases the asset.
     * If a shared leader leaves, the asset stays with the other members and no new leader is picked.
     */
    public function releaseUser(Asset $asset, User $user, string $reason, AccountabilityContext $ctx): void
    {
        DB::transaction(function () use ($asset, $user, $reason, $ctx) {
            $this->lockHolders($asset);
            $before = $this->currentHolders($asset, lock: true);
            $held = array_key_exists($user->id, $before) || (int) $asset->user_id === $user->id;
            if (!$held) {
                return;
            }

            $remaining = array_diff_key($before, [$user->id => true]);
            if (($asset->accountability_type ?? 'individual') !== 'shared' || $remaining === []) {
                $this->release($asset, $reason, $ctx);

                return;
            }

            $wasLeader = (bool) ($before[$user->id][0] ?? false) || (int) $asset->user_id === $user->id;
            $asset->accountableUsers()->detach($user->id);
            $asset->unsetRelation('accountableUsers');
            $this->closeRows(
                AssetAssignment::where('asset_id', $asset->id)->where('user_id', $user->id)->whereNull('released_at')->lockForUpdate()->get(),
                $reason,
                $ctx
            );
            if ($wasLeader) {
                $asset->forceFill(['user_id' => null, 'assigned_personnel' => null])->save();
            }

            $this->log(
                'Release Accountability',
                "{$asset->asset_tag}: {$user->name} removed from shared accountability ({$reason})."
                    .($wasLeader ? ' They were the team leader; the asset needs a new leader.' : ''),
                $ctx
            );
        });
    }

    /**
     * Bring the history rows in line with the new holder set.
     * Kept with the same type and leader flag: untouched (no re-acknowledgment).
     * Kept but the leader flag changed: updated in place.
     * Kept but the type changed (individual to shared or back): closed and a new row opened, so both show in the history.
     * Any other open row: closed, even if the holder list no longer mentions that person. Added: opened.
     *
     * @param  array<int, array{0: bool, 1: string}>  $before
     * @param  array<int, array{0: bool, 1: string}>  $after
     */
    private function syncLedger(Asset $asset, array $before, array $after, Collection $users, string $type, AccountabilityContext $ctx): void
    {
        $open = AssetAssignment::where('asset_id', $asset->id)->whereNull('released_at')->lockForUpdate()->get()->keyBy('user_id');

        // Filter on user_id: Eloquent's Collection::only() matches model ids, not array keys.
        $removed = $open->reject(fn ($row) => isset($after[(int) $row->user_id]))->values();
        if ($removed->isNotEmpty()) {
            $someoneStays = array_intersect_key($before, $after) !== [];
            $reason = $after === [] ? 'unassigned' : ($type === 'shared' && $someoneStays ? 'removed_from_group' : 'transferred');
            $this->closeRows($removed, $reason, $ctx);
        }

        $added = [];
        foreach ($after as $userId => [$isLeader, $rowType]) {
            $row = $open->get($userId);
            if ($row && $row->accountability_type === $rowType) {
                if ($row->is_team_leader !== $isLeader) {
                    $row->update(['is_team_leader' => $isLeader]);
                    if ($isLeader) {
                        $added[] = $row; // The new leader now has to accept the asset.
                    }
                }
                continue;
            }
            if ($row) {
                $this->closeRows(collect([$row]), 'type_changed', $ctx);
            }

            $created = AssetAssignment::create([
                'asset_id' => $asset->id,
                'asset_tag' => (string) $asset->asset_tag,
                'user_id' => $userId,
                'user_name' => $users[$userId]->name,
                'accountability_type' => $rowType,
                'is_team_leader' => $isLeader,
                'assigned_at' => now(),
                'assigned_by' => $ctx->actor?->id,
                'requested_by' => $ctx->requestedBy?->id,
                'change_request_id' => $ctx->changeRequestId,
                'source' => $ctx->source,
                'remarks' => $ctx->remarks,
            ]);
            if ($row) {
                // The same person under another type: what they asked for goes on.
                AssetStaffRequest::where('assignment_id', $row->id)->whereIn('status', ['open', 'in_progress'])->update(['assignment_id' => $created->id]);
            }
            $added[] = $created;
        }
        // After every row is saved, because who has to accept a shared asset depends on whether it has a leader.
        foreach ($added as $row) {
            $this->notifyHolder($row, $users[$row->user_id], $ctx);
        }
    }

    private function notifyHolder(AssetAssignment $row, User $user, AccountabilityContext $ctx): void
    {
        if ($ctx->actor && $ctx->actor->id === $user->id) {
            return; // Assigned it to themselves.
        }
        $states = AccountabilityForms::states($user->id);
        if ($states->get($row->id) === AccountabilityForms::TO_ACCEPT) {
            try {
                // One request for everything that waits, so many assets at once do not fill the list.
                AssetAssignedNotification::unanswered($user)->delete();
                $user->notify(new AssetAssignedNotification($row, $states->filter(fn ($state) => $state === AccountabilityForms::TO_ACCEPT)->count()));
            } catch (\Throwable $e) {
                Log::warning('The request to accept an asset could not be sent.', ['assignment_id' => $row->id, 'exception' => $e->getMessage()]);
            }

            return;
        }
        if ($this->following || !$row->wasRecentlyCreated) {
            return; // One notification for the main item is enough.
        }
        if (in_array($ctx->source, ['staff_change', self::SHARED_IN_BULK], true)) {
            return; // Can add many shared assets at once; My Assets lists them.
        }

        try {
            $user->notify(new AssetAssignedNotification($row));
        } catch (\Throwable $e) {
            Log::warning('Asset assignment notification could not be sent.', ['assignment_id' => $row->id, 'exception' => $e->getMessage()]);
        }
    }

    private function closeRows(Collection $rows, string $reason, AccountabilityContext $ctx, ?string $conditionOnReturn = null): void
    {
        foreach ($rows as $row) {
            $row->update([
                'released_at' => now(),
                'released_by' => $ctx->actor?->id,
                'release_reason' => $reason,
                'condition_on_return' => $conditionOnReturn,
            ]);
        }
        // A confirmed return closes its own request; with another accountability type the person still holds the asset.
        if (!in_array($reason, ['returned', 'type_changed'], true)) {
            $this->closeReturnRequests($rows, $reason, $ctx);
        }
    }

    /** Starts the note of the return requests closed below. Restoring an archived asset opens those again. */
    public const CLOSED_BY_ITSELF = 'Closed by itself: ';
    public const LEFT_WHILE_ARCHIVED = self::CLOSED_BY_ITSELF.'the asset was archived.';

    /** Someone who asked to return an asset and no longer has it does not need the request any more. */
    private function closeReturnRequests(Collection $rows, string $reason, AccountabilityContext $ctx): void
    {
        $requests = AssetStaffRequest::where('kind', 'return')->whereIn('assignment_id', $rows->pluck('id'))->whereIn('status', ['open', 'in_progress'])->lockForUpdate()->get();
        foreach ($requests as $request) {
            $note = match ($reason) {
                'archived', 'import_reversed' => self::LEFT_WHILE_ARCHIVED,
                'transferred', 'removed_from_group' => self::CLOSED_BY_ITSELF.'someone else is accountable for the asset now.',
                default => self::CLOSED_BY_ITSELF.'the asset is no longer assigned to the employee.',
            };
            $request->update(['status' => 'resolved', 'handled_by' => $ctx->actor?->id, 'resolution_note' => $note, 'resolved_at' => now()]);
            AssetApprovalHandoff::where('asset_staff_request_id', $request->id)->where('status', AssetApprovalHandoff::ACTIVE)->update(['status' => AssetApprovalHandoff::COMPLETED]);
            app(AssetTickets::class)->record($request, 'asset_return_closed', 'Return request closed: '.lcfirst(substr($note, strlen(self::CLOSED_BY_ITSELF))));
        }
    }

    /** @return array{0: string, 1: list<int>, 2: ?int} */
    private function normalise(string $type, array $userIds, ?int $leaderId): array
    {
        if (!in_array($type, ['individual', 'shared'], true)) {
            throw ValidationException::withMessages(['type' => 'Accountability must be individual or shared.']);
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn ($id) => $id > 0)));
        $leaderId = $leaderId ?: null;

        if ($type === 'individual') {
            if ($ids === [] && $leaderId) {
                $ids = [$leaderId];
            }
            if (count($ids) > 1) {
                throw ValidationException::withMessages(['user_ids' => 'Individual accountability can have only one employee.']);
            }

            return ['individual', $ids, $ids[0] ?? null];
        }

        if ($ids === [] && !$leaderId) {
            throw ValidationException::withMessages(['user_ids' => 'Select at least one employee for shared accountability.']);
        }
        if (!$leaderId) {
            throw ValidationException::withMessages(['team_leader_id' => 'Select the team leader for shared accountability.']);
        }
        if (!in_array($leaderId, $ids, true)) {
            $ids[] = $leaderId;
        }

        return ['shared', $ids, $leaderId];
    }

    /** @return array<int, array{0: bool, 1: string}> user id => [is_team_leader, accountability_type] */
    private function currentHolders(Asset $asset, bool $lock = false): array
    {
        if (!$asset->exists) {
            return [];
        }

        return self::holderMap(DB::table('asset_user')
            ->where('asset_id', $asset->id)
            ->when($lock, fn ($query) => $query->lockForUpdate()) // a plain read can still show the holders from before the wait
            ->get(['user_id', 'is_team_leader', 'accountability_type']));
    }

    /** @return array<int, array{0: bool, 1: string}> user id => [is_team_leader, accountability_type] */
    private static function holderMap(Collection $rows): array
    {
        return $rows
            ->mapWithKeys(fn ($row) => [(int) $row->user_id => [(bool) $row->is_team_leader, (string) ($row->accountability_type ?: 'individual')]])
            ->all();
    }

    private function sameHolders(array $before, array $after): bool
    {
        ksort($before);
        ksort($after);

        return $before === $after;
    }

    private function describeHolders(array $holders, string $type, Asset $asset): string
    {
        if ($holders === []) {
            // Legacy rows: a linked user without a pivot row, or free text from an import.
            return $asset->user_id
                ? (User::find($asset->user_id)?->name ?? $asset->assigned_personnel ?? 'none')
                : ($asset->assigned_personnel ? $asset->assigned_personnel.' (not linked)' : 'none');
        }

        $names = User::whereIn('id', array_keys($holders))->pluck('name', 'id');

        return collect($holders)
            ->map(fn ($row, $id) => ($names[$id] ?? "User #{$id}").($type === 'shared' && $row[0] ? ' (leader)' : ''))
            ->implode(', ');
    }

    private function log(string $action, string $description, AccountabilityContext $ctx): void
    {
        if ($ctx->requestedBy && $ctx->requestedBy->id !== $ctx->actor?->id) {
            $description .= " Requested by {$ctx->requestedBy->name}";
            $description .= $ctx->actor ? ", approved by {$ctx->actor->name}." : '.';
        }
        if ($ctx->remarks) {
            $description .= " Remarks: {$ctx->remarks}";
        }
        $description .= " [source: {$ctx->source}".($ctx->changeRequestId ? ", request #{$ctx->changeRequestId}" : '').']';

        try {
            SystemLog::create([
                'user_id' => $ctx->actor?->id,
                'action' => $action,
                'module' => self::LOG_MODULE,
                'description' => $description,
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        } catch (\Throwable $e) {
            Log::info('Accountability change could not be written to system logs: '.$description, ['exception' => $e->getMessage()]);
        }
    }
}
