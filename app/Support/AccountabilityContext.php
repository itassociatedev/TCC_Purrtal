<?php

namespace App\Support;

use App\Models\AssetChangeRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Who changed an asset's accountability, and how. Passed to AssetAccountabilityService.
 *
 * actor: the user whose action applies the change (the reviewer when an approval is replayed).
 * requestedBy / changeRequestId: filled when the change came through the asset approval queue.
 */
final class AccountabilityContext
{
    public function __construct(
        public readonly ?User $actor,
        public readonly string $source,
        public readonly ?User $requestedBy = null,
        public readonly ?int $changeRequestId = null,
        public readonly ?string $remarks = null,
    ) {}

    public static function fromRequest(?Request $request, string $source, ?string $remarks = null): self
    {
        $request ??= request();
        $change = $request?->attributes->get('asset_change_request');
        $change = $change instanceof AssetChangeRequest ? $change : null;

        return new self(
            actor: Auth::user(),
            source: $source,
            requestedBy: $change?->requester,
            changeRequestId: $change?->id,
            remarks: $remarks,
        );
    }

    public function withRequester(?User $requestedBy): self
    {
        return new self($this->actor, $this->source, $requestedBy, $this->changeRequestId, $this->remarks);
    }
}
