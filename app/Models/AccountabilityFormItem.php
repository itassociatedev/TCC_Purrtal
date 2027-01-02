<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One asset on a printed accountability form, as the paper shows it. */
class AccountabilityFormItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    public function form(): BelongsTo
    {
        return $this->belongsTo(AccountabilityForm::class, 'form_id');
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(AssetAssignment::class, 'assignment_id');
    }
}
