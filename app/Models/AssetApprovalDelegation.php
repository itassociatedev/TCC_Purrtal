<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssetApprovalDelegation extends Model
{
    protected $fillable = [
        'supervisor_id',
        'associate_id',
        'starts_at',
        'ends_at',
        'revoked_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function supervisor()
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function associate()
    {
        return $this->belongsTo(User::class, 'associate_id');
    }
}
