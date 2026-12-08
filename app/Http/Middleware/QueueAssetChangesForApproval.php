<?php

namespace App\Http\Middleware;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Services\AssetArchiver;
use App\Services\AssetChangeApprovalService;
use App\Services\AssetTagGenerator;
use App\Support\AssetAccess;
use App\Support\AssetAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards every asset-changing route. It checks the matrix and the user's branch/team scope, and for
 * changes that need approval (IT Associates/Interns, Inventory & Procurement) it saves the request
 * instead of running it. Controllers check again, so this is not the only line of defence.
 */
class QueueAssetChangesForApproval
{
    public const ROUTE_ACTIONS = [
        'admin.assets.store' => AssetAccess::ADD,
        'admin.assets.update' => AssetAccess::EDIT,
        'admin.assets.archive' => AssetAccess::ARCHIVE,
        'admin.assets.bulk-archive' => AssetAccess::ARCHIVE,
        'admin.assets.bulk-transfer' => AssetAccess::ASSIGN,
        'admin.assets.unassign' => AssetAccess::ASSIGN,
        'admin.assets.accountability' => AssetAccess::ASSIGN,
        'admin.assets.import' => AssetAccess::IMPORT,
        'admin.assets.import-workbook' => AssetAccess::IMPORT,
        'admin.assets.import-batches.reverse' => AssetAccess::REVERSE_IMPORT,
        'admin.assets.archived.restore' => AssetAccess::RESTORE,
        // IT confirms an asset an employee returned (Staff Requests); releases the holder like unassign.
        'admin.assets.confirm-return' => AssetAccess::ASSIGN,
    ];

    public function handle(Request $request, \Closure $next): Response
    {
        // An approved request being replayed was authorised when it was submitted and again on approval.
        if ($request->attributes->get('asset_change_approval_bypass')) {
            return $next($request);
        }

        $user = $request->user();
        $route = $request->route();
        $routeName = (string) $route?->getName();
        $action = self::ROUTE_ACTIONS[$routeName] ?? null;
        abort_unless($action && AssetAccess::allows($user, $action), 403, 'You do not have access to this asset action.');

        $this->authorizeScope($request, $user, $routeName);

        if (!AssetAccess::needsApproval($user, $action)) {
            return $next($request);
        }

        $target = $route?->parameter('asset') ?? $route?->parameter('batch') ?? $route?->parameter('archivedAsset') ?? $route?->parameter('staffRequest');
        $targetId = $target instanceof Model ? (int) $target->getKey() : ($target ? (int) $target : null);

        $change = app(AssetChangeApprovalService::class)->submit($request, $routeName, $targetId);
        AssetAudit::log('Request', "Submitted asset request #{$change->id} for approval: {$change->summary}.");

        return back()->with('success', 'Your request was sent to the IT Supervisor / EVP for approval. Nothing changes until it is approved.');
    }

    private function authorizeScope(Request $request, $user, string $routeName): void
    {
        $route = $request->route();

        switch ($routeName) {
            case 'admin.assets.store':
                $this->assertBranch($user, $request->input('branch'));
                break;

            case 'admin.assets.update':
            case 'admin.assets.accountability':
                $this->assertAsset($user, $route->parameter('asset'));
                if ($request->filled('branch')) {
                    $this->assertBranch($user, $request->input('branch'));
                }
                break;

            case 'admin.assets.archive':
                $this->assertAsset($user, $route->parameter('asset'));
                $request->validate(
                    ['proof_photo' => AssetArchiver::PROOF_RULES],
                    ['proof_photo.required' => 'Add a photo of the asset before archiving it.']
                );
                break;

            case 'admin.assets.bulk-archive':
                $ids = (array) $request->input('ids', []);
                AssetAccess::assertVisibleIds($user, $ids);
                $request->validate(
                    ['ids' => ['required', 'array', 'min:1'], 'proof_photos' => ['required', 'array']]
                    + collect($ids)->mapWithKeys(fn ($id) => ['proof_photos.'.(int) $id => AssetArchiver::PROOF_RULES])->all(),
                    ['proof_photos.*.required' => 'Add a photo of every asset before archiving.', 'proof_photos.required' => 'Add a photo of every asset before archiving.']
                );
                break;

            case 'admin.assets.bulk-transfer':
            case 'admin.assets.unassign':
                AssetAccess::assertVisibleIds($user, (array) $request->input('ids', []));
                if ($request->filled('branch')) {
                    $this->assertBranch($user, $request->input('branch'));
                }
                break;

            case 'admin.assets.archived.restore':
                $archived = $route->parameter('archivedAsset');
                $archived = $archived instanceof ArchivedAsset ? $archived : ArchivedAsset::find($archived);
                abort_unless($archived, 404);
                if (AssetAccess::isBranchLimited($user)) {
                    abort_unless(
                        AssetAccess::canUseBranch($user, $archived->branch)
                            || in_array(AssetTagGenerator::codeForBranch(explode('-', (string) $archived->asset_tag)[0]), AssetAccess::branchCodes($user), true),
                        403,
                        'This archived asset is outside your branch.'
                    );
                }
                break;
        }
    }

    private function assertAsset($user, $asset): void
    {
        $asset = $asset instanceof Asset ? $asset : Asset::find($asset);
        abort_unless($asset && AssetAccess::canSeeAsset($user, $asset), 403, 'This asset is outside your branch or team.');
    }

    private function assertBranch($user, $branch): void
    {
        abort_unless(AssetAccess::canUseBranch($user, $branch), 403, 'You can only add or move assets in your own branch.');
    }
}
