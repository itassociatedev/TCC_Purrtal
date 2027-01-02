<?php
// Middleware to restrict admin-only routes and checks

namespace App\Http\Middleware;

use App\Http\Controllers\Admin\AssetStaffRequestController;
use App\Support\AssetAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
   public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return redirect()->route('login')
                ->with('error', 'Unauthenticated. Please log in to access this module.');
        }

        $module = $this->resolveAdminModule($request);

        if ($module !== null) {
            if ($this->userCanAccessAdminModule($user, $module, $request)) {
                return $next($request);
            }

            // Asset actions answer 403 (also for guessed URLs and ids); pages redirect as before.
            if ($module === 'assets' && !$request->isMethod('GET')) {
                abort(403, 'You do not have access to this asset action.');
            }

            return redirect()->route('dashboard')
                ->with('error', config('admin-acl.unauthorized_message'));
        }

        if ($user->has_global_access) {
            return $next($request);
        }

        return redirect()->route('dashboard')
            ->with('error', 'Unauthorized access. Admin privileges are required to access this module.');
    }

    private function userCanAccessAdminModule($user, ?string $module, Request $request): bool
    {
        $routeName = $request->route()?->getName();

        // Asset Management is decided by AssetAccess alone (position tiers), not by the ACL module.
        // Controllers check every action again, including branch and team scope.
        if ($module === 'assets') {
            return $this->userCanAccessAssetRoute($user, (string) $routeName);
        }

        // Same levels as the ACL page: view = read only, edit = change, full = also delete.
        if (!$request->isMethodSafe()) {
            return $request->isMethod('DELETE') ? $user->canDeleteModule($module) : $user->canEditModule($module);
        }

        if ($user->canAccessModule($module)) {
            return true;
        }

        if ($module === 'admin_overview') {
            $fallbackModules = [
                'announcements',
                'employees',
                'company_content',
                'org_chart',
                'resource_links',
                'system_logs',
                'access_control',
            ];

            foreach ($fallbackModules as $fallbackModule) {
                if ($user->canAccessModule($fallbackModule)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function userCanAccessAssetRoute($user, string $routeName): bool
    {
        if (str_starts_with($routeName, 'admin.assets.settings')) {
            return AssetAccess::canManageAssetSettings($user);
        }

        // The controller checks uploading and approving.
        if (str_starts_with($routeName, 'admin.assets.forms.')) {
            return AssetAccess::canViewSignedForms($user);
        }

        if (isset(QueueAssetChangesForApproval::ROUTE_ACTIONS[$routeName])) {
            return AssetAccess::allows($user, QueueAssetChangesForApproval::ROUTE_ACTIONS[$routeName]);
        }

        $importOrReverse = AssetAccess::allows($user, AssetAccess::IMPORT) || AssetAccess::allows($user, AssetAccess::REVERSE_IMPORT);

        return match ($routeName) {
            // The overview sends people without list access to Asset Entry or their Profile.
            'admin.assets.index' => true,
            'admin.assets.entry' => AssetAccess::canOpenEntry($user),
            'admin.assets.missing-details' => AssetAccess::allows($user, AssetAccess::EDIT),
            // More assets for a page already open: the same access as that page.
            'admin.assets.rows', 'admin.assets.live' => \App\Support\AssetPageRows::allows((string) request()->route('page'), $user),
            'admin.assets.next-tag' => AssetAccess::allows($user, AssetAccess::ADD),
            'admin.assets.shared-team' => AssetAccess::allows($user, AssetAccess::ADD) || AssetAccess::allows($user, AssetAccess::ASSIGN),
            'admin.assets.export-excel', 'admin.assets.log-export',
            'admin.assets.tasks.export' => AssetAccess::allows($user, AssetAccess::EXPORT),
            // Each background task is only readable by the user who started it; the download checks what kind of file it is.
            'admin.assets.tasks.show', 'admin.assets.tasks.download' => true,
            'admin.assets.import-check' => AssetAccess::allows($user, AssetAccess::IMPORT),
            'admin.assets.template', 'admin.assets.log-template',
            'admin.assets.import-batches', 'admin.assets.import-batches.download' => $importOrReverse,
            'admin.assets.sticker', 'admin.assets.stickers', 'admin.assets.tasks.stickers' => AssetAccess::canPrintAssetStickers($user),
            'admin.assets.archived', 'admin.assets.archived.export' => AssetAccess::canViewArchived($user),
            // The controller lets the archiver and the requester see their own proof photo.
            'admin.assets.archived.proof' => true,
            'admin.assets.history' => AssetAccess::allows($user, AssetAccess::VIEW_HISTORY),
            // Accountability (Miel): history of one asset, IT's staff-request queue, paper acknowledgments.
            'admin.assets.accountability-history', 'admin.assets.details', 'admin.assets.search', 'admin.assets.pick' => AssetAccess::allows($user, AssetAccess::VIEW_LIST),
            'admin.assets.staff-requests.index', 'admin.assets.staff-requests.update' => AssetStaffRequestController::canHandle($user),
            'admin.assets.assignments.acknowledge-paper', 'admin.assets.assignments.acknowledge-paper-bulk' => AssetAccess::canDirectly($user, AssetAccess::ASSIGN),
            'admin.assets.approvals.count' => true, // 0 for anyone who approves nothing
            'admin.assets.approvals.index', 'admin.assets.approvals.files.download',
            'admin.assets.approvals.approve', 'admin.assets.approvals.bulk-approve', 'admin.assets.approvals.reject' => AssetAccess::canViewAssetApprovals($user),
            'admin.assets.approvals.delegations.store', 'admin.assets.approvals.delegations.revoke',
            'admin.assets.approvals.handoffs.store', 'admin.assets.approvals.handoffs.take-back' => AssetAccess::canManageAssetDelegations($user),
            default => false,
        };
    }

    private function resolveAdminModule(Request $request): ?string
    {
        $route = $request->route();
        $routeName = $route ? $route->getName() : null;

        $routeMap = [
            'admin.dashboard' => 'admin_overview',
            'admin.assets.entry' => 'assets',
            'admin.logs.index' => 'system_logs',
            'admin.logs.export' => 'system_logs',
            'admin.company-content.index' => 'company_content',
            'admin.announcements.index' => 'announcements',
            'admin.resource-links.index' => 'resource_links',
            'admin.access-control.index' => 'access_control',
            'admin.employees' => 'employees',
            'admin.org-chart.index' => 'org_chart',
            'admin.documents.index' => 'documents',
        ];

        if ($routeName && isset($routeMap[$routeName])) {
            return $routeMap[$routeName];
        }

        $path = trim($request->path(), '/');
        if (!str_starts_with($path, 'admin/')) {
            return null;
        }

        $moduleSegment = explode('/', substr($path, 6))[0] ?? null;
        if (!$moduleSegment) {
            return null;
        }

        if ($moduleSegment === 'dashboard') {
            return 'admin_overview';
        }

        $moduleKey = strtolower(str_replace('-', '_', $moduleSegment));

        // Map legacy "users" route segment to the ACL module key 'employees'
        if ($moduleKey === 'users') {
            return 'employees';
        }

        return $moduleKey;
    }
}
