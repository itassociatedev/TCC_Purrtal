<?php

namespace App\Services;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Support\AccountabilityContext;
use Illuminate\Validation\ValidationException;

/**
 * Keeps which set an archived asset was in, and puts it back when it is restored. The snapshot names the main item, or
 * the parts of a main item, by number and tag: a restored asset has a new number but keeps its tag.
 */
class ArchivedAssetSets
{
    /** Call before the asset is removed from the active list. */
    public static function snapshot(Asset $asset): ?array
    {
        $name = fn (Asset $item) => ['id' => $item->id, 'tag' => $item->asset_tag];
        if ($main = $asset->setMain()->first()) {
            return ['main' => $name($main)];
        }
        $parts = $asset->setParts()->orderBy('assets.id')->get()->map($name)->all();

        return $parts ? ['parts' => $parts] : null;
    }

    /** Call inside the restore's transaction, after the holder is back. Returns what the person restoring must know. */
    public function restore(ArchivedAsset $archived, Asset $asset, AccountabilityContext $ctx): string
    {
        $set = $archived->set_snapshot ?? [];
        if (isset($set['main'])) {
            return $this->rejoinMain($set['main'], $asset, $ctx);
        }

        return isset($set['parts']) ? $this->bringPartsBack($set['parts'], $archived, $asset, $ctx) : '';
    }

    private function rejoinMain(array $named, Asset $part, AccountabilityContext $ctx): string
    {
        if ($main = Asset::active()->where(fn ($query) => $this->named($query, [$named], 'id'))->first()) {
            return $this->join($main, $part, $ctx)
                ? " It is back in the set of {$main->name} ({$main->asset_tag})."
                : " It is not back in the set of {$main->name} ({$main->asset_tag}), because that changed meanwhile.";
        }
        // The main item is archived too: it collects this part when it is restored.
        if ($main = $this->archived([$named])->first()) {
            $parts = collect($main->set_snapshot['parts'] ?? [])->reject(fn ($item) => $item['tag'] === $part->asset_tag)->push(['id' => $part->id, 'tag' => $part->asset_tag]);
            $main->update(['set_snapshot' => ['parts' => $parts->values()->all()]]);

            return " Its main item {$main->asset_tag} is still archived. Restore that too, and the set is back.";
        }

        return '';
    }

    private function bringPartsBack(array $named, ArchivedAsset $archived, Asset $main, AccountabilityContext $ctx): string
    {
        $back = $changed = [];
        foreach (Asset::active()->where(fn ($query) => $this->named($query, $named, 'id'))->whereKeyNot($main->id)->orderBy('id')->get() as $part) {
            // Someone else got it while the main item was away: they keep it.
            $free = ! $part->user_id && blank($part->assigned_personnel);
            $same = (int) $part->user_id === (int) $main->user_id && $part->accountability_type === $main->accountability_type;
            ($free || $same) && $this->join($main, $part, $ctx) ? $back[] = $part->asset_tag : $changed[] = $part->asset_tag;
        }
        // Parts that are archived themselves come back to this main item, which has a new number now.
        $waiting = $this->archived($named);
        $waiting->each(fn (ArchivedAsset $part) => $part->update(['set_snapshot' => ['main' => ['id' => $main->id, 'tag' => $main->asset_tag]]]));

        return ($back ? ' Its set is back with '.implode(', ', $back).'.' : '')
            .($changed ? ' Not in the set anymore, because they were given to someone else or changed: '.implode(', ', $changed).'.' : '')
            .($waiting->isNotEmpty() ? ' Still archived from its set: '.$waiting->pluck('asset_tag')->implode(', ').'.' : '');
    }

    private function join(Asset $main, Asset $part, AccountabilityContext $ctx): bool
    {
        try {
            app(AssetAccountabilityService::class)->addToSet($main, [$part->id], $ctx);

            return true;
        } catch (ValidationException) {
            return false; // In another set or another branch by now.
        }
    }

    private function named($query, array $named, string $id)
    {
        return $query->whereIn($id, array_column($named, 'id'))->orWhereIn('asset_tag', array_column($named, 'tag'));
    }

    private function archived(array $named)
    {
        return ArchivedAsset::where(fn ($query) => $this->named($query, $named, 'source_asset_id'))->orderBy('id')->lockForUpdate()->get();
    }
}
