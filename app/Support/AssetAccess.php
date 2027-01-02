<?php

namespace App\Support;

use App\Models\AccountabilityForm;
use App\Models\Asset;
use App\Models\AssetApprovalDelegation;
use App\Models\AssetApprovalHandoff;
use App\Models\AssetBranchLocation;
use App\Models\AssetChangeRequest;
use App\Models\AssetPhotoSubmission;
use App\Models\AssetStaffRequest;
use App\Services\AssetTagGenerator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Asset Management access control: the one place that decides who may do what with assets.
 *
 * A user's tier comes from their position only (decided by Nico on 2026-12-07; no name lists and no
 * admin-role shortcut). The matrix follows "Developer Handoff – Asset Management Access Control"
 * (26 Nov 2026), with one deliberate difference: IT Associates and Interns keep having every asset
 * change queued for approval, as before.
 */
class AssetAccess
{
    public const EXECUTIVE = 'executive';
    public const OPERATIONS_MANAGER = 'operations_manager';
    public const TEAM_LEADER = 'team_leader';
    public const DEPARTMENT_HEAD = 'department_head';
    public const IT_SUPERVISOR = 'it_supervisor';
    public const IT_STAFF = 'it_staff';
    public const INVENTORY = 'inventory';
    public const PROCUREMENT = 'procurement';
    public const FINANCE = 'finance';
    public const STAFF = 'staff';

    // Matrix rows. "Allowed" means the user can do it directly or ask for it through an approval request.
    public const VIEW_LIST = 'view_list';
    public const EXPORT = 'export';
    public const ADD = 'add';
    public const EDIT = 'edit';
    public const ASSIGN = 'assign';
    public const IMPORT = 'import';
    public const REVERSE_IMPORT = 'reverse_import';
    public const ARCHIVE = 'archive';
    public const RESTORE = 'restore';
    public const VIEW_HISTORY = 'view_history';
    public const SUBMIT_PHOTOS = 'submit_photos';

    /**
     * Portal position names (lower case, "&" written as "and") mapped to tiers. Company-directory
     * titles that differ from the portal's positions table are listed as aliases.
     */
    private const POSITION_TIERS = [
        // Executives
        'president' => self::EXECUTIVE,
        'chairman' => self::EXECUTIVE,
        'executive vice president' => self::EXECUTIVE,
        'executive assistant' => self::EXECUTIVE,
        'director of corporate services and operations' => self::EXECUTIVE,

        // Operations Managers ("Clinic Operations Manager - Makati" in the directory)
        'operations manager' => self::OPERATIONS_MANAGER,
        'operation manager' => self::OPERATIONS_MANAGER,
        'clinic operations manager' => self::OPERATIONS_MANAGER,

        // Clinic team leaders: their own team in their own branch
        'chief veterinarian' => self::TEAM_LEADER,
        'veterinary technician team leader' => self::TEAM_LEADER,
        'clinic assistant tl' => self::TEAM_LEADER,
        'clinic assistant team leader' => self::TEAM_LEADER,
        'cashier team leader' => self::TEAM_LEADER,
        'housekeeping team leader' => self::TEAM_LEADER,
        'senior veterinarian asst. tl' => self::TEAM_LEADER,
        'senior veterinarian asst tl' => self::TEAM_LEADER,

        // Department heads: their department in every branch
        'marketing manager' => self::DEPARTMENT_HEAD,
        'sales and marketing manager' => self::DEPARTMENT_HEAD,
        'human resources business partner' => self::DEPARTMENT_HEAD,
        'hr manager' => self::DEPARTMENT_HEAD,
        'human resources manager' => self::DEPARTMENT_HEAD,

        // IT (the directory's "IT Supervisor" is the portal's "IT Team Leader")
        'it team leader' => self::IT_SUPERVISOR,
        'it supervisor' => self::IT_SUPERVISOR,
        'it associate' => self::IT_STAFF,
        'it intern' => self::IT_STAFF,
        'it admin' => self::IT_STAFF,

        // Inventory & Procurement
        'inventory team leader' => self::INVENTORY,
        'inventory supervisor' => self::INVENTORY,
        'inventory assistant' => self::INVENTORY,
        'procurement team leader' => self::PROCUREMENT,
        'procurement supervisor' => self::PROCUREMENT,
        'procurement assistant' => self::PROCUREMENT,

        // Finance, Accounting & Audit
        'operations and finance coordination lead' => self::FINANCE,
        'finance and audit assistant' => self::FINANCE,
        'general accounting' => self::FINANCE,
        'general accounting assistant' => self::FINANCE,
        'accountant' => self::FINANCE,
        'bookkeeper' => self::FINANCE,
        'audit team leader' => self::FINANCE,
        'audit assistant' => self::FINANCE,
        'internal auditor' => self::FINANCE,
        'finance supervisor' => self::FINANCE,
    ];

