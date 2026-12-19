<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAssetChanges;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetPhotoSubmission;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Supplier;
use App\Models\SystemLog;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Services\AssetBranchLocationService;
use App\Services\AssetDropdownOptionService;
use App\Services\AssetStickerPdfService;
use App\Services\AssetTagGenerator;
use App\Services\ImageOptimizer;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use App\Support\SharedTeam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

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

    public function index()
    {
        $user = Auth::user();
        if (!AssetAccess::allows($user, AssetAccess::VIEW_LIST)) {
            return AssetAccess::canOpenEntry($user)
                ? redirect()->route('admin.assets.entry')
                : redirect()->route('staff.assets.index');
        }

        // Pickers never offer disabled employees, and need only these fields.
        $users = User::notDisabled()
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

        $assets = Asset::active()
            ->visibleTo($user)
            ->with([
                'user' => fn ($query) => $query->without('role')->select(['id', 'name']),
                'accountableUsers' => fn ($query) => $query->without('role')->select(['users.id', 'users.name']),
                'openAssignments' => fn ($query) => $query->select([
                    'id', 'asset_id', 'user_id', 'user_name', 'source', 'released_at',
                    'acknowledged_at', 'is_team_leader',
                ]),
                'openAssignments.user' => fn ($query) => $query->without('role')->select(['users.id', 'users.status']),
            ])
            ->latest()
            ->get()
            ->each(function (Asset $asset) {
                $asset->user?->makeHidden(['has_password', 'has_global_access']);
                $asset->accountableUsers->each(
                    fn (User $employee) => $employee->makeHidden(['has_password', 'has_global_access'])
                );

                // Acknowledgment badge: null (no holder), acknowledged, pending, or mixed (shared, some pending).
                $rows = $asset->openAssignments;
                $pending = $rows->filter(fn ($row) => $row->isPendingAcknowledgment());
                $asset->setAttribute('acknowledgment_status', $rows->isEmpty() ? null
                    : ($pending->isEmpty() ? 'acknowledged' : ($pending->count() === $rows->count() ? 'pending' : 'mixed')));
                $asset->setAttribute('pending_assignment_ids', $pending->pluck('id')->values()->all());
                // Clearance view: holders whose account is disabled, and shared assets left without an active leader.
                $disabled = $rows->filter(fn ($row) => $row->user?->status === 'Disabled');
                $asset->setAttribute('disabled_holders', $disabled->pluck('user_name')->values()->all());
                $asset->setAttribute('needs_new_leader', $asset->accountability_type === 'shared' && $rows->isNotEmpty()
                    && !$rows->contains(fn ($row) => $row->is_team_leader && $row->user?->status !== 'Disabled'));
                $asset->unsetRelation('openAssignments');
            });

        return Inertia::render('Admin/Assets', [
            'assets' => $assets,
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

        // Pickers (accountability editor, bulk transfer, edit form) never offer disabled employees.
        $users = User::notDisabled()->with(['department', 'position', 'branch', 'branches'])->orderBy('name')->get();
        $assets = Asset::select('id', 'name', 'asset_tag', 'image_path', 'branch')
            ->visibleTo($user)
            ->withExists([
                'photoSubmissions as has_pending_photo' => fn ($query) => $query->where('status', 'pending'),
                'photoSubmissions as has_approved_photo' => fn ($query) => $query
                    ->where('status', 'approved')
                    ->whereNotNull('onedrive_item_id'),
            ])
            ->orderBy('asset_tag')
            ->get()
            ->each(function (Asset $asset) {
                $asset->setAttribute('has_pending_photo', (bool) $asset->has_pending_photo);
                $asset->setAttribute('has_approved_photo', (bool) $asset->has_approved_photo);
            });

        return Inertia::render('Admin/AssetEntry', [
            // Entry-only roles can submit photos for any existing asset, but do
            // not receive the full asset-management record creation privileges.
            'assets' => $assets,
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

    /** Excel masterlist (Asset Roll layout) for the assets the user is looking at; ids come from the overview table. */
    public function exportExcel(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::allows($user, AssetAccess::EXPORT), 403);
        $ids = collect($request->input('ids', []))->map(fn ($id) => (int) $id)->filter()->unique()->values();
        abort_if($ids->isEmpty(), 422, 'No assets were selected for the export.');
        // Only rows from the list the user can see.
        AssetAccess::assertVisibleIds($user, $ids);

        $assets = Asset::with(['user', 'supplier', 'accountableUsers', 'photoSubmissions'])
            ->whereIn('id', $ids)
            ->get()
            ->sort(fn ($a, $b) => strnatcasecmp((string) $a->asset_tag, (string) $b->asset_tag))
            ->values();

        try {
            SystemLog::create(['user_id' => Auth::id(), 'action' => 'Export', 'module' => 'Asset Management Module', 'description' => 'Exported '.$assets->count().' asset(s) to the Excel masterlist.', 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        } catch (\Throwable $e) {
            Log::info('Asset Excel export by user '.Auth::id());
        }

        return app(\App\Services\AssetMasterlistWorkbook::class)->download($assets, 'asset-masterlist-'.now()->format('Y-m-d').'.xlsx');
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

    public function stickers()
    {
        abort_unless(\App\Support\AssetAccess::canPrintAssetStickers(Auth::user()), 403);

        return Inertia::render('Admin/AssetStickers', [
            'assets' => Asset::select(['id', 'name', 'asset_tag', 'branch', 'department'])
                ->visibleTo(Auth::user())
                ->orderBy('asset_tag')
                ->get(),
        ]);
    }

    public function stickerPdf(Request $request, AssetStickerPdfService $stickerPdf)
    {
        abort_unless(\App\Support\AssetAccess::canPrintAssetStickers(Auth::user()), 403);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:assets,id'],
        ]);
        AssetAccess::assertVisibleIds(Auth::user(), $validated['ids']);

        $assets = Asset::select(['id', 'name', 'asset_tag', 'image_path', 'qr_code'])
            ->whereIn('id', $validated['ids'])
            ->orderBy('asset_tag')
            ->get();

        $assets->each(function (Asset $asset) {
            $asset->public_image_url = filled($asset->image_path)
                ? $this->stickerQrUrl($asset)
                : null;
        });

        return response($stickerPdf->render($assets), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="asset-stickers.pdf"',
        ]);
    }

    public function sticker(Request $request, Asset $asset, AssetStickerPdfService $pdfService)
    {
        abort_unless(AssetAccess::canPrintAssetStickers($request->user()), 403);
        abort_unless(AssetAccess::canSeeAsset($request->user(), $asset), 403);
        abort_if(blank($asset->image_path), 404, 'This asset does not have an image linked yet.');

        $asset->public_image_url = $this->stickerQrUrl($asset);
        $pdf = $pdfService->render([$asset]);
        $safeTag = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $asset->asset_tag) ?: 'asset-'.$asset->id;

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="asset-sticker-'.$safeTag.'.pdf"',
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeAsset($request, AssetAccess::canDirectly($request->user(), AssetAccess::ADD));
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
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120', //泙 Validates image
        ], ['qty.max' => 'You can add at most 50 assets at a time.']);

        // Quantity 1 creates one asset. Quantity 2 or more creates that many separate assets (qty 1 each) with
        // consecutive tags (GH-00456, GH-00457). Name and the other shared details are copied; serial, model, color,
        // remarks, condition and the photo can differ per unit (submitted as units[i]).
        $count = max(1, (int) ($validated['qty'] ?? 1));
        $units = $validated['units'] ?? [];
        $type = $validated['accountability_type'] ?? 'individual';
        $userIds = array_values(array_unique(array_map('intval', $validated['user_ids'] ?? [])));
        $leaderId = null;
        if ($type === 'shared') {
            // The whole team, whatever the form sent. Checked here too, so a photo submission fails now and not at review.
            $team = SharedTeam::members($validated['branch'] ?? null, $validated['department'] ?? null);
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
        ];
        $shared = collect($validated)->except(['image', 'units', 'asset_tag', 'qty', 'user_ids', 'team_leader_id', 'user_id', 'accountability_type'])->all();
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
        }
        $typedTag = trim((string) ($validated['asset_tag'] ?? ''));

        if ($count === 1 && $typedTag !== '') {
            $tags = [$typedTag];
        } else {
            $branchCode = AssetTagGenerator::codeForBranch($validated['branch'] ?? null);
            if (! $branchCode) {
                return back()->withErrors(['asset_tag' => 'Choose Greenhills, Makati or Alabang as the branch so asset tags can be generated.']);
            }
            $generator = app(AssetTagGenerator::class);
            $tags = $count === 1 ? [$generator->next($branchCode)] : $generator->nextMany($branchCode, $count);
        }

        $deviation = null;
        if (! empty($shared['purchase_date']) && ! empty($shared['warranty_expiration'])) {
            $deviation = round((strtotime($shared['warranty_expiration']) - strtotime($shared['purchase_date'])) / 86400).' Days';
        }

        $pendingTags = AssetPhotoSubmission::where('submission_type', 'new_asset')->where('status', 'pending')->get()
            ->map(fn ($submission) => strtolower((string) ($submission->asset_data['asset_tag'] ?? '')))->all();

        $saved = [];
        $staged = [];
        DB::transaction(function () use ($request, $count, $units, $shared, $tags, $deviation, $pendingTags, $accountability, $stagedHolder, &$saved, &$staged) {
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
                    if (in_array(strtolower($tag), $pendingTags, true)) {
                        throw ValidationException::withMessages(['asset_tag' => "Asset tag {$tag} is already waiting for IT approval."]);
                    }
                    $assetData = array_merge($asset->getAttributes(), $stagedHolder);
                    $assetData['_accountability'] = $accountability;
                    $this->stageAssetPhoto($request, null, 'new_asset', $assetData, $file);
                    $staged[] = $tag;
                } else {
                    $asset->save();
                    $this->syncCreatedAssetAccountability($asset, $accountability);
                    $saved[] = $tag;
                }
            }
        });

        $message = count($saved) === 1 && ! $staged
            ? 'Asset created successfully with tag '.$saved[0].'.'
            : ($saved ? count($saved).' asset(s) created: '.implode(', ', $saved).'. ' : '');
        if ($staged) {
            $message .= 'Submitted for IT review with photo: '.implode(', ', $staged).'. They will appear after approval.';
        }

        return back()->with('success', trim($message));
    }

    private function syncCreatedAssetAccountability(Asset $asset, array $accountability): void
    {
        $ctx = AccountabilityContext::fromRequest(request(), 'create');
        if ($accountability['type'] === 'shared') {
            app(AssetAccountabilityService::class)->assignTeam($asset, $accountability['team_leader_id'], $ctx);
        } elseif ($userId = $accountability['user_ids'][0] ?? null) {
            app(AssetAccountabilityService::class)->assign($asset, 'individual', [$userId], $userId, $ctx);
        }
        // Individual with no employee: the asset keeps the status from the form, so there is nothing to assign.
    }

