<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class TicketLocation extends Model
{
    use SoftDeletes;

    public const BRANCH_CODES = ['alabang' => 'ALB', 'greenhills' => 'GHS', 'makati' => 'MKT'];

    /** Not a code the locations page accepts, so nobody can create it there. */
    private const NO_BRANCH_CODE = 'NO_BR';

    public $timestamps = false;

    protected $fillable = ['name', 'code'];

    /**
     * Where a ticket goes when neither its asset nor its requester has a known branch, so IT still gets it.
     * Kept as a removed location: tickets show it, and nobody can pick it on a form.
     */
    public static function noBranch(): self
    {
        $location = self::withTrashed()->createOrFirst(['code' => self::NO_BRANCH_CODE], ['name' => 'No branch set']);
        if (!$location->trashed()) {
            $location->delete();
        }

        return $location;
    }

    public function isNoBranch(): bool
    {
        return $this->code === self::NO_BRANCH_CODE;
    }
}
