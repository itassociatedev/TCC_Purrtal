<?php
// Employee management for admin interfaces (CRUD, roles)

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\User;
use App\Models\Department;
use App\Models\Position;
use App\Models\Branch;
use App\Models\Role;
use App\Exports\UsersExport;
use App\Exports\UsersTemplateExport;
use App\Imports\UsersImport;
use Maatwebsite\Excel\Facades\Excel;
use App\Notifications\AccountActivation;
use App\Notifications\AdminPasswordReset;
use Inertia\Inertia;
use App\Models\SystemLog;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use App\Support\HeldAssets;

class EmployeeController extends Controller
{
    public function show($id)
    {
        // 🟢 Eager load the user profile alongside any assets assigned to them
        $user = User::with('assets')->findOrFail($id);

        // 🟢 Return the React Profile View
        return Inertia::render('Profile/Show', [
            'userProfile' => $user,
        ]);
    }
    public function index()
    {
        $users = User::with(['department', 'position', 'branches'])->get();
        $positions = Position::cachedAll();
        $departments = Department::cachedAll();
        $branches = Branch::cachedAll();
        $roles = Role::all();

        return Inertia::render('Admin/EmployeeManagement', [
            'users' => $users,
            'departments' => $departments,
            'positions' => $positions,
            'branches' => $branches,
            'roles' => $roles
        ]);
    }

    // ----------------Store User, Position, Branch functions ----------------

    public function storeUser(Request $request)
    {
        $user = Auth::user();
        if (!$user?->canEditModule('employees')) {
            abort(403, 'You do not have permission to add employees.');
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'string|min:8|',
            'role_id' => 'required|exists:roles,id',
            'department_id' => 'required|exists:departments,id',
            'position_id' => 'required|exists:positions,id',
            'branch_ids' => 'required|array',
            'branch_ids.*' => 'exists:branches,id',
        ]);
        $this->refusePrivilegeEscalation($request);
        
        try {
            // Check if the PERSON CREATING the user is an Admin
            $actorRole = Auth::user()->role ? strtolower(Auth::user()->role->name) : '';
            $isActorAdmin = ($actorRole === 'admin' || $actorRole === 'super admin');
            
            // If they are an Admin, respect their input. Otherwise, default to 2.
            $device_limit = $isActorAdmin && $request->filled('device_limit') ? $request->device_limit : 2;

            $user = User::create([
                'name' => trim($request->name),
                'email' => trim($request->email),
                'password' => null,
                'role_id' => $request->role_id,
                'department_id' => $request->department_id,
                'position_id' => $request->position_id,
                'device_limit'=> $device_limit,
                'branch_id' => $request->branch_ids[0] ?? null,
                'is_rotating'=> count($request->branch_ids) > 1,
            ]);

            $user->branches()->attach($request->branch_ids);
            $this->refreshSharedAssets([$user->department_id]);

            return redirect()->back()->with('success', 'Employee added successfully.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'An error occurred while adding the employee: ' . $e->getMessage());
        }
    }

