<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AssetPhotoSubmission extends Model
{
    protected $fillable = ['asset_id', 'submission_type', 'asset_data', 'submitted_by', 'reviewed_by', 'reviewed_on_behalf_of_id', 'temporary_path', 'status', 'rejection_reason', 'onedrive_item_id', 'onedrive_url', 'reviewed_at'];

    protected $casts = ['asset_data' => 'array', 'reviewed_at' => 'datetime'];

    /** Saved photos of an asset, the one in use first. A broken asset's photo is in use before it reaches OneDrive. */
    public function scopeCurrent(Builder $query): void
    {
        $query->where('status', 'approved')
            ->where(fn ($photo) => $photo->whereNotNull('onedrive_item_id')->orWhere('temporary_path', '!=', ''))
            ->orderByDesc('reviewed_at')->orderByDesc('id');
    }

    public function scopeWaitingForOneDrive(Builder $query): void
    {
        $query->where('submission_type', 'broken_photo')->whereNull('onedrive_item_id')->where('temporary_path', '!=', '');
    }

    public function asset()
    {
        return $this->belongsTo(Asset::class);
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function reviewedOnBehalfOf()
    {
        return $this->belongsTo(User::class, 'reviewed_on_behalf_of_id');
    }
}
