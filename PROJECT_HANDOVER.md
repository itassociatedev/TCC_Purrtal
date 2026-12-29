# TCC Purrtal and Project Brave: project handover

Written 2026-12-29 from branch `project-brave-nico`. This is the front door for anyone picking up the project.
It says where things stand and where to read more. It does not repeat the detailed guides; follow the links.

## 1. What the project is

**TCC Purrtal** is The Cat Clinic's staff portal: Laravel 12 (PHP 8.4), Inertia with React, Vite, Tailwind, MySQL 8.4.
**Project Brave** is the Asset Management and Accountability module built inside it (assets, who is responsible for
them, photos, approvals, stickers, archive). Several other modules sit in the same portal.

| Module | Where it lives (routes) | Read more |
|---|---|---|
| Asset Management (Project Brave) | `admin/assets*`, `my-assets*`, `asset-photos*`, `a/{code}` | `PROJECT_BRAVE_OVERVIEW.md`, `AGENT_CONTEXT_project_brave.md` |
| Tasks and scoring | `task-module*` | `docs/task-module-scoring.md`, `docs/task-module-flowcharts.md` |
| IT Ticketing | `tickets*` | `Documentation/TICKETING.md` and the other files in `Documentation/` |
| HR, Manpower, Documents | `hr*`, `hr-module*` | `docs/role-access-matrix.md` |
| Purchase requests and orders | `prpo*` | |
| Attendance, Duty Meals | `attendance*`, `duty-meals*` | |
| Admin: employees, announcements, access control, org chart, resource links, system logs | `admin/*` | `docs/role-access-matrix.md` |

Who can see what is decided by the `admin_acl` table (role by module by level), except Asset Management, which is
decided by position (see section 6).

## 2. Branches and how work flows

| Branch | Purpose |
|---|---|
| `main` | Production. **A push to `main` deploys the live site** (`.github/workflows/deploy.yml` runs `deploy.sh` on the server). Nobody has pushed to `main` since Project Brave started, so it is 0 commits ahead and 197 behind `project-brave-nico`. |
| `project-brave-merge` | Shared team branch. Developers cut their own branch from it. |
| `project-brave-nico`, `-miel`, `-ivan` | One per developer. Developers push only their own branch; Nico merges them into the shared branch. |

