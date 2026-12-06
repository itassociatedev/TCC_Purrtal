# Agent Context: Project Brave (TCC Purrtal)

Read this first if you are an AI agent picking up this work. Written 2026-11-25 from a working session with Nico
(IT Associate, The Cat Clinic). Longer background: `PROJECT_BRAVE_OVERVIEW.md`, merge plan:
`PROJECT_BRAVE_MERGE_TO_MAIN_GUIDE.md`, PDF spec: `mockups/asset-pdf/README.md`.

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
| `project-brave-nico` | Nico's working branch. Latest pushed commit: `456a360` (merge of `origin/project-brave`). |

- Plan agreed with the lead: merge into `project-brave`, present it for 1 to 2 months, then into `main`. Merge method into
  `project-brave` is undecided ("not yet"). Do not open PRs or merge unasked.
- Commit only when asked. Add files by name (never `git add -A`). Do not commit `package-lock.json` (it is modified locally
  from `npm install`) or the untracked `HANDOFF_*.md`, `AGENT_CONTEXT_*.md`, `PROJECT_BRAVE_*.md`, `mockups/`.
- Commit messages end with the `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` line.
- `vite.config.js`: keep `hmr.host: 'localhost'`. A LAN IP there gives a blank page on other machines.
- Never commit secrets or `.env`.

## 3. Local environment

- PHP 8.5 from Homebrew (`/opt/homebrew/bin/php`; may not be on PATH in a fresh shell, so use `export PATH=/opt/homebrew/bin:$PATH`),
  Node 22, Composer 2, MySQL (root, blank password).
- `composer install` needed `--ignore-platform-req=php` (phpspreadsheet 1.30 requires PHP below 8.5).
- `.env` (gitignored): `APP_ENV=local`, `DB_DATABASE=tccportal_backup_2026_11_10`, `MAIL_MAILER=log`, OneDrive disabled.
- Data: a Nov 10 production backup restored locally. 282 assets (Nico's Excel import), no photos or photo submissions.
- Run: `php artisan serve --port=8000` and `npm run dev` (Vite on 5173). Site: http://localhost:8000.
  Servers are background processes and stop when the session ends. Check with `curl -s -o /dev/null -w "%{http_code}" http://localhost:8000`.
- The user signs in themselves. Do not type passwords. A dev account switcher exists only in `local`/`testing`.
- Tests: `php vendor/bin/pest tests/Unit` (sqlite in-memory; 14 pass). Some Feature tests fail on sqlite because of old
  migrations, unrelated to this module. New tests that need the app container must `uses(Tests\TestCase::class)` in `tests/Unit`.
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
- **Asset PDF** rewritten (`app/Services/AssetAccountabilityFormPdfService.php`, called from `AssetController::pdf`): one A4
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

- OneDrive upload and photo naming are unit-tested only; never run against real OneDrive (needs IT credentials).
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
