<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Branch;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AssetBranchLocationService;
use App\Services\AssetTagGenerator;
use App\Services\AssetDropdownOptionService;
use App\Services\AssetStickerPdfService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage; // 泙 CRITICAL: Required for saving images
use Illuminate\Support\Facades\URL;
use App\Models\Department; // Make sure this is imported
use App\Models\SystemLog;   // 🟢 Added for tracking
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\AssetImportBatch;
use App\Models\AssetImportItem;
use App\Exports\AssetTemplateExport;
use App\Exports\ArchivedAssetsExport;
use App\Models\ArchivedAsset;
use App\Models\AssetAssignment;
use App\Models\AssetPhotoSubmission;
use App\Services\AssetArchiver;
use App\Services\OneDriveAssetPhotoService;
use App\Support\AssetAccess;
use App\Support\SharedTeam;
use App\Support\AssetAudit;
use App\Support\AssetImportHeaderMatcher;
use App\Support\AssetImportWorksheetSelector;
use App\Support\ImportedPersonnelMatcher;
use Illuminate\Support\Str;
use App\Services\AccountabilityPdfService;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use App\Services\ImageOptimizer;
use Illuminate\Validation\ValidationException;

class AssetController extends Controller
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
        $leaderUserIds = $users
            ->filter(fn ($employee) => preg_match('/(team leader|(?:^|\s)tl(?:\s|$)|supervisor|manager|head|director|chief|president)/i', $employee->position?->name ?? ''))
            ->pluck('id')
            ->values()
            ->all();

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
            'leaderUserIds' => $leaderUserIds,
            'branches' => $this->branchOptions($user),
            'departments' => Department::all(),
            'assetOptions' => app(AssetDropdownOptionService::class)->forForms(),
            'canArchiveAssets' => AssetAccess::allows($user, AssetAccess::ARCHIVE),
            'access' => AssetAccess::capabilities($user),
        ]);
    }

    public function archived()
    {
        $user = Auth::user();
        abort_unless(AssetAccess::canViewArchived($user), 403, 'Only executives and the IT Supervisor can view every archived asset.');

        return Inertia::render('Admin/ArchivedAssets', [
            'assets' => ArchivedAsset::query()
                ->with(['user', 'supplier', 'archiver:id,name', 'archiveRequester:id,name'])
                ->latest('archived_at')
                ->get()
                ->each(fn (ArchivedAsset $asset) => $asset->setAttribute(
                    'proof_url',
                    $asset->archive_proof_path ? route('admin.assets.archived.proof', $asset) : null
                )),
            'canRestore' => AssetAccess::canDirectly($user, AssetAccess::RESTORE),
        ]);
    }

    public function exportArchivedAssets()
    {
        abort_unless(AssetAccess::canViewArchived(Auth::user()), 403, 'Only executives and the IT Supervisor can export archived assets.');

        return Excel::download(new ArchivedAssetsExport(), 'archived_assets.xlsx');
    }

    /** The photo of the broken asset taken when it was archived. */
    public function archivedProof(Request $request, ArchivedAsset $archivedAsset)
    {
        $user = $request->user();
        abort_unless(
            AssetAccess::canViewArchived($user)
                || (int) $archivedAsset->archived_by === (int) $user->id
                || (int) $archivedAsset->archive_requested_by === (int) $user->id,
            403
        );
        $path = (string) $archivedAsset->archive_proof_path;
        if ($path !== '' && Storage::disk('local')->exists($path)) {
            return response()->file(Storage::disk('local')->path($path));
        }

        abort_unless(filled($archivedAsset->archive_proof_onedrive_item_id), 404);
        $file = app(OneDriveAssetPhotoService::class)->download($archivedAsset->archive_proof_onedrive_item_id);
        $contentType = strtolower(trim(explode(';', $file['content_type'])[0]));
        abort_unless(in_array($contentType, ['image/jpeg', 'image/png', 'image/webp'], true), 502, 'OneDrive returned an unsupported archive proof image.');

        return response($file['contents'], 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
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
        $leaderUserIds = $users
            ->filter(fn ($employee) => preg_match('/(team leader|(?:^|\s)tl(?:\s|$)|supervisor|manager|head|director|chief|president)/i', $employee->position?->name ?? ''))
            ->pluck('id')
            ->values()
            ->all();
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
            'leaderUserIds' => $leaderUserIds,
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

    private const PROOF_HELD_NOTE = ' OneDrive cannot be reached, so the photo is kept here and will upload by itself later.';

    /** Archive, never delete. A photo of the broken asset is required every time. */
    public function archive(Request $request, Asset $asset)
    {
        $user = $request->user();
        $this->authorizeAsset(
            $request,
            AssetAccess::canDirectly($user, AssetAccess::ARCHIVE) && AssetAccess::canSeeAsset($user, $asset),
            'You cannot archive this asset directly.'
        );
        $request->validate(
            ['proof_photo' => AssetArchiver::PROOF_RULES],
            ['proof_photo.required' => 'Add a photo of the asset before archiving it.']
        );

        $archiver = app(AssetArchiver::class);
        $proofAssetTag = $asset->asset_tag;
        $proofAssetBranch = $asset->branch;
        $proofPath = $archiver->storeProof($request->file('proof_photo'));
        try {
            $proofUpload = $archiver->uploadProof($asset, $proofPath);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($proofPath);
            Log::warning('Asset archive proof could not be saved to OneDrive.', [
                'asset_id' => $asset->id,
                'exception' => $exception->getMessage(),
            ]);

            return back()->withErrors(['proof_photo' => 'The proof photo could not be saved to OneDrive. The asset was not archived.']);
        }

        try {
            DB::transaction(function () use ($asset, $archiver, $proofPath, $proofUpload, $request, $proofAssetTag, $proofAssetBranch) {
                $asset = Asset::query()->lockForUpdate()->findOrFail($asset->id);
                abort_if($asset->archived_at, 404);
                abort_if(
                    $asset->asset_tag !== $proofAssetTag || $asset->branch !== $proofAssetBranch,
                    409,
                    'The asset branch or tag changed while its archive proof was being uploaded. Please retry.'
                );

                $archiver->archive(
                    $asset,
                    Auth::id(),
                    $proofPath,
                    AssetArchiver::REASON_ARCHIVED,
                    $request->attributes->get('asset_change_requested_by'),
                    $proofUpload
                );
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($proofPath);
            $archiver->deleteProofUpload($proofUpload);
            throw $exception;
        }

        return back()->with('success', 'Asset moved to Archived Assets.'.(($proofUpload['held'] ?? false) ? self::PROOF_HELD_NOTE : ''));
    }

    public function restore(Request $request, ArchivedAsset $archivedAsset)
    {
        $this->authorizeAsset(
            $request,
            AssetAccess::canDirectly($request->user(), AssetAccess::RESTORE),
            'Only the IT Supervisor and the EVP can restore archived assets.'
        );

        DB::transaction(function () use ($archivedAsset) {
            $archivedAsset = ArchivedAsset::query()->lockForUpdate()->findOrFail($archivedAsset->id);
            abort_if(
                Asset::where('asset_tag', $archivedAsset->asset_tag)->exists(),
                409,
                'An active asset already uses this asset tag. Resolve the duplicate before restoring.'
            );

            $attributes = $archivedAsset->getAttributes();
            unset(
                $attributes['id'],
                $attributes['source_asset_id'],
                $attributes['archived_at'],
                $attributes['updated_at'],
                $attributes['accountability_snapshot'],
                $attributes['photo_submissions_snapshot'],
                $attributes['import_item_ids_snapshot'],
                $attributes['archived_by'],
                $attributes['archive_requested_by'],
                $attributes['archive_reason'],
                $attributes['archive_proof_path'],
                $attributes['archive_proof_onedrive_item_id'],
                $attributes['archive_proof_onedrive_url']
            );

            $holders = $this->archivedHolders($archivedAsset);
            if ($holders['ids']) {
                // Written by AssetAccountabilityService below.
                unset($attributes['user_id'], $attributes['assigned_personnel'], $attributes['accountability_type']);
            } elseif (!empty($attributes['user_id']) && !User::whereKey($attributes['user_id'])->exists()) {
                $attributes['user_id'] = null;
            }

            $asset = new Asset();
            $asset->forceFill($attributes);
            $asset->save();

            $this->restoreArchivedAssetRelationships($archivedAsset, $asset);

            // Restore creates a new asset id. Move this asset's history rows to it (matched on the old
            // id and the tag, in case the old id was reused).
            AssetAssignment::where('asset_id', $archivedAsset->source_asset_id)
                ->where('asset_tag', $archivedAsset->asset_tag)
                ->update(['asset_id' => $asset->id]);

            if ($holders['ids']) {
                app(AssetAccountabilityService::class)->assign(
                    $asset,
                    $holders['type'],
                    $holders['ids'],
                    $holders['leader'],
                    AccountabilityContext::fromRequest(request(), 'restore')
                );
            }
            $archivedAsset->delete();
        });

        $requestedBy = $request->attributes->get('asset_change_requested_by');
        AssetAudit::log(
            'Restore',
            "Restored archived asset {$archivedAsset->asset_tag} ({$archivedAsset->name})".($requestedBy ? " requested by user #{$requestedBy}" : '').'.'
        );
        // A photo still waiting for OneDrive stays; assets:upload-held-proofs removes it after the upload.
        if ($archivedAsset->archive_proof_path
            && !DB::table('held_archive_proofs')->where('proof_path', $archivedAsset->archive_proof_path)->exists()) {
            Storage::disk('local')->delete($archivedAsset->archive_proof_path);
        }

        return back()->with('success', 'Asset restored to the overview.');
    }

    /**
     * Holders to give back on restore: the archived asset_user rows, or for older rows with only a
     * linked user, that user as personal.
     *
     * @return array{type: string, ids: list<int>, leader: ?int}
     */
    private function archivedHolders(ArchivedAsset $archivedAsset): array
    {
        $rows = collect($archivedAsset->accountability_snapshot ?? []);
        if ($rows->isEmpty()) {
            $userId = $archivedAsset->user_id ? (int) $archivedAsset->user_id : null;
            $exists = $userId && User::whereKey($userId)->exists();

            return ['type' => 'individual', 'ids' => $exists ? [$userId] : [], 'leader' => $exists ? $userId : null];
        }

        $type = $rows->contains(fn ($row) => ($row['accountability_type'] ?? null) === 'shared') ? 'shared' : 'individual';
        $ids = $rows->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $leader = $type === 'shared'
            ? (int) ($rows->first(fn ($row) => !empty($row['is_team_leader']))['user_id'] ?? 0) ?: null
            : ($ids[0] ?? null);
        if ($type === 'individual') {
            $ids = array_slice($ids, 0, 1);
        }

        return ['type' => $type, 'ids' => $ids, 'leader' => $leader];
    }

    private function restoreArchivedAssetRelationships(ArchivedAsset $archivedAsset, Asset $asset): void
    {
        $accountability = $archivedAsset->accountability_snapshot ?? [];
        $photoSubmissions = $archivedAsset->photo_submissions_snapshot ?? [];
        $userIds = collect($accountability)
            ->pluck('user_id')
            ->merge(collect($photoSubmissions)->pluck('submitted_by'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($userIds->isNotEmpty()) {
            $existingUserIds = DB::table('users')
                ->whereIn('id', $userIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id);
            abort_if(
                $userIds->diff($existingUserIds)->isNotEmpty(),
                409,
                'A linked user account no longer exists. Restore that account before restoring this asset.'
            );
        }

        foreach ($photoSubmissions as $row) {
            unset($row['id']);
            $row['asset_id'] = $asset->id;
            if (! empty($row['reviewed_by']) && ! DB::table('users')->where('id', $row['reviewed_by'])->exists()) {
                $row['reviewed_by'] = null;
            }
            DB::table('asset_photo_submissions')->insert($row);
        }

        $importItemIds = $archivedAsset->import_item_ids_snapshot ?? [];
        if ($importItemIds !== []) {
            DB::table('asset_import_items')
                ->whereIn('id', $importItemIds)
                ->whereNull('asset_id')
                ->update(['asset_id' => $asset->id]);
        }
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
     * Imports: a row whose personnel matches an employee assigns that employee (personal) through the
     * service, so the pivot row exists. An unmatched name stays as free text with no linked user.
     * A row with no (or an unmatched) name releases any linked holder the asset had.
     */
    private function applyImportedPersonnel(Asset $asset, ?User $user, string $person, ?string $status, AccountabilityContext $ctx): void
    {
        $service = app(AssetAccountabilityService::class);
        if ($user) {
            $service->assign($asset, 'individual', [$user->id], $user->id, $ctx);

            return;
        }

        if ($asset->user_id || $asset->accountableUsers()->exists()) {
            $service->release($asset, 'unassigned', $ctx);
        }
        $asset->forceFill([
            'assigned_personnel' => $person !== '' ? $person : null,
            'asset_status' => $status,
        ])->save();
    }

    /** Asset column => the workbook headers that fill it. */
    private const MASTERLIST_CELLS = [
        'serial_no' => ['serial no.', 'serial no'],
        'model_no' => ['model no.', 'model no'],
        'color' => ['color'],
        'category' => ['category'],
        'classification' => ['asset classification', 'classification', 'noncurrent/supplies'],
        'department' => ['department'],
        'area' => ['area'],
        'supplier_name' => ['supplier'],
        'purchase_date' => ['date', 'purchased date', 'purchase date', 'purchase_date'],
        'warranty_expiration' => ['warranty expiration', 'warranty exp.', 'warranty exp', 'warranty date'],
        'condition' => ['condition'],
        'asset_status' => ['status', 'assigned personnel', 'assigned personel', 'assigned_personnel', 'assigned_personel', 'personnel', 'personel'],
        'unit_value' => ['unit value', 'value'],
    ];

    /**
     * Counting masterlists have no asset tags, only a Sticker Code (A-1) and a T-Number (T-1). A row whose codes
     * and branch match an asset already in Purrtal gets that asset's tag, so importing the list again updates it.
     * Every code in the row must match, so a renumbered list never overwrites a different asset.
     * Rows with neither a tag nor a name are dropped.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function matchMasterlistRows(array $rows, ?string $defaultBranch): array
    {
        $cell = fn (array $row, string $key) => trim((string) ($row[$key] ?? ''));
        $key = fn (string $branch, string $sticker, string $tNumber) => mb_strtolower($branch.'|'.$sticker.'|'.$tNumber);
        $hasCodes = false;
        $kept = [];
        foreach ($rows as $row) {
            $tag = '';
            foreach (['tag', 'asset tag', 'assettag', 'asset_tag'] as $header) {
                $tag = $tag ?: $cell($row, $header);
            }
            if ($tag === '' && $cell($row, 'name') === '' && $cell($row, 'asset name') === '' && $cell($row, 'asst name') === '') {
                continue;
            }
            $row['__matched'] = false;
            $row['__tagless'] = $tag === '';
            $hasCodes = $hasCodes || ($tag === '' && ($cell($row, 'sticker code') !== '' || $cell($row, 't-number') !== ''));
            $kept[] = $row;
        }
        if (! $hasCodes) {
            return $kept;
        }

        $known = [];
        Asset::query()
            ->where(fn ($query) => $query->whereNotNull('sticker_code')->orWhereNotNull('t_number'))
            ->orderBy('id')
            ->get(['id', 'asset_tag', 'branch', 'sticker_code', 't_number'])
            ->each(function (Asset $asset) use (&$known, $key) {
                $known[$key((string) $asset->branch, (string) $asset->sticker_code, (string) $asset->t_number)] ??= $asset->asset_tag;
            });

        foreach ($kept as &$row) {
            $sticker = $cell($row, 'sticker code');
            $tNumber = $cell($row, 't-number');
            if (! $row['__tagless'] || ($sticker === '' && $tNumber === '')) {
                continue;
            }
            $branch = $cell($row, 'branch') ?: (string) $defaultBranch;
            // New assets are saved under the branch name their tag stands for (GH becomes Greenhills).
            $code = AssetTagGenerator::codeForBranch($branch);
            $saved = $code ? self::branchFromAssetTag($code.'-', self::branchCodeMap()) : null;
            $tag = $known[$key($saved ?? $branch, $sticker, $tNumber)] ?? null;
            if ($tag !== null) {
                $row['tag'] = $tag;
                $row['__matched'] = true;
            }
        }
        unset($row);

        return $kept;
    }

    public function importSpreadsheet(Request $request)
    {
        $this->authorizeAsset($request, AssetAccess::canDirectly($request->user(), AssetAccess::IMPORT));
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls', 'max:20480'],
            'fallback_branch' => ['nullable', 'string', 'max:255'],
        ]);
        // A masterlist can hold over a thousand rows, more than the usual 30 seconds allows.
        $timeLimit = (int) ini_get('max_execution_time');
        if ($timeLimit > 0 && $timeLimit < 300) set_time_limit(300);
        $file = $request->file('file');
        $storedPath = $file->store('asset-imports', 'local');
        if (!is_string($storedPath)) {
            Log::error('Asset workbook could not be saved to private local storage.');

            return back()->withErrors(['file' => 'The workbook could not be saved. No assets were imported.']);
        }
        $batch = AssetImportBatch::create([
            'uploaded_by' => Auth::id(),
            'original_filename' => $file->getClientOriginalName(),
            'stored_path' => $storedPath,
            'file_hash' => hash_file('sha256', $file->getRealPath()),
            'status' => 'processing',
        ]);

        try {
            $sheets = Excel::toArray(null, $file);
            $rows = [];
            $headers = [];
            $headerRowIndex = null;
            $workbookBranch = null;
            $sheetOrder = array_keys($sheets);
            if (in_array(strtolower($file->getClientOriginalExtension()), ['xls', 'xlsx'], true)) {
                $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($file->getRealPath());
                $worksheetNames = $reader->listWorksheetNames($file->getRealPath());
                $sheetOrder = AssetImportWorksheetSelector::preferredOrder($worksheetNames, count($sheets));
            }

            // Some masterfiles have title, summary, and grouped-header rows before
            // the actual table. Find the sheet/row containing the asset columns.
            foreach ($sheetOrder as $sheetIndex) {
                $sheetRows = $sheets[$sheetIndex];
                foreach (array_slice($sheetRows, 0, 60, true) as $index => $candidate) {
                    $candidateHeaders = array_map([self::class, 'normalizeImportHeader'], $candidate);
                    if (AssetImportHeaderMatcher::isMasterlist($candidateHeaders)) {
                        $rows = $sheetRows;
                        $headers = $candidateHeaders;
                        $headerRowIndex = $index;
                        break 2;
                    }
                }
            }

            if ($headerRowIndex === null) {
                abort(422, 'No masterlist header was found. Include an Asset Name/Name column and asset details such as Branch, Area or Serial No. Tags are generated automatically when omitted.');
            }

            // Use the workbook-level branch as the fallback for rows that do not
            // carry their own branch value (e.g. the Project Brave masterfile).
            foreach (array_slice($rows, 0, $headerRowIndex) as $metadataRow) {
                foreach ($metadataRow as $column => $value) {
                    // The masterfile label is "Branch:" (with a colon) followed by the branch name in the next cell.
                    if (rtrim(self::normalizeImportHeader($value), ' :') === 'branch') {
                        $workbookBranch = trim((string) ($metadataRow[$column + 1] ?? '')) ?: null;
                        break 2;
                    }
                }
            }

            $rows = array_slice($rows, $headerRowIndex + 1);
            $created = 0; $updated = 0; $unmatchedPersonnelCount = 0;
            $branchCodes = self::branchCodeMap();

            $fallbackBranch = trim((string) $request->input('fallback_branch')) ?: null;
            $employees = User::query()->get(['id', 'name']);

            $importCtx = AccountabilityContext::fromRequest($request, 'import');
            DB::transaction(function () use ($rows, $headers, $batch, $branchCodes, $workbookBranch, $fallbackBranch, $employees, $importCtx, &$created, &$updated, &$unmatchedPersonnelCount) {
                $assocRows = array_map(fn ($values) => array_combine($headers, array_pad(array_slice($values, 0, count($headers)), count($headers), null)), $rows);
                // Remarks beside a "Verification Flag" column are the checker's notes about the list, not about the asset.
                $importRemarks = in_array('remarks', $headers, true) && ! in_array('verification flag', $headers, true);
                $assocRows = $this->matchMasterlistRows($assocRows, $workbookBranch ?: $fallbackBranch);
                foreach ($this->expandImportRows($assocRows, $workbookBranch ?: $fallbackBranch) as $row) {
                    $tag = trim((string) ($row['tag'] ?? $row['asset tag'] ?? $row['assettag'] ?? $row['asset_tag'] ?? ''));
                    $name = trim((string) ($row['name'] ?? $row['asset name'] ?? $row['asst name'] ?? ''));
                    if ($tag === '' && $name === '') continue;
                    if ($tag === '') {
                        // No tag in the workbook: use the next branch number (GH-00378) when the branch
                        // is known; otherwise keep the old random placeholder so the row still imports.
                        $tagBranchCode = AssetTagGenerator::codeForBranch(trim((string) ($row['branch'] ?? '')) ?: $workbookBranch ?: $fallbackBranch);
                        $tag = $tagBranchCode
                            ? app(AssetTagGenerator::class)->next($tagBranchCode)
                            : 'AST-' . strtoupper(substr(hash('sha256', $name . microtime(true)), 0, 8));
                    }

                    $prefix = strtolower((string) preg_replace('/-.*/', '', $tag));
                    $branch = self::branchFromAssetTag($tag, $branchCodes)
                        ?? trim((string) ($row['branch'] ?? ''))
                        ?: $workbookBranch
                        ?: $fallbackBranch;
                    $person = '';
                    foreach (['assigned personnel', 'assigned personel', 'assigned_personnel', 'assigned_personel', 'personnel', 'personel'] as $personnelKey) {
                        $person = trim((string) ($row[$personnelKey] ?? ''));
                        if ($person !== '') break;
                    }
                    $user = $person ? ImportedPersonnelMatcher::match($person, $employees) : null;
                    if ($person !== '' && !$user) $unmatchedPersonnelCount++;
                    $asset = Asset::whereRaw('LOWER(asset_tag) = ?', [strtolower($tag)])->first();
                    $isNew = !$asset;
                    $before = $asset?->getAttributes();
                    $asset ??= new Asset();
                    $values = [
                        'name' => $name ?: 'Unnamed Asset', 'asset_tag' => $tag,
                        'serial_no' => $row['serial no.'] ?? $row['serial no'] ?? null,
                        'model_no' => $row['model no.'] ?? $row['model no'] ?? null,
                        'color' => $row['color'] ?? null, 'category' => $row['category'] ?? null,
                        'classification' => $row['asset classification'] ?? $row['classification'] ?? $row['noncurrent/supplies'] ?? null, 'department' => $row['department'] ?? null,
                        'branch' => $branch, 'area' => $row['area'] ?? null, 'supplier_name' => $row['supplier'] ?? null,
                        'purchase_date' => self::parseImportDate($row['date'] ?? $row['purchased date'] ?? $row['purchase date'] ?? $row['purchase_date'] ?? null),
                        'warranty_expiration' => self::parseImportDate($row['warranty expiration'] ?? $row['warranty exp.'] ?? $row['warranty exp'] ?? $row['warranty date'] ?? null),
                        'condition' => $row['condition'] ?? 'Good', 'asset_status' => $person ? 'Assigned' : ($row['status'] ?? 'New'),
                        'qty' => max(1, (int) ($row['qty'] ?? $row['quantity'] ?? 1)),
                        'unit_value' => (float) preg_replace('/[^0-9.\-]/', '', (string) ($row['unit value'] ?? $row['value'] ?? 0)),
                    ];
                    foreach (['sticker_code' => 'sticker code', 't_number' => 't-number'] as $column => $header) {
                        $code = trim((string) ($row[$header] ?? ''));
                        if ($code !== '') $values[$column] = $code;
                    }
                    $remarks = $importRemarks ? trim((string) ($row['remarks'] ?? '')) : '';
                    if ($remarks !== '') $values['remarks'] = $remarks;
                    // Found by its masterlist codes: an empty cell keeps what Purrtal already has.
                    $matchedByCode = ! empty($row['__matched']);
                    if ($matchedByCode) {
                        foreach (self::MASTERLIST_CELLS as $column => $cells) {
                            $filled = array_filter($cells, fn ($cell) => trim((string) ($row[$cell] ?? '')) !== '');
                            if (! $filled) unset($values[$column]);
                        }
                    }
                    $keepHolder = $matchedByCode && $person === ''
                        && (filled($asset->assigned_personnel) || $asset->user_id || $asset->accountableUsers()->exists());
                    if ($keepHolder) unset($values['asset_status']);
                    $asset->fill($values);
                    $asset->total_value = $asset->qty * $asset->unit_value;
                    $asset->save();
                    if (! $keepHolder) $this->applyImportedPersonnel($asset, $user, $person, $asset->asset_status, $importCtx);
                    $afterHash = hash('sha256', json_encode($asset->fresh()->getAttributes(), JSON_UNESCAPED_UNICODE));
                    $batch->items()->create(['asset_id' => $asset->id, 'created_by_batch' => $isNew, 'before_values' => $before, 'after_hash' => $afterHash]);
                    $isNew ? $created++ : $updated++;
                }
            });
            $batch->update(['created_count' => $created, 'updated_count' => $updated, 'status' => 'completed']);
            $message = "Import complete: {$created} created, {$updated} updated.";
            if ($unmatchedPersonnelCount > 0) {
                $message .= " Warning: {$unmatchedPersonnelCount} row(s) had personnel names that could not be matched uniquely; those names were kept as text without an employee assignment.";
            }

            return back()->with('success', $message);
        } catch (\Throwable $e) {
            $batch->update(['status' => 'failed']);
            Log::error('Asset workbook import failed', ['exception' => $e]);
            return back()->withErrors(['file' => 'Import failed: ' . $e->getMessage()]);
        }
    }

    /**
     * One asset per unit, like the Add Asset form: a row with quantity 3 becomes three rows with quantity 1 and
     * consecutive tags. Blank tags continue from the branch's highest number, a range tag (GH-00004-00022) becomes
     * its individual tags, and a single tag with quantity N keeps that tag and takes the next N-1 numbers.
     *
     * @param  array<int, array<string, mixed>>  $rows  Rows keyed by lower-case header.
     */
    private function expandImportRows(array $rows, ?string $defaultBranch): array
    {
        $generator = app(AssetTagGenerator::class);
        $cursor = [];
        // Generated tags start above every tag written in this file too, so they never land on another row's asset.
        $highest = fn (string $code): int => max($generator->highest($code), 0, ...array_values(array_map(
            fn ($row) => max(array_map(fn ($key) => AssetTagGenerator::highestNumber($code, (string) ($row[$key] ?? '')), ['tag', 'asset tag', 'assettag', 'asset_tag'])),
            $rows
        )));
        $reserve = function (string $code, int $count) use ($highest, &$cursor): array {
            $cursor[$code] ??= $highest($code);
            $tags = [];
            for ($i = 0; $i < $count; $i++) {
                $tags[] = AssetTagGenerator::format($code, ++$cursor[$code]);
            }

            return $tags;
        };
        $tagKeys = ['tag', 'asset tag', 'assettag', 'asset_tag'];
        $out = [];
        $knownCodes = implode('|', array_map(
            fn ($code) => preg_quote($code, '/'),
            array_keys(self::branchCodeMap())
        ));
        $branchCodePattern = '/^('.$knownCodes.')\b/i';

        foreach ($rows as $row) {
            $tag = '';
            foreach ($tagKeys as $key) {
                $tag = trim((string) ($row[$key] ?? ''));
                if ($tag !== '') break;
            }
            $qty = max(1, (int) preg_replace('/[^0-9]/', '', (string) ($row['qty'] ?? $row['quantity'] ?? '1')));
            $range = $tag !== '' ? AssetTagGenerator::expandRange($tag) : [];
            if ($qty === 1 && ! $range && ($tag !== '' || empty($row['__tagless']))) {
                $out[] = $row;
                continue;
            }

            $code = null;
            if ($tag !== '' && preg_match($branchCodePattern, $tag, $m)) {
                $code = strtoupper($m[1]);
            }
            $code ??= AssetTagGenerator::codeForBranch(trim((string) ($row['branch'] ?? '')) ?: $defaultBranch);

            if ($range) {
                $tags = $range;
            } elseif ($tag === '') {
                $tags = $code ? $reserve($code, $qty) : array_fill(0, $qty, '');
            } else {
                if ($code && preg_match('/^'.preg_quote($code, '/').'-(\d+)$/i', $tag, $m)) {
                    // Keep counting from the given tag: GH-00500 with quantity 2 gives GH-00500 and GH-00501.
                    $first = (int) $m[1];
                    $tags = array_map(fn (int $n) => AssetTagGenerator::format($code, $n), range($first, $first + $qty - 1));
                    $tags[0] = $tag;
                    $cursor[$code] = max($cursor[$code] ?? $highest($code), $first + $qty - 1);
                } else {
                    $tags = $code ? array_merge([$tag], $reserve($code, $qty - 1)) : [$tag];
                }
            }

            foreach ($tags as $unitTag) {
                $copy = $row;
                if (! empty($row['__tagless'])) $copy['tag'] = $unitTag;
                foreach ($tagKeys as $key) {
                    if (array_key_exists($key, $copy)) $copy[$key] = $unitTag;
                }
                foreach (['qty', 'quantity'] as $key) {
                    if (array_key_exists($key, $copy)) $copy[$key] = 1;
                }
                $out[] = $copy;
            }
        }

        return $out;
    }

    private static function normalizeImportHeader($header): string
    {
        $header = strtolower(trim((string) $header));
        $header = preg_replace('/[\r\n]+/', ' ', $header);
        $header = preg_replace('/\s+/', ' ', $header);
        return trim($header);
    }

    private static function branchFromAssetTag(string $tag, array $branchCodes): ?string
    {
        $knownCodes = implode('|', array_map(
            fn ($code) => preg_quote($code, '/'),
            array_keys($branchCodes)
        ));
        if ($knownCodes !== '' && preg_match('/^('.$knownCodes.')(?:[-_\s]|\d|$)/i', trim($tag), $match)) {
            return $branchCodes[strtolower($match[1])] ?? null;
        }

        return null;
    }

    private static function branchCodeMap(): array
    {
        $branchCodes = Schema::hasTable('branches') && Schema::hasColumn('branches', 'code')
            ? Branch::query()
                ->whereNotNull('code')
                ->get(['name', 'code'])
                ->mapWithKeys(fn (Branch $branch) => [strtolower($branch->code) => $branch->name])
                ->all()
            : [];

        return [
            'gh' => 'Greenhills',
            'mkt' => 'Makati',
            'alb' => 'Alabang',
            ...$branchCodes,
            ...AssetBranchLocationService::tagCodeNames(),
        ];
    }

    private static function parseImportDate($value): ?string
    {
        if (!$value) return null;
        if (is_numeric($value)) return date('Y-m-d', (int) (($value - 25569) * 86400));
        return strtotime((string) $value) ? date('Y-m-d', strtotime((string) $value)) : null;
    }

    /** Archives several assets; each one needs its own photo (proof_photos[<asset id>]). */
    public function bulkArchive(Request $request)
    {
        $user = $request->user();
        $this->authorizeAsset($request, AssetAccess::canDirectly($user, AssetAccess::ARCHIVE), 'You cannot archive assets directly.');

        $ids = collect((array) $request->input('ids', []))->map(fn ($id) => (int) $id)->all();
        $data = $request->validate(
            [
                'ids' => ['required', 'array', 'min:1'],
                'ids.*' => ['integer', 'distinct', 'exists:assets,id'],
                'proof_photos' => ['required', 'array'],
            ] + collect($ids)->mapWithKeys(fn ($id) => ['proof_photos.'.$id => AssetArchiver::PROOF_RULES])->all(),
            ['proof_photos.*.required' => 'Add a photo of every asset before archiving.', 'proof_photos.required' => 'Add a photo of every asset before archiving.']
        );
        if (!$this->isApprovalReplay($request)) {
            AssetAccess::assertVisibleIds($user, $data['ids']);
        }

        $archiver = app(AssetArchiver::class);
        $proofAssets = Asset::active()->whereIn('id', $data['ids'])->get()->keyBy('id');
        abort_unless($proofAssets->count() === count($data['ids']), 404, 'One or more selected assets are no longer active.');
        $proofPaths = [];
        foreach ($data['ids'] as $id) {
            $assetId = (int) $id;
            $asset = $proofAssets->get($assetId);
            $proofPaths[$assetId] = $archiver->storeProof($request->file('proof_photos.'.$assetId));
        }

        $proofUploads = [];
        $held = false;
        try {
            foreach ($data['ids'] as $id) {
                $assetId = (int) $id;
                // Once OneDrive is out of reach, hold the rest instead of waiting for each one to time out.
                $proofUploads[$assetId] = $held
                    ? ['held' => true]
                    : $archiver->uploadProof($proofAssets->get($assetId), $proofPaths[$assetId]);
                $held = $proofUploads[$assetId]['held'] ?? false;
            }
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete(array_values($proofPaths));
            foreach ($proofUploads as $proofUpload) {
                $archiver->deleteProofUpload($proofUpload);
            }
            Log::warning('Bulk asset archive proofs could not all be saved to OneDrive.', [
                'asset_ids' => array_keys($proofPaths),
                'exception' => $exception->getMessage(),
            ]);

            return back()->withErrors(['proof_photos' => 'The proof photos could not all be saved to OneDrive. No assets were archived.']);
        }

        try {
            $count = DB::transaction(function () use ($data, $archiver, $proofPaths, $proofUploads, $proofAssets, $request) {
                $assets = Asset::active()
                    ->whereIn('id', $data['ids'])
                    ->lockForUpdate()
                    ->get();
                abort_if($assets->count() !== count($data['ids']), 409, 'One or more selected assets are no longer active.');

                foreach ($assets as $asset) {
                    $assetId = (int) $asset->id;
                    $proofAsset = $proofAssets->get($assetId);
                    abort_if(
                        !$proofAsset || $asset->asset_tag !== $proofAsset->asset_tag || $asset->branch !== $proofAsset->branch,
                        409,
                        'An asset branch or tag changed while its archive proof was being uploaded. Please retry.'
                    );
                    $archiver->archive(
                        $asset,
                        Auth::id(),
                        $proofPaths[$assetId] ?? null,
                        AssetArchiver::REASON_ARCHIVED,
                        $request->attributes->get('asset_change_requested_by'),
                        $proofUploads[$assetId] ?? null
                    );
                }

                return $assets->count();
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete(array_values($proofPaths));
            foreach ($proofUploads as $proofUpload) {
                $archiver->deleteProofUpload($proofUpload);
            }
            throw $exception;
        }

        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Bulk Archive',
                'module' => 'Accountability Management Module',
                'description' => "Archived {$count} assets.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
        } catch (\Exception $e) {
            Log::info("Assets bulk archived by User " . Auth::id() . " - Count: " . $count);
        }

        return back()->with('success', "Moved {$count} asset(s) to Archived Assets.".($held ? self::PROOF_HELD_NOTE : ''));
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

    public function import(Request $request)
    {
        $this->authorizeAsset($request, AssetAccess::canDirectly($request->user(), AssetAccess::IMPORT));
        $request->validate([
            'file' => 'required|file',
        ]);

        try {
            $file = $request->file('file');
            $extension = strtolower($file->getClientOriginalExtension());

            if (!in_array($extension, ['csv', 'txt'])) {
                return back()->withErrors(['file' => 'ERROR: You must open your Excel file and click "Save As -> CSV (Comma delimited)" before uploading.']);
            }

            $csvData = file_get_contents($file->getRealPath());
            $csvData = preg_replace('/\r\n|\r/', "\n", $csvData);
            $csvData = preg_replace('/^\xEF\xBB\xBF/', '', $csvData);
            
            $lines = explode("\n", $csvData);

            if (count($lines) < 2) {
                return back()->withErrors(['file' => 'The file is empty or only contains headers.']);
            }

            $headers = str_getcsv(array_shift($lines));
            $headers = array_map(function($col) {
                $col = preg_replace('/[^\x20-\x7E]/', '', $col);
                return trim(strtolower($col));
            }, $headers);

            $importedCount = 0;

            $csvRows = [];
            foreach ($lines as $line) {
                if (empty(trim($line))) continue;

                $data = str_getcsv($line);
                
                if (count($headers) > count($data)) {
                    $data = array_pad($data, count($headers), '');
                } elseif (count($data) > count($headers)) {
                    $data = array_slice($data, 0, count($headers));
                }

                $csvRows[] = array_combine($headers, $data);
            }

            foreach ($this->expandImportRows($csvRows, null) as $row) {

                $assetName = trim($row['asset name'] ?? $row['asst name'] ?? '');
                $assetTag = trim($row['asset tag'] ?? $row['assettag'] ?? $row['asset_tag'] ?? '');

                if (empty($assetTag) && empty($assetName)) continue;

                if (empty($assetTag)) {
                    $tagBranchCode = AssetTagGenerator::codeForBranch(trim($row['branch'] ?? ''));
                    $assetTag = $tagBranchCode
                        ? app(AssetTagGenerator::class)->next($tagBranchCode)
                        : 'AST-' . strtoupper(substr(md5(uniqid()), 0, 6));
                }
                if (empty($assetName)) {
                    $assetName = 'Unnamed Asset';
                }

                $qtyStr = $row['qty'] ?? $row['quantity'] ?? '1';
                $qty = (int) preg_replace('/[^0-9]/', '', $qtyStr);
                if ($qty <= 0) $qty = 1;

                $unitValueStr = $row['unit value'] ?? $row['unit_value'] ?? $row['value'] ?? '0';
                $unitValue = (float) preg_replace('/[^0-9.]/', '', $unitValueStr);

                $personnelName = trim($row['assigned personnel'] ?? $row['assigned_personnel'] ?? $row['personnel'] ?? '');
                $user = !empty($personnelName) ? User::where('name', $personnelName)->first() : null;

                $purchasedDateRaw = trim($row['purchased date'] ?? $row['purchase date'] ?? $row['purchase_date'] ?? '');
                $purchasedDate = (!empty($purchasedDateRaw) && strtotime($purchasedDateRaw)) ? date('Y-m-d', strtotime($purchasedDateRaw)) : null;

                $warrantyDateRaw = trim($row['warranty exp.'] ?? $row['warranty date'] ?? $row['warranty exp'] ?? '');
                $warrantyDate = (!empty($warrantyDateRaw) && strtotime($warrantyDateRaw)) ? date('Y-m-d', strtotime($warrantyDateRaw)) : null;

                $deviation = trim($row['deviation'] ?? '');
                if (empty($deviation) && $purchasedDate && $warrantyDate) {
                    $pDate = strtotime($purchasedDate);
                    $wDate = strtotime($warrantyDate);
                    $diff = round(($wDate - $pDate) / 86400);
                    $deviation = $diff . ' Days';
                }

                $asset = Asset::firstOrNew(['asset_tag' => $assetTag]);
                $asset->name = $assetName;
                $asset->serial_no = trim($row['serial no.'] ?? $row['serial no'] ?? '') ?: null;
                $asset->model_no = trim($row['model no.'] ?? $row['model no'] ?? '') ?: null;
                $asset->color = trim($row['color'] ?? '') ?: null;
                $asset->category = trim($row['category'] ?? '') ?: null;
                $asset->department = trim($row['department'] ?? '') ?: null;
                $asset->branch = trim($row['branch'] ?? '') ?: null;
                $asset->area = trim($row['area'] ?? '') ?: null;
                $asset->supplier_name = trim($row['supplier'] ?? '') ?: null;
                $asset->purchase_date = $purchasedDate;
                $asset->warranty_expiration = $warrantyDate;
                $asset->deviation = $deviation ?: null;
                $asset->qty = $qty;
                $asset->unit_value = $unitValue;
                $asset->total_value = ($qty * $unitValue);
                $asset->condition = trim($row['condition'] ?? 'Good');
                $asset->asset_status = !empty($personnelName) ? 'Assigned' : (trim($row['status'] ?? '') ?: 'New');
                
                $asset->save();
                $this->applyImportedPersonnel($asset, $user, $personnelName, $asset->asset_status, AccountabilityContext::fromRequest($request, 'import'));
                
                $importedCount++;
            }

            if ($importedCount === 0) {
                return back()->withErrors(['file' => 'We opened the file, but no readable data was found. Ensure your columns match the template.']);
            }

            // 🟢 RECORD ACTION TO SYSTEM LOGS
            try {
                SystemLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'Import',
                    'module' => 'Asset Management Module',
                    'description' => "Imported {$importedCount} assets via CSV.",
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent()
                ]);
            } catch (\Exception $e) {
                Log::info("Assets imported by User " . Auth::id() . " - Count: {$importedCount}");
            }

            return back()->with('success', "Success! Imported {$importedCount} assets.");
        } catch (\Throwable $e) {
            Log::error("CSV Import Error: " . $e->getMessage());
            return back()->withErrors(['file' => 'Import Error: ' . $e->getMessage()]);
        }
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

        $assets = Asset::with(['user.department', 'user.branches', 'accountableUsers.department', 'accountableUsers.branches'])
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

    public function logTemplateDownload(Request $request)
    {
        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Download',
                'module' => 'Asset Management Module',
                'description' => "Downloaded the Asset Import CSV Template.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
            return back();
        } catch (\Exception $e) {
            Log::error("Failed to log template download: " . $e->getMessage());
            return back();
        }
    }

    public function downloadTemplate(Request $request)
    {
        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Download',
                'module' => 'Asset Management Module',
                'description' => "Downloaded the Asset Import Template.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
        } catch (\Exception $e) {
            Log::info("Template downloaded by User " . Auth::id());
        }

        return Excel::download(new AssetTemplateExport, 'asset_import_template.xlsx');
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