    public function storePosition(Request $request)
    {
        $user = Auth::user();
        if (!$user?->canEditModule('employees')) {
            abort(403, 'You do not have permission to add positions.');
        }

        try {
            $request->validate([
                'department_id' => 'required|exists:departments,id',
                'position_name' => 'required|string|max:255',
            ]);

            Position::create([
                'department_id' => $request->department_id,
                'name' => $request->position_name,
            ]);

            return redirect()->back()->with('success', 'Position added successfully.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'An error occurred while adding the position: ' . $e->getMessage());
        }
    }

    public function storeBranch(Request $request)
    {
        $user = Auth::user();
        if (!$user?->canEditModule('employees')) {
            abort(403, 'You do not have permission to add branches.');
        }

        try {
            $request->validate([
                'name' => 'required|string|max:255',
            ]);

            Branch::create([
                'name' => $request->name,
            ]);

            return redirect()->back()->with('success', 'Branch added successfully.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'An error occurred while adding the branch: ' . $e->getMessage());
        }
    }

    public function storeDepartment(Request $request)
    {
        $user = Auth::user();
        if (!$user?->canEditModule('employees')) {
            abort(403, 'You do not have permission to add departments.');
        }

        try {
            $request->validate([
                'name' => 'required|string|max:255|unique:departments,name',
            ]);
            
            Department::create([
                'name' => $request->name,
            ]);
            
            return back()->with('success', 'Department added successfully.');
        } catch(\Exception $e) {
            return back()->with('error', 'An error occured while adding the department: ' . $e->getMessage());
        }
    }

    public function storeRole(Request $request)
    {
        $user = Auth::user();
        if (!$user?->canEditModule('employees')) {
            abort(403, 'You do not have permission to add roles.');
        }

        try {
            $request->validate([
                'name' => 'required|string|max:255|unique:roles,name',
            ]);

            Role::create([
                'name' => $request->name,
            ]);

            return back()->with('success', 'System role added successfully.');
        } catch(\Exception $e) {
            return back()->with('error', 'An error occured while adding the role: ' . $e->getMessage());
        }
    }

    // =====================================
    // SAFE DELETE METHODS (BULLETPROOF)
    // =====================================

    public function destroyRole(Role $role)
    {
        $user = Auth::user();
        if (!$user?->canDeleteModule('employees')) {
            abort(403, 'You do not have permission to delete roles.');
        }

        try {
            if (strtolower($role->name) === 'admin' || strtolower($role->name) === 'super admin') {
                return back()->with('error', 'Cannot delete core system roles.');
            }

            if (DB::table('users')->where('role_id', $role->id)->exists()) {
                return back()->with('error', 'Cannot delete this Role because it is assigned to existing or archived employees. Reassign them first.');
            }
            
            $role->delete();
            return back()->with('success', 'Role deleted successfully.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Database restriction: Cannot delete this role. It is still tied to other records.');
        }
    }

    public function destroyDepartment(Department $department)
    {
        $user = Auth::user();
        if (!$user?->canDeleteModule('employees')) {
            abort(403, 'You do not have permission to delete departments.');
        }

        try {
            if (DB::table('users')->where('department_id', $department->id)->exists()) {
                return back()->with('error', 'Cannot delete this Department because it has employees assigned to it.');
            }
            
            if (DB::table('positions')->where('department_id', $department->id)->exists()) {
                return back()->with('error', 'Cannot delete this Department because it has positions attached to it. Delete the positions first.');
            }
            
            $department->delete();
            return back()->with('success', 'Department deleted successfully.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Database restriction: Cannot delete this department.');
        }
    }

    public function destroyPosition(Position $position)
    {
        $user = Auth::user();
        if (!$user?->canDeleteModule('employees')) {
            abort(403, 'You do not have permission to delete positions.');
        }

        try {
            if (DB::table('users')->where('position_id', $position->id)->exists()) {
                return back()->with('error', 'Cannot delete this Position because it is assigned to existing or archived employees.');
            }
            
            $position->delete();
            return back()->with('success', 'Position deleted successfully.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Database restriction: Cannot delete this position.');
        }
    }

    public function destroyBranch(Branch $branch)
    {
        $user = Auth::user();
        if (!$user?->canDeleteModule('employees')) {
            abort(403, 'You do not have permission to delete branches.');
        }

        try {
            if (DB::table('branch_user')->where('branch_id', $branch->id)->exists()) {
                return back()->with('error', 'Cannot delete this Branch because it is assigned to existing employees.');
            }
            
            DB::table('announcement_branch')->where('branch_id', $branch->id)->delete();
            
            $branch->delete();
            return back()->with('success', 'Branch deleted successfully.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Database restriction: Cannot delete this branch.');
        }
    }

    // ----------------Edit, Device Reset, and User Delete functions ----------------

    public function updateUser(Request $request, User $user)
    {
        $authUser = Auth::user();
        if (!$authUser?->canEditModule('employees')) {
            abort(403, 'You do not have permission to edit employees.');
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email,' . $user->id,
            'role_id' => 'required|exists:roles,id',
            'department_id' => 'required|exists:departments,id',
            'position_id' => 'required|exists:positions,id',
            'device_limit' => 'nullable|integer|min:1',
            'branch_ids' => 'required|array|min:1',
            'branch_ids.*' => 'exists:branches,id',
        ]);
        $this->refusePrivilegeEscalation($request, $user);

        try {
            $actorRole = Auth::user()->role ? strtolower(Auth::user()->role->name) : '';
            $isActorAdmin = ($actorRole === 'admin' || $actorRole === 'super admin');

            $updateData = [
                'name' => trim($request->name),
                'email' => trim($request->email),
                'role_id' => $request->role_id,
                'department_id' => $request->department_id,
                'position_id' => $request->position_id,
                'branch_id' => $request->branch_ids[0] ?? null, 
                'is_rotating'=> count($request->branch_ids) > 1,
            ];

            // Only append the device limit to the update array if the actor is an admin
            if ($isActorAdmin && $request->filled('device_limit')) {
                $updateData['device_limit'] = $request->device_limit;
            }

            $oldDepartmentId = $user->department_id;
            DB::transaction(function () use ($request, $user, $updateData, $oldDepartmentId) {
                $user->update($updateData);
                $user->branches()->sync($request->branch_ids);
                $this->refreshSharedAssets([$oldDepartmentId, $user->department_id]);
            });

            return redirect()->back()->with('success', 'Employee updated successfully.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'An error occurred while updating the employee: ' . $e->getMessage());
        }
    }

    /**
     * Roles decide ACL access and positions decide asset access, so nobody changes their own. Admin and any
     * other role that opens Access Control can only be given, or edited, by someone who can edit Access Control
     * (editing includes the email: changing it and sending a reset link would take the account over).
     */
    private function refusePrivilegeEscalation(Request $request, ?User $target = null): void
    {
        $actor = Auth::user();

        if ($target?->is($actor)) {
            foreach (['role_id' => 'role', 'position_id' => 'position'] as $field => $label) {
                if ((int) $request->input($field) !== (int) $actor->$field) {
                    throw ValidationException::withMessages([$field => "You cannot change your own {$label}. Ask another administrator."]);
                }
            }
        }

        if ($actor->canEditModule('access_control')) {
            return;
        }

        $withNewRole = (new User)->setRelation('role', Role::find($request->input('role_id')));
        if ($withNewRole->canAccessModule('access_control') || $target?->canAccessModule('access_control')) {
            throw ValidationException::withMessages(['role_id' => 'Only someone who can edit Access Control can give this role or edit an account that has it.']);
        }
    }

    /** A shared asset belongs to the whole department in its branch, so it follows staff who join, move or come back. */
    private function refreshSharedAssets(array $departmentIds): void
    {
        app(AssetAccountabilityService::class)->refreshTeams(
            Department::whereIn('id', $departmentIds)->pluck('name')->all(),
            AccountabilityContext::fromRequest(request(), 'staff_change')
        );
    }

    public function resetDevice(User $user)
    {
        try {
            $user->authorized_device_ids = null;
            $user->save();
            return redirect()->back()->with('success', "Device successfully reset for {$user->name}.");
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Failed to reset device: ' . $e->getMessage());
        }
    }

    public function destroy(User $user)
    {
        $authUser = Auth::user();
        if (!$authUser?->canDeleteModule('employees')) {
            abort(403, 'You do not have permission to delete employees.');
        }

        Log::info("Delete route hit for user ID: {$user->id}");

        try {
            if (Auth::id() === $user->id) {
                Log::warning("Admin attempted to delete themselves. ID: {$user->id}");
                return back()->with('error', 'You cannot delete your own admin account!');
            }

            if ($refusal = $this->refuseDeletingHolders(collect([$user]))) {
                return $refusal;
            }

            Log::info("Detaching branches for user ID: {$user->id}");
            $user->branches()->detach();

            Log::info("Attempting to delete user ID: {$user->id} from database");
            $user->delete();

            Log::info("Successfully deleted user ID: {$user->id}");
            return back()->with('success', "Employee {$user->name} has been permanently deleted.");
            
        } catch (\Exception $e) {
            Log::error("Failed to delete user ID {$user->id}. Error: " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
            
            return back()->with('error', 'Failed to delete user: ' . $e->getMessage());
        }
    }

    // ---------------- Export & Import Functions ----------------

    public function export(Request $request)
    {
        // 🟢 Capture all filters passed from EmployeeManagement.jsx
        $filters = $request->only(['search', 'department', 'branch', 'position', 'status']);

        // Pass the array of filters directly to your UsersExport class
        return Excel::download(
            new UsersExport($filters), 
            'employees_export_' . now()->format('Ymd_His') . '.xlsx'
        );
    }

    public function downloadTemplate()
    {
        return Excel::download(new UsersTemplateExport, 'employee_import_template.xlsx');
    }

    public function import(Request $request)
    {
        $request->validate(['import_file' => 'required|mimes:xlsx|max:10240']);
        
        try {
            DB::transaction(function () use ($request) {
                Excel::import(new UsersImport(\App\Support\WorkbookLayout::headingRow($request->file('import_file')->getRealPath())), $request->file('import_file'));
                app(AssetAccountabilityService::class)->refreshTeams(null, AccountabilityContext::fromRequest($request, 'staff_change'));
            });
            
            return back()->with('success', 'Employees imported successfully.');
            
        } catch (\Exception $e) {
            return back()->with('error', \App\Support\ImportFeedback::message($e));
        }
    }

    public function sendActivationLink(User $user)
    {
        if (!Auth::user()?->canEditModule('employees')) {
            abort(403, 'You do not have permission to send account links.');
        }

        // FIX: Check Status instead of checking if password exists
        if ($user->status !== 'Pending Setup') {
            return back()->with('error', 'This account is already active. Send a password reset link instead.');
        }

        /** @var \Illuminate\Auth\Passwords\PasswordBroker $broker */
        $broker = Password::broker();
        $token = $broker->createToken($user);
        
        $user->notify(new AccountActivation($token));

        return back()->with('success', 'Activation link sent to ' . $user->email);
    }

    public function sendResetLink(User $user)
    {
        if (!Auth::user()?->canEditModule('employees')) {
            abort(403, 'You do not have permission to send account links.');
        }

        /** @var \Illuminate\Auth\Passwords\PasswordBroker $broker */
        $broker = Password::broker();
        $token = $broker->createToken($user);
        
        $user->notify(new AdminPasswordReset($token));
        $this->markPasswordReset($user);

        return back()->with('success', 'Password reset link sent to ' . $user->email);
    }

    /** A disabled account stays disabled until its owner sets a new password from the link. */
    private function markPasswordReset(User $user): void
    {
        if ($user->status !== 'Disabled') {
            $user->update(['status' => 'Password Reset']);
        }
    }

    public function toggleStatus(Request $request, User $user)
    {
        try {
            if ($user->status === 'Disabled') {
                $user->status = 'Active';
                $message = "Access re-enabled for {$user->name}.";
            } else {
                if ($stop = $this->confirmDisablingHolders($request, collect([$user]))) {
                    return $stop;
                }
                $user->status = 'Disabled';
                $message = "Account disabled for {$user->name}.";
            }
            
            DB::transaction(function () use ($user) {
                $user->save();
                if ($user->status === 'Active') {
                    $this->refreshSharedAssets([$user->department_id]);
                }
            });

            return back()->with('success', $message);
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to change user status: ' . $e->getMessage());
        }
    }

    /**
     * Disabling someone who still holds assets needs a second, confirmed request (confirm_assets=1).
     * The assets stay assigned; IT clears them from the "Held by disabled employees" view on the Assets page.
     */
    private function confirmDisablingHolders(Request $request, $usersToDisable)
    {
        $held = HeldAssets::forUsers($usersToDisable->pluck('id')->map(fn ($id) => (int) $id)->all());
        if ($held->isEmpty()) {
            return null;
        }

        $lines = $usersToDisable->filter(fn ($user) => $held->has($user->id))
            ->map(fn ($user) => "{$user->name}: ".HeldAssets::describe($held[$user->id]))
            ->values();

        if (!$request->boolean('confirm_assets')) {
            return back()->withErrors([
                'assets' => "Still holding assets — {$lines->implode(' | ')}. Disabling keeps these assigned until IT transfers or unassigns them.",
            ]);
        }

        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Disable Asset Holder',
                'module' => AssetAccountabilityService::LOG_MODULE,
                'description' => 'Disabled while holding assets (confirmed): '.$lines->implode(' | ').'.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
            // Logging must not block the status change.
        }

        return null;
    }

    /** Deleting someone who still holds assets would orphan their accountability: refuse, delete nothing. */
    private function refuseDeletingHolders($users)
    {
        $held = HeldAssets::forUsers($users->pluck('id')->map(fn ($id) => (int) $id)->all());
        if ($held->isEmpty()) {
            return null;
        }

        $lines = $users->filter(fn ($user) => $held->has($user->id))
            ->map(fn ($user) => "{$user->name}: ".HeldAssets::describe($held[$user->id]))
            ->implode(' | ');

        return back()->withErrors([
            'assets' => "Nothing was deleted. Release or transfer these assets first — {$lines}.",
        ]);
    }

    // =====================================
    // BULK ACTION METHODS
    // =====================================

    public function bulkDestroy(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:users,id'
        ]);

        try {
            $users = User::whereIn('id', $request->ids)->get();
            if ($refusal = $this->refuseDeletingHolders($users->reject(fn ($user) => Auth::id() === $user->id))) {
                return $refusal;
            }
            $deletedCount = 0;

            foreach ($users as $user) {
                // Prevent admin from deleting themselves in a bulk action
                if (Auth::id() === $user->id) {
                    Log::warning("Admin attempted to bulk-delete themselves. ID: {$user->id}");
                    continue; 
                }

                // Detach branches before deleting, matching your single delete logic
                $user->branches()->detach();
                $user->delete();
                $deletedCount++;
            }

            Log::info("Successfully bulk deleted {$deletedCount} users.");
            return back()->with('success', "{$deletedCount} selected employees have been permanently deleted.");
            
        } catch (\Exception $e) {
            Log::error("Failed during bulk delete. Error: " . $e->getMessage());
            return back()->with('error', 'Failed to delete selected users: ' . $e->getMessage());
        }
    }

