<?php

namespace App\Http\Middleware;

use App\Services\AssetChangeApprovalService;
use App\Support\AssetAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class QueueAssetChangesForApproval
{
    public function handle(Request $request, \Closure $next): Response
    {
        if (!AssetAccess::requiresAssetApproval($request->user())
            || $request->attributes->get('asset_change_approval_bypass')) {
            return $next($request);
        }

        $route = $request->route();
        $routeName = $route?->getName();
        $target = $route?->parameter('asset') ?? $route?->parameter('batch') ?? $route?->parameter('staffRequest');
        $targetId = $target instanceof Model ? (int) $target->getKey() : ($target ? (int) $target : null);

        app(AssetChangeApprovalService::class)->submit($request, (string) $routeName, $targetId);

        return back()->with('success', 'Your asset change was submitted for IT Supervisor approval. No changes were applied yet.');
    }
}
