<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAssetChanges;
use App\Http\Controllers\AssetPhotoController;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetPhotoSubmission;
use App\Models\AssetStaffRequest;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Supplier;
use App\Models\SystemLog;
use App\Models\User;
use App\Services\AssetChangeApprovalService;
use App\Services\AssetAccountabilityService;
use App\Services\AssetBranchLocationService;
use App\Services\AssetDropdownOptionService;
use App\Services\BrokenAssetPhotos;
use App\Services\AssetTagGenerator;
use App\Services\ImageOptimizer;
use App\Services\TicketAccess;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use App\Support\AssetListRows;
use App\Support\AssetPageRows;
use App\Support\SharedTeam;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AssetController extends Controller
{
    use AuthorizesAssetChanges;

    /** Branch picker options, limited to the user's own branches for branch-limited tiers. */
    private function branchOptions($user): array
    {
        $branches = app(AssetBranchLocationService::class)->all();
        if (!AssetAccess::isBranchLimited($user)) {
            return $branches;
        }

        $codes = AssetAccess::branchCodes($user);

        return array_values(array_filter($branches, fn ($branch) => in_array(strtoupper((string) ($branch['code'] ?? '')), $codes, true)));
    }

    /** Employee pickers never offer disabled accounts, and need only these fields. */
    private function pickerUsers()
    {
        return User::notDisabled()
            ->without('role')
            ->select(['id', 'name', 'department_id', 'position_id', 'branch_id', 'status'])
            ->with([
                'department:id,name',
                'position:id,name',
                'branch:id,name,code',
                'branches:id,name,code',
            ])
            ->orderBy('name')
            ->get()
            ->each(fn (User $employee) => $employee->makeHidden(['has_password', 'has_global_access']));
    }

    public function index()
    {
        $user = Auth::user();
        if (!AssetAccess::allows($user, AssetAccess::VIEW_LIST)) {
            return AssetAccess::canOpenEntry($user)
                ? redirect()->route('admin.assets.entry')
                : redirect()->route('staff.assets.index');
        }

        $users = $this->pickerUsers();

        return Inertia::render('Admin/Assets', [
            ...AssetPageRows::props('list', $user),
            // Paper acknowledgments: only users who may assign assets directly.
            'acknowledgmentEnabled' => (bool) config('asset-accountability.acknowledgment_enabled', false),
            'canRecordPaperAcknowledgment' => AssetAccess::canDirectly($user, AssetAccess::ASSIGN),
            'suppliers' => Supplier::where('status', 'Active')->orderBy('name')->get(['id', 'name']),
            'users' => $users,
            'branches' => $this->branchOptions($user),
            'departments' => Department::all(),
            'assetOptions' => app(AssetDropdownOptionService::class)->forForms(),
            'canArchiveAssets' => AssetAccess::allows($user, AssetAccess::ARCHIVE),
            'access' => AssetAccess::capabilities($user),
        ]);
    }

    /** The next part of a page's assets. Which ones is up to the browser; what the user may see is checked here. */
    public function rows(Request $request, string $page)
    {
        abort_unless(AssetPageRows::allows($page, $request->user()), 403);
        $data = $request->validate(['ids' => 'required|array|max:'.AssetPageRows::PART, 'ids.*' => 'integer', 'have' => 'nullable|string|max:32']);
        $response = response()->json(AssetPageRows::rows($page, $request->user(), $data['ids']));
        $version = md5($response->getContent());

        // The page already holds exactly these rows, so they are not sent again.
        return $version === ($data['have'] ?? null) ? response()->noContent() : $response->header('X-Rows-Version', $version);
    }

    /** What changed on an asset page since the mark it has, for a page that stays open. */
    public function changedRows(Request $request, string $page)
    {
        abort_unless(AssetPageRows::allows($page, $request->user()), 403);

        return \App\Support\LiveChanges::rows($page, $request->user(), (string) $request->query('since'));
    }

    public function entry()
    {
        $user = Auth::user();
        abort_unless(AssetAccess::canOpenEntry($user), 403);

        // Rejected photo history: executives and the IT Supervisor see everyone's; others only their own.
        $rejectedPhotos = AssetPhotoSubmission::with(['asset:id,name,asset_tag', 'submitter:id,name', 'reviewer:id,name', 'reviewedOnBehalfOf:id,name'])
            ->where('status', 'rejected');
        if (!AssetAccess::seesEverything($user)) {
            $rejectedPhotos->where('submitted_by', $user->id);
        }

        $rejectedPhotoSubmissions = $rejectedPhotos->latest()->get();
        $this->attachDraftAssetData($rejectedPhotoSubmissions);

        $users = $this->pickerUsers();

        return Inertia::render('Admin/AssetEntry', [
            // Entry-only roles can submit photos for any existing asset, but do
            // not receive the full asset-management record creation privileges.
            ...AssetPageRows::props('entry', $user),
            'suppliers' => Supplier::where('status', 'Active')->orderBy('name')->get(['id', 'name']),
            'branches' => $this->branchOptions($user),
            'departments' => Department::all(),
            'assetOptions' => app(AssetDropdownOptionService::class)->forForms(),
            'users' => $users,
            'rejectedPhotoSubmissions' => $rejectedPhotoSubmissions,
            'canEnterAssets' => true,
            'canAddAssetRecords' => AssetAccess::allows($user, AssetAccess::ADD),
            'canSubmitPhotos' => AssetAccess::allows($user, AssetAccess::SUBMIT_PHOTOS),
            'access' => AssetAccess::capabilities($user),
        ]);
    }

    /** The old masterlist page showed every asset to anyone signed in; send people to the scoped pages instead. */
    public function masterlist()
    {
        return AssetAccess::allows(Auth::user(), AssetAccess::VIEW_LIST)
            ? redirect()->route('admin.assets.index')
            : redirect()->route('staff.assets.index');
    }

    /** Preview of the tag a new asset in this branch would get (used by the Add Asset form). */
    public function nextTag(Request $request)
    {
        abort_unless(AssetAccess::allows($request->user(), AssetAccess::ADD), 403);
        $code = AssetTagGenerator::codeForBranch((string) $request->query('branch'));
        $count = min(50, max(1, (int) $request->query('count', 1)));
        $tags = $code ? app(AssetTagGenerator::class)->nextMany($code, $count) : [];

        return response()->json(['tag' => $tags[0] ?? null, 'tags' => $tags, 'code' => $code]);
    }

    public function store(Request $request)
    {
        $this->authorizeAsset($request, AssetAccess::canDirectly($request->user(), AssetAccess::ADD) || AssetAccess::sendsOwnPhoto($request));
        $this->authorizeAsset(
            $request,
            AssetAccess::canUseBranch($request->user(), $request->input('branch')),
            'You can only add assets in your own branch.'
        );

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'asset_tag' => 'nullable|string|max:255|unique:assets',
            'category' => 'nullable|string|max:255',
            'classification' => 'nullable|string|max:255',
            'department' => 'nullable|string|max:255',
            'branch' => 'nullable|string|max:255',
            'assigned_personnel' => 'nullable|string|max:255',
            'area' => 'nullable|string|max:255',
            'purchase_date' => 'nullable|date',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'supplier_name' => 'nullable|string|max:255',
            'warranty_expiration' => 'nullable|date',
            'deviation' => 'nullable|string|max:255',
            'condition' => 'required|string|max:255',
            'unit_value' => 'nullable|numeric|min:0',
            'qty' => 'nullable|integer|min:1|max:50',
            'units' => 'nullable|array|max:50',
            'units.*.serial_no' => 'nullable|string|max:255',
            'units.*.model_no' => 'nullable|string|max:255',
            'units.*.color' => 'nullable|string|max:255',
            'units.*.remarks' => 'nullable|string|max:1000',
            'units.*.condition' => 'nullable|string|max:255',
            'units.*.image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'asset_status' => 'required|string|max:255',
            'model_no' => 'nullable|string|max:255',
            'serial_no' => 'nullable|string|max:255',
            'color' => 'nullable|string|max:255',
            'remarks' => 'nullable|string|max:1000',
            'user_id' => 'nullable|exists:users,id',
            'user_ids' => 'nullable|array',
            'user_ids.*' => 'integer|distinct|exists:users,id',
            'accountability_type' => 'nullable|in:individual,shared',
            'team_leader_id' => 'nullable|integer|exists:users,id',
            'excluded_user_ids' => 'nullable|array',
            'excluded_user_ids.*' => 'integer',
            'set_main_id' => 'nullable|integer|exists:assets,id',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120', //泙 Validates image
        ], ['qty.max' => 'You can add at most 50 assets at a time.']);

        // Added straight into a set: the main item decides the holder, department and area.
        $setMain = null;
        if (! empty($validated['set_main_id'])) {
            if (! $this->isApprovalReplay($request)) {
                AssetAccess::assertVisibleIds($request->user(), [$validated['set_main_id']]);
            }
            $setMain = Asset::active()->find($validated['set_main_id']);
            if (! $setMain || $setMain->branch !== ($validated['branch'] ?? null) || $setMain->setMain()->exists()) {
                throw ValidationException::withMessages(['set_main_id' => 'This asset cannot be the main item: it must be in the same branch and not part of another set.']);
            }
            $validated = [
                ...collect($validated)->except(['user_id', 'user_ids', 'team_leader_id', 'excluded_user_ids', 'assigned_personnel'])->all(),
                ...$setMain->only(['department', 'area']),
                'accountability_type' => 'individual',
            ];
        }

        // Quantity 1 creates one asset. Quantity 2 or more creates that many separate assets (qty 1 each) with
        // consecutive tags (GH-00456, GH-00457). Name and the other shared details are copied; serial, model, color,
        // remarks, condition and the photo can differ per unit (submitted as units[i]).
        $count = max(1, (int) ($validated['qty'] ?? 1));
        $units = $validated['units'] ?? [];
        $type = $validated['accountability_type'] ?? 'individual';
        $userIds = array_values(array_unique(array_map('intval', $validated['user_ids'] ?? [])));
        $leaderId = null;
        if ($type === 'shared') {
            // The whole team except the people left out, whatever else the form sent. Checked here too, so a photo submission fails now and not at review.
            $team = SharedTeam::without(SharedTeam::members($validated['branch'] ?? null, $validated['department'] ?? null), $validated['excluded_user_ids'] ?? []);
            $userIds = $team->pluck('id')->all();
            $leaderId = SharedTeam::leaderId($team, isset($validated['team_leader_id']) ? (int) $validated['team_leader_id'] : null);
            if (!$leaderId) {
                throw ValidationException::withMessages(['user_ids' => 'This department has no active employees in this branch.']);
            }
        } else {
            $leaderId = isset($validated['user_id']) ? (int) $validated['user_id'] : ($userIds[0] ?? null);
            $userIds = $leaderId ? [$leaderId] : [];
        }

        $accountability = [
            'type' => $type,
            'user_ids' => $userIds,
            'team_leader_id' => $type === 'shared' ? $leaderId : null,
            'excluded_user_ids' => $validated['excluded_user_ids'] ?? [],
        ];
        $shared = collect($validated)->except(['image', 'units', 'asset_tag', 'qty', 'user_ids', 'team_leader_id', 'excluded_user_ids', 'user_id', 'accountability_type', 'set_main_id'])->all();
        if ($leaderId) {
            // The holder columns are written by AssetAccountabilityService after the asset is saved.
            unset($shared['assigned_personnel']);
        }
        // Staged (photo) submissions keep the holder in their payload so the review screen can show it;
        // the service applies it when the photo is approved.
        $stagedHolder = ['accountability_type' => $type, 'user_id' => $leaderId];
        if ($leaderId) {
            $stagedHolder['assigned_personnel'] = User::find($leaderId)?->name;
            $stagedHolder['asset_status'] = 'Assigned';
        } elseif ($setMain) {
            // Shown to the reviewer; the set gives the real holder when the photo is approved.
            $stagedHolder['assigned_personnel'] = $setMain->assigned_personnel;
        }
        $typedTag = trim((string) ($validated['asset_tag'] ?? ''));

        $branchCode = null;
        if ($count === 1 && $typedTag !== '') {
            $this->refuseTakenTag($typedTag);
            $tags = [$typedTag];
        } else {
            $branchCode = AssetTagGenerator::codeForBranch($validated['branch'] ?? null);
            if (! $branchCode) {
                return back()->withErrors(['asset_tag' => 'Choose Greenhills, Makati or Alabang as the branch so asset tags can be generated.']);
            }
            $tags = app(AssetTagGenerator::class)->nextMany($branchCode, $count);
        }

        $deviation = null;
        if (! empty($shared['purchase_date']) && ! empty($shared['warranty_expiration'])) {
            $deviation = round((strtotime($shared['warranty_expiration']) - strtotime($shared['purchase_date'])) / 86400).' Days';
        }

        $saved = [];
        $staged = [];
        $photoPaths = [];
        $save = function () use ($request, $count, $units, $shared, &$tags, $deviation, $accountability, $stagedHolder, $setMain, &$saved, &$staged, &$photoPaths) {
            $parts = [];
            foreach ($tags as $i => $tag) {
                $asset = new Asset();
                $asset->fill($shared);
                $asset->asset_tag = $tag;
                foreach (['serial_no', 'model_no', 'color', 'remarks', 'condition'] as $field) {
                    if (isset($units[$i]) && array_key_exists($field, $units[$i]) && ($field !== 'condition' || filled($units[$i][$field]))) {
                        $asset->{$field} = $units[$i][$field];
                    }
                }
                if ($deviation !== null) {
                    $asset->deviation = $deviation;
                }
                // unit_value is optional in the form but the column is NOT NULL.
                $asset->unit_value = $asset->unit_value ?? 0;
                $asset->qty = 1;
                $asset->total_value = $asset->unit_value;

                $file = $count === 1 ? $request->file('image') : $request->file("units.$i.image");
                if ($file) {
                    $assetData = array_merge($asset->getAttributes(), $stagedHolder);
                    $assetData['_accountability'] = $accountability;
                    $assetData['_set_main_id'] = $setMain?->id;
                    $photoPaths[] = $this->stageAssetPhoto($request, null, 'new_asset', $assetData, $file);
                    $staged[] = $tag;
                } else {
                    $asset->save();
                    $this->syncCreatedAssetAccountability($asset, $accountability);
                    $saved[] = $tag;
                    $parts[] = $asset->id;
                }
            }
            if ($setMain && $parts) {
                app(AssetAccountabilityService::class)->addToSet($setMain, $parts, AccountabilityContext::fromRequest($request, 'set'));
            }
        };

        for ($attempt = 1; ; $attempt++) {
            try {
                DB::transaction($save);
                break;
            } catch (UniqueConstraintViolationException) {
                // Someone saved the same tag a moment earlier. Nothing of this try was kept.
                Storage::disk('local')->delete($photoPaths);
                [$saved, $staged, $photoPaths] = [[], [], []];
                if (! $branchCode || $attempt === 5) {
                    throw ValidationException::withMessages(['asset_tag' => 'Someone else just used asset tag '.implode(', ', $tags).', so nothing was saved. Please try again.']);
                }
                $tags = app(AssetTagGenerator::class)->nextMany($branchCode, $count, latest: true);
            }
        }

        $message = count($saved) === 1 && ! $staged
            ? 'Asset created successfully with tag '.$saved[0].'.'
            : ($saved ? count($saved).' asset(s) created: '.implode(', ', $saved).'. ' : '');
        if ($staged && $this->approvesOwnPhotos($request)) {
            [$added, $error] = $this->approveOwnPhotos($request, $photoPaths);
            $message .= $added ? 'Added with photo: '.implode(', ', $added).'. ' : '';
            $message .= $error ? 'Waiting in Photo Submissions: '.implode(', ', array_diff($staged, $added)).'. '.$error : '';
        } elseif ($staged) {
            $message .= 'Submitted '.self::PHOTO_WAITS.' with photo: '.implode(', ', $staged).'. They will appear after the photo is approved in Photo Submissions.';
            $this->askForPhotoReview($request, implode(', ', $staged));
        }

        return back()->with('success', trim($message));
    }

    private function refuseTakenTag(string $tag): void
    {
        if (AssetTagGenerator::isWaiting($tag)) {
            throw ValidationException::withMessages(['asset_tag' => "Asset tag {$tag} is already waiting for IT approval."]);
        }
        if (AssetTagGenerator::isArchived($tag)) {
            throw ValidationException::withMessages(['asset_tag' => "Asset tag {$tag} belongs to an archived asset. Restore that asset, or use another tag."]);
        }
    }

    private function syncCreatedAssetAccountability(Asset $asset, array $accountability): void
    {
        $ctx = AccountabilityContext::fromRequest(request(), 'create');
        if ($accountability['type'] === 'shared') {
            app(AssetAccountabilityService::class)->assignTeam($asset, $accountability['team_leader_id'], $ctx, $accountability['excluded_user_ids']);
        } elseif ($userId = $accountability['user_ids'][0] ?? null) {
            app(AssetAccountabilityService::class)->assign($asset, 'individual', [$userId], $userId, $ctx);
        }
        // Individual with no employee: the asset keeps the status from the form, so there is nothing to assign.
    }

    /** The forms send the time of the version they opened. If someone saved the asset since, saving would undo their change. */
    private function refuseIfChangedSinceOpened(Request $request, Asset $asset): void
    {
        $request->validate(['updated_at' => ['nullable', 'date']]);
        if ($this->isApprovalReplay($request) || !$request->filled('updated_at')) {
            return;
        }

        if (Asset::whereKey($asset->id)->lockForUpdate()->first()?->updated_at?->gt($request->date('updated_at'))) {
            throw ValidationException::withMessages(['asset' => 'Someone else saved this asset after you opened it, so nothing was saved. Close this window and open it again to see the new details.']);
        }
    }

    public function update(Request $request, Asset $asset)
    {
        $user = $request->user();
        $this->authorizeAsset($request, (AssetAccess::canDirectly($user, AssetAccess::EDIT) || AssetAccess::sendsOwnPhoto($request)) && AssetAccess::canSeeAsset($user, $asset));
        if ($request->filled('branch')) {
            $this->authorizeAsset($request, AssetAccess::canUseBranch($user, $request->input('branch')), 'You can only move assets within your own branch.');
        }
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'asset_tag' => 'required|string|max:255|unique:assets,asset_tag,' . $asset->id,
            'category' => 'nullable|string|max:255',
            'classification' => 'nullable|string|max:255',
            'department' => 'nullable|string|max:255',
            'branch' => 'nullable|string|max:255',
            'assigned_personnel' => 'nullable|string|max:255',
            'area' => 'nullable|string|max:255',
            'purchase_date' => 'nullable|date',
            'user_id' => 'nullable|exists:users,id',
            'changes_set' => 'nullable|boolean',
            'set_main_id' => 'nullable|integer|exists:assets,id',
            'changes_accountability' => 'nullable|boolean',
            'accountability_type' => 'nullable|required_if_accepted:changes_accountability|in:individual,shared',
            'team_leader_id' => 'nullable|integer|exists:users,id',
            'excluded_user_ids' => 'nullable|array',
            'excluded_user_ids.*' => 'integer',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'supplier_name' => 'nullable|string|max:255',
            'warranty_expiration' => 'nullable|date',
            'deviation' => 'nullable|string|max:255',
            'condition' => 'required|string|max:255',
            'unit_value' => 'nullable|numeric|min:0',
            'qty' => 'nullable|integer|min:1',
            'asset_status' => 'required|string|max:255',
            'model_no' => 'nullable|string|max:255',
            'serial_no' => 'nullable|string|max:255',
            'color' => 'nullable|string|max:255',
            'remarks' => 'nullable|string|max:1000',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);

        if (!$this->isApprovalReplay($request)) {
            BrokenAssetPhotos::check($request, 'image', $asset, $validated['condition']);
        }
        if (strcasecmp($validated['asset_tag'], (string) $asset->asset_tag) !== 0) {
            $this->refuseTakenTag($validated['asset_tag']);
        }

        // The edit form sends the asset's current user_id (for a shared asset, the leader). Only a
        // different value is a change of holder, and that is refused on shared assets.
        $changesHolder = false;
        $newHolderId = null;
        if ($request->has('user_id')) {
            $newHolderId = $request->filled('user_id') ? (int) $request->input('user_id') : null;
            $changesHolder = $newHolderId !== ($asset->user_id ? (int) $asset->user_id : null);
        }

        // The form always sends set_main_id, so it only counts when the user changed it. Null: not in a set.
        $toSet = null;
        if ($request->boolean('changes_set')) {
            $mainId = isset($validated['set_main_id']) ? (int) $validated['set_main_id'] : null;
            if ($mainId !== $asset->setMain()->first()?->id) {
                if ($mainId) {
                    if (!$this->isApprovalReplay($request)) {
                        AssetAccess::assertVisibleIds($user, [$mainId]);
                    }
                    $setMain = Asset::active()->find($mainId);
                    if (!$setMain || $mainId === $asset->id || $setMain->branch !== ($validated['branch'] ?? null) || $setMain->setMain()->exists() || $asset->setParts()->exists()) {
                        return back()->withErrors(['set_main_id' => 'This asset cannot be the main item: it must be in the same branch and not part of another set.']);
                    }
                    // The main item decides the holder.
                    $changesHolder = false;
                    $request->merge(['changes_accountability' => false]);
                }
                $toSet = ['main_id' => $mainId];
            }
        }

        // The form always sends accountability_type, so it only counts when the user changed it (or the shared team).
        $toTeam = null;
        if ($request->boolean('changes_accountability')) {
            $switchesType = $validated['accountability_type'] !== ($asset->accountability_type ?: 'individual');
            if ($validated['accountability_type'] === 'shared') {
                $toTeam = [
                    'type' => 'shared',
                    'team_leader_id' => isset($validated['team_leader_id']) ? (int) $validated['team_leader_id'] : null,
                    // Empty: the list was not loaded, so the people left out before stay out. A form with files leaves out an empty list.
                    'excluded_user_ids' => $request->has('excluded_user_ids') ? $request->input('excluded_user_ids') : [],
                ];
                $changesHolder = $switchesType;
            } elseif ($switchesType && !$newHolderId) {
                return back()->withErrors(['user_id' => 'Choose the employee who is accountable for this asset.']);
            } else {
                $changesHolder = $changesHolder || $switchesType;
            }
        } elseif ($changesHolder && $asset->accountability_type === 'shared') {
            return back()->withErrors(['user_id' => 'This asset has shared accountability. Use the Accountability editor to change holders.']);
        }

        // Only unassigning puts a held asset in storage; a status on its own would leave it stored and still assigned.
        if ($asset->user_id && !$changesHolder && $validated['asset_status'] === 'In Storage' && $asset->asset_status !== 'In Storage') {
            return back()->withErrors(['asset_status' => 'Someone is still accountable for this asset. Unassign it first, and it moves to In Storage by itself.']);
        }

        // The picture of a broken asset is saved with the change, so the asset does not stay Good while a photo waits.
        if ($request->hasFile('image') && !BrokenAssetPhotos::becomesBroken($asset, $validated['condition'])) {
            if (AssetPhotoSubmission::where('asset_id', $asset->id)->where('status', 'pending')->exists()) {
                return back()->withErrors(['image' => 'This asset already has a photo or asset update waiting for IT review.']);
            }

            $this->refuseIfChangedSinceOpened($request, $asset);
            $pendingAsset = clone $asset;
            $pendingAsset->fill(collect($validated)->except('image')->all());
            if (!empty($pendingAsset->purchase_date) && !empty($pendingAsset->warranty_expiration)) {
                $pendingAsset->deviation = round((strtotime($pendingAsset->warranty_expiration) - strtotime($pendingAsset->purchase_date)) / 86400) . ' Days';
            }
            $pendingAsset->total_value = ($pendingAsset->unit_value * $pendingAsset->qty);
            // Only what changed: approving must not put back values that others changed while the photo waited.
            $changes = $pendingAsset->getDirty();
            if ($toTeam || $request->boolean('changes_accountability')) {
                unset($changes['user_id'], $changes['accountability_type']);
                if ($toTeam || $changesHolder) {
                    $changes['_accountability'] = $toTeam ?? ['type' => 'individual', 'user_ids' => array_filter([$newHolderId])];
                }
            }
            if ($toSet) {
                $changes['_set'] = $toSet;
                if ($toSet['main_id']) {
                    unset($changes['user_id'], $changes['accountability_type']);
                }
            }
            $path = $this->stageAssetPhoto($request, $asset->id, 'asset_update', $changes);
            if ($this->approvesOwnPhotos($request)) {
                [, $error] = $this->approveOwnPhotos($request, [$path]);

                return back()->with('success', $error
                    ? 'Your changes and photo were kept in Photo Submissions but are not on the asset yet. '.$error
                    : 'Asset and photo updated successfully.');
            }
            $this->askForPhotoReview($request, (string) $asset->asset_tag);

            return back()->with('success', 'Asset changes and photo were submitted '.self::PHOTO_WAITS.'. Current asset details remain unchanged until the photo is approved in Photo Submissions.');
        }

        // Holder columns are written only by AssetAccountabilityService. Free-text personnel (imported
        // names with no linked user) can still be edited while the asset has no linked holder.
        $except = ['image', 'user_id', 'changes_accountability', 'accountability_type', 'team_leader_id', 'excluded_user_ids', 'changes_set', 'set_main_id'];
        if ($asset->user_id || $changesHolder || $toTeam) {
            $except[] = 'assigned_personnel';
        }
        $asset->fill(collect($validated)->except($except)->all());

        //泙 HANDLE IMAGE UPDATE
        if (!empty($asset->purchase_date) && !empty($asset->warranty_expiration)) {
            $pDate = strtotime($asset->purchase_date);
            $wDate = strtotime($asset->warranty_expiration);
            $diff = round(($wDate - $pDate) / 86400);
            $asset->deviation = $diff . ' Days';
        }

        $asset->total_value = ($asset->unit_value * $asset->qty);
        $movesTeam = $asset->accountability_type === 'shared' && $asset->user_id && $asset->isDirty(['branch', 'department']);

        DB::transaction(function () use ($request, $asset, $changesHolder, $newHolderId, $movesTeam, $toTeam, $toSet) {
            $this->refuseIfChangedSinceOpened($request, $asset);
            if ($toSet) {
                // First, because an asset in a set cannot get another place or holder.
                app(AssetAccountabilityService::class)->removeFromSet([$asset->id]);
            }
            app(BrokenAssetPhotos::class)->keep($asset, $asset->condition, $request->file('image'));
            $asset->save();
            $ctx = AccountabilityContext::fromRequest($request, 'edit');
            if ($toSet && $toSet['main_id']) {
                app(AssetAccountabilityService::class)->addToSet(Asset::findOrFail($toSet['main_id']), [$asset->id], $ctx);
            } elseif ($toTeam) {
                app(AssetAccountabilityService::class)->assignTeam($asset, $toTeam['team_leader_id'], $ctx, $toTeam['excluded_user_ids']);
            } elseif ($changesHolder) {
                app(AssetAccountabilityService::class)->assign($asset, 'individual', $newHolderId ? [$newHolderId] : [], $newHolderId, $ctx);
            } elseif ($movesTeam) {
                app(AssetAccountabilityService::class)->assignTeam($asset, $asset->user_id, $ctx);
            }
        });

        return back()->with('success', 'Asset updated successfully.');
    }

    /** The people a shared asset in this branch and department belongs to, and who may lead them. */
    public function sharedTeam(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::allows($user, AssetAccess::ADD) || AssetAccess::allows($user, AssetAccess::ASSIGN), 403);
        $data = $request->validate(['asset_id' => 'nullable|integer', 'excluded' => 'nullable|array', 'excluded.*' => 'integer']);
        $members = SharedTeam::members((string) $request->query('branch'), (string) $request->query('department'));
        // The form opens without a list: start from the people already left out of this asset.
        $asset = isset($data['asset_id']) && !isset($data['excluded']) ? Asset::find($data['asset_id']) : null;
        $excluded = $asset && AssetAccess::canSeeAsset($user, $asset) ? AssetAccountabilityService::excludedIds($asset) : ($data['excluded'] ?? []);

        return response()->json([
            'members' => $members->map(fn (User $member) => ['id' => $member->id, 'name' => $member->name, 'position' => $member->position?->name]),
            'leader_ids' => SharedTeam::leaders(SharedTeam::staying($members, $excluded))->pluck('id'),
            'fixed_ids' => $fixed = SharedTeam::fixedIds($members),
            'excluded_ids' => $members->pluck('id')->intersect($excluded)->diff($fixed)->values(),
        ]);
    }

    /** One asset as the asset list has it, with the assets of its set, for pages whose own rows hold less. */
    public function details(Asset $asset)
    {
        $user = Auth::user();
        abort_unless(AssetAccess::allows($user, AssetAccess::VIEW_LIST) && AssetAccess::canSeeAsset($user, $asset), 403);

        $main = DB::table('asset_set_items')->where('asset_id', $asset->id)->value('main_asset_id') ?? $asset->id;
        $set = DB::table('asset_set_items')->where('main_asset_id', $main)->pluck('asset_id')->push($main);

        return response()->json(AssetListRows::for(Asset::query()->visibleTo($user)
            ->where(fn ($query) => $query->whereKey($asset->id)->orWhere(fn ($others) => $others->active()->whereIn('assets.id', $set)))));
    }

    /** Accountability history of one asset, newest first. Same visibility as the asset overview. */
    public function accountabilityHistory(Asset $asset)
    {
        $user = Auth::user();
        abort_unless(AssetAccess::allows($user, AssetAccess::VIEW_LIST) && AssetAccess::canSeeAsset($user, $asset), 403);

        $rows = AssetAssignment::with(['assignedBy:id,name', 'requestedBy:id,name', 'releasedBy:id,name', 'acknowledgedBy:id,name'])
            ->where('asset_id', $asset->id)
            ->orderByDesc('assigned_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (AssetAssignment $row) => [
                'id' => $row->id,
                'user_name' => $row->user_name,
                'accountability_type' => $row->accountability_type,
                'is_team_leader' => $row->is_team_leader,
                'assigned_at' => $row->assigned_at?->toIso8601String(),
                'assigned_by' => $row->assignedBy?->name,
                'requested_by' => $row->requestedBy?->name,
                'source' => $row->source,
                'released_at' => $row->released_at?->toIso8601String(),
                'released_by' => $row->releasedBy?->name,
                'release_reason' => $row->release_reason,
                'condition_on_return' => $row->condition_on_return,
                'acknowledged_at' => $row->acknowledged_at?->toIso8601String(),
                'acknowledgment_method' => $row->acknowledgment_method,
            ]);

        $opensTickets = TicketAccess::role($user) !== 'employee';
        $tickets = AssetStaffRequest::with('ticket')
            ->where('asset_id', $asset->id)->whereHas('ticket')->latest('id')->limit(20)->get()
            ->map(fn (AssetStaffRequest $row) => [
                'id' => $row->ticket_id,
                'code' => $row->ticket->ticket_code,
                'subject' => $row->ticket->subject,
                'status' => $row->ticket->status,
                'created_at' => $row->ticket->created_at?->toIso8601String(),
                'can_open' => $opensTickets || (int) $row->ticket->creator_id === (int) $user->id,
            ]);

        return response()->json(['history' => $rows, 'tickets' => $tickets]);
    }

    public function bulkTransfer(Request $request)
    {
        $user = $request->user();
        $this->authorizeAsset($request, AssetAccess::canDirectly($user, AssetAccess::ASSIGN));
        if (!$this->isApprovalReplay($request)) {
            AssetAccess::assertVisibleIds($user, (array) $request->input('ids', []));
        }
        $data = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:assets,id',
            'user_id' => 'nullable|exists:users,id',
            'accountability_type' => 'nullable|in:individual,shared',
            'user_ids' => 'nullable|array',
            'user_ids.*' => 'integer|exists:users,id',
            'team_leader_id' => 'nullable|integer|exists:users,id',
            'excluded_user_ids' => 'nullable|array',
            'excluded_user_ids.*' => 'integer',
            'branch' => 'nullable|string|max:255',
            'department' => 'nullable|string|max:255',
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['user_ids'] ?? [])));
        if (!$ids && !empty($data['user_id'])) $ids = [(int) $data['user_id']];
        $type = $data['accountability_type'] ?? 'individual';
        if ($type === 'individual') $ids = array_slice($ids, 0, 1);
        $leader = !empty($data['team_leader_id']) ? (int) $data['team_leader_id'] : ($type === 'individual' ? ($ids[0] ?? null) : null);

        // The transfer form always sends branch and department, empty when the user picked none.
        // Empty means "keep the asset's current value", not "clear it".
        $location = array_filter([
            'branch' => $data['branch'] ?? null,
            'department' => $data['department'] ?? null,
        ], fn ($value) => filled($value));
        if ($type === 'individual' && !$ids && !$location) {
            throw ValidationException::withMessages(['user_id' => 'Choose a person, a branch or a department.']);
        }
        $service = app(AssetAccountabilityService::class);
        $ctx = AccountabilityContext::fromRequest($request, 'bulk_transfer');

        DB::transaction(function () use ($data, $location, $service, $ctx, $type, $ids, $leader) {
            // Main items first: the rest of their set then already has the new place and holder.
            foreach (Asset::whereIn('id', $data['ids'])->withExists('setMain')->get()->sortBy('set_main_exists') as $asset) {
                unset($asset->set_main_exists);
                if ($location) {
                    $asset->update($location);
                }
                if ($type === 'shared') {
                    $service->assignTeam($asset, $leader, $ctx, $data['excluded_user_ids'] ?? null);
                } elseif ($ids) {
                    $service->assign($asset, $type, $ids, $leader, $ctx);
                } elseif ($asset->accountability_type === 'shared' && $asset->user_id && $asset->wasChanged(['branch', 'department'])) {
                    // No person chosen keeps the holder. A shared asset follows its department, as in an edit.
                    $service->assignTeam($asset, $asset->user_id, $ctx);
                }
            }
        });

        // 🟢 RECORD ACTION TO SYSTEM LOGS
        try {
            $count = count($request->ids);
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Bulk Transfer',
                'module' => 'Accountability Management Module',
                'description' => "Bulk transferred {$count} assets.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
        } catch (\Exception $e) {
            Log::info("Assets bulk transferred by User " . Auth::id() . " - Count: " . count($request->ids));
        }

        return back()->with('success', 'Selected assets transferred successfully.');
    }

    public function unassign(Request $request)
    {
        $this->authorizeAsset($request, AssetAccess::canDirectly($request->user(), AssetAccess::ASSIGN));
        $data = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer', 'exists:assets,id']]);
        if (!$this->isApprovalReplay($request)) {
            AssetAccess::assertVisibleIds($request->user(), $data['ids']);
        }
        $service = app(AssetAccountabilityService::class);
        $ctx = AccountabilityContext::fromRequest($request, 'unassign');
        DB::transaction(function () use ($data, $service, $ctx) {
            foreach (Asset::whereIn('id', $data['ids'])->withExists('setMain')->get()->sortBy('set_main_exists') as $asset) {
                unset($asset->set_main_exists);
                $service->release($asset, 'unassigned', $ctx);
            }
        });
        return back()->with('success', 'Selected assets were unassigned and moved to In Storage.');
    }

    public function syncAccountability(Request $request, Asset $asset)
    {
        $user = $request->user();
        $this->authorizeAsset($request, AssetAccess::canDirectly($user, AssetAccess::ASSIGN) && AssetAccess::canSeeAsset($user, $asset));
        $data = $request->validate([
            'type' => ['required', 'in:individual,shared'],
            'user_ids' => ['array'],
            'user_ids.*' => ['integer', 'exists:users,id'],
            'team_leader_id' => ['nullable', 'integer', 'exists:users,id'],
            'excluded_user_ids' => ['nullable', 'array'],
            'excluded_user_ids.*' => ['integer'],
            'branch' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($request, $asset, $data) {
            $this->refuseIfChangedSinceOpened($request, $asset);
            $asset->update([
                'branch' => $data['branch'] ?? $asset->branch,
                'department' => $data['department'] ?? $asset->department,
                'area' => $data['area'] ?? $asset->area,
            ]);
            $ctx = AccountabilityContext::fromRequest($request, 'editor');
            if ($data['type'] === 'shared') {
                app(AssetAccountabilityService::class)->assignTeam($asset, isset($data['team_leader_id']) ? (int) $data['team_leader_id'] : null, $ctx, $data['excluded_user_ids'] ?? null);
            } else {
                $id = isset($data['user_ids'][0]) ? (int) $data['user_ids'][0] : null;
                app(AssetAccountabilityService::class)->assign($asset, 'individual', $id ? [$id] : [], $id, $ctx);
            }
        });

        return back()->with('success', 'Asset accountability updated.');
    }

    /** In the message of every save that still waits for its photo to be approved. */
    public const PHOTO_WAITS = 'for IT review';

    private function askForPhotoReview(Request $request, string $tags): void
    {
        $sender = User::find($request->attributes->get('asset_change_requested_by')) ?? $request->user();
        AssetChangeApprovalService::notifyApprovers($sender, 'sent an asset photo for review.', $tags, 'photos');
    }

    /** Not while approving someone else's request: that photo is not their own. */
    private function approvesOwnPhotos(Request $request): bool
    {
        return ! $this->isApprovalReplay($request) && AssetAccess::savesOwnPhotos($request->user());
    }

    /** @return array{0: string[], 1: ?string} The tags saved with their photo, and why the rest still waits. */
    private function approveOwnPhotos(Request $request, array $paths): array
    {
        $saved = [];
        foreach (AssetPhotoSubmission::whereIn('temporary_path', $paths)->orderBy('id')->get() as $submission) {
            if ($error = app(AssetPhotoController::class)->approveOwn($submission, $request->user())) {
                return [$saved, $error]; // The rest would most likely fail the same way; they stay pending.
            }
            $saved[] = (string) $submission->fresh()->asset?->asset_tag;
        }

        return [$saved, null];
    }

    private function stageAssetPhoto(Request $request, ?int $assetId, string $type, array $assetData, ?\Illuminate\Http\UploadedFile $file = null): string
    {
        $file ??= $request->file('image');
        $contents = $this->compressedJpeg($file);
        $image = @getimagesizefromstring($contents);
        $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        $extension = $extensions[$image[2] ?? null] ?? strtolower($file->extension() ?: 'jpg');
        $path = 'asset-photos/pending/' . Str::uuid() . '.' . $extension;
        if (!Storage::disk('local')->put($path, $contents)) {
            throw new \RuntimeException('The temporary asset photo could not be stored.');
        }

        try {
            AssetPhotoSubmission::create([
                'asset_id' => $assetId,
                'submission_type' => $type,
                'asset_data' => $assetData,
                'submitted_by' => $request->attributes->get('asset_change_requested_by') ?? $request->user()->id,
                'temporary_path' => $path,
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return $path;
    }

    private function attachDraftAssetData($submissions): void
    {
        $submissions->each(function (AssetPhotoSubmission $submission) {
            if (!$submission->asset && $submission->asset_data) {
                $submission->setRelation('asset', new Asset($submission->asset_data));
            }
        });
    }

    private function compressedJpeg($file): string
    {
        return ImageOptimizer::compressToJpeg($file);
    }
}
