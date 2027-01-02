<?php

use App\Models\Announcement;
use App\Models\CompanyContent;
use App\Models\ResourceLink;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\CompanyContentController;
use App\Http\Controllers\Admin\SystemLogController;
use App\Http\Controllers\Admin\ResourceLinkController;
use App\Http\Controllers\Admin\AssetController;
use App\Http\Controllers\Admin\AssetSettingsController;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\CheckDutyMealAccess;
use App\Http\Middleware\PublicPageHeaders;
use App\Http\Controllers\Admin\DocumentController;
use App\Http\Controllers\Admin\AnnouncementController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Admin\DutyMealController;
use App\Http\Controllers\Admin\OrgChartController;
use App\Http\Controllers\Admin\AccessControlController;
use App\Http\Controllers\HrRequestController;
use App\Http\Controllers\HR\ManpowerRequestController;
use App\Http\Controllers\ProductController;
use App\Models\Department; 
use App\Http\Controllers\Auth\LinkExpired;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PurchaseRequestController;
use App\Http\Controllers\Auth\SetupAccountController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\PRPOStatusController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\Admin\AttendanceSettingsController;
use App\Http\Controllers\DevelopmentAccountSwitcherController;

Route::get('/', function () {
    return Inertia::render('Auth/Login', []);
});

// Whether the login still works. A page that stayed open asks this before it sends a save again.
Route::get('/signed-in', fn () => response()->json(['signed_in' => auth()->check()])->header('Cache-Control', 'no-store'))->name('signed-in');

Route::post('/forgot-password-notify', [AuthenticatedSessionController::class, 'requestPasswordReset'])
    ->name('password.request.admin');

Route::get('/assets/{asset}/public-image', [\App\Http\Controllers\AssetPhotoController::class, 'showPublicImage'])
    ->middleware(['signed', 'throttle:60,1'])->name('assets.public-image');

Route::get('/assets/{asset}/public-image-file', [\App\Http\Controllers\AssetPhotoController::class, 'showPublicImageFile'])
    ->middleware(['signed', 'throttle:1200,1,asset-photo'])->name('assets.public-image-file');

Route::get('/assets/{asset}/public-view', [\App\Http\Controllers\AssetPhotoController::class, 'showPublicAsset'])
    ->middleware(['signed', 'throttle:60,1', PublicPageHeaders::class])->name('assets.public-view');

// Permanent sticker QR link (see App\Support\AssetQrCode). Throttled so codes cannot be guessed by brute force.
Route::get('/a/{code}', [\App\Http\Controllers\AssetPhotoController::class, 'showPublicAssetByQrCode'])
    ->where('code', '[A-Za-z0-9]{6,16}')
    ->middleware(['throttle:60,1', PublicPageHeaders::class])
    ->name('assets.qr');

