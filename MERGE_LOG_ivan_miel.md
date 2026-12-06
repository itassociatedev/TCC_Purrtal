# Merge log: `project-brave-ivan` + `project-brave-miel` into `project-brave-merge`

Date: 2026-12-06. Done locally by Claude for Nico. **Nothing is committed or pushed.** The merge is still in progress
(`git status` shows "All conflicts fixed but you are still merging"), so Nico decides when to commit.

"ivan" = `origin/project-brave-ivan` (Fihee, Dec 5). "miel" = `origin/project-brave-miel` (Fihee, Dec 5).
"HEAD" in a conflict = our branch after ivan was merged in.

## Order

1. `git stash` of the local `package-lock.json` change (from `npm install`). It is still in the stash, restore with `git stash pop`.
2. Merged `origin/project-brave-ivan`: clean, no conflicts.
3. Merged `origin/project-brave-miel`: 9 files conflicted (25 hunks). Resolved below.

## The one real design clash

- **ivan** replaced "delete asset" with **archive** (`archive`, `bulkArchive`, `restore`, Archived Assets page). The controller no longer has `destroy()` or `bulkDelete()`.
- **miel** built the **approval workflow** (`AssetChangeApprovalService`, `QueueAssetChangesForApproval`), which still called `destroy()` and `bulkDelete()`.
- **Resolution (mine, not from either branch):** archive won. Approvals now wrap **archive** and **bulk archive**
  instead of delete. The `DELETE /assets/{asset}` and `POST /assets/bulk-delete` routes are gone.
  `restore` is not routed through approval (it was never in either branch's approval list). Say so if you want it to be.

## File by file

| File | Won | Lost / dropped | Notes |
|---|---|---|---|
| `app/Http/Controllers/Admin/AssetController.php` | Both `use` imports kept. Both Inertia props kept (`assetOptions` from ivan, `users` and `leaderUserIds` from miel). Import: miel's `$unmatchedPersonnelCount` kept, ivan's `self::branchCodeMap()` kept. | miel's hardcoded `['gh'=>'Greenhills',...]` branch map (lost to ivan's helper). | |
| `app/Http/Middleware/AdminMiddleware.php` | miel's per-route permission lists (approvals, delegations, stickers, exports...). | ivan's short list `[index, entry, store]`. A duplicate `$routeName` line from miel was removed. | I added `admin.assets.store` to miel's "can enter" list so ivan's rule (entry-level users can create assets) still works. In the manage list `destroy`/`bulk-delete` became `archive`/`bulk-archive`. |
| `routes/web.php` | miel's approvals routes and `QueueAssetChangesForApproval` middleware on store, update, bulk-transfer, unassign, accountability, import, import-workbook. ivan's Asset Settings routes. miel's `/assets/{asset}/sticker`. | ivan's un-wrapped (no approval) copies of the same routes. miel's `destroy` and `bulk-delete` routes (dropped, see above). | `bulk-archive` and `archive` now carry the approval middleware (my addition). |
| `app/Services/AssetChangeApprovalService.php` | miel's service. | Its `destroy` / `bulk-delete` actions. | Labels, target-action list and dispatch map now use `archive` / `bulk-archive`. Not a conflict file, edited by me to keep approvals working. |
| `resources/js/Config/navigation.jsx` | ivan's menu structure (Archived Assets, Add Asset action link, Settings link, `else if (canEnterAssets)`). miel's `isItSupervisor` and `isItAssociateOrIntern` variables. miel's rule for who sees **Asset Approvals**. | miel's flat `if (canEnterAssets)`. ivan's rule that any IT user sees Approvals. | ivan's `isItIntern` and `canManageAssetSettings` kept as well. |
| `resources/js/Layouts/SidebarLayout.jsx` | ivan (supports `isAction` buttons and `activeSidebarLinkLabel`). | miel's plain `<Link>` item. | |
| `resources/js/Pages/Admin/AssetEntry.jsx` | Both prop sets (`assetOptions`, `users`, `leaderUserIds`), passed to the modal. | nothing | |
| `resources/js/Pages/Admin/AssetStickers.jsx` | ivan's pagination footer. | miel's "N asset(s) shown" footer line. | miel's QR note ("assets with linked images get a QR code...") replaced ivan's "QR area will remain blank" note, because miel added the image QR codes. |
| `resources/js/Pages/Admin/Assets.jsx` (8 hunks) | miel: `allDepartments` (excludes IT) plus `assetDepartments`; page title uses `canManageAssets`. ivan: configurable `conditions`, `displayedAssetLinks` sidebar, inline-add page padding, dynamic condition/status dropdowns, `changeAssetBranch`. | ivan's simple `allDepartments`. miel's hardcoded condition list and `assetLinks` sidebar prop. miel's hardcoded condition and status `<option>`s. | Mixed: `Obsolete` added to ivan's condition breakdown; miel's required fields (`Condition *`, `Asset Status *`, `Branch *`) added on top of ivan's dropdowns. |
| `resources/js/Pages/Admin/AssetsAddAssetModal.jsx` (3 big hunks) | miel: `initialFormData`, accountability fields (`user_ids`, `team_leader_id`...), department list, required Branch. ivan: `assetOptions` (categories, conditions, statuses, areas per branch), `changeBranch`, branch labels with parent. | ivan's older form state block. miel's hardcoded Excellent/Good/Fair/Poor condition options. | `changeBranch` now uses the functional `setData` form so it does not overwrite miel's other fields. Conditions now come from Asset Settings only. |

