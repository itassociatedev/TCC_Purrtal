<?php
// Middleware to restrict admin-only routes and checks

namespace App\Http\Middleware;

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
        if ($module === 'assets' && str_starts_with((string) $routeName, 'admin.assets.settings')) {
            return AssetAccess::canManageAssetSettings($user);
        }

        if ($user->canAccessModule($module)) {
            return true;
        }

        // Accountability (assets) is not an ACL module; it uses the same asset admin roles as AssetController
        if ($module === 'assets') {
            if (in_array($routeName, ['admin.assets.approvals.index', 'admin.assets.approvals.files.download'], true)) {
                return AssetAccess::canViewAssetApprovals($user);
            }
            if (in_array($routeName, ['admin.assets.approvals.approve', 'admin.assets.approvals.reject'], true)) {
                return AssetAccess::canReviewAssetActions($user);
            }
            if (in_array($routeName, ['admin.assets.approvals.delegations.store', 'admin.assets.approvals.delegations.revoke'], true)) {
                return AssetAccess::canManageAssetDelegations($user);
            }
            if (in_array($routeName, ['admin.assets.archived', 'admin.assets.archived.export', 'admin.assets.archived.restore'], true)) {
                return AssetAccess::canArchiveAssets($user);
            }
            if ($routeName === 'admin.assets.accountability-history') {
                return AssetAccess::canViewOverview($user);
            }
            if (in_array($routeName, ['admin.assets.staff-requests.index', 'admin.assets.staff-requests.update'], true)) {
                return \App\Http\Controllers\Admin\AssetStaffRequestController::canHandle($user);
            }
            if (in_array($routeName, ['admin.assets.assignments.acknowledge-paper', 'admin.assets.assignments.acknowledge-paper-bulk'], true)) {
                return AssetAccess::canManageAssets($user);
            }
            if (in_array($routeName, [
                'admin.assets.index',
                'admin.assets.entry',
                'admin.assets.store',
                'admin.assets.next-tag',
                'admin.assets.import-batches',
                'admin.assets.import-batches.download',
                'admin.assets.template',
                'admin.assets.export-excel',
                'admin.assets.log-template',
                'admin.assets.log-export',
                'admin.assets.sticker',
                'admin.assets.stickers',
                'admin.assets.stickers.pdf',
            ], true)) {
                return AssetAccess::canEnter($user);
            }

            if (in_array($routeName, [
                'admin.assets.store',
                'admin.assets.update',
                'admin.assets.archive',
                'admin.assets.bulk-transfer',
                'admin.assets.bulk-archive',
                'admin.assets.unassign',
                'admin.assets.accountability',
                'admin.assets.import',
                'admin.assets.import-workbook',
                'admin.assets.import-batches.reverse',
                'admin.assets.confirm-return',
            ], true)) {
                return AssetAccess::canManageAssets($user)
                    || AssetAccess::requiresAssetApproval($user)
                    || ($routeName === 'admin.assets.store' && AssetAccess::canEnter($user));
            }

            return AssetAccess::isFullManager($user);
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
