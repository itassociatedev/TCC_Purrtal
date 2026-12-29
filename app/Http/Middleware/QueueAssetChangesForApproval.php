<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Admin\AssetMissingDetailsController;
use App\Http\Controllers\Admin\AssetSetController;
use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Services\AssetArchiver;
use App\Services\AssetChangeApprovalService;
use App\Services\AssetTagGenerator;
use App\Services\BrokenAssetPhotos;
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
        // Joining a set changes the holder.
        'admin.assets.set' => AssetAccess::ASSIGN,
        'admin.assets.set.remove' => AssetAccess::ASSIGN,
        'admin.assets.import-workbook' => AssetAccess::IMPORT,
        'admin.assets.import-batches.reverse' => AssetAccess::REVERSE_IMPORT,
        'admin.assets.archived.restore' => AssetAccess::RESTORE,
        // IT confirms an asset an employee returned (Staff Requests); releases the holder like unassign.
        'admin.assets.confirm-return' => AssetAccess::ASSIGN,
        // Entries that change who is accountable also need ASSIGN (see authorizeScope).
        AssetMissingDetailsController::FILL_ACTION => AssetAccess::EDIT,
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

        // The supervisor handed this staff request to this IT Associate/Intern: they confirm it directly.
        $staffRequest = $routeName === 'admin.assets.confirm-return' ? $route?->parameter('staffRequest') : null;
        if ($staffRequest instanceof \App\Models\AssetStaffRequest && AssetAccess::activeHandoff($user, $staffRequest)) {
            return $next($request);
        }

        // A delegate's own photo is saved at once, with the asset details sent in the same form.
        if (in_array($routeName, ['admin.assets.store', 'admin.assets.update'], true) && AssetAccess::sendsOwnPhoto($request)) {
            return $next($request);
        }

        $this->validateBeforeQueue($request, $routeName);

        $target = $route?->parameter('asset') ?? $route?->parameter('batch') ?? $route?->parameter('archivedAsset') ?? $route?->parameter('staffRequest');
        $targetId = $target instanceof Model ? (int) $target->getKey() : ($target ? (int) $target : null);

        $change = app(AssetChangeApprovalService::class)->submit($request, $routeName, $targetId);
        if ($change->wasRecentlyCreated) AssetAudit::log('Request', "Submitted asset request #{$change->id} for approval: {$change->summary}.");

        return back()->with('success', 'Your request was sent to the IT Supervisor / EVP for approval. Nothing changes until it is approved.');
    }

    /**
     * The required fields the controller will check when the request is approved, checked now, so
     * an incomplete request is refused at once instead of failing in the approver's queue.
     */
    private function validateBeforeQueue(Request $request, string $routeName): void
    {
        $rules = match ($routeName) {
            'admin.assets.store' => [
                'name' => 'required|string|max:255',
                'condition' => 'required|string|max:255',
                'asset_status' => 'required|string|max:255',
                'qty' => 'nullable|integer|min:1|max:50',
                'set_main_id' => 'nullable|integer|exists:assets,id',
            ],
            'admin.assets.update' => [
                'asset_tag' => 'required|string|max:255',
                'name' => 'required|string|max:255',
                'condition' => 'required|string|max:255',
                'asset_status' => 'required|string|max:255',
                'accountability_type' => 'nullable|required_if_accepted:changes_accountability|in:individual,shared',
                'set_main_id' => 'nullable|integer|exists:assets,id',
            ],
            'admin.assets.accountability' => ['type' => 'required|in:individual,shared'],
            'admin.assets.bulk-transfer', 'admin.assets.unassign' => ['ids' => 'required|array|min:1'],
            'admin.assets.set' => AssetSetController::RULES + ['main_id' => 'required|integer'],
            'admin.assets.set.remove' => AssetSetController::RULES,
            'admin.assets.confirm-return' => ['condition_on_return' => 'required|string|max:100'],
            default => [],
        };

        if ($rules !== []) {
            $request->validate($rules, ['qty.max' => 'You can add at most 50 assets at a time.']);
        }

        // The picture of a broken asset waits for approval together with the request.
        if ($routeName === 'admin.assets.store') {
            BrokenAssetPhotos::checkNew($request);
        } elseif ($routeName === 'admin.assets.update') {
            BrokenAssetPhotos::check($request, 'image', $request->route('asset'), $request->input('condition'));
        } elseif ($routeName === 'admin.assets.confirm-return' && $asset = $request->route('staffRequest')->asset) {
            BrokenAssetPhotos::check($request, 'broken_photo', $asset, $request->input('condition_on_return'), $request->route('staffRequest'));
        }
    }

    private function authorizeScope(Request $request, $user, string $routeName): void
    {
        $route = $request->route();

        switch ($routeName) {
            case 'admin.assets.store':
                $this->assertBranch($user, $request->input('branch'));
                AssetAccess::assertVisibleIds($user, array_filter([$request->input('set_main_id')]));
                break;

            case 'admin.assets.update':
                abort_if($request->boolean('changes_accountability') && !AssetAccess::allows($user, AssetAccess::ASSIGN), 403, 'You cannot change who is accountable for an asset.');
                if ($request->boolean('changes_set')) {
                    // Joining a set changes the holder.
                    abort_unless(AssetAccess::allows($user, AssetAccess::ASSIGN), 403, 'You cannot change the set of an asset.');
                    AssetAccess::assertVisibleIds($user, array_filter([$request->input('set_main_id')]));
                }
                // no break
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
            case 'admin.assets.set':
            case 'admin.assets.set.remove':
                AssetAccess::assertVisibleIds($user, array_filter([...(array) $request->input('ids', []), $request->input('main_id')]));
                if ($request->filled('branch')) {
                    $this->assertBranch($user, $request->input('branch'));
                }
                break;

            case AssetMissingDetailsController::FILL_ACTION:
                $entries = AssetMissingDetailsController::validated($request);
                abort_if(AssetMissingDetailsController::changesAccountability($entries) && !AssetAccess::allows($user, AssetAccess::ASSIGN), 403, 'You cannot change who is accountable for an asset.');
                AssetAccess::assertVisibleIds($user, collect($entries)->flatMap(fn ($entry) => $entry['ids']));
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
