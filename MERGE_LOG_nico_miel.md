# Merge log: access control (`project-brave-nico`) + Accountability (`project-brave-miel`) into `project-brave-merge`

Date: 2026-12-08. Done locally by Claude for Nico (Miel handed the merge over).

"ours" = `project-brave-nico` at `2ee5363` (Asset Management access control by position tier), fast-forwarded into
`project-brave-merge` first. "miel" = `origin/project-brave-miel` at `9242dd4` (Accountability Phases 0–6 and
"Move Staff Requests into Asset Approvals", 7 Dec).

## The one rule used everywhere

Asset access now comes from the user's **position** (`App\Support\AssetAccess`), not their role. Miel's code was written
against the old role helpers, which no longer exist. Every place his code asked "is this an asset manager?" now asks the
tier matrix instead:

| Old call (removed) | Now |
|---|---|
| `AssetAccess::canManageAssets($user)` | `AssetAccess::canDirectly($user, AssetAccess::ASSIGN)` (EVP/executives, IT Supervisor) |
| `canManageAssets \|\| requiresAssetApproval` | `AssetAccess::allows($user, AssetAccess::ASSIGN)` (the above plus IT Associates/Interns) |
| `AssetAccess::canViewOverview($user)` | `AssetAccess::allows($user, AssetAccess::VIEW_LIST)` plus `canSeeAsset` for one asset |
| `AssetAccess::isFullManager($user)` | dropped with his AdminMiddleware block (ours decides asset routes by tier) |

## Conflicts (11 files)

| File | Result |
|---|---|
| `AssetController.php` | Users list: miel's `notDisabled()` (no disabled employees in pickers). Overview: miel's acknowledgment / clearance data, **limited to `visibleTo($user)`** (ours). `canRecordPaperAcknowledgment` = `canDirectly(ASSIGN)`. miel's `accountabilityHistory` endpoint kept, now checks the tier and that the asset is visible. Archive: ours (photo required, `AssetArchiver`); miel's `storeArchiveSnapshot` removed. Unassign: our visibility check + miel's `release()` loop. |
| `AssetImportBatchController.php` | Ours: assets created by a reversed import are **archived**, not deleted. Both `use` lines kept. |
| `AssetChangeApprovalService.php` | Both labels (restore, confirm return). Both request attributes set on replay (`asset_change_requested_by` for ours, `asset_change_request` for miel's `AccountabilityContext`). miel's confirm-return summary kept; archived restores still skip the asset lookup. |
| `QueueAssetChangesForApproval.php` | Ours, plus miel's `staffRequest` target. **Added** `admin.assets.confirm-return => ASSIGN` to `ROUTE_ACTIONS`, otherwise confirming a return was a 403 for everyone. |
| `AdminMiddleware.php` | Ours. miel's role block dropped. His routes added to the tier match: accountability history (`VIEW_LIST`), staff requests (`allows(ASSIGN)`), paper acknowledgment (`canDirectly(ASSIGN)`). |
| `routes/web.php` | Both: our My Assets Excel export and miel's staff issue / return / acknowledge routes. |
| `AssetApprovalController.php` | Both prop sets (our handoffs, miel's staff requests). miel's `initialTab` (has the Staff Requests tab). |
| `AssetApprovals.jsx` | Both prop sets. |
| `Assets.jsx` | Both imports. Our tier-gated bulk buttons, plus miel's "Mark Paper Acknowledged". |
| `SidebarLayout.jsx` | miel's `has_assigned_assets` + our tier flags (no role checks). |
| `navigation.jsx` | miel's order with our tier checks: Asset Overview, Asset Entry, Asset Approvals, Asset History, Print Asset Stickers, Archived Assets, Settings, My Assets. |

## Changes outside the conflicts

- `AssetArchiver` (ours) now calls miel's `AssetAccountabilityService::release()` before it archives, so the assignment
  history is closed with reason `archived` (or `import_reversed`). This is what his `storeArchiveSnapshot` did.
- `AssetStaffRequestController`, `AssetAcknowledgmentController`: removed methods replaced as in the table above.
  Confirming a return directly needs `canDirectly(ASSIGN)`; IT staff go through the approval queue.
- `Staff/MyAssetController`: git merged it without a conflict but miel's version dropped `use App\Models\Asset`, so our
  My Assets Excel export crashed (500). Fixed; the export now lists the same assets as the My Assets page.
- miel's 6 test files: users still get their role, and also the matching position through
  `tests/Support/AssetTestPositions.php` (Admin / IT Supervisor → IT Team Leader, IT Associate → IT Associate).
  Two archive tests now send the required photo.

## Migrations

No clash. Both sides have a `2026_12_07_000001_*` file; ours (`add_asset_access_control_tables`) sorts first. miel's
three migrations (assignments table, backfill, staff requests table) were run locally: 45 assignment rows backfilled.

## Checks

- Asset tests: 154 passed (1 warning, the old stdClass user in `AssetArchiveAccessTest`).
- Full suite: 204 passed, 44 failed. The 44 are the ones in `HANDOVER_failing_tests_other_modules.md`, none in assets.
- `npm run build` passes. No missing route names or controller methods from the merge.
- In the running app, with temporary users (deleted afterwards): IT Team Leader, IT Associate and staff each see the
  pages their tier allows (overview, approvals with Staff Requests tab, history, archived, My Assets, profile).

## UI fixes after the review in the app (2026-12-08, approved by Nico)

1. Sidebar: "Asset History" (clock) and "My Assets" (box, same as My Accountability) had no icon and showed a blank square.
2. Report an issue / Request return / Acknowledge with an issue: the photo field uses the same "Choose from gallery or
   files" and "Take a picture" buttons as the archive dialog (JPG, PNG or WebP), with the chosen file's name and Remove.
3. My Assets detail dialog: the Assignment and Procurement panels get the `asset-detail-*` classes the admin dialog
   already has, so they are dark in dark mode (they were pale grey and hard to read). This was older than both branches.
4. `PrimaryButton`: in dark mode the default button (gray-800) vanished on dark cards and dialogs ("Save
   Accountability", "Create Delegation", the password "Save"). It now gets the indigo action colour in dark mode only;
   buttons that pass their own `bg-` class keep it. Light mode is unchanged.

Checked in the app with a temporary IT Team Leader (deleted afterwards): all four show as intended, and an issue report
with a photo picked through the new buttons was saved with the photo.

Not changed (for Nico to decide): when a staff action dialog closes it shows "Acknowledge asset" for a moment during the
fade-out (`MyAsset.jsx` falls back to mode "acknowledge" when `action` is cleared).
