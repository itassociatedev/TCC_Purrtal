<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetBranchLocation extends Model
{
    protected $fillable = ['branch_id', 'name', 'code'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