// The picture alone. Excel loads every photo in a masterlist at once, so it has its own, higher limit.
Route::get('/a/{code}/photo', [\App\Http\Controllers\AssetPhotoController::class, 'showPublicPhotoByQrCode'])
    ->where('code', '[A-Za-z0-9]{6,16}')
    ->middleware('throttle:1200,1,asset-photo')
    ->name('assets.qr.photo');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/notifications/ticketing-feed', function (Request $request) {
        $live = \App\Support\LiveChanges::header();
        $query = NotificationController::ticketRecipient($request)->notifications()->where('type', \App\Notifications\TicketNotification::class);
        // One query for every number: every open page asks this every 10 seconds.
        $groups = NotificationController::groupCounts($request->user());
        $response = response()->json([
            'notifications' => $query->orderByDesc('id')->limit(30)->get(),
            'unread' => $groups['tickets']['unread'],
            // Everything else, in the same check so the page does not have to ask twice.
            'portal' => [
                'notifications' => NotificationController::portalNotifications($request->user())->orderByDesc('id')->limit(20)->get(),
                'unread' => array_sum(array_column($groups, 'unread')) - $groups['tickets']['unread'],
                'total' => array_sum(array_column($groups, 'total')) - $groups['tickets']['total'],
            ],
            'groups' => $groups,
        ]);
        // Nothing new: the browser keeps its copy, and mobile data is spared the same list over and over.
        $response->setEtag(md5($response->getContent()), true)->setPrivate()->headers->addCacheControlDirective('no-cache');
        $response->isNotModified($request);
        // Beside the notifications, not in them: a change of an asset does not send the list again.
        $response->headers->set(\App\Support\LiveChanges::HEADER, $live);

        return $response;
    })->middleware('throttle:30,1,ticketing-feed')->name('notifications.ticketing-feed');

    Route::post('/notifications/ticketing-feed/{id}/read', function (Request $request, $id) {
        NotificationController::ticketRecipient($request)->notifications()
            ->where('type', \App\Notifications\TicketNotification::class)->findOrFail($id)->markAsRead();
        return response()->json(['success' => true]);
    })->name('notifications.ticketing-read');

    Route::post('/spreadsheet-import/export', [\App\Http\Controllers\SpreadsheetImportController::class, 'export'])->middleware('throttle:20,1');
    Route::post('/spreadsheet-import/read', [\App\Http\Controllers\SpreadsheetImportController::class, 'read'])->middleware('throttle:20,1');
    Route::post('/spreadsheet-import/template', [\App\Http\Controllers\SpreadsheetImportController::class, 'template'])->middleware('throttle:20,1');

    Route::get('/task-module/settings/task-ids', [\App\Http\Controllers\TaskIdSettingsController::class,'show'])->name('tasks.ids.show');
    Route::post('/task-module/settings/task-ids', [\App\Http\Controllers\TaskIdSettingsController::class,'update'])->name('tasks.ids.update');
    Route::get('/task-module/records', [\App\Http\Controllers\TaskModuleController::class, 'index'])->name('tasks.records.index');
    Route::get('/task-module/settings/scoring', [\App\Http\Controllers\TaskScoringController::class,'show'])->name('tasks.scoring.show');
    Route::post('/task-module/settings/scoring', [\App\Http\Controllers\TaskScoringController::class,'update'])->name('tasks.scoring.update');
    Route::get('/task-module/leaderboard', [\App\Http\Controllers\TaskModuleController::class, 'leaderboard'])->middleware('throttle:30,1')->name('tasks.records.leaderboard');
    Route::post('/task-module/records', [\App\Http\Controllers\TaskModuleController::class, 'store'])->middleware('throttle:60,1')->name('tasks.records.store');
    Route::post('/task-module/turnover-batch', [\App\Http\Controllers\TaskModuleController::class, 'turnoverBatch'])->middleware('throttle:20,1')->name('tasks.turnover.batch');
    Route::post('/task-module/turnover', [\App\Http\Controllers\TaskModuleController::class, 'turnover'])->middleware('throttle:60,1')->name('tasks.turnover');
    Route::delete('/task-module/records', [\App\Http\Controllers\TaskModuleController::class, 'destroy'])->name('tasks.records.destroy');

    // Serve the Task Module UI with account identities matched to the confirmed staff roster.
    Route::get('/task-module', function (Request $request) {
        // Setup access follows the authenticated account, never the selectable UI preview role.
        $isTaskAdmin = strtolower(trim($request->user()->role?->name ?? '')) === 'admin';
        $taskAccess = app(\App\Services\TaskModuleAccess::class);
        abort_unless($taskAccess->active($request->user()), 403);
        $serverReady = config('task_module.server_enabled') && \Illuminate\Support\Facades\Schema::hasTable('task_module_records') && \Illuminate\Support\Facades\Schema::hasTable('task_module_events');
        abort_if(app()->environment('production') && !$serverReady, 503, 'Shared Task Module storage must be configured before use.');
        abort_if($request->query('view') === 'Workspace Setup' && !$isTaskAdmin, 403);
        abort_if($request->query('view') === 'Team Progress' && !\App\Services\TaskScoring::canView($request->user()),403);
        return Inertia::render('Tasks/Index', [
            'taskLeaderboardAllowed' => \App\Services\TaskScoring::canView($request->user()),
            'taskIdFormat' => \App\Services\TaskIdSettings::current(),
            'taskAdmin' => $isTaskAdmin,
            'taskViewer' => [
                'id' => $request->user()->id, 'name' => $request->user()->name,
                'role' => $taskAccess->role($request->user()),
                'department' => $taskAccess->department($request->user()),
                'position' => $taskAccess->position($request->user()),
                'branch' => $request->user()->branch?->name,
                'availableBranches' => $taskAccess->branches($request->user()),
            ],
            'taskServerEnabled' => config('task_module.server_enabled') && \Illuminate\Support\Facades\Schema::hasTable('task_module_records'),
            'taskEmailMode' => config('task_module.email_mode'),
            // Serialize directory fields only; never send account credentials or device data.
            'taskDirectory' => [
                'authoritative' => (bool) config('task_module.server_enabled'),
                'users' => \App\Models\User::with(['department:id,name', 'position:id,name', 'branch:id,name', 'branches:id,name'])
                    ->orderBy('name')->get()->map(fn ($user) => [
                        'id' => $user->id, 'name' => $user->name,
                        'department' => $user->department?->name, 'position' => $user->position?->name,
                        'branch' => $user->branch?->name, 'branches' => $user->branches->pluck('name')->values(),
                        'status' => $user->status,
                        'taskAccess' => [
                            'role' => app(\App\Services\TaskModuleAccess::class)->role($user),
                            'position' => app(\App\Services\TaskModuleAccess::class)->position($user),
                            'department' => app(\App\Services\TaskModuleAccess::class)->department($user),
                            'branches' => app(\App\Services\TaskModuleAccess::class)->branches($user),
                        ],
                    ]),
            ],
        ]);
    })->name('tasks.index');

    Route::prefix('tickets')->name('tickets.')->group(function () {
        Route::get('/faq/{faq}', [\App\Http\Controllers\TicketFaqController::class, 'show'])->whereNumber('faq')->name('faq.show');
        Route::get('/admin/faqs', [\App\Http\Controllers\TicketFaqController::class, 'index'])->name('faq.admin');
        Route::get('/admin/faqs/approvals', [\App\Http\Controllers\TicketFaqController::class, 'approvals'])->name('faq.approvals');
        Route::patch('/admin/faqs/approvals/{edit}', [\App\Http\Controllers\TicketFaqController::class, 'review'])->whereNumber('edit')->name('faq.review');
        Route::delete('/admin/faqs/{faq}', [\App\Http\Controllers\TicketFaqController::class, 'destroy'])->whereNumber('faq')->name('faq.destroy');
        Route::post('/admin/faqs', [\App\Http\Controllers\TicketFaqController::class, 'store'])->name('faq.store');
        Route::patch('/admin/faqs/{faq}', [\App\Http\Controllers\TicketFaqController::class, 'update'])->whereNumber('faq')->name('faq.update');

        // Record IDs are numeric: unknown text paths must not match write-only endpoints.
        // Named screen paths share the existing role and filter checks.
        foreach (['dashboard', 'all', 'open', 'closed', 'assigned', 'leaderboard', 'locations', 'revisions', 'handover', 'admin'] as $view) {
            Route::get('/'.$view, [\App\Http\Controllers\TicketController::class, 'index'])
                ->defaults('ticket_view', $view)->name($view);
        }
        Route::get('/admin/locations', [\App\Http\Controllers\TicketController::class, 'index'])->defaults('ticket_view', 'locations')->name('admin.locations');
        Route::get('/admin/sla', [\App\Http\Controllers\TicketController::class, 'index'])->defaults('ticket_view', 'sla_settings')->name('admin.sla');
        Route::post('/admin/priorities', [\App\Http\Controllers\TicketPriorityController::class, 'store'])->name('priorities.store');
        Route::patch('/admin/priorities/{priority}', [\App\Http\Controllers\TicketPriorityController::class, 'update'])->whereNumber('priority')->name('priorities.update');
        Route::delete('/admin/priorities/{priority}', [\App\Http\Controllers\TicketPriorityController::class, 'destroy'])->whereNumber('priority')->name('priorities.destroy');
        Route::post('/admin/priorities/{priority}/restore', [\App\Http\Controllers\TicketPriorityController::class, 'restore'])->whereNumber('priority')->name('priorities.restore');
        Route::get('/admin/handover', [\App\Http\Controllers\TicketController::class, 'index'])
            ->defaults('ticket_view', 'handover')->name('admin.handover');
        Route::get('/export', [\App\Http\Controllers\TicketController::class, 'index'])->name('export');
        Route::post('/handover', [\App\Http\Controllers\TicketController::class, 'storeHandover'])->name('handover.store');
        Route::delete('/handover/{handover}', [\App\Http\Controllers\TicketController::class, 'revokeHandover'])->whereNumber('handover')->name('handover.revoke');
        Route::patch('/{ticket}/handover-assignment', [\App\Http\Controllers\TicketController::class, 'assignDuringHandover'])->whereNumber('ticket')->name('handover.assign');
        Route::patch('/revisions/{ticket}', [\App\Http\Controllers\TicketController::class, 'resubmitRevision'])->whereNumber('ticket')->name('revisions.update');
        Route::get('/assets/search', [\App\Http\Controllers\TicketController::class, 'searchAssets'])->name('assets.search');
        Route::put('/{ticket}/asset', [\App\Http\Controllers\TicketController::class, 'linkAsset'])->whereNumber('ticket')->name('asset');
        Route::post('/locations', [\App\Http\Controllers\TicketController::class, 'storeLocation'])->name('locations.store');
        Route::delete('/locations/{ticketLocation}', [\App\Http\Controllers\TicketController::class, 'destroyLocation'])->whereNumber('ticketLocation')->name('locations.destroy');
        Route::get('/import-template', [\App\Http\Controllers\TicketController::class, 'workbookTemplate'])->name('template');
        Route::post('/import', [\App\Http\Controllers\TicketController::class, 'workbookImport'])->name('import')->block(30, 30);
    });
    Route::get('/tickets/create', [\App\Http\Controllers\TicketController::class, 'index'])->name('tickets.create');
    Route::get('/tickets', [\App\Http\Controllers\TicketController::class, 'index'])->name('tickets.index');
    Route::post('/tickets', [\App\Http\Controllers\TicketController::class, 'store'])->name('tickets.store');
    Route::patch('/tickets/{ticket}', [\App\Http\Controllers\TicketController::class, 'update'])->whereNumber('ticket')->name('tickets.update');

    Route::middleware('throttle:60,1')->prefix('dev/account-switcher')->name('dev.account-switcher.')->group(function () {
        Route::get('/users', [DevelopmentAccountSwitcherController::class, 'users'])->name('users');
        Route::post('/switch/{target}', [DevelopmentAccountSwitcherController::class, 'switch'])->name('switch');
        Route::post('/restore', [DevelopmentAccountSwitcherController::class, 'restore'])->name('restore');
    });

    // --- HR MODULE (User Requests) ---
    Route::get('/hr-module', [HrRequestController::class, 'index'])->name('hr.index');
    Route::post('/hr-module/request', [HrRequestController::class, 'store'])->name('hr.store');

    Route::get('/my-assets', [\App\Http\Controllers\Staff\MyAssetController::class, 'index'])->name('staff.assets.index');
    Route::post('/my-assets/accept', [\App\Http\Controllers\Staff\MyAssetController::class, 'accept'])->name('staff.assets.accept');
    Route::get('/accountability-forms/{form}/scans/{index}', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'scan'])->whereNumber(['form', 'index'])->name('accountability-forms.scan');
    Route::get('/my-assets/export-excel', [\App\Http\Controllers\Staff\MyAssetController::class, 'exportExcel'])->name('staff.assets.export-excel');
    // Staff self-service: the employee's own record, never queued for approval.
    Route::post('/my-assets/{asset}/issues', [\App\Http\Controllers\Staff\AssetStaffRequestController::class, 'storeIssue'])->middleware('throttle:20,1,asset-issue')->name('staff.assets.issues.store');
    Route::post('/my-assets/{asset}/return-requests', [\App\Http\Controllers\Staff\AssetStaffRequestController::class, 'storeReturn'])->middleware('throttle:20,1,asset-return')->name('staff.assets.return-requests.store');
    Route::post('/my-assets/assignments/{assignment}/acknowledge', [\App\Http\Controllers\Staff\AssetAcknowledgmentController::class, 'store'])->name('staff.assets.acknowledge');
    // Asset Photo Routes - both unprefixed and admin-prefixed for compatibility
    Route::post('/asset-photos', [\App\Http\Controllers\AssetPhotoController::class, 'submit'])->name('asset-photos.submit');
    Route::get('/asset-photos/capture', [\App\Http\Controllers\AssetPhotoController::class, 'capture'])->name('asset-photos.capture');
    Route::get('/asset-photos/{submission}/preview', [\App\Http\Controllers\AssetPhotoController::class, 'preview'])->name('asset-photos.preview');
    Route::get('/assets/{asset}/photo', [\App\Http\Controllers\AssetPhotoController::class, 'showApproved'])->name('assets.photo.show');
    Route::get('/asset-photos/review', [\App\Http\Controllers\AssetPhotoController::class, 'index'])->name('asset-photos.review');
    Route::patch('/asset-photos/{submission}', [\App\Http\Controllers\AssetPhotoController::class, 'decide'])->name('asset-photos.decide');
    Route::post('/asset-photos/bulk-decide', [\App\Http\Controllers\AssetPhotoController::class, 'bulkDecide'])->name('asset-photos.bulk-decide');

    // Keep existing photo-review URLs and decision endpoints compatible; the index redirects to Asset Approvals.
    Route::get('/asset-photo-review', [\App\Http\Controllers\AssetPhotoController::class, 'index'])->name('asset-photo-review.index');
    Route::post('/asset-photo-review', [\App\Http\Controllers\AssetPhotoController::class, 'submit'])->name('asset-photo-review.submit');
    // Register fixed paths before the {submission} route so "bulk-decide" is not
    // mistaken for a submission ID (which caused the reject action to 404).
    Route::post('/asset-photo-review/bulk-decide', [\App\Http\Controllers\AssetPhotoController::class, 'bulkDecide'])->name('asset-photo-review.bulk-decide');
    Route::post('/asset-photo-review/{submission}', [\App\Http\Controllers\AssetPhotoController::class, 'decide'])->whereNumber('submission')->name('asset-photo-review.decide');
    Route::get('/asset-photo-review/{submission}/preview', [\App\Http\Controllers\AssetPhotoController::class, 'preview'])->name('asset-photo-review.preview');
    
    // --- HR MODULE (Admin Management) --- 
    Route::get('/hr-module/admin', [HrRequestController::class, 'adminIndex'])->name('hr.admin.index');
    Route::patch('/hr-module/admin/{hrRequest}/status', [HrRequestController::class, 'updateStatus'])->name('hr.admin.update-status');
    // --- NEW: HR MODULE (Accounting Approvals) ---
    Route::get('/hr-module/accounting-approvals', [HrRequestController::class, 'accountingApprovals'])->name('hr.accounting.index');
    Route::patch('/hr-module/accounting-approvals/{hrRequest}/status', [HrRequestController::class, 'updateAccountingStatus'])->name('hr.accounting.update');

    // --- OVERVIEW DASHBOARD ---
    Route::get('/dashboard', function () {
        $user = Auth::user();
        $userRole = strtolower(trim($user->role->name ?? ''));
        $isGlobalViewer = $userRole === 'admin' || str_contains($userRole, 'director');

        $query = App\Models\Announcement::with(['priorityLevel', 'branches', 'comments.user:id,name,image_path'])->latest();

        if (!$isGlobalViewer) {
            $branchIds = [$user->branch_id];

            $rotating = Illuminate\Support\Facades\DB::table('branch_user')
                ->where('user_id', $user->id)
                ->pluck('branch_id')
                ->toArray();

            $allowedBranchIds = array_values(array_unique(array_filter(array_merge($branchIds, $rotating))));

            if (empty($allowedBranchIds)) {
                $query->where('id', 0);
            } else {
                $query->whereHas('branches', function ($q) use ($allowedBranchIds) {
                    $q->whereIn('branches.id', $allowedBranchIds);
                });
            }
        }

        return Inertia::render('Overview', [
            'announcements' => $query->get(),
            'contents' => CompanyContent::all()
        ]);
    })->name('dashboard');


    // --- ANNOUNCEMENTS BOARD ---
    Route::get('/dashboard/announcements', function () {
        $user = Auth::user();
        $userRole = strtolower(trim($user->role->name ?? ''));
        $isGlobalViewer = $userRole === 'admin' || str_contains($userRole, 'director');

        $query = App\Models\Announcement::with(['priorityLevel', 'branches', 'comments.user:id,name,image_path'])->latest();

        if (!$isGlobalViewer) {
            $branchIds = [$user->branch_id];
            $rotating = Illuminate\Support\Facades\DB::table('branch_user')->where('user_id', $user->id)->pluck('branch_id')->toArray();
            $allowedBranchIds = array_values(array_unique(array_filter(array_merge($branchIds, $rotating))));

            if (empty($allowedBranchIds)) {
                $query->where('id', 0);
            } else {
                $query->whereHas('branches', function ($q) use ($allowedBranchIds) {
                    $q->whereIn('branches.id', $allowedBranchIds);
                });
            }
        }

        return Inertia::render('Dashboard', [
            'announcements' => $query->get()
        ]);
    })->name('dashboard.announcements');

    // --- MISSION & VISION ---
    Route::get('/dashboard/mission-vision', function () {
        $contents = CompanyContent::all();

        return Inertia::render('MissionVision', [
            'contents' => $contents
        ]);
    })->name('dashboard.mission-vision');

    // --- UPDATED: RESOURCES LINKS ---
    Route::get('/resources/internal-links', function () {
        $links = ResourceLink::where('type', 'internal')
            ->where('is_active', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        return Inertia::render('Resources/InternalLinks', [
            'links' => $links
        ]);
    })->name('resources.internal');

    Route::get('/resources/external-links', function () {
        $links = ResourceLink::where('type', 'external')
            ->where('is_active', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        return Inertia::render('Resources/ExternalLinks', [
            'links' => $links
        ]);
    })->name('resources.external');

    // --- ORGANIZATIONAL CHART (USER VIEW) ---
    Route::get('/dashboard/org-chart', [OrgChartController::class, 'userIndex'])->name('dashboard.org-chart');

    Route::get('/documents', [DocumentController::class, 'index'])
        ->middleware('auth', 'admin_acl:documents')
        ->name('admin.documents.index');

    Route::get('/documents/{document}/view/{filename?}', [DocumentController::class, 'show'])
        ->middleware('auth', 'admin_acl:documents')
        ->name('documents.show');
});


Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // 🔐 PERMISSION REFRESH ROUTES: Allow users to refresh permissions without logging out
    Route::post('/permissions/refresh', [PermissionController::class, 'refreshPermissions'])->name('permissions.refresh');
    Route::post('/permissions/clear-session-cache', [PermissionController::class, 'clearSessionCache'])->name('permissions.clear-session-cache');

    // Staff Duty Meal Routes
    Route::get('/duty-meals/my-duty-meals', [\App\Http\Controllers\Staff\DutyMealController::class, 'index'])->name('staff.duty-meals.index');
    Route::patch('/my-duty-meals/{participantId}/choice', [\App\Http\Controllers\Staff\DutyMealController::class, 'updateChoice'])->name('staff.duty-meals.choice');
    Route::post('/duty-meals/bulk-lock-in', [App\Http\Controllers\Staff\DutyMealController::class, 'bulkLockIn'])
    ->name('staff.duty-meals.bulk-lock-in');

    Route::post('/notifications/{id}/mark-as-read', function (Request $request, $id) {
        $user = $request->user();
        if ($user) {
            $notification = $user->notifications()->findOrFail($id);
            $notification->markAsRead();
        }
        // The panel only needs to know that it worked; a redirect would send the whole page again.
        return $request->wantsJson() ? response()->noContent() : back();
    })->name('notifications.read');

    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
    Route::post('/notifications/clear', [NotificationController::class, 'clear'])->name('notifications.clear');
    Route::get('/notifications/load-more', [NotificationController::class, 'loadMore'])->name('notifications.load-more');
    Route::get('/admin/asset-masterlist', [\App\Http\Controllers\Admin\AssetController::class, 'masterlist'])->name('admin.asset-masterlist');
    Route::get('/asset-masterlist/pdf', [\App\Http\Controllers\Admin\AssetExportController::class, 'pdf'])->name('masterlist.pdf');
});