    private const ALL_BRANCH_TIERS = [self::EXECUTIVE, self::IT_SUPERVISOR, self::IT_STAFF, self::FINANCE];

    /** Free-text asset department values that mean a portal department (keys are canonical names). */
    private const DEPARTMENT_ALIASES = [
        'veterinary technicians' => ['vet tech', 'vet techs', 'veterinary technician', 'veterinary technicians'],
        'veterinarians' => ['veterinarian', 'veterinarians', 'vet', 'vets'],
        'clinic assistants' => ['clinic assistant', 'clinic assistants', 'ca'],
        'information technology' => ['it', 'information technology'],
        'human resources' => ['hr', 'human resources'],
        'marketing' => ['marketing', 'sales and marketing'],
        'housekeeping' => ['housekeeping'],
        'cashier' => ['cashier', 'cashiers'],
        'inventory' => ['inventory'],
        'procurement' => ['procurement'],
        'accounting' => ['accounting'],
        'audit' => ['audit'],
    ];

    // ---------------------------------------------------------------------------------------------
    // Tiers
    // ---------------------------------------------------------------------------------------------

    public static function tier($user): string
    {
        if (!$user) {
            return self::STAFF;
        }

        return self::POSITION_TIERS[self::positionKey($user)] ?? self::STAFF;
    }

    public static function isExecutiveVicePresident($user): bool
    {
        return self::positionKey($user) === 'executive vice president';
    }

    public static function isItSupervisor($user): bool
    {
        return self::tier($user) === self::IT_SUPERVISOR;
    }

    public static function isItStaff($user): bool
    {
        return self::tier($user) === self::IT_STAFF;
    }

    public static function isIt($user): bool
    {
        return in_array(self::tier($user), [self::IT_SUPERVISOR, self::IT_STAFF], true);
    }

    /** Sees every asset, every request and every archived asset (Asset History rule 7). */
    public static function seesEverything($user): bool
    {
        return in_array(self::tier($user), [self::EXECUTIVE, self::IT_SUPERVISOR], true);
    }

    // ---------------------------------------------------------------------------------------------
    // Matrix
    // ---------------------------------------------------------------------------------------------

    public static function allows($user, string $action): bool
    {
        $tier = self::tier($user);

        return match ($action) {
            self::VIEW_LIST, self::EXPORT => $tier !== self::STAFF,
            self::ADD, self::EDIT, self::ARCHIVE, self::SUBMIT_PHOTOS => in_array($tier, [
                self::EXECUTIVE, self::IT_SUPERVISOR, self::IT_STAFF, self::INVENTORY, self::PROCUREMENT,
            ], true),
            self::ASSIGN, self::IMPORT => in_array($tier, [self::EXECUTIVE, self::IT_SUPERVISOR, self::IT_STAFF], true),
            self::REVERSE_IMPORT => in_array($tier, [self::EXECUTIVE, self::IT_SUPERVISOR], true),
            // Direct restore for the IT Supervisor and EVP; IT staff and Inventory (not Procurement) request one.
            self::RESTORE => self::canApprove($user) || in_array($tier, [self::IT_STAFF, self::INVENTORY], true),
            self::VIEW_HISTORY => in_array($tier, [
                self::EXECUTIVE, self::IT_SUPERVISOR, self::IT_STAFF, self::INVENTORY, self::PROCUREMENT,
            ], true),
            default => false,
        };
    }

