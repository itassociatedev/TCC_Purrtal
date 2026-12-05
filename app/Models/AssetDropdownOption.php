<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetDropdownOption extends Model
{
    protected $fillable = ['type', 'value', 'branch_id', 'branch_name'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
