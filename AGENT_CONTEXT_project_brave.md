# Agent Context: Project Brave (TCC Purrtal)

Read this first if you are an AI agent picking up this work. Written 2026-11-25 from a working session with Nico
(IT Associate, The Cat Clinic). Longer background: `PROJECT_BRAVE_OVERVIEW.md`, merge plan:
`PROJECT_BRAVE_MERGE_TO_MAIN_GUIDE.md`, PDF spec: `mockups/asset-pdf/README.md`.

## 0b. Asset screens on a phone, shared people, photo approval (2026-12-20)

No migration. After pulling: `npm run build`, then `php artisan queue:restart` and start the `assets` worker again.

- Long asset names wrap (`.cell-text` in `resources/css/app.css`). Use it for long text in asset tables.
- Asset list below 640px: only the checkbox and name cells show (`asset-list-main`), and the name cell carries the main details and buttons. A new column is hidden on a phone unless it is added there too.
- Asset details: a shared asset has a "Shared with N people" section, team leader first.
- Photo approval: buttons lock while the photo uploads. Deciding on something already handled returns a message instead of a 422 page.

## 0a. If you pulled `project-brave-miel` (2026-12-19), read this first

Where this differs from the older sections below, this section wins. It covers the code up to the `beta` merge and the asset ticket link.

**Do this after pulling**

1. **Back up your database, then run `php artisan migrate`, after every pull or merge.** Git brings the code, not the tables, so each
   developer and each server must run it. `php artisan migrate:status` must show nothing as `Pending`. If it is skipped:
   - **Missing Details** (`asset_detail_marks`) shows an error when opened;
   - archiving without internet (`held_archive_proofs`) and the asset link on tickets (`asset_staff_requests.ticket_id`) fail;
   - pages are slower (new indexes on `notifications` and `system_logs`);
   - sharing an asset (`asset_team_exclusions`) and sending an asset request for approval (`asset_change_requests.comparison`) fail.

   What is in it: `beta` adds eight migrations (ticket FAQs, task and ticket scoring) and the ticket link adds
   one. Also new since `project-brave-merge`: the OneDrive columns on
   `archived_assets`, the `held_archive_proofs` table, and Nico's rename of `personal` accountability to `individual` (it rewrites existing rows, so back
   up your database first). `project-brave-nico` already has the rename.
2. Run `npm run build`, or keep `npm run dev` running.
3. Check the OneDrive values in your `.env` (`ONEDRIVE_PHOTO_SETUP.md`). **Archiving an asset now fails if OneDrive is off.**
4. The server must run `php artisan schedule:run` every minute, or held archive photos never reach OneDrive (see below).
5. Optional: keep `php artisan queue:work assets --timeout=1700 --memory=1024` running, so asset imports, import approvals and Excel downloads run in the
   background. Restart it after every pull, because a running worker keeps the old code. Without it they still work, but the user waits for them.

**What changed**

- **People can be left out of a shared asset.** The × in `SharedTeamField.jsx` saves them per asset in `asset_team_exclusions`, and
  `refreshTeams()` keeps them out. Missing Details starts the next assets of the same branch and department with the same people removed
  (`sessionStorage`, until the tab closes).
- **Requests show Before and After.** The old values are saved when the request is sent (`asset_change_requests.comparison`).
- **Approving an import runs on the `assets` queue** (`RunAssetApproval`) with the lower-right progress box.
- **Notifications update by themselves.** The 10-second `notifications.ticketing-feed` check now also returns the regular bell (`portal`).
  New ones slide in at the lower right (`NotificationPopups.jsx`); more than three become one box. The IT Supervisor and active delegates
  are told about new asset requests and photos (`AssetChangeApprovalService::notifyApprovers()`), and the requester about the decision.
- **Archive proof photos go to OneDrive** (`9b253c2`). `AssetArchiver::archive()` refuses a proof photo that has no
  OneDrive upload. The OneDrive copy is kept permanently on purpose, so restoring an asset does not delete it.
- **No internet: archive photos are held, not lost.** If OneDrive cannot be reached, the asset is archived anyway. The
  photo stays on the server, listed in the new `held_archive_proofs` table (needs `php artisan migrate`), and
  `assets:upload-held-proofs` uploads it later. Wrong OneDrive settings still stop the archive. Photo approvals and
  "Archive import" are not held: they stop with a clear message and nothing changes.
