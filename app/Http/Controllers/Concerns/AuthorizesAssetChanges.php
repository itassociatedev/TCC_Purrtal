<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/** Access checks shared by the asset controllers. */
trait AuthorizesAssetChanges
{
    /**
     * Every action checks the access matrix here as well as in the route middleware. A request being
     * replayed after approval was already checked when it was submitted and when it was approved.
     */
    private function authorizeAsset(Request $request, bool $allowed, string $message = 'You do not have access to this asset action.'): void
    {
        if ($request->attributes->get('asset_change_approval_bypass')) {
            return;
        }

        abort_unless($allowed, 403, $message);
    }

    private function isApprovalReplay(Request $request): bool
    {
        return (bool) $request->attributes->get('asset_change_approval_bypass');
    }
}
