<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One approval task (a change request or a photo submission) handed by the IT Supervisor to a delegate. */
class AssetApprovalHandoff extends Model
{
    public const ACTIVE = 'active';
    public const TAKEN_BACK = 'taken_back';
    public const COMPLETED = 'completed';

    protected $fillable = [
        'asset_change_request_id',
        'asset_photo_submission_id',
        'asset_staff_request_id',
        'from_user_id',
        'to_user_id',
        'status',
        'taken_back_at',
    ];

    protected $casts = [
        'taken_back_at' => 'datetime',
    ];

    public function changeRequest()
    {
        return $this->belongsTo(AssetChangeRequest::class, 'asset_change_request_id');
    }

    public function photoSubmission()
    {
        return $this->belongsTo(AssetPhotoSubmission::class, 'asset_photo_submission_id');
    }

    public function staffRequest()
    {
        return $this->belongsTo(AssetStaffRequest::class, 'asset_staff_request_id');
    }

    public function fromUser()
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    public function toUser()
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }
}