- **`personal` is now `individual`** for asset accountability, in code, data and PDFs.
- **ACL levels are enforced on changes** (`68fd397`, `AdminMiddleware`). View = read only, edit = change, full = also
  delete. Asset Management routes still use `AssetAccess` (position based), not these levels.
- **No self-promotion** (`68fd397`, `EmployeeController::refusePrivilegeEscalation()`). Nobody can change their own role
  or position, Admins included. Giving a role that opens Access Control, or editing an account that has one, needs edit
  rights on Access Control. `UsersImport` also refuses to change the importer's own position. Keep these checks when
  resolving merge conflicts, and do not fix them again.
- **Shared assets belong to a whole team, decided in one place** (`app/Support/SharedTeam.php`). The team is every active
  employee of the asset's department in the asset's branch. Departments in `config/asset-accountability.php`
  (`roving_departments`: IT and Audit) count in every branch. The server ignores any list of people the browser sends.
  - Always share through `AssetAccountabilityService::assignTeam()`. Screens use `SharedTeamField.jsx`, which asks
    `admin.assets.shared-team`. Do not write the rule again in PHP or JS.
  - The person shown: Team Leader or Chief Vet, then supervisor, then other managers. With none of these, the team
    member who comes first in the Organizational Directory.
  - When staff are added, moved, imported or enabled again, `EmployeeController` updates the shared assets
    (`refreshTeams()`). A disabled holder stays until IT clears the asset. A team with nobody left puts it In Storage.
- **Waiting photo edits store only the changed fields.** Approving an old one no longer brings back an old holder.
- **React reads `accountable_users`**, not `accountableUsers`: Laravel sends relations in snake_case.

- **`AssetController` is split** (code moved, behavior unchanged). Route names and addresses are the same.
  - `AssetController`: list, add, edit, transfer, unassign, shared team, history of one asset.
  - `AssetArchiveController`: archive, bulk archive, restore, archived list and proof photo.
  - `AssetImportController`: Excel and CSV import, import template.
  - `AssetExportController`: Excel, CSV, PDF and stickers.
  - `Concerns/AuthorizesAssetChanges`: the access checks they share. If a merge brings back a moved method in
    `AssetController`, put the change in its new file instead.
- **A return request belongs to one assignment.** If the asset left and came back, the old request is refused.
- **Accountability PDFs print the employee's main branch** (`users.branch_id`), then the first branch in their list.
- **Newer changes are not silently undone.** Edit and Transfer send the `updated_at` they opened with, and an older one is
  refused (`AssetController::refuseIfChangedSinceOpened()`). Approving a request older than the asset needs
  `approve_anyway`, after the page shows both versions (`AssetChangeApprovalService::newerAssets()`). Bulk approval skips these.
- **`beta` is merged in (up to `5c8d958`).** The old "View as role" preview is gone. The DEV account switcher stays.
  `php artisan db:seed --class=TicketFaqSeeder` adds 50 starter FAQs; it is optional and has not been run for you.
- **Asset issue and return requests open an IT ticket.** `AssetStaffRequest.ticket_id` links them.
  - Create tickets through `TicketIntake`. Link, sync and alerts are in `AssetTickets`. Do not copy that logic.
  - The ticket status drives the issue status (`Ticket::booted()`). A return ticket cannot be resolved while its return is
    still waiting for a decision.
  - An employee with no branch, on an asset with no branch, gets no ticket: the request stays in Asset Approvals.
  - Tests that build their own small database and change a ticket's status also need an `asset_staff_requests` table.
- **OneDrive reuses the server's own app sign-in** for about an hour (encrypted in the cache). No person signs in. After
  changing app permissions in Microsoft, run `php artisan cache:clear`.

- **Imports do not erase what the file leaves out.** For an asset already in Purrtal, an empty, missing or unreadable cell
  keeps the saved value, for every column and the holder (`AssetImportController::IMPORT_CELLS`).
  - A shared asset keeps its team when the file lists several names. One matched person outside the team is a transfer.
  - Undoing an import gives the asset back to the whole group (`before_values['__holders']`).
  - A date must be a full date. A year alone is left blank, and the import message counts them.
  - A row with Qty 2 never takes a tag that belongs to another asset or another row.
- **Restoring an asset works after its holder or photo sender was deleted**, and its issue and return requests follow it to
  the new asset id. Put holders back only through `AssetAccountabilityService::giveBack()`.
