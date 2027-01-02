<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One printed accountability form: the assets on the paper, its signed scan and the supervisor's decision. */
class AccountabilityForm extends Model
{
    public const PRINTED = 'printed';
    public const WAITING = 'waiting';
    public const APPROVED = 'approved';
    public const RETURNED = 'returned';

    protected $guarded = ['id'];

    protected $casts = [
        'scans' => 'array',
        'printed_at' => 'datetime',
        'uploaded_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public static function numberFor(int $id): string
    {
        return sprintf('AF-%05d', $id);
    }

    public function number(): string
    {
        return self::numberFor($this->id);
    }

    /** "AF-00012", "af 12" and "12" all mean form 12; anything else is no form number. */
    public static function idFrom(string $text): ?int
    {
        return preg_match('/^\s*(?:af)?[\s-]*0*([1-9]\d{0,9})\s*$/i', $text, $match) ? (int) $match[1] : null;
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountabilityFormItem::class, 'form_id')->orderBy('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function printedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