Route::middleware(['auth', AdminMiddleware::class])->prefix('admin')->name('admin')->group(function(){
    
    Route::post('/quick-departments', function(Illuminate\Http\Request $request) {
        $request->validate(['name' => 'required|string|max:255']);
        Department::firstOrCreate(['name' => $request->name]);
        return back();
    })->name('.departments.quick-store');

    Route::delete('/quick-departments/{name}', function($name) {
        Department::where('name', $name)->delete();
        return back();
    })->name('.departments.quick-destroy');

    Route::get('/logs', [SystemLogController::class, 'index'])->name('.logs.index');
    Route::get('/logs/export', [SystemLogController::class, 'export'])->name('.logs.export');

    Route::get('/dashboard', function(){
        $totalActiveEmployees = \App\Models\User::whereIn('status', ['Active', 'Password Reset'])->count();
        $totalBranches = \App\Models\Branch::count();

        $activeSessions = DB::table('sessions')
            ->whereNotNull('user_id')
            ->where('last_activity', '>=', now()->subMinutes(15)->getTimestamp())
            ->distinct('user_id')
            ->count('user_id');

        return Inertia::render('Admin/AdminDashboard', [
            'totalActiveEmployees' => $totalActiveEmployees,
            'totalBranches' => $totalBranches,
            'activeSessions' => $activeSessions,
        ]);
    })->name('.dashboard');

    // EMPLOYEE MANAGEMENT ROUTES
    Route::get('/employees', [EmployeeController::class, 'index'])->name('.employees');
    Route::post('/positions', [EmployeeController::class, 'storePosition'])->name('.positions.store');
    Route::post('/branches', [EmployeeController::class, 'storeBranch'])->name('.branches.store');
    
    Route::post('/departments', [EmployeeController::class, 'storeDepartment'])->name('.departments.store');
    Route::delete('/departments/{department}', [EmployeeController::class, 'destroyDepartment'])->name('.departments.destroy');
    
    Route::post('/roles', [EmployeeController::class, 'storeRole'])->name('.roles.store');
    Route::post('/users', [EmployeeController::class, 'storeUser'])->name('.users.store');

    Route::put('/users/{user}', [EmployeeController::class, 'updateUser'])->name('.users.update');
    Route::patch('/users/{user}/reset-device', [EmployeeController::class, 'resetDevice'])->name('.users.reset-device');
    Route::patch('/users/{user}/toggle-status', [EmployeeController::class, 'toggleStatus'])->name('.users.toggle-status');
    Route::patch('/users/{user}/toggle-comment-ban', [EmployeeController::class, 'toggleCommentBan'])->name('.users.toggle-comment-ban');

    Route::post('/users/bulk-send-links', [EmployeeController::class, 'bulkSendLinks'])->name('.users.bulk-send-links');
    Route::patch('/users/bulk-device-limit', [EmployeeController::class, 'bulkUpdateDeviceLimit'])->name('.users.bulk-update-device-limit');
    Route::patch('/users/bulk-reset-device', [EmployeeController::class, 'bulkResetDevice'])->name('.users.bulk-reset-device');
    Route::patch('/users/bulk-toggle-status', [EmployeeController::class, 'bulkToggleStatus'])->name('.users.bulk-toggle-status');
    Route::patch('/users/bulk-toggle-comment-ban', [EmployeeController::class, 'bulkToggleCommentBan'])->name('.users.bulk-toggle-comment-ban');
    Route::delete('/users/bulk-destroy', [EmployeeController::class, 'bulkDestroy'])->name('.users.bulk-destroy');

    Route::delete('/users/{user}', [EmployeeController::class, 'destroy'])->name('.users.destroy');
    Route::delete('/roles/{role}', [EmployeeController::class, 'destroyRole'])->name('.roles.destroy');
    Route::delete('/positions/{position}', [EmployeeController::class, 'destroyPosition'])->name('.positions.destroy');
    Route::delete('/branches/{branch}', [EmployeeController::class, 'destroyBranch'])->name('.branches.destroy');

    Route::get('/employees/export', [EmployeeController::class, 'export'])->name('.employees.export');
    Route::get('/employees/import-template', [EmployeeController::class, 'downloadTemplate'])->name('.employees.template');
    Route::post('/employees/import', [EmployeeController::class, 'import'])->name('.employees.import');

    Route::get('/company-content', [CompanyContentController::class, 'index'])->name('.company-content.index');
    Route::post('/company-content', [CompanyContentController::class, 'store'])->name('.company-content.store');
    Route::put('/company-content/{companyContent}', [CompanyContentController::class, 'update'])->name('.company-content.update');
    Route::delete('/company-content/{companyContent}', [CompanyContentController::class, 'destroy'])->name('.company-content.destroy');

    Route::post('/company-content/type', [CompanyContentController::class, 'storeType'])->name('.company-content.type.store');
    Route::put('/company-content/type/{type}', [CompanyContentController::class, 'updateType'])->name('.company-content.type.update');
    Route::delete('/company-content/type/{type}', [CompanyContentController::class, 'destroyType'])->name('.company-content.type.destroy');

    Route::get('/announcements', [AnnouncementController::class, 'index'])->name('.announcements.index');
    Route::post('/announcements', [AnnouncementController::class, 'store'])->name('.announcements.store');
    Route::put('/announcements/{announcement}', [AnnouncementController::class, 'update'])->name('.announcements.update');
    Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy'])->name('.announcements.destroy');
    Route::post('/announcements/priority', [AnnouncementController::class, 'storePriority'])->name('.announcements.priority.store');
    Route::put('/announcements/priority/{priority}', [AnnouncementController::class, 'updatePriority'])->name('.announcements.priority.update');
    Route::delete('/announcements/priority/{priority}', [AnnouncementController::class, 'destroyPriority'])->name('.announcements.priority.destroy');

    Route::post('/org-chart/asset', [OrgChartController::class, 'storeAsset'])->name('.org-chart.asset.store');
    Route::get('/org-chart', [OrgChartController::class, 'index'])->name('.org-chart.index');
    Route::post('/org-chart/structure', [OrgChartController::class, 'saveStructure'])->name('.org-chart.structure.save');
    Route::post('/org-chart', [OrgChartController::class, 'store'])->name('.org-chart.store');
    Route::put('/org-chart/{member}', [OrgChartController::class, 'update'])->name('.org-chart.update');
    Route::post('/org-chart/reorder', [OrgChartController::class, 'reorder'])->name('.org-chart.reorder');
    Route::delete('/org-chart/{member}', [OrgChartController::class, 'destroy'])->name('.org-chart.destroy');

    Route::post('/documents', [DocumentController::class, 'store'])->name('.documents.store');
    Route::put('/documents/{document}', [DocumentController::class, 'update'])->name('.documents.update');
    Route::delete('/documents/{document}', [DocumentController::class, 'destroy'])->name('.documents.destroy');

    Route::post('/documents/category', [DocumentController::class, 'storeCategory'])->name('.documents.category.store');
    Route::patch('/documents/category/{id}', [DocumentController::class, 'updateCategory'])->name('.documents.category.update');
    Route::delete('/documents/category/{id}', [DocumentController::class, 'destroyCategory'])->name('.documents.category.destroy');
    Route::patch('/documents/category/{id}/toggle-downloadable', [DocumentController::class, 'toggleDownloadable'])->name('.documents.category.toggle-downloadable');

    Route::post('/resource-links/reorder', [ResourceLinkController::class, 'reorder'])->name('.resource-links.reorder');
    Route::get('/resource-links', [ResourceLinkController::class, 'index'])->name('.resource-links.index');
    Route::post('/resource-links', [ResourceLinkController::class, 'store'])->name('.resource-links.store');
    Route::put('/resource-links/{resourceLink}', [ResourceLinkController::class, 'update'])->name('.resource-links.update');
    Route::delete('/resource-links/{resourceLink}', [ResourceLinkController::class, 'destroy'])->name('.resource-links.destroy');

    Route::get('/assets/approvals', [\App\Http\Controllers\Admin\AssetApprovalController::class, 'index'])->name('.assets.approvals.index');
    Route::get('/assets/approvals/{change}/files/{file}', [\App\Http\Controllers\Admin\AssetApprovalController::class, 'downloadFile'])->whereNumber('file')->name('.assets.approvals.files.download');
    Route::post('/assets/approvals/{change}/approve', [\App\Http\Controllers\Admin\AssetApprovalController::class, 'approve'])->name('.assets.approvals.approve');
    Route::post('/assets/approvals/bulk-approve', [\App\Http\Controllers\Admin\AssetApprovalController::class, 'bulkApprove'])->name('.assets.approvals.bulk-approve');
    Route::post('/assets/approvals/{change}/reject', [\App\Http\Controllers\Admin\AssetApprovalController::class, 'reject'])->name('.assets.approvals.reject');
    Route::post('/assets/approvals/delegations', [\App\Http\Controllers\Admin\AssetApprovalController::class, 'storeDelegation'])->name('.assets.approvals.delegations.store');
    Route::delete('/assets/approvals/delegations/{delegation}', [\App\Http\Controllers\Admin\AssetApprovalController::class, 'revokeDelegation'])->name('.assets.approvals.delegations.revoke');
    Route::post('/assets/approvals/handoffs', [\App\Http\Controllers\Admin\AssetApprovalController::class, 'storeHandoff'])->name('.assets.approvals.handoffs.store');
    Route::post('/assets/approvals/handoffs/{handoff}/take-back', [\App\Http\Controllers\Admin\AssetApprovalController::class, 'takeBackHandoff'])->name('.assets.approvals.handoffs.take-back');
    Route::prefix('/assets/forms')->name('.assets.forms.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'index'])->name('index');
        Route::get('/find', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'find'])->name('find');
        Route::get('/more', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'more'])->name('more');
        Route::post('/way', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'way'])->name('way');
        Route::get('/people/{user}', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'person'])->name('person');
        Route::post('/people/{user}/remind', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'remind'])->middleware('throttle:60,1')->name('remind');
        Route::get('/people/{user}/print', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'print'])->name('print');
        Route::get('/{form}', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'show'])->whereNumber('form')->name('show');
        Route::get('/{form}/print', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'printAgain'])->whereNumber('form')->name('print-again');
        Route::post('/{form}/upload', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'upload'])->whereNumber('form')->name('upload');
        Route::post('/{form}/approve', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'approve'])->whereNumber('form')->name('approve');
        Route::post('/{form}/return', [\App\Http\Controllers\Admin\AccountabilityFormController::class, 'returnToIt'])->whereNumber('form')->name('return');
    });
    Route::get('/assets/history', [\App\Http\Controllers\Admin\AssetHistoryController::class, 'index'])->name('.assets.history');

    Route::post('/assets/bulk-transfer', [\App\Http\Controllers\Admin\AssetController::class, 'bulkTransfer'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.bulk-transfer');
    Route::post('/assets/bulk-archive', [\App\Http\Controllers\Admin\AssetArchiveController::class, 'bulkArchive'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.bulk-archive');
    Route::post('/assets/unassign', [\App\Http\Controllers\Admin\AssetController::class, 'unassign'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.unassign');
    Route::post('/assets/set', [\App\Http\Controllers\Admin\AssetSetController::class, 'store'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.set');
    Route::post('/assets/set/remove', [\App\Http\Controllers\Admin\AssetSetController::class, 'remove'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.set.remove');
    Route::post('/assets/{asset}/accountability', [\App\Http\Controllers\Admin\AssetController::class, 'syncAccountability'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.accountability')
        ->missing(fn ($request) => \App\Support\AssetRules::refuseArchived([$request->route('asset')]) ?? abort(404));
    Route::post('/assets/export-tasks', [\App\Http\Controllers\Admin\AssetTaskController::class, 'export'])->name('.assets.tasks.export');
    Route::post('/assets/sticker-tasks', [\App\Http\Controllers\Admin\AssetTaskController::class, 'stickers'])->name('.assets.tasks.stickers');
    Route::get('/assets/tasks/{task}', [\App\Http\Controllers\Admin\AssetTaskController::class, 'show'])->name('.assets.tasks.show');
    Route::get('/assets/tasks/{task}/download', [\App\Http\Controllers\Admin\AssetTaskController::class, 'download'])->name('.assets.tasks.download');
    Route::post('/assets/import-check', [\App\Http\Controllers\Admin\AssetImportController::class, 'check'])->name('.assets.import-check');
    Route::post('/assets/import-workbook', [\App\Http\Controllers\Admin\AssetImportController::class, 'importSpreadsheet'])->middleware(\App\Support\CheckedImportFile::class)->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.import-workbook');
    Route::get('/assets/import-batches', [\App\Http\Controllers\Admin\AssetImportBatchController::class, 'index'])->name('.assets.import-batches');
    Route::get('/assets/import-batches/{batch}/download', [\App\Http\Controllers\Admin\AssetImportBatchController::class, 'download'])->name('.assets.import-batches.download');
    Route::post('/assets/import-batches/{batch}/reverse', [\App\Http\Controllers\Admin\AssetImportBatchController::class, 'reverse'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.import-batches.reverse');
    Route::post('/assets/log-template', [\App\Http\Controllers\Admin\AssetImportController::class, 'logTemplateDownload'])->name('.assets.log-template');
    Route::get('/assets/import-template', [\App\Http\Controllers\Admin\AssetImportController::class, 'downloadTemplate'])->name('.assets.template');
    Route::post('/assets/log-export', [\App\Http\Controllers\Admin\AssetExportController::class, 'logExport'])->name('.assets.log-export');

    Route::get('/assets/missing-details', [\App\Http\Controllers\Admin\AssetMissingDetailsController::class, 'index'])->name('.assets.missing-details');
    Route::post('/assets/missing-details', [\App\Http\Controllers\Admin\AssetMissingDetailsController::class, 'fill'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.missing-details.fill');
    Route::get('/assets/settings', [AssetSettingsController::class, 'index'])->name('.assets.settings');
    Route::put('/assets/settings/qr-upload', [AssetSettingsController::class, 'switchQrUpload'])->name('.assets.settings.qr-upload');
    Route::post('/assets/settings/options', [AssetSettingsController::class, 'storeOption'])->name('.assets.settings.options.store');
    Route::put('/assets/settings/options/{option}', [AssetSettingsController::class, 'updateOption'])->name('.assets.settings.options.update');
    Route::delete('/assets/settings/options/{option}', [AssetSettingsController::class, 'destroyOption'])->name('.assets.settings.options.destroy');
    Route::post('/assets/settings/locations', [AssetSettingsController::class, 'storeLocation'])->name('.assets.settings.locations.store');
    Route::put('/assets/settings/locations/{location}', [AssetSettingsController::class, 'updateLocation'])->name('.assets.settings.locations.update');
    Route::delete('/assets/settings/locations/{location}', [AssetSettingsController::class, 'destroyLocation'])->name('.assets.settings.locations.destroy');
    Route::put('/assets/settings/branches/{branch}/tag-prefix', [AssetSettingsController::class, 'updateBranchPrefix'])->name('.assets.settings.branch-prefixes.update');

    Route::get('/assets/{asset}/sticker', [\App\Http\Controllers\Admin\AssetExportController::class, 'sticker'])->name('.assets.sticker');
    Route::get('/assets/{asset}/details', [\App\Http\Controllers\Admin\AssetController::class, 'details'])->whereNumber('asset')->name('.assets.details');
    Route::get('/assets/{asset}/accountability-history', [\App\Http\Controllers\Admin\AssetController::class, 'accountabilityHistory'])->name('.assets.accountability-history');
    // Paper acknowledgments record a fact without changing holders, so they are not queued for approval.
    Route::post('/assets/assignments/acknowledge-paper', [\App\Http\Controllers\Admin\AssetAcknowledgmentController::class, 'paperBulk'])->name('.assets.assignments.acknowledge-paper-bulk');
    Route::get('/assets/staff-requests', [\App\Http\Controllers\Admin\AssetStaffRequestController::class, 'index'])->name('.assets.staff-requests.index');
    Route::patch('/assets/staff-requests/{staffRequest}', [\App\Http\Controllers\Admin\AssetStaffRequestController::class, 'update'])->name('.assets.staff-requests.update');
    Route::post('/assets/staff-requests/{staffRequest}/confirm-return', [\App\Http\Controllers\Admin\AssetStaffRequestController::class, 'confirmReturn'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.confirm-return');
    Route::post('/assets/assignments/{assignment}/acknowledge-paper', [\App\Http\Controllers\Admin\AssetAcknowledgmentController::class, 'paper'])->name('.assets.assignments.acknowledge-paper');
    Route::get('/assets', [\App\Http\Controllers\Admin\AssetController::class, 'index'])->name('.assets.index');
    Route::post('/assets/search', [\App\Http\Controllers\Admin\AssetController::class, 'search'])->name('.assets.search');
    Route::get('/assets/pick', [\App\Http\Controllers\Admin\AssetController::class, 'pick'])->name('.assets.pick');
    Route::post('/assets/rows/{page}', [\App\Http\Controllers\Admin\AssetController::class, 'rows'])->whereIn('page', \App\Support\AssetPageRows::PAGES)->name('.assets.rows');
    Route::get('/assets/live/{page}', [\App\Http\Controllers\Admin\AssetController::class, 'changedRows'])->whereIn('page', \App\Support\AssetPageRows::PAGES)->name('.assets.live');
    Route::get('/assets/approvals/count', fn (\Illuminate\Http\Request $request) => ['count' => \App\Support\AssetAccess::pendingApprovalCount($request->user()), 'forms' => \App\Support\AssetAccess::waitingFormCount($request->user())])->name('.assets.approvals.count');
    Route::get('/assets/archived', [\App\Http\Controllers\Admin\AssetArchiveController::class, 'archived'])->name('.assets.archived');
    Route::get('/assets/archived/export', [\App\Http\Controllers\Admin\AssetArchiveController::class, 'exportArchivedAssets'])->name('.assets.archived.export');
    Route::post('/assets/{asset}/archive', [\App\Http\Controllers\Admin\AssetArchiveController::class, 'archive'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.archive')
        ->missing(fn ($request) => \App\Support\AssetRules::refuseArchived([$request->route('asset')]) ?? abort(404));
    Route::get('/assets/archived/{archivedAsset}/proof', [\App\Http\Controllers\Admin\AssetArchiveController::class, 'archivedProof'])->name('.assets.archived.proof');
    Route::post('/assets/archived/{archivedAsset}/restore', [\App\Http\Controllers\Admin\AssetArchiveController::class, 'restore'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.archived.restore');
    Route::get('/assets/stickers', [\App\Http\Controllers\Admin\AssetExportController::class, 'stickers'])->name('.assets.stickers');
    Route::get('/asset-entry', [\App\Http\Controllers\Admin\AssetController::class, 'entry'])->name('.assets.entry');
    Route::match(['get', 'post'], '/assets/export-excel', [\App\Http\Controllers\Admin\AssetExportController::class, 'exportExcel'])->name('.assets.export-excel');
    Route::get('/assets/shared-team', [\App\Http\Controllers\Admin\AssetController::class, 'sharedTeam'])->name('.assets.shared-team');
    Route::get('/assets/next-tag', [\App\Http\Controllers\Admin\AssetController::class, 'nextTag'])->name('.assets.next-tag');
    Route::post('/assets', [\App\Http\Controllers\Admin\AssetController::class, 'store'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.store');
    Route::put('/assets/{asset}', [\App\Http\Controllers\Admin\AssetController::class, 'update'])->middleware(\App\Http\Middleware\QueueAssetChangesForApproval::class)->name('.assets.update')
        ->missing(fn ($request) => \App\Support\AssetRules::refuseArchived([$request->route('asset')]) ?? abort(404));
});

// ACCESS CONTROL MODULE (Admin only)
Route::middleware(['auth', 'admin_acl:access_control'])->prefix('admin')->name('admin')->group(function(){
    Route::get('/access-control', [AccessControlController::class, 'index'])->name('.access-control.index');
    Route::post('/access-control/permission', [AccessControlController::class, 'updatePermission'])->name('.access-control.update-permission');
    Route::post('/access-control/bulk-update', [AccessControlController::class, 'bulkUpdate'])->name('.access-control.bulk-update');
    Route::post('/access-control/reset', [AccessControlController::class, 'reset'])->name('.access-control.reset');
    Route::get('/access-control/export', [AccessControlController::class, 'export'])->name('.access-control.export');
});

Route::middleware(['auth'])->group(function () {
    Route::post('/employees/{user}/send-activation', [EmployeeController::class, 'sendActivationLink'])->name('employees.send-activation');
    Route::post('/employees/{user}/send-reset', [EmployeeController::class, 'sendResetLink'])->name('employees.send-reset');
    Route::post('/announcements/{announcement}/comments', [\App\Http\Controllers\CommentController::class, 'store'])
    ->name('announcements.comments.store');
    Route::delete('/comments/{comment}', [\App\Http\Controllers\CommentController::class, 'destroy'])
        ->name('comments.destroy');
});

Route::middleware(['guest'])->group(function () {
    Route::get('/setup-account', [SetupAccountController::class, 'showSetupForm'])->name('setup.account');
    Route::post('/setup-account', [SetupAccountController::class, 'setupPassword'])->name('setup.account.store');

    Route::get('/reset-password', [PasswordResetLinkController::class, 'showResetForm'])->name('password.reset-link');
    Route::post('/reset-password', [PasswordResetLinkController::class, 'resetPassword'])->name('password.reset-link.store');

    Route::get('/link-expired', [LinkExpired::class, 'index'])->name('link.expired');
});

Route::middleware(['auth', CheckDutyMealAccess::class])->group(function () {
    Route::get('/duty-meals/logs', [SystemLogController::class, 'index'])->name('admin.duty-meals.logs.index');
    Route::get('/duty-meals/logs/export', [SystemLogController::class, 'export'])->name('admin.duty-meals.logs.export');
    Route::get('/duty-meals/overview', [DutyMealController::class, 'index'])->name('admin.duty-meals.index');
    Route::get('/duty-meals/set-up', [DutyMealController::class, 'create'])->name('admin.duty-meals.create');
    Route::post('/admin/duty-meals', [DutyMealController::class, 'store'])->name('admin.duty-meals.store');
    Route::patch('admin/duty-meals/{id}/update-meals', [DutyMealController::class, 'updateMeals'])->name('admin.duty-meals.update-meals');
    Route::patch('admin/participants/{id}/update-choice', [DutyMealController::class, 'updateParticipantChoice'])->name('admin.participants.update-choice');
    Route::patch('admin/participants/{id}/update-shift', [DutyMealController::class, 'updateParticipantShift'])->name('admin.participants.update-shift');
    Route::delete('/admin/duty-meals/participants/{id}', [DutyMealController::class, 'removeParticipant'])->name('admin.participants.remove');
    Route::post('/duty-meals/{id}/add-participant', [DutyMealController::class, 'addParticipant'])->name('admin.duty-meals.add-participant');
    Route::get('/duty-meals/archive', [DutyMealController::class, 'archive'])->name('admin.duty-meals.archive');
    Route::delete('/duty-meals/{id}', [DutyMealController::class, 'destroy'])->name('admin.duty-meals.destroy');
    Route::post('/duty-meals/bulk-delete', [DutyMealController::class, 'bulkDelete'])->name('admin.duty-meals.bulk-delete');
    Route::get('/admin/duty-meals/export', [DutyMealController::class, 'export'])->name('admin.duty-meals.export');
});

Route::middleware(['auth'])->group(function(){
    Route::get('/hr/feedback', [\App\Http\Controllers\HR\FeedbackController::class, 'create'])
        ->middleware('admin_acl:feedback_form')
        ->name('hr.feedback.create');
    Route::post('/hr/feedback', [\App\Http\Controllers\HR\FeedbackController::class, 'store'])
        ->middleware('admin_acl:feedback_form')
        ->name('hr.feedback.store');
    Route::get('/prpo/status', [PRPOStatusController::class, 'index'])->name('prpo.status.index');

    Route::prefix('hr')->name('hr.')->group(function(){
        // Dynamic ACL protection for HR modules instead of hardcoded role names
        Route::middleware(['auth', 'admin_acl:manpower_requests_form'])->group(function(){
            Route::get('/manpower-requests/create', [ManpowerRequestController::class, 'create'])->name('manpower-requests.create');
            Route::post('/manpower-requests', [ManpowerRequestController::class, 'store'])->name('manpower-requests.store');
        });

        Route::middleware(['auth', 'admin_acl:feedback_form'])->group(function () {
            Route::get('/feedback-submissions', [\App\Http\Controllers\HR\FeedbackController::class, 'index'])->name('feedback.index');
        });

        Route::middleware(['auth', 'admin_acl:approval_board_hr'])->group(function () {
            Route::get('/manpower-requests', [ManpowerRequestController::class, 'index'])->name('manpower-requests.index');
            Route::patch('/manpower-requests/{manpowerRequest}/status', [ManpowerRequestController::class, 'updateStatus'])->name('manpower-requests.update-status');
        });
    });
});

Route::prefix('prpo')->name('prpo.')->middleware(['auth'])->group(function () {
    Route::get('/products', [ProductController::class, 'index'])->middleware('admin_acl:products')->name('products.index');
    Route::get('/products/import-template', [ProductController::class, 'downloadTemplate'])->name('products.import-template');
    Route::post('/products/import', [ProductController::class, 'import'])->name('products.import');
    Route::get('/products/export', [ProductController::class, 'export'])->name('products.export');

    Route::get('/suppliers/export', [SupplierController::class, 'export'])
        ->middleware('admin_acl:suppliers')
        ->name('suppliers.export');
    Route::get('/suppliers/import-template', [SupplierController::class, 'downloadTemplate'])
        ->middleware('admin_acl:suppliers')
        ->name('suppliers.template');
    Route::post('/suppliers/import', [SupplierController::class, 'import'])
        ->middleware('admin_acl:suppliers')
        ->name('suppliers.import');
    Route::post('/suppliers', [SupplierController::class, 'store'])
        ->middleware('admin_acl:suppliers')
        ->name('suppliers.store');
    Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])
        ->middleware('admin_acl:suppliers')
        ->name('suppliers.update');
    Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy'])
        ->middleware('admin_acl:suppliers')
        ->name('suppliers.destroy');
    Route::post('/suppliers/batch-destroy', [SupplierController::class, 'batchDestroy'])
        ->middleware('admin_acl:suppliers')
        ->name('suppliers.batch-destroy');
    Route::patch('/suppliers/{supplier}/toggle-status', [SupplierController::class, 'toggleStatus'])
        ->middleware('admin_acl:suppliers')
        ->name('suppliers.toggle-status');

    // 🔐 PROTECTED: Product CRUD operations require 'edit' permission
    Route::post('/products', [ProductController::class, 'store'])->middleware('admin_acl:products')->name('products.store');
    Route::put('/products/{product}', [ProductController::class, 'update'])->middleware('admin_acl:products')->name('products.update');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])->middleware('admin_acl:products')->name('products.destroy');
    Route::post('/products/batch-destroy', [ProductController::class, 'batchDestroy'])->middleware('admin_acl:products')->name('products.batch-destroy');
    Route::patch('/products/{product}/toggle-status', [ProductController::class, 'toggleStatus'])->middleware('admin_acl:products')->name('products.toggle-status');

    // --- PR/PO WORKFLOW --- BUG FIXES AND IMPROVEMENTS BY PRIMO ---
    Route::post('/purchase-requests/batch-destroy', [PurchaseRequestController::class, 'batchDestroy'])->middleware('admin_acl:purchase_requests')->name('purchase-requests.batch-destroy');
    Route::post('/purchase-orders/batch-destroy', [PurchaseOrderController::class, 'batchDestroy'])->middleware('admin_acl:purchase_orders')->name('purchase-orders.batch-destroy');

    Route::get('/purchase-request/create', [PurchaseRequestController::class, 'create'])->name('purchase-requests.create');
    Route::post('/purchase-request', [PurchaseRequestController::class, 'store'])->middleware('admin_acl:purchase_requests')->name('purchase-requests.store');
    Route::put('/purchase-requests/{id}', [PurchaseRequestController::class, 'update'])->middleware('admin_acl:purchase_requests')->name('purchase-requests.update');
    Route::get('/approval-board', [PurchaseRequestController::class, 'approvalBoard'])->name('approval-board');
    Route::patch('/purchase-requests/{purchaseRequest}/status', [PurchaseRequestController::class, 'updateStatus'])->middleware('admin_acl:purchase_requests')->name('purchase-requests.update-status');

    Route::post('/purchase-requests/{purchaseRequest}/generate-pos', [PurchaseOrderController::class, 'generateFromPR'])->middleware('admin_acl:purchase_orders')->name('purchase-requests.generate-pos');
    Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])->middleware('admin_acl:purchase_orders')->name('purchase-orders.index');
    Route::put('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update'])->middleware('admin_acl:purchase_orders')->name('purchase-orders.update');

    Route::get('/purchase-requests/{purchaseRequest}/print', [PurchaseRequestController::class, 'print'])->name('purchase-requests.print');
    Route::get('/purchase-orders/{purchaseOrder}/print', [PurchaseOrderController::class, 'print'])->name('purchase-orders.print');
});

// --- ATTENDANCE MODULE NI MARX HAHAHAHAH ---
    Route::prefix('attendance')->middleware(['auth'])->group(function () {
    Route::get('/overview', [AttendanceController::class, 'overview'])->name('attendance.overview');
    Route::get('/setup-schedule', [AttendanceController::class, 'setupSchedule'])->name('attendance.setup-schedule');
    // Schedule View was merged into Setup Schedule (view-only for schedule_view access); keep old links working
    Route::get('/schedule-view', fn () => redirect()->route('attendance.setup-schedule'))->name('attendance.schedule-view');
    Route::get('/calendar', [AttendanceController::class, 'calendar'])->name('attendance.calendar');
});

Route::post('/setup-schedule', [AttendanceController::class, 'storeSchedule'])->name('attendance.setup-schedule.store');
Route::post('/schedule-override', [AttendanceController::class, 'storeOverride'])->name('attendance.schedule-override.store');

Route::get('admin/attendance-settings', [AttendanceSettingsController::class, 'index'])->name('admin.attendance-settings.index');
Route::post('/attendance-settings/shift', [AttendanceSettingsController::class, 'storeShift'])->name('admin.attendance-settings.store-shift');
Route::put('/admin/attendance-settings/shift/{id}', [\App\Http\Controllers\Admin\AttendanceSettingsController::class, 'updateShift'])->name('admin.attendance-settings.update-shift');
Route::delete('/admin/attendance-settings/shift/{id}', [\App\Http\Controllers\Admin\AttendanceSettingsController::class, 'deleteShift'])->name('admin.attendance-settings.delete-shift');
Route::post('/attendance-settings/cutoffs', [AttendanceSettingsController::class, 'updateCutoffs'])->name('admin.attendance-settings.update-cutoffs');

Route::post('/attendance/schedule-override/reset', [\App\Http\Controllers\AttendanceController::class, 'resetOverride'])->name('attendance.schedule-override.reset');

Route::delete('/admin/attendance-settings/shift/{id}', [\App\Http\Controllers\Admin\AttendanceSettingsController::class, 'deleteShift'])->name('admin.attendance-settings.delete-shift');

Route::get('/attendance/export-overview', [\App\Http\Controllers\AttendanceController::class, 'exportOverview'])->name('attendance.export-overview');

Route::post('/admin/attendance-settings/holiday', [AttendanceSettingsController::class, 'storeHoliday'])->name('admin.attendance-settings.store-holiday');
Route::delete('/admin/attendance-settings/holiday/{id}', [AttendanceSettingsController::class, 'deleteHoliday'])->name('admin.attendance-settings.delete-holiday');

Route::post('/attendance/setup-schedule/import', [App\Http\Controllers\AttendanceController::class, 'importSchedule'])->name('attendance.setup-schedule.import');

require __DIR__.'/auth.php';
