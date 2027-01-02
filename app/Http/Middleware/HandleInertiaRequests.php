<?php
// Inertia middleware to share common props and handle requests

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $shared = null;
        $load = function () use ($request, &$shared) {
            return $shared ??= $this->userProps($request);
        };

        // Read now, before the page reads its data: a save in between then shows as a change.
        $live = $request->user() && !$request->expectsJson() ? \App\Support\LiveChanges::marks() : [];

        // Closures: read only when a page is sent, not for the 10-second notification check, files or redirects.
        return [
            ...parent::share($request),
            'auth' => fn () => $load()['auth'],
            'flash' => [
                // Identify the notification event, not just its wording. Repeated saves
                // get fresh IDs; partial reloads retaining old props cannot replay it.
                'id' => function () use ($request) {
                    if (!$request->session()->has('success') && !$request->session()->has('error')) return null;
                    $id = $request->session()->get('ui_flash_event_id');
                    if (!$id) {
                        $id = (string) \Illuminate\Support\Str::uuid();
                        $request->session()->now('ui_flash_event_id', $id);
                    }
                    return $id;
                },
                // Validation responses also need event identity when partial reloads retain errors.
                'validation_id' => fn() => $request->session()->has('errors')
                    ? (string) \Illuminate\Support\Str::uuid() : null,
                'success' => fn() => $request->session()->get('success'),
                'error' => fn() => $request->session()->get('error'),
            ],
            'system' => [
                'serverDate' => fn() => \Carbon\Carbon::now()->toDateString(),
                'serverNow' => fn() => \Carbon\Carbon::now()->toIso8601String(),
                'timezone' => config('app.timezone'),
            ],
            'live' => $live,
            'devAccountSwitcher' => fn () => $load()['devAccountSwitcher'],
            // Counted only on asset pages, the only ones with Asset Approvals in the menu.
            'waitingSignedForms' => fn () => $request->user() && $request->routeIs('admin.assets.*')
                ? rescue(fn () => \App\Support\AssetAccess::waitingFormCount($request->user()), 0, false)
                : 0,
            'pendingAssetApprovals' => fn () => $request->user() && $request->routeIs('admin.assets.*')
                ? rescue(fn () => \App\Support\AssetAccess::pendingApprovalCount($request->user()), 0, false)
                : 0,
        ];
    }

    /** @return array{auth: array<string, mixed>, devAccountSwitcher: array<string, mixed>} */
    private function userProps(Request $request): array
    {
        $user = $request->user();

        $hasDepartmentAssets = false;
        $assetsSchemaReady = false;
        $sharedAssetsReady = false;

        // Load shared account relationships. Asset data is optional until the
        // accountability migrations have been applied to this database.
        if ($user) {
            $user->load(['role', 'role.adminAcls', 'position', 'department', 'branch', 'branches']);

            try {
                $assetsSchemaReady = \App\Support\SchemaCache::hasTable('assets') && \App\Support\SchemaCache::hasColumn('assets', 'user_id');
                $sharedAssetsReady = $assetsSchemaReady && \App\Support\SchemaCache::hasTable('asset_user');
            } catch (\Throwable $e) {
                $assetsSchemaReady = false;
            }

            if ($assetsSchemaReady) {

            try {
                $deptName = is_object($user->department) ? ($user->department->name ?? '') : (is_string($user->department) ? $user->department : '');

                $hasDepartmentAssets = DB::table('assets')
                    ->where('department', $deptName)
                    ->orWhere('user_id', $user->id)
                    ->exists();
                } catch (\Throwable $e) {
                $hasDepartmentAssets = false;
            }
        }
        }

        $permissions = $this->getPermissionStrings($user);

        // One grouped query for all four notification counts, instead of four separate COUNT queries per page.
        $counts = ['portal_total' => 0, 'portal_unread' => 0, 'ticket_unread' => 0];
        if ($user) {
            // notifications() sorts by date, and MariaDB refuses a sorted total, so drop the sorting.
            $row = $user->notifications()
                ->reorder()
                ->toBase()
                ->selectRaw('SUM(CASE WHEN type <> ? THEN 1 ELSE 0 END) AS portal_total', [\App\Notifications\TicketNotification::class])
                ->selectRaw('SUM(CASE WHEN type <> ? AND read_at IS NULL THEN 1 ELSE 0 END) AS portal_unread', [\App\Notifications\TicketNotification::class])
                ->selectRaw('SUM(CASE WHEN type = ? AND read_at IS NULL THEN 1 ELSE 0 END) AS ticket_unread', [\App\Notifications\TicketNotification::class])
                ->first();
            $counts = [
                'portal_total' => (int) ($row->portal_total ?? 0),
                'portal_unread' => (int) ($row->portal_unread ?? 0),
                'ticket_unread' => (int) ($row->ticket_unread ?? 0),
            ];
        }

        $devSwitcherEmail = config('app.dev_switcher_email', env('DEV_ACCOUNT_SWITCHER_EMAIL', 'itassociate@catclinic.ph'));
        $devSwitcherEnabled = app()->environment(['local', 'testing'])
            && $user
            && ($user->email === $devSwitcherEmail || $request->session()->has('dev_switcher_original_user_id'));

        return [
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,

                    // Now we send the FULL role, position, and department objects to React!
                    // The role without its ACL rows: the browser reads the ACL from the
                    // permission fields below, so sending every row again just adds weight.
                    'role' => $user->role ? tap(clone $user->role)->unsetRelation('adminAcls') : null,
                    // Ticket views follow the HR position independently of portal ACL roles.
                    'ticketing_role' => \App\Services\TicketAccess::role($user),
                    'position' => $user->position,
                    'department' => $user->department,

                    // Send the branch data to React
                    'branch' => $user->branch,
                    'branches' => $user->branches,

                    // Only cheap flags here; Profile and My Assets load the asset list themselves (MyAccountability).
                    ...($assetsSchemaReady
                        ? rescue(fn () => \App\Support\MyAccountability::flags($user), ['has_assigned_assets' => false, 'pending_acknowledgments' => 0], false)
                        : ['has_assigned_assets' => false, 'pending_acknowledgments' => 0]),

                    'is_rotating' => $user->is_rotating,
                    'image_path' => $user->image_path,
                    'is_comment_banned' => $user->is_comment_banned,

                    // Ensure the global access helper makes it to React.
                    'has_global_access' => $user->has_global_access,

                    // 🟢 NEW: Share permission strings from the role-based ACL
                    'permissions' => $permissions,
                    'acl_modules' => $permissions,
                    'acl_permissions' => $this->getAclPermissionLevels($user),
                    'has_admin_acl_access' => $this->userHasAdminModuleAccess($user),
                    'asset_permissions' => $this->getAssetPermissions($user),
                // Asset Management tier and capability flags; the server checks every action again.
                'asset_access' => \App\Support\AssetAccess::capabilities($user),
                ] : null,

                // FIX: Only attempt to fetch notifications if $user is NOT null!
                'notifications' => $user ? \App\Http\Controllers\NotificationController::portalNotifications($user)->orderByDesc('id')->take(20)->get() : [],

                // FIX: Matched the key to your React code
                'unreadNotificationsCount' => $counts['portal_unread'],

                // Regular-feed totals must match its filtered rows and pagination.
                // Ticket alerts have their own bell, including for non-IT requesters.
                'ticketNotifications' => $user ? $user->notifications()->where('type', \App\Notifications\TicketNotification::class)->orderByDesc('id')->take(30)->get() : [],
                'ticketUnreadNotificationsCount' => $counts['ticket_unread'],
                'totalNotificationsCount' => $counts['portal_total'],

                // 🟢 NEW: Global visibility flag for the Asset Management module
                'has_department_assets' => $hasDepartmentAssets,
                'has_assets_schema' => $assetsSchemaReady,
            ],

            'devAccountSwitcher' => [
                'enabled' => $devSwitcherEnabled,
                'isImpersonating' => $devSwitcherEnabled && $request->session()->has('dev_switcher_original_user_id'),
                'currentUser' => $devSwitcherEnabled && $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ] : null,
            ],
        ];
    }

    /**
     * Get the ACL modules the current user is allowed to access.
     *
     * @param  \Illuminate\Contracts\Auth\Authenticatable|null  $user
     * @return array<int, string>
     */
    protected function getPermissionStrings($user): array
    {
        if (!$user || !$user->role) {
            return [];
        }

        $role = $user->role;
        $permissions = [];

        if ($role->relationLoaded('adminAcls')) {
            $permissions = $role->adminAcls
                ->filter(fn ($acl) => $acl->permission_level !== 'no_access')
                ->pluck('module')
                ->map(fn ($module) => trim(strtolower($module)))
                ->values()
                ->all();
        } else {
            $permissions = $role->adminAcls()
                ->where('permission_level', '!=', 'no_access')
                ->pluck('module')
                ->map(fn ($module) => trim(strtolower($module)))
                ->values()
                ->all();
        }

        if (empty($permissions) && strtolower(trim($role->name)) === strtolower(trim(config('admin-acl.superadmin_role', 'admin')))) {
            return array_map('strtolower', array_keys(config('admin-acl.modules', [])));
        }

        return $permissions;
    }

    /**
     * Get the ACL permission levels for the current user.
     *
     * @param  \Illuminate\Contracts\Auth\Authenticatable|null  $user
     * @return array<int, string>
     */
    protected function getAclPermissionLevels($user): array
    {
        if (!$user || !$user->role) {
            return [];
        }

        $role = $user->role;
        $aclEntries = $role->relationLoaded('adminAcls')
            ? $role->adminAcls
            : $role->adminAcls()->get();

        $permissionLevels = $aclEntries
            ->mapWithKeys(fn ($acl) => [trim(strtolower($acl->module)) => trim(strtolower($acl->permission_level))])
            ->all();

        if (empty($permissionLevels) && strtolower(trim($role->name)) === strtolower(trim(config('admin-acl.superadmin_role', 'admin')))) {
            $permissionLevels = [];
            foreach (array_keys(config('admin-acl.modules', [])) as $module) {
                $permissionLevels[trim(strtolower($module))] = 'full';
            }
        }

        return $permissionLevels;
    }

    /**
     * Check whether the current user has access to any Admin module items.
     *
     * @param  \Illuminate\Contracts\Auth\Authenticatable|null  $user
     * @return bool
     */
    protected function userHasAdminModuleAccess($user): bool
    {
        if (!$user) {
            return false;
        }

        $adminModuleKeys = [
            'admin_overview',
            'announcements',
            'employees',
            'company_content',
            'org_chart',
            'resource_links',
            'system_logs',
            'access_control',
        ];

        return count(array_intersect($this->getPermissionStrings($user), $adminModuleKeys)) > 0;
    }

    /**
     * Get asset management permissions for the user
     */
    protected function getAssetPermissions($user): array
    {
        if (!$user) {
            return [
                'canViewAssetManagement' => false,
                'canAddAssetRecords' => false,
                'canManageAssetRecords' => false,
                'canReviewAssetPhotos' => false,
                'canViewRejectedAssetPhotos' => false,
            ];
        }

        $role = $user->role;
        if (!$role) {
            return [
                'canViewAssetManagement' => false,
                'canAddAssetRecords' => false,
                'canManageAssetRecords' => false,
                'canReviewAssetPhotos' => false,
                'canViewRejectedAssetPhotos' => false,
            ];
        }

        // Check ACL permissions for asset management. userProps() already loaded
        // role.adminAcls, so read that instead of running another query per page.
        $aclPermission = $role->relationLoaded('adminAcls')
            ? $role->adminAcls->first(fn ($acl) => strtolower(trim($acl->module)) === 'asset_management')
            : $role->adminAcls()->whereRaw('LOWER(TRIM(module)) = ?', ['asset_management'])->first();

        $level = $aclPermission ? strtolower(trim($aclPermission->permission_level)) : 'no_access';

        return [
            'canViewAssetManagement' => in_array($level, ['full', 'edit', 'view'], true),
            'canAddAssetRecords' => in_array($level, ['full', 'edit'], true),
            'canManageAssetRecords' => in_array($level, ['full', 'edit'], true),
            'canReviewAssetPhotos' => in_array($level, ['full', 'edit'], true),
            'canViewRejectedAssetPhotos' => in_array($level, ['full', 'edit', 'view'], true),
        ];
    }
}