- **A tag waiting for photo approval is taken** (`AssetTagGenerator::isWaiting()`). When two people add assets at the same
  moment, the second one gets the next free tag.
- **Asset Settings changes by IT staff go to Asset Approvals**, like their asset changes. The IT Supervisor and EVP decide. Every
  change is in the system log. New settings actions must go through `AssetSettingsController::change()`.
- **Upload to OneDrive before opening a database transaction**, never inside it, so a slow upload does not block other people.
- **"Report an asset" on the Create Ticket page** is not a real category. The form sends `asset_id`; the server saves a
  Hardware ticket and links it to the asset through `AssetTickets::request()`, the same code My Assets uses.
- **Excel masterlist** (`AssetMasterlistWorkbook`): a shared asset lists its leader only, with an "Individual or Shared" column. "View photo" opens
  `/a/{code}/photo` (`assets.qr.photo`): the picture alone, no login, built from `APP_URL`. Ticked ids are posted as one field (PHP drops past 5,000).
- **Missing Details** (`AssetMissingDetailsController`, run the `asset_detail_marks` migration) fills blanks on many assets at once. It never
  replaces a value someone else entered. "None or not known" and "keep individual" are stored in `asset_detail_marks`, not on `assets`,
  because archiving and import undo copy or compare every `assets` column.
- **One holder change at a time per asset.** `AssetAccountabilityService` locks the asset first (`lockHolders()`). A second
  change waits, then is refused if the holder changed meanwhile. Pass it an asset you just loaded, not an old copy.
- **The asset list is built by `App\Support\AssetListRows`** from plain query rows (8,000 assets: 4.9 s and 193 MB before, 0.6 s and 92 MB now; PHP allows 128 MB by default).
  Add a new list field there.
  The list, entry, missing details and sticker pages open with the first 100 assets and load the rest through
  `POST /admin/assets/rows/{page}` (`AssetPageRows`, `useAssetRows.jsx`). Access there is the same as the page's own.
- **Missing Details opens from a button on Asset Overview**, not from the side menu.
- **Asset Approvals and Asset History read only the opened tab.** The address (`tab`, `view`) decides which one; the other lists are null.
  Approvals filters also limit `pendingChangeIds`, which is what "Select all" approves.
- **Same requests are grouped for one approval** (`AssetChangeApprovalService::sameKey()`): same person, same action, same values.
  Imports, settings and returns are never grouped. Grouping covers the 25 requests on the page.
- **A request for a shared team saves the team it was sent with** (`payload.team_at_request`). If people left, joined or the leader changed,
  approval stops until the approver chooses "Approve anyway" (`people()`). Requests sent before this have nothing to compare.
- **`php artisan notifications:delete-old-read`** deletes notifications read over 90 days ago (`--pretend` only counts).
  It is not scheduled yet: the owner decides after seeing the count.
- **The old CSV export (`AssetExportController::export`, page `AssetMasterlist.jsx`) has no route on purpose.** The Excel
  export on Asset Overview replaced it. `masterlist.pdf` still works.

**To do later (nobody has started)**

- `resources/js/Pages/Admin/Assets.jsx` (about 2,100 lines) can be split the same way.
- Tags of archived assets can be given out again. Accepted while testing, because the assets are reset at rollout. Decide
  before rollout whether an archived tag stays reserved for good.
- Decide the HR account hierarchy: which accounts HR and other employee editors may disable or delete. The owner will ask HR.
- Depreciation and total value calculations: do not change them without asking the owner. They are worth a review later.
- The task list gets slow when there are many tasks. It is not part of asset management, so it was only noted.

**Running tests: six of them use the real OneDrive on purpose**

Jamiero decided this on 2026-12-19: **do not fake or mock OneDrive in the six tests below.** With OneDrive enabled in
`.env`, they upload small test photos to the real clinic OneDrive and do not delete them (file names contain
`-archive-proof-`). Run them that way only when the user means to. For everyday runs, turn OneDrive off:

```powershell
$env:ONEDRIVE_ENABLED='false'; php vendor/bin/pest
```

If PHP says `could not find driver`, run
`php -d extension=pdo_sqlite -d extension=sqlite3 vendor/pestphp/pest/bin/pest` instead.

With OneDrive off these six fail, which is expected:

