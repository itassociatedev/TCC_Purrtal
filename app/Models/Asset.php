<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Asset extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'asset_tag',
        'category',
        'classification',
        'department',
        'branch',
        'user_id',
        'assigned_personnel',
        'area',
        'purchase_date',
        'supplier_id',
        'supplier_name',
        'warranty_expiration',
        'deviation',
        'condition',
        'unit_value',
        'qty',
        'total_value',
        'asset_status',
        'model_no',
        'serial_no',
        'sticker_code',
        't_number',
        'color',
        'remarks',
        'photo_path',
        'image_path',
        'accountability_form',
        'accountability_type',
        'archived_at',
    ];

    // qr_code is deliberately not fillable: it is assigned here and must never change from a form.
    protected static function booted(): void
    {
        static::creating(function (Asset $asset) {
            if (blank($asset->qr_code)) {
                $asset->qr_code = \App\Support\AssetQrCode::generate();
            }
            // Who added it, for the Asset History tab. An approved request credits the requester.
            if (blank($asset->created_by)) {
                $asset->created_by = app()->bound('request')
                    ? (request()->attributes->get('asset_change_requested_by') ?? auth()->id())
                    : auth()->id();
            }
        });
        // The history must never stop the change itself.
        static::updated(fn (Asset $asset) => rescue(fn () => AssetChange::record($asset)));
    }

    /** Assets the user may see in the asset list (branch / team scope). See AssetAccess::scopeVisible. */
    public function scopeVisibleTo(Builder $query, $user): Builder
    {
        return \App\Support\AssetAccess::scopeVisible($query, $user);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function scopeArchived(Builder $query): Builder
    {
        return $query->whereNotNull('archived_at');
    }

    // This links the asset back to your PR/PO Supplier list!
    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    // This links the asset to a specific user
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function accountableUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'asset_user')
            ->withPivot('is_team_leader', 'accountability_type')
            ->withTimestamps()
            ->orderByPivot('is_team_leader', 'desc');
    }

    /** Team members left out of this shared asset. */
    public function excludedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'asset_team_exclusions');
    }

    /** Accountability history rows for this asset (open and closed). */
    public function assignments()
    {
        return $this->hasMany(AssetAssignment::class);
    }

    public function openAssignments()
    {
        return $this->assignments()->whereNull('released_at');
    }

    public function photoSubmissions()
    {
        return $this->hasMany(AssetPhotoSubmission::class);
    }
}
