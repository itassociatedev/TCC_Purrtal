<?php

namespace App\Models;

use App\Services\AssetChangeApprovalService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One saved edit of an asset, for the Changes tab of Asset History. Written by Asset::updated, so every page is covered. */
class AssetChange extends Model
{
    public const UPDATED_AT = null;

    private const FIELDS = AssetChangeApprovalService::COMPARED_FIELDS + [
        'assigned_personnel' => 'Assigned to', 'accountability_type' => 'Accountability', 'sticker_code' => 'Sticker code', 't_number' => 'T number',
    ];

    protected $guarded = ['id'];

    protected $casts = ['details' => 'array'];

    /** Call while the asset still knows its old values (the "updated" event). */
    public static function record(Asset $asset): void
    {
        // Setting the holder right after an asset is added is part of adding it.
        if ($asset->wasRecentlyCreated) {
            return;
        }

        $changes = [];
        foreach (array_intersect_key(self::FIELDS, $asset->getChanges()) as $field => $label) {
            [$from, $to] = array_map(fn ($value) => trim((string) $value), [$asset->getRawOriginal($field), $asset->getAttributes()[$field]]);
            if (is_numeric($from) && is_numeric($to) ? (float) $from !== (float) $to : $from !== $to) {
                $changes[] = ['label' => $label, 'from' => $from, 'to' => $to];
            }
        }
        if (!$changes) {
            return;
        }

        self::store($asset, $changes);
    }

    /** @param  list<array{label: string, from: string, to: string}>  $changes */
    public static function store(Asset $asset, array $changes): void
    {
        $request = request();
        self::create([
            'asset_id' => $asset->id,
            'asset_tag' => $asset->asset_tag,
            'asset_name' => $asset->name,
            'details' => $changes,
            'user_id' => auth()->id(),
            'requested_by' => $request->attributes->get('asset_change_requested_by'),
            'ticket_id' => $request->attributes->get('asset_change_ticket_id'),
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }
}