- `AssetAccessControlTest`: the associate archive, supervisor restore and inventory restore tests (3)
- `AssetAccountabilityHistoryTest`: archive and restore keep history, restore rebuilds a shared group (2)
- `AssetQrCodeTest`: the code survives archive and restore (1)

Do not loosen the check in `AssetArchiver` to make them pass. Other failing tests:
`HANDOVER_failing_tests_other_modules.md`.

**Not in this branch:** `d6c061b` (simpler serial number heading on the accountability PDF) is on
`project-brave-ivan` and `project-brave-merge` only.

## 0. Latest state (2026-12-06), read this before the older sections

**`project-brave-merge` is the shared team branch** (since 2026-12-07): it holds the ivan + miel merge plus the fixes
below. Every developer works on their own `project-brave-<name>` branch cut from it, and work is merged back into it.
How to clone, update and push: **`TEAM_GIT_WORKFLOW.md`**. Details of the merge: `MERGE_LOG_ivan_miel.md`.
**Working for Ivan or Miel?** Start with `GUIDE_FOR_IVAN_AND_MIEL.md` (what happened to their code, how to update).
Nico's machine is now Windows (PHP 8.4 via winget).

- **Merge of ivan + miel** (`44cb707`): ivan's archive replaced delete; miel's approval workflow now queues archive and
  bulk archive. Ivan's later "configurable asset sub-locations" commit was merged in too (`690ed95`).
- **Archive permissions (interim until ACL covers assets):** archive, bulk archive, the Archived Assets page, its export
  and restore are allowed only for **IT Supervisors / Team Leaders and the EVP** (`AssetAccess::canArchiveAssets()`,
  mirrored in `resources/js/Config/navigation.jsx`). Admins / other full managers cannot. IT associates / interns can
  request an archive, which goes to approval. Restore is direct (no approval). Change both places when ACL lands.
- **Sticker QR codes are permanent:** every asset has a random 10-character `qr_code` (`App\Support\AssetQrCode`,
  assigned on create in `Asset::booted()`, not fillable, kept through archive → restore). Stickers print
  `<APP_URL>/a/<code>` (route `assets.qr`, throttled 60/min, case-insensitive). Do not switch to sequential ids or asset
  tags in the link: the public page shows assigned personnel and location, so guessable links would expose every asset.
  The old signed `/assets/{id}/public-view` links still work. After `git pull`, run `php artisan migrate` (backfills codes).
- **APP_URL matters for stickers:** the QR link is built from `APP_URL`, never from the browser's address. Locally it must
  be this PC's Wi-Fi IP (e.g. `http://192.168.3.184:8000`) so phones on the same Wi-Fi can open it; on deploy, the real
  `https://` domain. **After deploying, every sticker printed before must be reprinted once.**
- **Tests now run on SQLite:** two MySQL-only migrations were fixed (`2026_09_14_..._historical_snapshot`,
  `2026_10_27_..._normalize_password_reset_status`). Asset tests all pass. Remaining failures are outside assets; see
  `HANDOVER_failing_tests_other_modules.md` (a separate session works on them).
- **Local photo upload:** see `ONEDRIVE_PHOTO_SETUP.md` (OneDrive values shared privately, never committed; php.ini CA
  bundle for `cURL error 60`; php.ini upload limits for "The image failed to upload.").
- **The GitHub repo is public.** Never commit `.env` or any secret.

## 1. What this is

TCC Purrtal is the clinic's employee portal (Laravel 12, Inertia + React, Vite, Tailwind, MySQL). **Project Brave** is
the Asset Accountability module: asset register, assignment to employees (personal or shared), photo review via
OneDrive, imports, and printable Asset Accountability Forms.

Repo: `https://github.com/itassociatedev/TCC_Purrtal`. Local path: `/Users/Nico/Projects/TCC_Purrtal` (macOS).

## 2. Branches and rules (important)

| Branch | Notes |
|---|---|
| `main` | **Production. A push deploys to the live site.** Do not push, merge or force-push to it. |
| `project-brave` | Shared team branch (Nico + coworker Fihee). Do not push to it unless Nico says so. |
| `project-brave-merge` | **Shared team branch.** Has the ivan + miel merge and everything in section 0. Everyone branches from here and merges back here. See `TEAM_GIT_WORKFLOW.md`. |
| `project-brave-nico` | Nico's own working branch (same content as `project-brave-merge` on 2026-12-07). |
| `project-brave-<name>` | Each other developer's own branch, cut from `project-brave-merge`. |

