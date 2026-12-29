<?php

namespace App\Support;

use App\Http\Controllers\Admin\AssetMissingDetailsController;
use App\Models\Asset;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The asset pages search, filter and total every asset in the browser. Sent all at once, 12,000 assets nearly used up
 * PHP's default memory and the page stayed blank until the last one arrived. So a page opens with its first assets and
 * the order of all of them, then asks for the rest in parts (useAssetRows.jsx, Utils/assetRows.mjs).
 */
final class AssetPageRows
{
    public const PAGES = ['list', 'entry', 'missing-details', 'stickers'];

    /** A part holds the assets with these ids: part 0 is 0 to 1999, part 1 is 2000 to 3999. */
    public const PART = 2000;

    private const ALL_AT_ONCE = 1000;

    private const FIRST = 100;

    public static function allows(string $page, User $user): bool
    {
        return match ($page) {
            'list' => AssetAccess::allows($user, AssetAccess::VIEW_LIST),
            'entry' => AssetAccess::canOpenEntry($user),
            'missing-details' => AssetAccess::allows($user, AssetAccess::EDIT),
            'stickers' => AssetAccess::canPrintAssetStickers($user),
        };
    }

    /** @return array{assets: \Closure, assetIds: \Closure} */
    public static function props(string $page, User $user): array
    {
        $all = null;
        $ids = function () use (&$all, $page, $user) {
            return $all ??= self::query($page, $user)->toBase()->pluck('assets.id');
        };

        return [
            'assetIds' => fn () => self::steps($ids()->all()),
            'assets' => function () use ($ids, $page, $user) {
                $all = $ids();

                return self::rows($page, $user, ($all->count() <= self::ALL_AT_ONCE ? $all : $all->take(self::FIRST)
                    // What was just saved shows its new values at once, wherever it is in the list.
                    ->merge(self::query($page, $user)->where('assets.updated_at', '>=', now()->subMinutes(5))->limit(500)->toBase()->pluck('assets.id'))
                    ->unique())->all());
            },
        ];
    }

    /**
     * One part, a list per field instead of the field names with every asset, which makes the download less than half as big.
     * A field that is the same for the whole part is sent once.
     *
     * @return array{ids: list<int>, same: object, fields: object}
     */
    public static function part(string $page, User $user, int $part): array
    {
        $ids = self::query($page, $user)->whereBetween('assets.id', [$part * self::PART, ($part + 1) * self::PART - 1])->toBase()->pluck('assets.id')->all();
        $rows = array_map(fn ($row) => $row instanceof \JsonSerializable ? $row->jsonSerialize() : (array) $row, self::rows($page, $user, $ids));
        $same = $fields = [];
        foreach (array_diff(array_keys($rows[0] ?? []), ['id']) as $field) {
            $values = array_column($rows, $field);
            $first = $values[0];
            is_array($first) || array_filter($values, fn ($value) => $value !== $first) ? $fields[$field] = $values : $same[$field] = $first;
        }

        return ['ids' => self::steps(array_column($rows, 'id')), 'same' => (object) $same, 'fields' => (object) $fields];
    }

    /** The first id, then the difference to the one before: mostly small repeating numbers, which compress to almost nothing. */
    private static function steps(array $ids): array
    {
        $before = 0;

        return array_map(function ($id) use (&$before) {
            [$step, $before] = [$id - $before, $id];

            return $step;
        }, $ids);
    }

    /** The given assets, in the page's order, without any the user may not see. */
    public static function rows(string $page, User $user, array $ids): array
    {
        $query = self::query($page, $user)->whereIn('assets.id', $ids);

        return match ($page) {
            'list' => AssetListRows::for($query),
            'missing-details' => AssetMissingDetailsController::rows($query),
            'stickers' => $query->toBase()->get(['id', 'name', 'asset_tag', 'branch', 'department'])->all(),
            'entry' => self::entryRows($query),
        };
    }

    private static function entryRows(Builder $query): array
    {
        $rows = $query->select(['id', 'name', 'asset_tag', 'image_path', 'branch', 'area', 'user_id', 'assigned_personnel'])
            ->addSelect(['set_main_id' => DB::table('asset_set_items')->select('main_asset_id')->whereColumn('asset_id', 'assets.id')])
            ->withExists([
                'photoSubmissions as has_pending_photo' => fn ($photos) => $photos->where('status', 'pending'),
                'photoSubmissions as has_approved_photo' => fn ($photos) => $photos->current(),
            ])
            ->toBase()->get();
        $names = User::query()->toBase()->pluck('name', 'id');
        $holders = DB::table('asset_user')->whereIn('asset_id', $rows->pluck('id'))
            ->orderByDesc('is_team_leader')->orderBy('id')->get(['asset_id', 'user_id'])->groupBy('asset_id');

        return $rows->each(function (object $row) use ($names, $holders) {
            $row->has_pending_photo = (bool) $row->has_pending_photo;
            $row->has_approved_photo = (bool) $row->has_approved_photo;
            // Everyone on a shared asset; imported assets may only have a typed name.
            $people = collect([$row->user_id])->merge(($holders->get($row->id) ?? collect())->pluck('user_id'))
                ->map(fn ($id) => $names->get($id))->filter()->unique()->values();
            $row->assigned_to = $people->isEmpty() ? array_values(array_filter([$row->assigned_personnel])) : $people->all();
            unset($row->user_id, $row->assigned_personnel);
        })->all();
    }

    public static function count(string $page, User $user): int
    {
        return self::query($page, $user)->toBase()->count();
    }

    private static function query(string $page, User $user): Builder
    {
        $query = Asset::query()->visibleTo($user);

        return match ($page) {
            'list' => $query->active()->latest()->latest('id'),
            'missing-details' => $query->active()->orderBy('asset_tag'),
            default => $query->orderBy('asset_tag'),
        };
    }
}