    /** True when the action is saved as a request that only takes effect once approved. */
    public static function needsApproval($user, string $action): bool
    {
        if (!self::allows($user, $action)) {
            return false;
        }

        return match (self::tier($user)) {
            // Interns and associates keep having every change queued (Nico, 2026-12-07).
            self::IT_STAFF => in_array($action, [self::ADD, self::EDIT, self::ASSIGN, self::IMPORT, self::ARCHIVE, self::RESTORE], true),
            self::INVENTORY, self::PROCUREMENT => in_array($action, [self::ADD, self::EDIT, self::ARCHIVE, self::RESTORE], true),
            default => false,
        };
    }

    public static function canDirectly($user, string $action): bool
    {
        return self::allows($user, $action) && !self::needsApproval($user, $action);
    }

    /** Only the IT Supervisor and the EVP approve requests, review photos and restore. */
    public static function canApprove($user): bool
    {
        return self::isItSupervisor($user) || self::isExecutiveVicePresident($user);
    }

    /**
     * Their own photos are saved without a review: the IT Supervisor, and whoever the supervisor made a temporary
     * delegate, while that lasts (Jamiero, 2026-12-28). The EVP may approve photos, but their own still wait.
     */
    public static function savesOwnPhotos($user): bool
    {
        return self::isItSupervisor($user) || self::activeAssetDelegation($user) !== null;
    }

    /** This add or edit form holds a photo that needs no review, so the details sent with it do not wait either. */
    public static function sendsOwnPhoto(Request $request): bool
    {
        return self::savesOwnPhotos($request->user())
            && ($request->hasFile('image') || collect((array) $request->file('units'))->pluck('image')->filter()->isNotEmpty());
    }

    /** Only the IT Supervisor hands approval tasks to IT Associates and Interns. */
    public static function canManageAssetDelegations($user): bool
    {
        return self::isItSupervisor($user);
    }

    public static function canReceiveHandoff($user): bool
    {
        return self::isItStaff($user);
    }

