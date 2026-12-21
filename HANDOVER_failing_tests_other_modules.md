# Handover: failing tests outside the Asset Management module

**Date:** 6 Dec 2026 · **Found on branch:** `project-brave-nico` · **Run with:** `php vendor/bin/pest` (SQLite in memory)

Project Brave only covers the Asset Management module, so these failures were **not fixed in that branch**.
Each one was traced to a cause, and a working fix was tried out (with it, all 43 tests below passed). That fix was then removed so each module's devs can decide.
In most cases the **test is out of date** after a deliberate app change. Where the **app looks wrong**, it says so.

Current state: **44 failed, 103 passed** with built assets (`public/build`). With the Vite dev server running (`public/hot` present), the sign-up page loads, so it's 43 failed. No asset tests fail.

---

## Decisions needed first (app behaviour, not just tests)

| # | Module | Issue | Why it matters |
|---|--------|-------|----------------|
| D1 | Auth / Registration | `Register.jsx` was removed (7 Apr 2026, `4873dd5`) but the `register` routes in `routes/auth.php` are still live. With built assets, `GET /register` returns a 500 (the page isn't in the Vite manifest; it only loads while the dev server is running), and **`POST /register` still creates an account and logs it in**. `Welcome.jsx:57` still links to it. | Anyone who can reach the portal can create their own account. Decide: remove the routes (recommended for an internal portal) or restore the page. |
| D2 | Profile / Audit log | Deleting your own account (`ProfileController::destroy`) returns a **500**. `AuditObserver::deleted()` logs with `user_id` = the user that was just deleted, which breaks the `system_logs.user_id` foreign key. MySQL enforces this key too, so production is likely affected. | Real bug. Tried-out fix: in `AuditObserver::deleted()`, if the model is a `User` that no longer exists and `$userId` equals its id, log with `user_id = null`. The description still names the person, and the key is already `nullOnDelete`. |
| D3 | Task module | When an **Operations Manager** assigns a standard task to an employee, `TaskModuleAccess::reviewer()` makes the **EVP** the reviewer. But the EVP branch of `TaskModuleAccess::visible()` doesn't include tasks they review, so the EVP gets a 403 and **nobody can complete the task**. | Decide who should review OM-assigned tasks (the OM, like the Team Leader rule in `TaskModuleWriter`?), or let the EVP see tasks where `reviewer_id` is them. |
| D4 | Task module | `TaskModuleWriter` allows an IT Team Leader to submit opening rounds on creation (`$directOpeningSubmission` with `!$previous`), but the "Start the task before submitting work" rule always blocks that. The UI always presses Start first (`Index.jsx:962`), so users don't hit it. | Unused path. Either let direct opening submissions skip the start check, or remove the `!$previous` branch. |

---

## 1. Access control: `tests/Feature/AclPermissionLevelsTest.php` (10 failing)

> **Fixed on `project-brave-miel` in `68fd397` (19 Dec 2026).** Nothing left to do here.

- **Cause:** `beforeEach` runs `$this->artisan('migrate:fresh')` on top of the global `RefreshDatabase` (`tests/Pest.php`). On SQLite, `migrate:fresh` runs `VACUUM`, which can't run inside the test transaction.
- **Fix (test):** delete that `beforeEach`. `RefreshDatabase` already gives each test a clean database.
- **Then 1 more fails**, "admin protected route returns 401 for guests and 403…". The test expects 401/403, but:
  - guests on a web route are redirected to login by `auth` (401 only for JSON);
  - `AdminACLMiddleware` has always redirected users without access to `dashboard` with an error flash.
  
  Fix (test): assert `assertRedirect(route('login'))` for a guest, `getJson(...)->assertStatus(401)`, and `assertRedirect(route('dashboard'))->assertSessionHas('error', config('admin-acl.unauthorized_message'))` for a signed-in user without access. **No permission check changes.**

## 2. Task module: `tests/Feature/TaskModuleEmailTest.php` (20 failing)

- **Fixed dates:** the fixtures use deadlines like `2026-10-30`, now in the past, so they hit "Choose today or a future date for the deadline". Fix: freeze time in `setUp()`, e.g. `$this->travelTo(Carbon::parse('2026-10-24 09:00:00','Asia/Manila'))`. In the recurring-schedule test, create the task **before** its own `travelTo('2026-10-31…')`.
- **Missing table:** the test builds its own tables and doesn't create `system_logs`, which the writer now logs to. Fix: also run `database/migrations/2026_03_31_130958_create_system_logs_table.php` in `setUp()`.
- **Start before submit (since 6 Nov):** submissions need `startedAt`. Add a step that sets status to `In Progress` (by the assignee) before each `Pending Review`. This includes the collaborative root task, which the coordinator must start before closing it. Note: "Parent closed before revision" currently passes for the wrong reason (it's rejected for not being started); assert the message `All child tasks must be approved first.`
- **IT Team Leader assignments skip approval (6 Nov rule in `TaskModuleWriter`):** tests expecting `Pending Approval` after the IT lead assigns to an employee are out of date. To keep the approval tests, use a path that still needs approval, e.g. a **non-IT Team Leader's own `Self-created request`**: the Operations Manager approves or denies it, and the OM reviews the submission. Add a test that the IT lead's assignment is `Not Started` with `approvalRequired = false`, and that the lead reviews the work.
- **Employee creating a task:** with `kind = 'Assigned task'` assigned to themselves, they now get 422 "Choose Self-created request…". To test the 403 permission, send `kind = 'Self-created request'` (non-utility employees can't self-create).
- **Child deadline:** since 13 Nov (`7cbe153`) a child may be due **on** the parent's deadline. Test with a date **after** the parent's deadline.
- **Audit timestamps test:** it relies on the EVP completing an OM-assigned task. Blocked by **D3**. Until that's decided, use an IT-lead-assigned task reviewed by the lead.

## 3. Tickets: `tests/Feature/TicketWorkflowTest.php` (6 failing)

- `positions.department_id` is now required. In `ticketUser()`, create the position with a department.
- Ticket submission rejects accounts with no department ("Your account has no assigned department"). This also hid the `branch_id` validation error. Give test users a department: IT staff get `Information Technology`, everyone else `Operations`.
- Users default to `Pending Setup`, and only `Active` users get new-ticket notifications. Set `status => 'Active'` in `ticketUser()`.
- **The 2 preview tests cover a removed feature:** the `tickets.preview.*` routes were removed on 7 Nov (`1762f07`, "Use local role sign-ins for ticket testing"). Delete them. Suggested replacement: a test that a legacy `is_preview = true` ticket doesn't appear in `tickets.index` and that `PATCH tickets.update` returns 404 for it.

## 4. Auth

- **`AuthenticationTest` (1 failing):** login now requires `device_id` (device limit). Add `'device_id' => 'test-device'` to the login post. Also add it to "users can not authenticate with invalid password": that test currently passes only because validation fails first, so it never checks the password.
- **`PasswordResetTest` (4 failing):** self-service `/forgot-password` was removed on 14 Apr (`526e2e4`). The current flow:
  - the user posts to `password.request.admin` (`/forgot-password-notify`);
  - their status becomes `Password Reset` and admins get `PasswordResetAlert`;
  - IT sends a link to `password.reset-link` (`/reset-password?token&email`);
  - posting to `password.reset-link.store` sets the password, status `Active`, and sends `PasswordResetSuccess`.
  
  Rewrite the tests for that flow (use `Password::broker()->createToken($user)` for the token).
- **`RegistrationTest` (1 failing):** see **D1**.

## 5. Profile: `tests/Feature/ProfileTest.php` (1 failing)

- "user can delete their account" returns 500. See **D2** (app bug, not a test problem). After the fix, it's worth asserting that a `system_logs` row with `action = 'Delete'` is still written.

## 6. System logs: `tests/Feature/SystemLogManagementTest.php` (1 failing)

- Since 6 Nov, `SystemLogController::destroy()` always aborts with 403 "Audit logs cannot be deleted", and the delete routes and UI were removed. **The test is out of date, not the rule.**
- Replace "authorized admin log deletion removes only selected entry" with a test that deletion is refused even with full delete permission, for both `admin.logs.destroy` and `admin.duty-meals.logs.destroy`, and that the log is still there. The other two delete tests now pass for the same reason and can be folded into it.

---

## Running the suite in a git worktree
A fresh worktree has no `vendor/`, `.env` or `public/build/` (all gitignored). Copy them from the main checkout, or run `composer install` / `npm run build`. Otherwise every Inertia page test fails with "Vite manifest not found".