public function update(Request $request, Asset $asset)
    {
        $user = $request->user();
        $this->authorizeAsset($request, AssetAccess::canDirectly($user, AssetAccess::EDIT) && AssetAccess::canSeeAsset($user, $asset));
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

        // The edit form sends the asset's current user_id (for a shared asset, the leader). Only a
        // different value is a change of holder, and that is refused on shared assets.
        $changesHolder = false;
        $newHolderId = null;
        if ($request->has('user_id')) {
            $newHolderId = $request->filled('user_id') ? (int) $request->input('user_id') : null;
            $changesHolder = $newHolderId !== ($asset->user_id ? (int) $asset->user_id : null);
        }
        if ($changesHolder && $asset->accountability_type === 'shared') {
            return back()->withErrors(['user_id' => 'This asset has shared accountability. Use the Accountability editor to change holders.']);
        }

        // Only unassigning puts a held asset in storage; a status on its own would leave it stored and still assigned.
        if ($asset->user_id && !$changesHolder && $validated['asset_status'] === 'In Storage' && $asset->asset_status !== 'In Storage') {
            return back()->withErrors(['asset_status' => 'Someone is still accountable for this asset. Unassign it first, and it moves to In Storage by itself.']);
        }

        if ($request->hasFile('image')) {
            if (AssetPhotoSubmission::where('asset_id', $asset->id)->where('status', 'pending')->exists()) {
                return back()->withErrors(['image' => 'This asset already has a photo or asset update waiting for IT review.']);
            }

            $pendingAsset = clone $asset;
            $pendingAsset->fill(collect($validated)->except('image')->all());
            if (!empty($pendingAsset->purchase_date) && !empty($pendingAsset->warranty_expiration)) {
                $pendingAsset->deviation = round((strtotime($pendingAsset->warranty_expiration) - strtotime($pendingAsset->purchase_date)) / 86400) . ' Days';
            }
            $pendingAsset->total_value = ($pendingAsset->unit_value * $pendingAsset->qty);
            // Only what changed: approving must not put back values that others changed while the photo waited.
            $this->stageAssetPhoto($request, $asset->id, 'asset_update', $pendingAsset->getDirty());

            return back()->with('success', 'Asset changes and photo were submitted for IT review. Current asset details remain unchanged until approval.');
        }

        // Holder columns are written only by AssetAccountabilityService. Free-text personnel (imported
        // names with no linked user) can still be edited while the asset has no linked holder.
        $except = ['image', 'user_id', 'accountability_type'];
        if ($asset->user_id || $changesHolder) {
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

        DB::transaction(function () use ($request, $asset, $changesHolder, $newHolderId, $movesTeam) {
            $asset->save();
            $ctx = AccountabilityContext::fromRequest($request, 'edit');
            if ($changesHolder) {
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
        $members = SharedTeam::members((string) $request->query('branch'), (string) $request->query('department'));

        return response()->json([
            'members' => $members->map(fn (User $member) => ['id' => $member->id, 'name' => $member->name, 'position' => $member->position?->name]),
            'leader_ids' => SharedTeam::leaders($members)->pluck('id'),
        ]);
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

        return response()->json(['history' => $rows]);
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
        $service = app(AssetAccountabilityService::class);
        $ctx = AccountabilityContext::fromRequest($request, 'bulk_transfer');

        DB::transaction(function () use ($data, $location, $service, $ctx, $type, $ids, $leader) {
            foreach (Asset::whereIn('id', $data['ids'])->get() as $asset) {
                if ($location) {
                    $asset->update($location);
                }
                $type === 'shared'
                    ? $service->assignTeam($asset, $leader, $ctx)
                    : $service->assign($asset, $type, $ids, $leader, $ctx);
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
            foreach (Asset::whereIn('id', $data['ids'])->get() as $asset) {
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
            'branch' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($request, $asset, $data) {
            $asset->update([
                'branch' => $data['branch'] ?? $asset->branch,
                'department' => $data['department'] ?? $asset->department,
                'area' => $data['area'] ?? $asset->area,
            ]);
            $ctx = AccountabilityContext::fromRequest($request, 'editor');
            if ($data['type'] === 'shared') {
                app(AssetAccountabilityService::class)->assignTeam($asset, isset($data['team_leader_id']) ? (int) $data['team_leader_id'] : null, $ctx);
            } else {
                $id = isset($data['user_ids'][0]) ? (int) $data['user_ids'][0] : null;
                app(AssetAccountabilityService::class)->assign($asset, 'individual', $id ? [$id] : [], $id, $ctx);
            }
        });

        return back()->with('success', 'Asset accountability updated.');
    }

    /**
     * Link printed in a sticker QR code: <APP_URL>/a/<permanent code>. It survives edits, transfers,
     * archive + restore and APP_KEY changes; only a change of APP_URL (the domain) needs a reprint.
     * Built from APP_URL, not from the address the printing browser used: a sticker printed while browsing
     * http://localhost would send phones to their own "localhost". APP_URL must be an address phones can
     * reach (this PC's Wi-Fi IP while testing, the real domain once deployed).
     */
    private function stickerQrUrl(Asset $asset): string
    {
        if (blank($asset->qr_code)) {
            // Safety net for rows created without model events (e.g. raw inserts).
            $asset->qr_code = \App\Support\AssetQrCode::generate();
            Asset::whereKey($asset->id)->whereNull('qr_code')->update(['qr_code' => $asset->qr_code]);
            $asset->qr_code = Asset::whereKey($asset->id)->value('qr_code') ?? $asset->qr_code;
        }

        $appUrl = rtrim((string) config('app.url'), '/');
        if ($appUrl === '') {
            return route('assets.qr', ['code' => $asset->qr_code]);
        }

        // Scheme, host and port all come from APP_URL (an https domain stays https even if printed over http).
        return $appUrl.route('assets.qr', ['code' => $asset->qr_code], false);
    }

    // 🟢 FIXED: Export function rewritten to avoid closure scope issues, match React headers, and fix Excel '#' dates
    public function export(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::allows($user, AssetAccess::EXPORT), 403);

        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Export',
                'module' => 'Asset Management Module',
                'description' => "Exported Asset records to CSV.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
        } catch (\Exception $e) {
            Log::info("Asset records exported by User " . Auth::id());
        }

        $assets = Asset::visibleTo($user)->with(['user', 'supplier', 'photoSubmissions'])->latest()->get();
        $fileName = "assets_records_export_" . date('Y-m-d') . ".csv";

        $headers = [
            "Content-type"        => "text/csv",
            "Content-Disposition" => "attachment; filename=$fileName",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ];

        return response()->streamDownload(function() use ($assets) {
            $file = fopen('php://output', 'w');
            // Write UTF-8 BOM so Excel opens it properly
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

            // Headers exactly matching Assets.jsx
            fputcsv($file, [
                'Asset Name', 'Asset Tag', 'Serial No.', 'Model No.', 'Color', 
                'Category', 'Status', 'Condition', 'Assigned Personnel', 
                'Department', 'Branch', 'Area', 'Supplier', 'Purchased Date', 
                'Warranty Exp.', 'Depreciation (Months)', 'Qty', 'Unit Value', 'Total Value',
                'Acc. Depreciation', 'Current Book Value', 'Photo Link'
            ]);

            foreach ($assets as $asset) {
                $personnelName = $asset->user ? $asset->user->name : ($asset->assigned_personnel ?: '-');
                
                $branchName = '-';
                if ($asset->branch) {
                    if (is_string($asset->branch) && str_starts_with($asset->branch, '{')) {
                        $decoded = json_decode($asset->branch);
                        $branchName = $decoded->name ?? $asset->branch;
                    } else {
                        $branchName = is_object($asset->branch) ? ($asset->branch->name ?? '') : $asset->branch;
                    }
                }

                // Format Dates (fixes Excel '#')
                $pDateStr = $asset->purchase_date ? date('M d, Y', strtotime($asset->purchase_date)) : '-';
                $wDateStr = $asset->warranty_expiration ? date('M d, Y', strtotime($asset->warranty_expiration)) : '-';

                // Calculate Depreciation Months
                $monthsStr = '-';
                if ($asset->purchase_date) {
                    $pTime = strtotime($asset->purchase_date);
                    if ($pTime) {
                        $diffDays = floor((time() - $pTime) / 86400);
                        $months = round($diffDays / 30.44);
                        $monthsStr = max(0, $months) . ' Months';
                    }
                }

                // Calculate Financials
                $qty = $asset->qty ?? 1;
                $unitValue = $asset->unit_value ?? 0;
                $originalValue = $asset->total_value ?? ($unitValue * $qty);
                $accumulated = 0;
                $current = $originalValue;

                if ($asset->purchase_date && $originalValue > 0) {
                    $pTime = strtotime($asset->purchase_date);
                    if ($pTime) {
                        $pYear = (int)date('Y', $pTime);
                        $pMonth = (int)date('n', $pTime);
                        $pDay = (int)date('j', $pTime);
                        
                        $tYear = (int)date('Y');
                        $tMonth = (int)date('n');
                        $tDay = (int)date('j');

                        $monthsAlive = (($tYear - $pYear) * 12) + ($tMonth - $pMonth);
                        if ($tDay < $pDay) {
                            $monthsAlive--;
                        }
                        $monthsAlive = max(0, $monthsAlive);

                        $depreciationRatio = min($monthsAlive / 60, 1); // 60 months (5 years)
                        $accumulated = $originalValue * $depreciationRatio;
                        $current = $originalValue - $accumulated;
                    }
                }

                fputcsv($file, [
                    $asset->name ?? '-',
                    $asset->asset_tag ?? '-',
                    $asset->serial_no ?: '-',
                    $asset->model_no ?: '-',
                    $asset->color ?: '-',
                    $asset->category ?: '-',
                    $asset->asset_status ?: 'New',
                    $asset->condition ?: 'Good',
                    $personnelName,
                    $asset->department ?: '-',
                    $branchName,
                    $asset->area ?: '-',
                    $asset->supplier_name ?: '-',
                    $pDateStr,
                    $wDateStr,
                    $monthsStr, 
                    $qty,
                    $unitValue,
                    $originalValue,
                    number_format($accumulated, 2, '.', ''),
                    number_format($current, 2, '.', ''),
                    $this->assetPhotoLink($asset)
                ]);
            }
            fclose($file);
        }, $fileName, $headers);
    }

    public function pdf(Request $request)
    {
        $user = $request->user();
        $ids = collect($request->input('ids', []))->map(fn ($id) => (int) $id)->filter()->unique()->values();
        abort_if($ids->isEmpty(), 422, 'No assets were selected for the PDF.');
        // Assets in the user's list scope, or assets the user is accountable for (My Assets).
        $ownIds = Asset::whereIn('id', $ids)
            ->where(fn ($query) => $query->where('user_id', $user->id)
                ->orWhereHas('accountableUsers', fn ($people) => $people->where('users.id', $user->id)))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $allowedIds = array_unique(array_merge($ownIds, AssetAccess::visibleIds($user, $ids)));
        abort_if(count($allowedIds) !== $ids->count(), 403, 'One or more selected assets are outside your branch or team.');

        $assets = Asset::with(['user.department', 'user.branch', 'user.branches', 'accountableUsers.department', 'accountableUsers.branch', 'accountableUsers.branches'])
            ->whereIn('id', $ids)
            ->get()
            ->sort(fn ($a, $b) => strnatcasecmp((string) $a->asset_tag, (string) $b->asset_tag))
            ->values();

        // Group by accountable employee: asset_user pivot rows, plus assets.user_id when it has no pivot row.
        $employees = [];
        $unassigned = collect();
        foreach ($assets as $asset) {
            $people = $asset->accountableUsers->keyBy('id');
            if ($asset->user && ! $people->has($asset->user->id)) {
                $people->put($asset->user->id, $asset->user);
            }
            if ($people->isEmpty()) {
                $unassigned->push($asset);

                continue;
            }
            foreach ($people as $person) {
                $type = $person->pivot?->accountability_type ?? $asset->accountability_type ?? 'individual';
                $employees[$person->id] ??= ['user' => $person, 'personal' => collect(), 'shared' => collect(), 'lead' => []];
                $employees[$person->id][$type === 'shared' ? 'shared' : 'personal']->push($asset);
                if ($person->pivot?->is_team_leader) {
                    $employees[$person->id]['lead'][$asset->id] = true;
                }
            }
        }

        // Open history rows per employee, for "date issued" and each asset's acknowledgment line.
        $openRows = AssetAssignment::open()
            ->whereIn('asset_id', $assets->pluck('id'))
            ->get()
            ->groupBy('user_id');

        $forms = collect($employees)
            ->map(function ($form) use ($openRows) {
                // Shared assets this employee leads come first; tag order is otherwise kept.
                $form['shared'] = $form['shared']->sortBy(fn ($asset) => isset($form['lead'][$asset->id]) ? 0 : 1)->values();
                $form['assignments'] = ($openRows[$form['user']->id] ?? collect())->keyBy('asset_id');

                return $form;
            })
            ->sortBy(fn ($form) => mb_strtolower((string) $form['user']->name))
            ->values();

        $pdf = app(\App\Services\AssetAccountabilityFormPdfService::class)->render($forms, $unassigned);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="asset-accountability-forms-'.now()->format('Ymd').'.pdf"',
        ]);
    }

    // 🟢 FIXED: Required functions to catch the 500 error from the React interface background logs
    public function logExport(Request $request)
    {
        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Export',
                'module' => 'Asset Management Module',
                'description' => "Exported Asset records to CSV (Frontend Trigger).",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
            return back();
        } catch (\Exception $e) {
            Log::error("Failed to log asset export: " . $e->getMessage());
            return back();
        }
    }

    private function stageAssetPhoto(Request $request, ?int $assetId, string $type, array $assetData, ?\Illuminate\Http\UploadedFile $file = null): void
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
                'submitted_by' => $request->user()->id,
                'temporary_path' => $path,
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
    }

    private function assetPhotoLink(Asset $asset): string
    {
        $approved = $asset->photoSubmissions
            ->where('status', 'approved')
            ->whereNotNull('onedrive_item_id')
            ->sortByDesc('reviewed_at')
            ->first();
        if ($approved) return route('assets.photo.show', $asset->id);
        if (empty($asset->image_path)) return '-';
        if (str_starts_with($asset->image_path, '/')) return url($asset->image_path);
        if (preg_match('/^https?:\/\//i', $asset->image_path)) return $asset->image_path;

        return Storage::disk('public')->url($asset->image_path);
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