Current state: `project-brave-nico` holds everything (Nico's, Miel's and Ivan's work, plus the speed work in section 5).
The remote `project-brave-merge` has **not** been updated since Ivan's merge (`751df2c`). The plan agreed earlier was to
present the module for one to two months and then merge into `main`.

Day-to-day steps and merge-conflict rules: `TEAM_GIT_WORKFLOW.md`. Merging into `main`:
`PROJECT_BRAVE_MERGE_TO_MAIN_GUIDE.md`. Merge history: `MERGE_LOG_*.md`.

## 3. Run it on your own PC

1. Copy `.env` (see `README.txt` for a template) and set the database name and `APP_URL`.
2. Start MySQL. On Nico's PC it is **not a Windows service**:
   `"C:\Program Files\MySQL\MySQL Server 8.4\bin\mysqld.exe" --datadir="C:/Users/Nico/mysql-data"`
3. Database: a restored production backup from 2026-11-10, named `tccportal_backup_2026_11_10`. A fresher backup has
   been requested (section 8).
4. After every pull or merge: `composer install`, then `php artisan migrate` (back the database up first), then
   `npm run build` (or leave `npm run dev` running). Git carries code, not tables.
5. `php artisan serve --host=127.0.0.1 --port=8000`, then open `http://127.0.0.1:8000`.
6. Optional background pieces: `php artisan schedule:run` every minute (ticket SLA checks, held archive photos,
   repeating tasks) and `php artisan queue:work assets --timeout=1700 --memory=1024` (imports and Excel downloads;
   restart it after each pull).
7. Local Tasks live sync is off unless `TASK_SERVER_ENABLED=true` in `.env`.
8. Test logins: `UsersCredentialsREADEME.txt` lists test accounts, but they do **not** exist in the restored
   database; create them locally as needed. Do not use real staff logins.

Tests: `php artisan test`. Section 7 lists the failures that already existed.

## 4. Deploying

Pushing to `main` runs `deploy.sh` on the server over SSH: pull, `composer install`, `npm install`, `npm run build`,
maintenance mode, `php artisan migrate --force`, `php artisan optimize`, back online. Before the first deploy of
Project Brave:
- `APP_URL` on the server must be the real https domain, because sticker QR codes are built from it. Stickers printed
  before that deploy must be reprinted once (they link to `APP_URL/a/{code}`; the code is permanent).
- Fill in the OneDrive values (`ONEDRIVE_PHOTO_SETUP.md`). Archiving an asset fails when OneDrive is off.
- The server needs `php artisan schedule:run` every minute and, ideally, a running `assets` queue worker.

## 5. What was done most recently

**Speed work, 2026-12-28.** Fewer repeated database questions on every page and on the Tasks refresh, smaller page
data, calmer background polling, lighter images, split build files, and a smoother organizational chart. Every change
is its own commit and can be undone with `git revert`. The wider list is in the git log from `b9b7971` onward; the
main ones:
- shared page data: fewer queries, ACL rows no longer sent to the browser, table checks remembered (`app/Support/SchemaCache.php`);
- Tasks: scoring rows loaded in one query per page, repeat-task generation at most once per 30 seconds;
- smaller user data on the home, announcements and HR overview pages (also stops other staff's emails reaching the browser);
- notification polling 20 seconds (was 10), System Logs 15 seconds (was 5), hidden tabs skip refreshes;
- `public/.htaccess`: compression and one-year cache for built files and the org chart SVG (needs Apache modules `mod_headers` and `mod_deflate`);
- new migration `2026_12_28_000001` indexing `assets.department` and `assets.branch`.

None of it has been timed on the live site; the gains come from reading the code.

**Earlier in December** (details in `AGENT_CONTEXT_project_brave.md`): asset phone view and shared-team rules, photo
approvals, OneDrive archive proof photos with a held-upload fallback, ACL enforcement and no self-promotion checks,
`personal` accountability renamed to `individual`, asset link on tickets, task and ticket scoring.

## 6. Decisions to keep

- **Asset access is by position, not role** (`app/Support/AssetAccess.php`). Executives, Operations Managers, Team
  Leaders, IT Supervisor, IT associates and interns each have a fixed tier. Names and the admin role are not shortcuts.
  IT associates and interns send every asset change for approval. Full decisions: `AGENT_CONTEXT_project_brave.md` and
  `docs/qa-handover-asset-management.md`.
- **Archiving, restoring, and the Archived Assets page** are limited to IT Supervisors / Team Leaders and the EVP. This
  was an interim rule; move it onto the ACL module when that covers assets.
- **Sticker QR codes are permanent** (`/a/{code}`, random 10-character code made when the asset is created).
- **Nobody can change their own role or position**, admins included. Keep these checks when resolving merge conflicts.
- **Shared assets belong to a whole team**, decided in one place (`app/Support/SharedTeam.php`). Do not re-write the rule.

## 7. Known issues

- 13 tests failed before the speed work and still fail the same way: 3 in `AssetMissingDetailsTest`, 2 in
  `OneDriveAssetPhotoServiceTest`, and the login, password reset, registration, account deletion and admin log
  deletion tests. Details: `HANDOVER_failing_tests_other_modules.md` and `HANDOFF_task_devs_failing_tests.md`.
- Every page contains an invisible red "ERROR" toast element with no message. It is not shown on screen; not yet
  investigated.
- The home Overview loads every announcement ever posted, with all comments; it is not paged.
- The speed changes have not been tested in a browser on the live site, and the org chart zoom was not exercised
  because the local database has no chart file.

## 8. Open items

1. **Project Brave finalization**, then the merge into `main` (`PROJECT_BRAVE_MERGE_TO_MAIN_GUIDE.md`).
2. Push `project-brave-merge` so the shared branch matches `project-brave-nico`.
3. **Fresh production database backup** (and the `storage/app/public` uploads folder) requested from Sir MJ, so the
   speed work and the features can be tested against current data.
4. Put the speed changes on a test copy of the site and **measure real load times** before and after.
5. Check the **file size of the uploaded org chart SVG**. A very large file stays slow whatever the code does.
6. Decide whether to trim the large CSS files and the route list sent to the browser (skipped: small gain, visible risk).
7. After pulling: run `php artisan migrate` on every environment, including the new index migration.

## 9. Document map

| Need | File |
|---|---|
| Project Brave features and code map | `PROJECT_BRAVE_OVERVIEW.md` (older, from 2026-11-25) |
| Most current Project Brave changes | `AGENT_CONTEXT_project_brave.md` (read section 0 first) |
| Team Git rules | `TEAM_GIT_WORKFLOW.md` |
| Merge into `main` | `PROJECT_BRAVE_MERGE_TO_MAIN_GUIDE.md` |
| QA test plan for assets | `docs/qa-handover-asset-management.md` |
| Who can see what | `docs/role-access-matrix.md` |
| OneDrive photos | `ONEDRIVE_PHOTO_SETUP.md`, `ONEDRIVE_ASSET_PHOTOS.md` |
| Tasks and ticketing | `docs/task-module-*.md`, `Documentation/` |
| Security notes | `SECURITY-REVIEW.md` |