## Checks run after the merge

- No conflict markers left; no stale references to `assets.destroy` / `assets.bulk-delete` in `app`, `resources`, `routes`, `tests`.
- `php -l` clean on the 4 PHP files I edited. `php artisan route:list` loads (35 asset routes).
- `php artisan migrate`: all new ivan + miel migrations ran on the local DB (archived assets, dropdown options, approval tables).
- `npm run build`: passes.
- `php vendor/bin/pest tests/Unit`: first run 36 pass, 7 fail. Causes were local setup, not the merge: PHP had no `pdo_sqlite`
  (5 `AssetArchiveTest` failures, fixed by enabling it in `php.ini`) and miel added a QR package that needed `composer install`
  (sticker PDF test, fixed). Now **42 pass, 1 fail**.
- The 1 failure is `AssetTagGeneratorTest > maps branch names and codes`. It **passes when run alone** and only fails in the
  full suite (`Target class [db.schema] does not exist`), so it looks like test-order pollution from one of the
  new `TestCase`-based tests. Not investigated further, not caused by a conflict resolution.
- **Not tested in a browser.** Nobody has signed in and clicked through Add Asset, archive, approvals or the sidebar yet.

## Things to look at by hand

1. Archive via approval: `archive()` requires `isFullManager`. When an approver approves a queued archive, it runs as the approver. Confirm that is the intent.
2. `restore` is not under approval.
3. Condition options in Add Asset now depend on Asset Settings data. If that table is empty the dropdown only shows "Good".
4. `public/build` was created by `npm run build`. It is not tracked, but delete it if Vite dev shows odd asset loading.

## Follow-up review (2026-12-06, Opus)

- The merge **is committed** as `44cb707` on `project-brave-merge` and `project-brave-nico` (not pushed). The "nothing is committed" line above is out of date.
- **Bug found:** miel widened `canManageAssets` in `Assets.jsx` to IT supervisors/associates (auto-merged, no conflict), so they saw
  Archive buttons, but ivan's `archive()` / `bulkArchive()` only allowed `isFullManager`. Supervisors got a 403, and approving a
  queued archive failed with an empty error.
- **Decision (Nico):** archive = **IT Supervisors / Team Leaders + EVP only**. Admins, Super Admins, the Director and the named
  full managers can no longer archive. Interim until ACL covers assets.
  - New `AssetAccess::canArchiveAssets()`; used in `archive()` and `bulkArchive()` (403 now has a message).
  - `Assets` page gets a `canArchiveAssets` prop (direct archivers + associates/interns, who are queued). Archive buttons hidden otherwise.
  - `tests/Unit/AssetArchiveAccessTest.php` added; `AssetArchiveTest` now signs in as the EVP.
- **Decision (Nico):** Archived Assets page, its export and `restore` follow the same rule (IT Supervisors / TLs + EVP).
  Controller checks, `AdminMiddleware` (archived routes) and the sidebar "Archived Assets" link all use it. Restore is direct,
  not routed through approval. Tests added for supervisor archive+restore and for a Super Admin being refused.
- **Test database fixed (Nico said yes):** two old migrations used MySQL-only SQL and broke every Feature test on SQLite.
  `2026_09_14_..._historical_snapshot` (UPDATE ... JOIN -> correlated subquery; dropForeign by column) and
  `2026_10_27_..._normalize_password_reset_status` (`BINARY` only on MySQL). Already-run databases are unaffected.
  Result: 100 pass / 44 fail (was 69 / 75). **miel's `AssetAccountabilityCreationTest` now passes (13/13).**
  The remaining 44 are outside assets (ACL VACUUM, auth/password reset, tickets, task deadlines, system logs) plus the known AssetTagGenerator one.
- Earlier note: full Pest suite had 75 failures that were pre-existing (SQLite-incompatible `2026_09_14` purchase_request_items migration, and
  hardcoded past dates in `TaskModuleEmailTest`). miel's `AssetAccountabilityCreationTest` has never run because of the migration.

## After the merge (2026-12-06, later)

- `690ed95`: merged ivan's later commit `3362460` ("Add configurable asset sub-locations"), which the merge had missed.
  Clean merge; new `asset_branch_locations` table; Settings routes covered by the existing `admin.assets.settings*` rule.
- `5fa8586` / `6e30979`: `.env.example` (no secrets) and `ONEDRIVE_PHOTO_SETUP.md` (OneDrive values shared privately,
  per-PC `DB_DATABASE` / `APP_URL`, php.ini CA bundle and upload limits). `.env` stays out of git: the repo is public.
- `e73f6e9`: **permanent sticker QR codes.** Each asset has a random `qr_code`; stickers print `<APP_URL>/a/<code>`.
  Fixes stickers printed from `localhost`, and links breaking on `APP_KEY` change or archive → restore (restore gives the
  asset a new id). Run `php artisan migrate` after pulling. Reprint stickers printed earlier, and once more after deploying.
