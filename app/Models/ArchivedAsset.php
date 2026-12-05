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
}