- Plan agreed with the lead: merge into `project-brave`, present it for 1 to 2 months, then into `main`. Merge method into
  `project-brave` is undecided ("not yet"). Do not open PRs or merge unasked.
- Commit only when asked. Add files by name (never `git add -A`). Do not commit `package-lock.json` (it is modified locally
  from `npm install`). These notes (`AGENT_CONTEXT_*.md`, `PROJECT_BRAVE_*.md`, `MERGE_LOG_*.md`, `mockups/`) are now
  committed on `project-brave-merge` / `project-brave-nico` so teammates get them; keep them up to date.
- Commit messages end with the `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` line.
- `vite.config.js`: keep `hmr.host: 'localhost'`. A LAN IP there gives a blank page on other machines.
- Never commit secrets or `.env`.

## 3. Local environment

- PHP 8.5 from Homebrew (`/opt/homebrew/bin/php`; may not be on PATH in a fresh shell, so use `export PATH=/opt/homebrew/bin:$PATH`),
  Node 22, Composer 2, MySQL (root, blank password).
- `composer install` needed `--ignore-platform-req=php` (phpspreadsheet 1.30 requires PHP below 8.5).
- `.env` (gitignored): `APP_ENV=local`, `DB_DATABASE=tccportal_backup_2026_11_10`, `MAIL_MAILER=log`, OneDrive **enabled**
  (values from Miel), `APP_URL` = this PC's Wi-Fi IP. Template without secrets: `.env.example`.
