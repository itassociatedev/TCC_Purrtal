<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssetChangeRequest extends Model
{
    protected $fillable = [
        'requested_by',
        'action',
        'target_id',
        'summary',
        'payload',
        'comparison',
        'files',
        'status',
        'reviewed_by',
        'approved_for_id',
        'reviewed_at',
        'review_note',
        'failure_message',
    ];

    protected $casts = [
        'payload' => 'array',
        'comparison' => 'array',
        'files' => 'array',
        'reviewed_at' => 'datetime',
    ];

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function approvedFor()
    {
        return $this->belongsTo(User::class, 'approved_for_id');
    }
}