    public static function activeAssetDelegation($user): ?AssetApprovalDelegation
    {
        if (!$user?->id || !self::isItStaff($user)) {
            return null;
        }

        return AssetApprovalDelegation::query()
            ->where('associate_id', $user->id)
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now())
            ->latest('starts_at')
            ->first();
    }

    /** The active per-task handoff of this change request, photo submission or staff request to this user, if any. */
    public static function activeHandoff($user, AssetChangeRequest|AssetPhotoSubmission|AssetStaffRequest $task): ?AssetApprovalHandoff
    {
        if (!$user?->id || !self::isItStaff($user) || !Schema::hasTable('asset_approval_handoffs')) {
            return null;
        }

        $column = match (true) {
            $task instanceof AssetChangeRequest => 'asset_change_request_id',
            $task instanceof AssetPhotoSubmission => 'asset_photo_submission_id',
            default => 'asset_staff_request_id',
        };
        if ($column === 'asset_staff_request_id' && !Schema::hasColumn('asset_approval_handoffs', $column)) {
            return null;
        }

        return AssetApprovalHandoff::query()
            ->where($column, $task->getKey())
            ->where('to_user_id', $user->id)
            ->where('status', AssetApprovalHandoff::ACTIVE)
            ->latest()
            ->first();
    }

    /** Holds a handed-off approval task (asset change or photo). Staff requests are counted apart. */
    public static function hasActiveHandoffs($user): bool
    {
        return $user?->id
            && self::isItStaff($user)
            && Schema::hasTable('asset_approval_handoffs')
            && AssetApprovalHandoff::query()
                ->where('to_user_id', $user->id)
                ->where('status', AssetApprovalHandoff::ACTIVE)
                ->where(fn ($query) => $query->whereNotNull('asset_change_request_id')->orWhereNotNull('asset_photo_submission_id'))
                ->exists();
    }

    /** Ids of the staff requests (issue reports, return requests) handed to this IT Associate/Intern. */
    public static function handedOffStaffRequestIds($user): array
    {
        if (!$user?->id || !self::isItStaff($user)
            || !Schema::hasTable('asset_approval_handoffs')
            || !Schema::hasColumn('asset_approval_handoffs', 'asset_staff_request_id')) {
            return [];
        }

        return AssetApprovalHandoff::query()
            ->where('to_user_id', $user->id)
            ->where('status', AssetApprovalHandoff::ACTIVE)
            ->whereNotNull('asset_staff_request_id')
            ->pluck('asset_staff_request_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Can this user approve or reject this particular request or photo? */
    public static function canDecide($user, AssetChangeRequest|AssetPhotoSubmission $task): bool
    {
        return self::canApprove($user)
            || self::activeAssetDelegation($user) !== null
            || self::activeHandoff($user, $task) !== null;
    }

    /** The supervisor a delegate acts for, recorded as approved_for / reviewed_on_behalf_of. */
    public static function decidingOnBehalfOf($user, AssetChangeRequest|AssetPhotoSubmission $task): ?int
    {
        if (self::canApprove($user)) {
            return null;
        }

        return self::activeHandoff($user, $task)?->from_user_id
            ?? self::activeAssetDelegation($user)?->supervisor_id;
    }

    /** Sees the approval queue (all of it, or only handed-off tasks for delegates). */
    public static function canReviewSomething($user): bool
    {
        return self::canApprove($user)
            || self::activeAssetDelegation($user) !== null
            || self::hasActiveHandoffs($user);
    }

    /** How many waiting changes, photos and staff requests this user can decide on. Shown beside Asset Approvals in the menu. */
    public static function pendingApprovalCount($user): int
    {
        $changes = AssetChangeRequest::where('status', 'pending');
        $photos = AssetPhotoSubmission::where('status', 'pending');

        if (self::canApprove($user) || self::activeAssetDelegation($user) !== null) {
            return $changes->count() + $photos->count() + AssetStaffRequest::queuedFor($user)->count();
        }
        if (!self::isItStaff($user)) {
            return 0;
        }

        // Without a full queue: only the tasks the supervisor handed over.
        $handoffs = AssetApprovalHandoff::where('to_user_id', $user->id)
            ->where('status', AssetApprovalHandoff::ACTIVE)
            ->get(['asset_change_request_id', 'asset_photo_submission_id', 'asset_staff_request_id']);
        if ($handoffs->isEmpty()) {
            return 0;
        }

        return $changes->whereIn('id', $handoffs->pluck('asset_change_request_id')->filter())->count()
            + $photos->whereIn('id', $handoffs->pluck('asset_photo_submission_id')->filter())->count()
            + AssetStaffRequest::queuedFor($user)->whereIn('id', $handoffs->pluck('asset_staff_request_id')->filter())->count();
    }

    /** The approvals page: reviewers, plus anyone who can send requests (to follow their own). */
    public static function canViewAssetApprovals($user): bool
    {
        return self::canReviewSomething($user)
            || self::allows($user, self::VIEW_HISTORY);
    }

    public static function canViewArchived($user): bool
    {
        return self::seesEverything($user);
    }

    public static function canPrintAssetStickers($user): bool
    {
        return in_array(self::tier($user), [self::EXECUTIVE, self::IT_SUPERVISOR, self::IT_STAFF, self::INVENTORY], true);
    }

    public static function canOpenEntry($user): bool
    {
        return self::allows($user, self::ADD) || self::allows($user, self::SUBMIT_PHOTOS);
    }

    public static function canManageAssetSettings($user): bool
    {
        $department = self::value($user?->department?->name);

        return self::isIt($user)
            || $department === 'it'
            || str_contains($department, 'information technology')
            || preg_match('/(^|\s)it(\s|$)/i', $department) === 1;
    }

    /** The switch for uploading photos on the QR page: only the IT Supervisor and the IT Admin (Jamiero, 2026-12-29). */
    public static function canSwitchQrUpload($user): bool
    {
        return self::isItSupervisor($user) || self::positionKey($user) === 'it admin';
    }

    /** Accountability Forms: IT uploads the signed paper (only IT: Jamiero, 2027-01-02); executives may look and print too. */
    public static function canUploadSignedForms($user): bool
    {
        return self::isIt($user) && self::canViewSignedForms($user);
    }

    /** Accountability Forms is not for IT Interns (Jamiero, 2027-01-02). They only print and see their own form, like any employee. */
    public static function canViewSignedForms($user): bool
    {
        return self::allows($user, self::ASSIGN) && self::positionKey($user) !== 'it intern';
    }

    public static function canDecideSignedForms($user): bool
    {
        return self::canApprove($user) || (self::canViewSignedForms($user) && self::activeAssetDelegation($user) !== null);
    }

    /** How many signed forms wait for this person. Shown beside Accountability Forms in the menu. */
    public static function waitingFormCount($user): int
    {
        return self::canDecideSignedForms($user) ? AccountabilityForm::where('status', AccountabilityForm::WAITING)->count() : 0;
    }

    /** Flags for the frontend (navigation and page buttons). The server checks every action again. */
    public static function capabilities($user): array
    {
        $flags = [
            'tier' => self::tier($user),
            'canViewList' => self::allows($user, self::VIEW_LIST),
            'canExport' => self::allows($user, self::EXPORT),
            'canOpenEntry' => self::canOpenEntry($user),
            'canPrintStickers' => self::canPrintAssetStickers($user),
            'canManageSettings' => self::canManageAssetSettings($user),
            'canSwitchQrUpload' => self::canSwitchQrUpload($user),
            'canViewArchived' => self::canViewArchived($user),
            'canViewHistory' => self::allows($user, self::VIEW_HISTORY),
            'canViewSignedForms' => self::canViewSignedForms($user),
            'canViewApprovals' => self::canViewAssetApprovals($user),
            'canApprove' => self::canApprove($user),
            'savesOwnPhotos' => self::savesOwnPhotos($user),
            'canManageDelegations' => self::canManageAssetDelegations($user),
            'canReverseImport' => self::allows($user, self::REVERSE_IMPORT),
            'readOnly' => !self::allows($user, self::ADD) && !self::allows($user, self::ASSIGN),
        ];

        foreach ([self::ADD, self::EDIT, self::ASSIGN, self::IMPORT, self::ARCHIVE, self::RESTORE, self::SUBMIT_PHOTOS] as $action) {
            $key = str_replace(' ', '', ucwords(str_replace('_', ' ', $action)));
            $flags['can'.$key] = self::allows($user, $action);
            $flags[lcfirst($key).'NeedsApproval'] = self::needsApproval($user, $action);
        }

        return $flags;
    }

    // ---------------------------------------------------------------------------------------------
    // Scope
    // ---------------------------------------------------------------------------------------------

    /**
     * Limits an Asset query to what the user may see in the asset list. My Assets (accountable
     * assets) is separate and always open to everyone.
     */
    public static function scopeVisible(Builder $query, $user): Builder
    {
        $tier = self::tier($user);

        if (in_array($tier, self::ALL_BRANCH_TIERS, true)) {
            return $query;
        }

        if ($tier === self::STAFF || !$user) {
            return $query->whereRaw('1 = 0');
        }

        if ($tier === self::DEPARTMENT_HEAD) {
            return self::whereTeam($query, $user);
        }

        self::whereInBranches($query, self::branchCodes($user));

        if ($tier === self::TEAM_LEADER) {
            self::whereTeam($query, $user);
        }

        return $query;
    }

    public static function canSeeAsset($user, Asset $asset): bool
    {
        return self::scopeVisible(Asset::query()->whereKey($asset->getKey()), $user)->exists();
    }

    /** Asset ids the user may act on, out of the given ids. */
    public static function visibleIds($user, iterable $ids): array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return self::scopeVisible(Asset::query()->whereIn('id', $ids), $user)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public static function assertVisibleIds($user, iterable $ids): void
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->filter()->unique();
        $visible = self::visibleIds($user, $ids);
        AssetRules::nameArchived($ids->diff($visible)->all());
        abort_if(
            count($visible) !== $ids->count(),
            403,
            'One or more selected assets are outside your branch or team.'
        );
    }

    /** For branch-limited tiers: may the user put an asset in this branch? */
    public static function canUseBranch($user, ?string $branch): bool
    {
        if (in_array(self::tier($user), self::ALL_BRANCH_TIERS, true)) {
            return true;
        }

        $code = AssetTagGenerator::codeForBranch($branch);

        return $code !== null && in_array($code, self::branchCodes($user), true);
    }

    public static function isBranchLimited($user): bool
    {
        return !in_array(self::tier($user), self::ALL_BRANCH_TIERS, true);
    }

    /**
     * Branch codes (MKT, ALB, GH ...) from the user's branches, plus asset sub-locations that
     * belong to those branches (FPV Facility and Back Office count as Makati).
     */
    public static function branchCodes($user): array
    {
        if (!$user) {
            return [];
        }

        $branches = collect();
        if (method_exists($user, 'loadMissing')) {
            $user->loadMissing(['branches', 'branch']);
        }
        $branches = $branches->merge($user->branches ?? [])->push($user->branch ?? null)->filter();

        $codes = $branches
            ->map(fn ($branch) => strtoupper((string) ($branch->code ?? '')) ?: AssetTagGenerator::codeForBranch($branch->name ?? null))
            ->filter()
            ->values();

        $branchIds = $branches->pluck('id')->filter()->all();
        if ($branchIds && Schema::hasTable('asset_branch_locations')) {
            $codes = $codes->merge(
                AssetBranchLocation::query()->whereIn('branch_id', $branchIds)->pluck('code')->map(fn ($code) => strtoupper((string) $code))
            );
        }

        return $codes->filter()->unique()->values()->all();
    }

    private static function whereInBranches(Builder $query, array $codes): Builder
    {
        if ($codes === []) {
            return $query->whereRaw('1 = 0');
        }

        // assets.branch is free text (name, code or JSON). Resolve each distinct value once.
        $resolvable = [];
        $matching = [];
        foreach (Asset::query()->whereNotNull('branch')->distinct()->pluck('branch') as $value) {
            $code = AssetTagGenerator::codeForBranch($value);
            if ($code === null) {
                continue;
            }
            $resolvable[] = $value;
            if (in_array($code, $codes, true)) {
                $matching[] = $value;
            }
        }

        return $query->where(function (Builder $inner) use ($codes, $matching, $resolvable) {
            $inner->whereIn('branch', $matching ?: ['__none__'])
                // No usable branch text: fall back to the tag prefix (MKT-, ALB-, GH-).
                ->orWhere(function (Builder $byTag) use ($codes, $resolvable) {
                    $byTag->where(function (Builder $noBranch) use ($resolvable) {
                        $noBranch->whereNull('branch')->orWhereNotIn('branch', $resolvable ?: ['__none__']);
                    })->where(function (Builder $tag) use ($codes) {
                        foreach ($codes as $code) {
                            $tag->orWhere('asset_tag', 'like', $code.'-%');
                        }
                    });
                });
        });
    }

    /** Team: the asset's department text means the user's department, or someone accountable is in it. */
    private static function whereTeam(Builder $query, $user): Builder
    {
        $departmentId = $user->department_id ?? $user->department?->id ?? null;
        $canonical = self::canonicalDepartment($user->department?->name ?? '');

        if (!$departmentId && $canonical === '') {
            return $query->whereRaw('1 = 0');
        }

        $textValues = $canonical === ''
            ? []
            : Asset::query()->whereNotNull('department')->distinct()->pluck('department')
                ->filter(fn ($value) => self::canonicalDepartment((string) $value) === $canonical)
                ->values()
                ->all();

        return $query->where(function (Builder $inner) use ($departmentId, $textValues) {
            $inner->whereIn('department', $textValues ?: ['__none__']);
            if ($departmentId) {
                $inner->orWhereHas('accountableUsers', fn ($people) => $people->where('users.department_id', $departmentId))
                    ->orWhereHas('user', fn ($person) => $person->where('department_id', $departmentId));
            }
        });
    }

    public static function canonicalDepartment(string $name): string
    {
        $name = self::normalize($name);
        if ($name === '') {
            return '';
        }

        foreach (self::DEPARTMENT_ALIASES as $canonical => $aliases) {
            if (in_array($name, $aliases, true)) {
                return $canonical;
            }
        }

        return $name;
    }

    // ---------------------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------------------

    private static function positionKey($user): string
    {
        $name = self::normalize($user?->position?->name ?? '');

        // "Inventory Assistant - Makati" / "Operation Manager - Alabang": the branch suffix is not part of the title.
        return trim((string) preg_replace('/\s+-\s+.*$/', '', $name));
    }

    private static function normalize(string $value): string
    {
        $value = strtolower(trim($value));
        $value = str_replace('&', ' and ', $value);

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    private static function value($value): string
    {
        return strtolower(trim((string) $value));
    }
}