- Data: a Nov 10 production backup restored locally. 282 assets (Nico's Excel import), no photos or photo submissions.
- Run: `php artisan serve --port=8000` and `npm run dev` (Vite on 5173). Site: http://localhost:8000.
  Servers are background processes and stop when the session ends. Check with `curl -s -o /dev/null -w "%{http_code}" http://localhost:8000`.
- The user signs in themselves. Do not type passwords. A dev account switcher exists only in `local`/`testing`.
- Tests: `php vendor/bin/pest` (sqlite in-memory; needs `pdo_sqlite`). All asset Unit and Feature tests pass; failures in
  other modules are tracked in `HANDOVER_failing_tests_other_modules.md`. New tests that need the app container must `uses(Tests\TestCase::class)` in `tests/Unit`.
- Browser pane tips: the scroll container is `<main>`; screenshot coordinates are not CSS pixels.

## 4. What is done (all pushed on `project-brave-nico` unless noted)

- Auto asset tags: Add Asset and imports assign the next tag per branch when blank (`app/Services/AssetTagGenerator.php`,
  e.g. `GH-00378`). Handles range tags (`GH-00004-00022`), ignores `ALB-2022-...`, `AST-` and untagged.
- Photo naming: **follows Fihee's build** (asset tag plus submission id, e.g. `GH-00044-91.jpg`). Nico explicitly chose this
  over his own rename-after-approval design, which was removed. `AssetTagGenerator::fileSafe()` is now unused but tested.
- Layout fix for the asset overview at about 1470px (2xl breakpoints in `Assets.jsx`).
- Remarks field on assets (`assets.remarks`, migration `2026_11_24_000001`), in Add, Edit, details modal and PDF.
- Bug fix: editing an imported asset used to wipe its assignment (`$previousUserId` guards in `AssetController::update` and
  `AssetPhotoController`).
- **Asset PDF** rewritten (`app/Services/AssetAccountabilityFormPdfService.php`, called from `AssetExportController::pdf`): one A4
  "Asset Accountability Form" per employee, header repeats, rows never split, acknowledgment and signatures kept together,
  footer with "Page X of Y", unassigned assets listed last. Built on the repo's own dependency-free PDF writer
  (Helvetica width table, Courier for tags). `AccountabilityPdfService::logoJpeg()` was made public to share the logo.
  The old `asset-masterlist-pdf.blade.php` is unused. Staff "My Accountability" PDF still uses the older US Letter layout.
- Merged Fihee's `e06ba51` (photo viewer in the details modal, upload fix).

## 5. In progress, NOT committed (as of writing)

**Latest additions (all uncommitted, none verified in the browser yet; Nico must sign in because agents cannot enter passwords):**
- Asset Excel export (AssetMasterlistWorkbook, route admin.assets.export-excel, overview popup AssetsExportOverviewModal.jsx) exporting only the rows ticked in the table. It replaced the PDF filter popup described below.
- Automatic, locked asset tags in the Register New Asset form (branch defaults to Makati; route admin.assets.next-tag previews tags).
- **Quantity splitting**: Add Asset with qty 2 to 50 creates that many separate assets (qty 1 each) with consecutive tags. The tag box becomes a dropdown of the tags; serial, model, color, remarks, condition and photo are per unit (units[i]); everything else is shared. Imports (xlsx and csv) split the same way (expandImportRows): blank tag takes the next numbers, a range tag like GH-00004-00022 becomes its individual tags, a single tag with qty N counts up from that tag. Old combined records will be reset by Nico, so there is no migration of them.
- Lists default to 10 rows; searching or filtering shows every match on one page; the page number is typed in PageNumberInput.jsx (no rows dropdown).

(Older note, superseded:)

**Asset PDF options popup.** Nico wants a popup before exporting the PDF with the same filters as the table (Search,
Assigned To, Warranty, Condition, Branch, Category, Department) so the exported PDF reflects the chosen options.
- New: `resources/js/Pages/Admin/AssetsPdfOptionsModal.jsx` (filters state, live "X of Y assets will be included", Clear options,
  "only selected rows" checkbox, Generate PDF disabled when nothing matches).
- Changed: `resources/js/Pages/Admin/Assets.jsx` (import, `isPdfOptionsOpen` state, `handlePdfOutput` now opens the modal,
  `assetMatchesPdfFilters`, `handleGeneratePdf` sends `ids[]` to `route('masterlist.pdf')`, modal rendered before
  `<AssetsAccountabilityModal`). The production build compiles.
- **Not yet verified in the browser** (the pane was logged out). Remaining: sign-in by Nico, try filter combinations, confirm
  the PDF changes accordingly, then commit and push to `project-brave-nico` when Nico says so.
- Known limits: the date-range filter on the page is not part of the popup; ids are sent in the query string (fine for a few
  hundred assets, consider POST for thousands).

## 5b. TODO (agreed with Nico)

- **Responsive pass on the asset overview** (later, not started). In the project-brave-merge merge, Nico chose ivan's top toolbar over the wrapping fix (`lg:flex-wrap`/`sm:flex-wrap`, `2xl:w-auto`). If the toolbar overflows again at about 1280 to 1535px, restore those classes. Goal: responsive at every width.
- **Rework personnel assignment per asset** (later, not started). Today the Add Asset form can still carry assigned_personnel/user_id; with quantity 2+ it is simply copied to every unit. Nico wants a redesign of how personnel are assigned to each asset before this is touched.

## 6. Open items and gotchas

- OneDrive: on 2026-12-06 Nico's PC connected to the real OneDrive (token, drive and `Asset management` folder all OK).
  A full photo upload through the UI has not been confirmed yet.
- Import batch reversal likely always blocked by an `after_hash` mismatch (untested).
- Imported assets keep the employee as text only (`assigned_personnel`, `user_id` NULL). Only assets with `user_id` or `asset_user`
  rows appear on an employee's form; the rest go to the "unassigned" pages.
- Open PDF decisions: unassigned page (included), photos in PDF (no), A4 vs Letter (A4), staff PDF layout (unchanged).
- Before any merge to `main`: restore `package-lock.json` from `main`, check `vite.config.js`, back up the production DB
  (deploy runs `php artisan migrate --force`). See the merge guide.
- Branch folder codes: GH = Greenhills, MKT = Makati, ALB = Alabang.
- Nico's writing style: short, casual messages. Prefers plain answers and explicit confirmation before commits or pushes.
  Daily narrative reports follow the "Tasks Completed / Pending Items" format used in Notion under The Cat Clinic.

## Local setup: OneDrive photo upload

See `ONEDRIVE_PHOTO_SETUP.md`. Copy `.env.example` to `.env`; get the OneDrive values privately from Nico or Miel; set your own `DB_DATABASE` and `APP_URL`; if uploads fail with `cURL error 60`, set `curl.cainfo` / `openssl.cafile` in php.ini; if the page says "The image failed to upload.", raise `upload_max_filesize` (12M), `post_max_size` (64M) and `memory_limit` (256M) in php.ini and restart the server. Never commit `.env`.