    public function bulkToggleStatus(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:users,id'
        ]);

        try {
            $users = User::whereIn('id', $request->ids)->get();
            if ($stop = $this->confirmDisablingHolders($request, $users->where('status', '!=', 'Disabled'))) {
                return $stop;
            }

            DB::transaction(function () use ($users) {
                foreach ($users as $user) {
                    $user->status = $user->status === 'Disabled' ? 'Active' : 'Disabled';
                    $user->save();
                }
                $this->refreshSharedAssets($users->where('status', 'Active')->pluck('department_id')->all());
            });

            return back()->with('success', 'Status toggled for ' . $users->count() . ' selected employees.');
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to toggle status: ' . $e->getMessage());
        }
    }

    public function bulkResetDevice(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:users,id'
        ]);

        try {
            // Nullify the authorized_device_ids column matching your single reset method
            User::whereIn('id', $request->ids)->update([
                'authorized_device_ids' => null 
            ]);

            return back()->with('success', "Devices successfully reset for " . count($request->ids) . " employees.");
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to reset devices: ' . $e->getMessage());
        }
    }

    public function bulkSendLinks(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:users,id'
        ]);

        try {
            $users = User::whereIn('id', $request->ids)->get();
            
            /** @var \Illuminate\Auth\Passwords\PasswordBroker $broker */
            $broker = Password::broker();
            
            $sentCount = 0;

            foreach ($users as $user) {
                $token = $broker->createToken($user);

                // FIX: Check Status instead of checking if password exists
                if ($user->status !== 'Pending Setup') {
                    $user->notify(new AdminPasswordReset($token));
                    $this->markPasswordReset($user);
                } else {
                    $user->notify(new AccountActivation($token));
                }
                
                $sentCount++;

                // Pause script for 1 second between emails to respect Mailtrap rate limits
                if ($sentCount < $users->count()) {
                    sleep(1); 
                }
            }

            return back()->with('success', "Activation/Reset links sent to {$sentCount} selected employees.");
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to send bulk links: ' . $e->getMessage());
        }
    }

    // 🟢 NEW METHOD FOR BULK UPDATING DEVICE LIMITS
    public function bulkUpdateDeviceLimit(Request $request)
    {
        // 1. Kick out non-admins immediately
        $actorRole = Auth::user()->role ? strtolower(Auth::user()->role->name) : '';
        if ($actorRole !== 'admin' && $actorRole !== 'super admin') {
            return back()->with('error', 'Unauthorized: Only Admins can bulk update device limits.');
        }

        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:users,id',
            'limit' => 'required|integer|min:1'
        ]);

        try {
            // 2. Perform a much faster, direct database bulk update
            User::whereIn('id', $request->ids)->update([
                'device_limit' => $request->limit
            ]);

            return back()->with('success', "Device limit updated for " . count($request->ids) . " selected employees.");
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to update device limits: ' . $e->getMessage());
        }
    }

    //Unbanning users from commenting (if they were auto-banned by the profanity filter)
    public function toggleCommentBan(User $user)
    {
        // Flip the boolean status
        $user->update([
            'is_comment_banned' => !$user->is_comment_banned
        ]);

        $status = $user->is_comment_banned ? 'restricted from commenting' : 'allowed to comment';
        return back()->with('success', "User has been {$status}.");
    }

    public function bulkToggleCommentBan(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:users,id'
        ]);

        $users = User::whereIn('id', $request->ids)->get();

        foreach ($users as $user) {
            // Flip the current ban status
            $user->update([
                'is_comment_banned' => !$user->is_comment_banned
            ]);
        }

        return back()->with('success', 'Comment restrictions updated for selected users.');
    }
}
