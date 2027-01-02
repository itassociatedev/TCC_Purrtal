<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The Asset List: searched, filtered, sorted and totalled here, and sent one page at a time (useAssetSearch.jsx), so the
 * page is as light with 100,000 assets as with 1,000. Every answer is limited to what the user may see.
 */
final class AssetSearch
{
    public const MOST_ROWS = 200;

    /** Rows that come with the page itself: the first page and the one after it. */
    private const FIRST = 20;

    private const USEFUL_LIFE_MONTHS = 60;

    /** What the Asset List opens with. */
    public static function first(User $user): array
    {
        return self::answer($user, ['offset' => 0, 'limit' => self::FIRST, 'totals' => true, 'choices' => true]);
    }

    /**
     * @param  array  $asked  filters, sort {col, direction}, only (ids), offset, limit, and true for each extra wanted: ids, totals, choices
     */
    public static function answer(User $user, array $asked): array
    {
        $query = self::matching($user, $asked['filters'] ?? [], $asked['only'] ?? null);
        $limit = min(self::MOST_ROWS, (int) ($asked['limit'] ?? 0));
        $answer = [];
        if ($limit || ! empty($asked['ids'])) {
            $ids = self::sorted($query, $asked['sort'] ?? null);
            $answer['total'] = count($ids);
            if ($limit) $answer['rows'] = self::rows($user, array_slice($ids, (int) ($asked['offset'] ?? 0), $limit));
            if (! empty($asked['ids'])) $answer['ids'] = AssetPageRows::steps($ids);
        }
        if (! empty($asked['totals'])) $answer['totals'] = self::totals($query);
        if (! empty($asked['choices'])) $answer['choices'] = self::choices($user);

        return $answer;
    }

    /** The given assets in the given order, each with the size of its set. Ones the user may not see are left out. */
    public static function rows(User $user, array $ids): array
    {
        $rows = collect(AssetListRows::for(self::visible($user)->whereIn('assets.id', $ids)))->map->jsonSerialize()->keyBy('id');
        $mains = $rows->map(fn ($row) => $row['set_main_id'] ?? $row['id'])->unique()->values();
        $parts = self::visible($user)->join('asset_set_items', 'asset_set_items.asset_id', '=', 'assets.id')
            ->whereIn('asset_set_items.main_asset_id', $mains)->groupBy('asset_set_items.main_asset_id')
            ->toBase()->selectRaw('asset_set_items.main_asset_id as main, count(*) as parts')->pluck('parts', 'main');
        $seen = self::visible($user)->whereIn('assets.id', $parts->keys())->toBase()->pluck('assets.id')->flip();

        return collect($ids)->map(fn ($id) => $rows->get($id))->filter()->map(function (array $row) use ($parts, $seen) {
            $main = $row['set_main_id'] ?? $row['id'];

            return $row + ['set_size' => $parts->has($main) ? (int) $parts[$main] + ($seen->has($main) ? 1 : 0) : 0];
        })->values()->all();
    }

    /**
     * Assets that can go into a set, by words in the name and tag. as: 'main' for one that can have others under it, 'part'
     * for one that can go under another.
     *
     * @return array{rows: array, total: int}
     */
    public static function pick(User $user, string $search, string $as, ?string $branch, int $except): array
    {
        $query = self::visible($user)->whereKeyNot($except)
            ->whereNotExists(fn ($set) => $set->from('asset_set_items')->whereColumn('asset_set_items.asset_id', 'assets.id'));
        foreach (preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $query->where(fn ($match) => self::contains($match, ['assets.name', 'assets.asset_tag'], $word));
        }
        if ($as === 'part') {
            $query->whereNotExists(fn ($set) => $set->from('asset_set_items')->whereColumn('asset_set_items.main_asset_id', 'assets.id'));
        }
        if ($branch !== null) self::same($query, 'assets.branch', $branch);

        return [
            'total' => $query->count(),
            'rows' => $query->latest('assets.created_at')->latest('assets.id')->limit(20)->toBase()
                ->get(['assets.id', 'name', 'asset_tag', 'branch', 'assigned_personnel', 'accountability_type'])->all(),
        ];
    }

