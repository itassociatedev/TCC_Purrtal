<?php

namespace App\Models;

use App\Services\TicketAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An issue report or return request an employee raised about an asset they hold. */
class AssetStaffRequest extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'resolved_at' => 'datetime',
    ];

    /**
     * Open requests Asset Approvals lists for this user. Requests with a ticket are handled there, but the
     * EVP cannot open tickets, so open returns stay listed for people without ticket access.
     */
    public function scopeQueuedFor(Builder $query, User $user): Builder
    {
        return $query->whereIn('status', ['open', 'in_progress'])
            ->where(fn (Builder $q) => $q->whereNull('ticket_id')
                ->when(TicketAccess::role($user) === 'employee', fn (Builder $q) => $q->orWhere('kind', 'return')));
    }

    /** The employee still holds the asset through the assignment this request was sent for. */
    public function stillHeld(): bool
    {
        if (!$this->asset) {
            return false;
        }

        return $this->assignment_id
            ? $this->assignment !== null && $this->assignment->released_at === null
            : AssetAssignment::open()->where('asset_id', $this->asset_id)->where('user_id', $this->user_id)->exists();
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(AssetAssignment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The IT ticket that handles this request. Older requests without one stay in Asset Approvals. */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
