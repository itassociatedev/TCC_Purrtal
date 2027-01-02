<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArchivedAsset extends Model
{
    protected $table = 'archived_assets';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
            'accountability_snapshot' => 'array',
            'photo_submissions_snapshot' => 'array',
            'import_item_ids_snapshot' => 'array',
            'set_snapshot' => 'array',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function archiver()
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function archiveRequester()
    {
        return $this->belongsTo(User::class, 'archive_requested_by');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Archived assets the user may see: everything for executives and the IT Supervisor, else their branch scope. */
    public function scopeVisibleTo($query, $user)
    {
        if (\App\Support\AssetAccess::seesEverything($user)) {
            return $query;
        }

        return $query->where(function ($inner) use ($user) {
            $inner->where('archived_by', $user?->id)
                ->orWhere('archive_requested_by', $user?->id)
                ->orWhere('created_by', $user?->id);
        });
    }
}