    private static function visible(User $user): Builder
    {
        return Asset::query()->visibleTo($user)->active();
    }

    private static function matching(User $user, array $filters, ?array $only): Builder
    {
        $query = self::visible($user);
        $wanted = fn (string $name) => mb_strtolower(trim((string) ($filters[$name] ?? '')));
        if ($only !== null) $query->whereIntegerInRaw('assets.id', $only);

        if (($search = $wanted('search')) !== '') {
            $columns = ['assets.name', 'assets.asset_tag', 'assets.serial_no', 'assets.sticker_code', 'assets.t_number', 'assets.model_no'];
            if (! empty($filters['everywhere'])) array_push($columns, 'assets.branch', 'assets.condition', 'assets.category');
            $query->where(function ($match) use ($columns, $search) {
                self::contains($match, $columns, $search);
                self::orHeldBy($match, fn ($name, $column) => self::contains($name, [$column], $search));
            });
        }
        foreach (['filterCategory' => 'category', 'filterDept' => 'department', 'filterCondition' => 'condition', 'filterStatus' => 'asset_status'] as $filter => $column) {
            if ($wanted($filter) !== '') self::same($query, "assets.{$column}", $wanted($filter));
        }
        if ($wanted('filterBranch') !== '') self::same($query, 'assets.branch', $wanted('filterBranch') === 'unassigned' ? '' : $wanted('filterBranch'));
        if ($wanted('filterPersonnel') === '__unassigned__') {
            $query->whereNot(fn ($held) => self::orHeldBy($held, fn ($name, $column) => $name->whereNotNull($column)->where($column, '<>', '')));
        } elseif ($wanted('filterPersonnel') !== '') {
            $query->where(fn ($held) => self::orHeldBy($held, fn ($name, $column) => self::same($name, $column, $wanted('filterPersonnel'))));
        }
        self::inDates($query, (string) ($filters['dateRangeType'] ?? ''), $filters['customStartDate'] ?? null, $filters['customEndDate'] ?? null);

        // A warranty that ends today already shows as expired, as in the list.
        match ($wanted('filterWarranty')) {
            'valid' => $query->whereDate('assets.warranty_expiration', '>', today()),
            'expired' => $query->whereDate('assets.warranty_expiration', '<=', today()),
            default => null,
        };

        $open = fn ($holders) => $holders->from('asset_assignments')->whereColumn('asset_assignments.asset_id', 'assets.id')->whereNull('asset_assignments.released_at');
        $pending = fn ($holders) => self::pending($open($holders));
        // "Pending" includes shared assets where only some have acknowledged.
        match ($wanted('filterAcknowledgment')) {
            'pending' => $query->whereExists($pending),
            'acknowledged' => $query->whereExists($open)->whereNotExists($pending),
            default => null,
        };
        $withAccount = fn ($holders) => $open($holders)->leftJoin('users', 'users.id', '=', 'asset_assignments.user_id');
        match ($wanted('filterClearance')) {
            'disabled' => $query->whereExists(fn ($holders) => $withAccount($holders)->where('users.status', 'Disabled')),
            'leader' => $query->where('assets.accountability_type', 'shared')->whereExists($open)
                ->whereNotExists(fn ($holders) => $withAccount($holders)->where('asset_assignments.is_team_leader', true)
                    ->where(fn ($active) => $active->whereNull('users.status')->orWhere('users.status', '<>', 'Disabled'))),
            default => null,
        };

        $photo = fn ($asset) => $asset->whereNotNull('assets.image_path')->whereRaw("trim(assets.image_path) <> ''");
        match ($wanted('filterPhoto')) {
            'with' => $query->where($photo),
            'without' => $query->whereNot($photo),
            default => null,
        };
        $inSet = fn ($asset) => $asset->whereIn('assets.id', DB::table('asset_set_items')->select('asset_id'))
            ->orWhereIn('assets.id', self::visible($user)->join('asset_set_items', 'asset_set_items.asset_id', '=', 'assets.id')->select('asset_set_items.main_asset_id')->toBase());
        match ($wanted('filterSet')) {
            'in' => $query->where($inSet),
            'out' => $query->whereNot($inSet),
            default => null,
        };

        return $query;
    }

