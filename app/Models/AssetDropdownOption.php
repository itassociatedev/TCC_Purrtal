<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetDropdownOption extends Model
{
    protected $fillable = ['type', 'value', 'branch_id', 'branch_name'];

    /** Not a dropdown value: this row exists while photo upload on the QR page is switched off. */
    public const QR_UPLOAD_OFF = ['type' => 'setting', 'value' => 'qr_upload_off'];

    public static function qrUploadOn(): bool
    {
        return ! self::where(self::QR_UPLOAD_OFF)->exists();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
