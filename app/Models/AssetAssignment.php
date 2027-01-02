<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One period of a person holding an asset. Written only by AssetAccountabilityService
 * (and the backfill migration). Rows are closed with released_at, never deleted.
 */
class AssetAssignment extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'is_team_leader' => 'boolean',
        'assigned_at' => 'datetime',
        'released_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('released_at');
    }

    /**
     * Open rows the holder has not acknowledged yet. Backfilled rows count only when
     * config('asset-accountability.backfill_requires_acknowledgment') is true.
     */
    public function scopePendingAcknowledgment(Builder $query): Builder
    {
        if (!config('asset-accountability.acknowledgment_enabled', false)) {
            return $query->whereRaw('1 = 0');
        }

        $query->whereNull('released_at')->whereNull('acknowledged_at');
        if (!config('asset-accountability.backfill_requires_acknowledgment', true)) {
            $query->where('source', '!=', 'backfill');
        }

        return $query;
    }

    public function isPendingAcknowledgment(): bool
    {
        return config('asset-accountability.acknowledgment_enabled', false)
            && $this->released_at === null
            && $this->acknowledged_at === null
            && ($this->source !== 'backfill' || config('asset-accountability.backfill_requires_acknowledgment', true));
    }

    public function staffRequests()
    {
        return $this->hasMany(AssetStaffRequest::class, 'assignment_id');
    }

    /** May be null once the asset is archived. */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /** The approved form this person signed for the asset. */
    public function signedForm(): BelongsTo
    {
        return $this->belongsTo(AccountabilityForm::class, 'signed_form_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