    /** Everyone accountable: the team, else the holder, else a name an import brought in. */
    private static function orHeldBy($query, \Closure $name): void
    {
        $team = fn ($people) => $people->from('asset_user')->join('users', 'users.id', '=', 'asset_user.user_id')->whereColumn('asset_user.asset_id', 'assets.id');
        $holder = fn ($people) => $people->from('users')->whereColumn('users.id', 'assets.user_id');

        $query->orWhereExists(fn ($people) => $team($people)->where(fn ($person) => $name($person, 'users.name')))
            ->orWhere(fn ($alone) => $alone->whereNotExists($team)->where(fn ($either) => $either
                ->whereExists(fn ($people) => $holder($people)->where(fn ($person) => $name($person, 'users.name')))
                ->orWhere(fn ($typed) => $typed->whereNotExists($holder)->where(fn ($person) => $name($person, 'assets.assigned_personnel')))));
    }

    private static function contains($query, array $columns, string $text): void
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($text)).'%';
        foreach ($columns as $column) {
            $query->orWhereRaw("lower({$query->getGrammar()->wrap($column)}) like ? escape '!'", [$pattern]);
        }
    }

    /** Equal without minding capitals or spaces around it. An empty text also finds the assets with nothing there. */
    private static function same($query, string $column, string $text): void
    {
        $query->whereRaw("lower(trim(coalesce({$query->getGrammar()->wrap($column)}, ''))) = ?", [mb_strtolower(trim($text))]);
    }

    private static function pending($holders)
    {
        if (! config('asset-accountability.acknowledgment_enabled', false)) return $holders->whereRaw('1 = 0');
        $holders->whereNull('asset_assignments.acknowledged_at');

        return config('asset-accountability.backfill_requires_acknowledgment', true) ? $holders : $holders->where('asset_assignments.source', '<>', 'backfill');
    }

    /** By purchase date, or the day it was added when there is none. */
    private static function inDates(Builder $query, string $type, ?string $from, ?string $to): void
    {
        $today = today();
        [$from, $to] = match ($type) {
            'Today' => [$today, $today],
            'This Week' => [$today->copy()->startOfWeek(\Carbon\CarbonInterface::SUNDAY), $today->copy()->endOfWeek(\Carbon\CarbonInterface::SATURDAY)],
            'This Month' => [$today->copy()->startOfMonth(), $today->copy()->endOfMonth()],
            'This Year' => [$today->copy()->startOfYear(), $today->copy()->endOfYear()],
            'Custom Range' => [$from ? \Carbon\Carbon::parse($from) : null, $to ? \Carbon\Carbon::parse($to) : null],
            default => [null, null],
        };
        foreach (['>=' => $from, '<=' => $to] as $compare => $date) {
            if ($date) $query->whereRaw("date(coalesce(assets.purchase_date, assets.created_at)) {$compare} ?", [$date->toDateString()]);
        }
    }

    /**
     * The ids of every match in the order of the list: newest first, or by a column with its blanks last. Sorted here and not
     * by the database, so "Item 2" comes before "Item 10" and the calculated columns can be sorted too.
     *
     * @return list<int>
     */
    private static function sorted(Builder $matching, ?array $sort): array
    {
        $query = (clone $matching)->latest('assets.created_at')->latest('assets.id')->toBase();
        $value = self::sortValues($matching, $sort['col'] ?? '');
        if (! $value) return $query->pluck('assets.id')->all();

        [$columns, $read, $flags] = $value;
        $values = $blank = [];
        foreach ($query->get(['assets.id', ...$columns]) as $row) {
            $found = $read($row);
            $found === null || $found === '' ? $blank[] = $row->id : $values[$row->id] = $found;
        }
        ($sort['direction'] ?? 'asc') === 'desc' ? arsort($values, $flags) : asort($values, $flags); // both keep equal ones in order

        return [...array_keys($values), ...$blank];
    }

    /** @return array{0: list<string>, 1: \Closure, 2: int}|null columns to read, the value to sort by, and how to compare */
    private static function sortValues(Builder $matching, string $column): ?array
    {
        $text = SORT_NATURAL | SORT_FLAG_CASE;
        $value = fn ($row) => (float) ($row->total_value ?? $row->unit_value * $row->qty);
        $money = ['assets.total_value', 'assets.unit_value', 'assets.qty', 'assets.purchase_date'];

        return match ($column) {
            'name', 'asset_tag', 'serial_no', 'model_no', 'color', 'category', 'condition', 'department', 'branch', 'area', 'supplier_name',
            'purchase_date', 'warranty_expiration' => [["assets.{$column}"], fn ($row) => $row->{$column}, $text],
            'status' => [['assets.asset_status'], fn ($row) => $row->asset_status ?: 'New', $text],
            'photo' => [['assets.image_path'], fn ($row) => trim((string) $row->image_path) === '' ? null : 'With photo', $text],
            'months' => [['assets.purchase_date'], fn ($row) => $row->purchase_date ? -strtotime($row->purchase_date) : null, SORT_NUMERIC],
            'qty' => [['assets.qty'], fn ($row) => $row->qty ?: 1, SORT_NUMERIC],
            'unit_value' => [['assets.unit_value'], fn ($row) => (float) $row->unit_value, SORT_NUMERIC],
            'total_value' => [$money, $value, SORT_NUMERIC],
            'accumulated' => [$money, fn ($row) => $value($row) * self::usedUp($row->purchase_date), SORT_NUMERIC],
            'current' => [$money, fn ($row) => $value($row) * (1 - self::usedUp($row->purchase_date)), SORT_NUMERIC],
            'personnel' => [['assets.user_id', 'assets.assigned_personnel'], self::firstHolder($matching), $text],
            'acknowledgment_status' => [[], self::acknowledgment($matching), $text],
            default => null,
        };
    }

    /** The name the list shows first: the team leader, else the first of the team, else the holder. */
    private static function firstHolder(Builder $matching): \Closure
    {
        $names = User::query()->toBase()->pluck('name', 'id');
        $first = DB::table('asset_user')->whereIn('asset_id', (clone $matching)->select('assets.id'))
            ->orderBy('is_team_leader')->orderByDesc('id')->pluck('user_id', 'asset_id'); // the last one read stays

        return fn ($row) => $names[$first[$row->id] ?? $row->user_id] ?? $row->assigned_personnel;
    }

    private static function acknowledgment(Builder $matching): \Closure
    {
        $open = DB::table('asset_assignments')->whereNull('released_at')->whereIn('asset_id', (clone $matching)->select('assets.id'));
        $pending = self::pending(clone $open)->groupBy('asset_id')->selectRaw('asset_id, count(*) as people')->pluck('people', 'asset_id');
        $all = $open->groupBy('asset_id')->selectRaw('asset_id, count(*) as people')->pluck('people', 'asset_id');

        return fn ($row) => match (true) {
            ! isset($all[$row->id]) => null,
            ! isset($pending[$row->id]) => 'acknowledged',
            default => $pending[$row->id] == $all[$row->id] ? 'pending' : 'mixed',
        };
    }

    /** How much of its value an asset has lost, 0 to 1. The same rule as getDepreciationData() in assetValues.js. */
    private static function usedUp(?string $purchased): float
    {
        if (! $purchased) return 0;
        $days = intdiv(time() - strtotime(substr($purchased, 0, 10).' UTC'), 86400);

        return min(1, max(0, intdiv($days, 30)) / self::USEFUL_LIFE_MONTHS);
    }

    /** The numbers of the overview and of the Excel window. The matches are read once and added up here. */
    private static function totals(Builder $matching): array
    {
        $none = ['records' => 0, 'units' => 0, 'value' => 0.0, 'current' => 0.0];
        $totals = $none + ['list_value' => 0.0, 'needs_action' => 0, 'assigned' => 0];
        $branches = $conditions = $holders = $typed = $usedUp = [];
        $rows = (clone $matching)->toBase()->select(['assets.id', 'branch', 'condition', 'purchase_date', 'qty', 'unit_value', 'total_value', 'user_id', 'assigned_personnel'])->cursor();
        foreach ($rows as $row) {
            $units = (int) $row->qty ?: 1;
            $value = (float) ($row->total_value ?? $row->unit_value * $row->qty);
            $current = $value * (1 - $usedUp[$row->purchase_date ?? ''] ??= self::usedUp($row->purchase_date));
            $branches[$row->branch ?: 'Unassigned'] ??= $none;
            $branch = &$branches[$row->branch ?: 'Unassigned'];
            foreach (['records' => 1, 'units' => $units, 'value' => $value, 'current' => $current] as $name => $number) {
                $totals[$name] += $number;
                $branch[$name] += $number;
            }
            unset($branch);
            $condition = (string) $row->condition;
            $conditions[$condition] ??= ['records' => 0, 'units' => 0];
            $conditions[$condition]['records']++;
            $conditions[$condition]['units'] += $units;
            $totals['list_value'] += (float) $row->unit_value * max(1, $units);
            if (! in_array(strtolower(trim((string) $row->condition)), ['', 'good', 'excellent', 'fair'], true)) $totals['needs_action']++;
            if ($row->user_id || $row->assigned_personnel) $totals['assigned']++;
            $holders[$row->id] = $row->user_id;
            if (! $row->user_id && $row->assigned_personnel) $typed[$row->id] = mb_strtolower(trim($row->assigned_personnel));
        }

        // Different people: the team of an asset, else its holder, else the name an import brought in.
        $people = [];
        foreach ($holders ? DB::table('asset_user')->get(['asset_id', 'user_id']) : [] as $member) {
            if (! array_key_exists($member->asset_id, $holders)) continue;
            $people[$member->user_id] = true;
            $teams[$member->asset_id] = true;
        }
        $people += array_flip(array_filter(array_diff_key($holders, $teams ?? [])));

        return [
            ...$totals,
            'branches' => (object) $branches,
            'conditions' => (object) $conditions,
            'people' => count($people) + count(array_unique(array_diff_key($typed, $teams ?? []))),
        ];
    }

    /** What the filters can offer besides Asset Settings: every value the user's assets have. */
    private static function choices(User $user): array
    {
        $used = fn (string $column) => self::visible($user)->toBase()->whereNotNull("assets.{$column}")->where("assets.{$column}", '<>', '')->distinct()->pluck("assets.{$column}");
        $ids = self::visible($user)->select('assets.id');
        $alone = self::visible($user)->toBase()->whereNotExists(fn ($team) => $team->from('asset_user')->whereColumn('asset_user.asset_id', 'assets.id'));
        $people = User::query()->toBase()->whereIn('id', DB::table('asset_user')->whereIn('asset_id', $ids)->select('user_id'))
            ->orWhereIn('id', (clone $alone)->select('assets.user_id'))->pluck('name');

        return [
            'departments' => $used('department'),
            'categories' => $used('category'),
            'conditions' => $used('condition'),
            'statuses' => $used('asset_status'),
            'people' => $people->merge($alone->whereNull('assets.user_id')->distinct()->pluck('assets.assigned_personnel'))->filter()->unique()->values(),
        ];
    }
}
