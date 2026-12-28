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
 * the order of all of them, then asks for the rest in parts (useAssetRows.jsx).
 */
final class AssetPageRows
{
    public const PAGES = ['list', 'entry', 'missing-details', 'stickers'];

    /** Assets per request. */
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
            'assetIds' => $ids,
            'assets' => function () use ($ids, $page, $user) {
                $all = $ids();

                return self::rows($page, $user, ($all->count() <= self::ALL_AT_ONCE ? $all : $all->take(self::FIRST)
                    // What was just saved shows its new values at once, wherever it is in the list.
                    ->merge(self::query($page, $user)->where('assets.updated_at', '>=', now()->subMinutes(5))->limit(500)->toBase()->pluck('assets.id'))
                    ->unique())->all());
            },
        ];
    }

    /** The given assets, in the page's order, without any the user may not see. */
    public static function rows(string $page, User $user, array $ids): array
    {
        $query = self::query($page, $user)->whereIn('assets.id', $ids);

        return match ($page) {
            'list' => AssetListRows::for($query),
            'missing-details' => AssetMissingDetailsController::rows($query),
            'stickers' => $query->toBase()->get(['id', 'name', 'asset_tag', 'branch', 'department'])->all(),
            'entry' => $query->select(['id', 'name', 'asset_tag', 'image_path', 'branch', 'area'])
                ->addSelect(['set_main_id' => DB::table('asset_set_items')->select('main_asset_id')->whereColumn('asset_id', 'assets.id')])
                ->withExists([
                    'photoSubmissions as has_pending_photo' => fn ($photos) => $photos->where('status', 'pending'),
                    'photoSubmissions as has_approved_photo' => fn ($photos) => $photos->current(),
                ])
                ->toBase()->get()
                ->each(function (object $row) {
                    $row->has_pending_photo = (bool) $row->has_pending_photo;
                    $row->has_approved_photo = (bool) $row->has_approved_photo;
                })->all(),
        };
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
