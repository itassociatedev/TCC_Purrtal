<?php

namespace App\Support;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Services\AssetDropdownOptionService;
use App\Services\AssetTagGenerator;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** The rules for the details of one asset, the same on the Add and Edit forms and when a request for them is approved. */
final class AssetRules
{
    private const DISPOSED_WHILE_HELD = 'Someone is still accountable for this asset. Return or unassign it first, then mark it Disposed.';

    /** What the Add and Edit forms may send, in the shapes the database can hold. */
    public static function fields(): array
    {
        return [
            'name' => 'required|string|max:255',
            'category' => 'nullable|string|max:255',
            'classification' => 'nullable|string|max:255',
            'department' => 'nullable|string|max:255',
            'branch' => 'nullable|string|max:255',
            'assigned_personnel' => 'nullable|string|max:255',
            'area' => 'nullable|string|max:255',
            'purchase_date' => 'nullable|date',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'supplier_name' => 'nullable|string|max:255',
            'warranty_expiration' => 'nullable|date',
            'deviation' => 'nullable|string|max:255',
            'condition' => 'required|string|max:255',
            'unit_value' => 'nullable|numeric|min:0|max:'.ImportRowCheck::MOST_VALUE,
            'asset_status' => 'required|string|max:255',
            'model_no' => 'nullable|string|max:255',
            'serial_no' => 'nullable|string|max:255',
            'color' => 'nullable|string|max:255',
            'remarks' => 'nullable|string|max:1000',
            'user_id' => 'nullable|exists:users,id',
            'accountability_type' => 'nullable|in:individual,shared',
            'team_leader_id' => 'nullable|integer|exists:users,id',
            'excluded_user_ids' => 'nullable|array',
            'excluded_user_ids.*' => 'integer',
            'set_main_id' => 'nullable|integer|exists:assets,id',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
        ];
    }

    public static function messages(): array
    {
        return [
            'qty.max' => 'You can add at most 50 assets at a time.',
            'unit_value.max' => 'The unit value is too large.',
            'unit_value.min' => 'The unit value cannot be below 0.',
        ];
    }

    /**
     * Refuses details that cannot be true. Different assets can have the same serial number. On Edit only what changed is checked, so an older record can still be saved.
     *
     * @param  array<string, mixed>  $data  the checked form
     * @param  Asset|null  $asset  the saved asset, null when adding
     * @param  bool  $held  someone is or becomes accountable
     */
    public static function check(array $data, ?Asset $asset, bool $held): void
    {
        $errors = [];
        $new = fn (string $field): bool => filled($data[$field] ?? null) && (! $asset || (string) $asset->getRawOriginal($field) !== (string) $data[$field]);
        $day = fn (string $field): ?string => filled($data[$field] ?? null) ? date('Y-m-d', strtotime((string) $data[$field])) : null;
        $newDay = fn (string $field): bool => $day($field) !== null && (! $asset || substr((string) $asset->getRawOriginal($field), 0, 10) !== $day($field));

        $options = app(AssetDropdownOptionService::class)->forForms();
        foreach (['condition' => 'conditions', 'asset_status' => 'statuses'] as $field => $list) {
            if ($new($field) && $options[$list]->isNotEmpty() && ! $options[$list]->contains($data[$field])) {
                $errors[$field] = "\"{$data[$field]}\" is not in Asset Settings. Choose one from the list.";
            }
        }

        $status = $data['asset_status'] ?? '';
        if ($new('asset_status') && $status === 'Disposed' && $held) {
            $errors['asset_status'] = self::DISPOSED_WHILE_HELD;
        } elseif ($new('asset_status') && $status === 'Assigned' && ! $held) {
            $errors['asset_status'] = 'Nobody is accountable for this asset, so it cannot be Assigned. Choose an employee, or another status.';
        }

        if ($newDay('purchase_date') && ($day('purchase_date') > now('Asia/Manila')->toDateString() || $day('purchase_date') < '1950-01-01')) {
            $errors['purchase_date'] = 'Choose a purchase date that is not in the future'.($day('purchase_date') < '1950-01-01' ? ' or too long ago.' : '.');
        } elseif (($newDay('purchase_date') || $newDay('warranty_expiration')) && $day('purchase_date') && $day('warranty_expiration') && $day('warranty_expiration') < $day('purchase_date')) {
            $errors['warranty_expiration'] = 'The warranty cannot end before the purchase date.';
        }

        if (! $asset || $new('unit_value') || $new('qty')) {
            if ((float) ($data['unit_value'] ?? 0) * max(1, (int) ($asset ? $data['qty'] ?? 1 : 1)) > ImportRowCheck::MOST_VALUE) {
                $errors['unit_value'] = 'The unit value times the quantity is too large.';
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** For every page that can change a status: only an asset nobody holds can become Disposed. */
    public static function refuseDisposedWhileHeld(Asset $asset): void
    {
        if ($asset->isDirty('asset_status') && $asset->asset_status === 'Disposed' && ($asset->user_id || filled($asset->assigned_personnel))) {
            throw ValidationException::withMessages(['asset_status' => self::DISPOSED_WHILE_HELD]);
        }
    }

    /** Names the chosen assets that were archived since the page was opened, or since the request was sent. */
    public static function refuseArchived(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $gone = array_diff($ids, Asset::active()->whereIn('id', $ids)->pluck('id')->all());
        if ($gone) {
            throw ValidationException::withMessages(['asset' => self::goneMessage($gone)]);
        }
    }

    /** The same, but says nothing about numbers that never were an asset this person may see. */
    public static function nameArchived(array $ids): void
    {
        if ($ids && self::archivedTags($ids)->isNotEmpty()) {
            throw ValidationException::withMessages(['asset' => self::goneMessage($ids)]);
        }
    }

    /** @param  array<int>  $ids */
    public static function goneMessage(array $ids): string
    {
        $tags = self::archivedTags($ids);
        if ($tags->isEmpty()) {
            return (count($ids) === 1 ? 'This asset is' : count($ids).' of these assets are').' no longer in the asset list, so nothing was changed. Refresh the page.';
        }
        $names = $tags->take(5)->implode(', ').($tags->count() > 5 ? ' and '.($tags->count() - 5).' more' : '');

        return $names.($tags->count() === 1 ? ' was' : ' were').' archived, so nothing was changed. Restore '.($tags->count() === 1 ? 'it' : 'them').' in Archived Assets first, or leave '.($tags->count() === 1 ? 'it' : 'them').' out.';
    }

    /** @return Collection<int, string> */
    private static function archivedTags(array $ids): Collection
    {
        // Not the tags of another branch: the numbers can be typed by hand.
        return ArchivedAsset::whereIn('source_asset_id', $ids)->orderBy('asset_tag')->get(['asset_tag', 'branch'])
            ->filter(fn (ArchivedAsset $asset) => AssetAccess::canUseBranch(auth()->user(), $asset->branch))->pluck('asset_tag');
    }

    public static function refuseTakenTag(string $tag): void
    {
        if (AssetTagGenerator::isWaiting($tag)) {
            throw ValidationException::withMessages(['asset_tag' => "Asset tag {$tag} is already waiting for IT approval."]);
        }
        if (AssetTagGenerator::isArchived($tag)) {
            throw ValidationException::withMessages(['asset_tag' => "Asset tag {$tag} belongs to an archived asset. Restore that asset, or use another tag."]);
        }
    }
}
