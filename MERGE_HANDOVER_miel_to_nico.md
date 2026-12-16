# Merge handover for Nico: `project-brave-miel` (16 Dec 2026)

From Jamiero (worked on with Claude). Read this before merging `project-brave-miel` into `project-brave-nico`.

## 1. What `project-brave-miel` is now

`project-brave-miel` was reset to **exactly your branch plus a small set of Asset Management changes**.

- Base: `project-brave-nico` at `bbe9664` ("Approvals queue redesign, photo previews, Transfer merged into one button...").
- On top: 10 files changed (318 insertions, 94 deletions). Nothing else differs from your branch.
- It was pushed as a normal (not forced) commit `661dfcc` whose parent is the old miel tip `b124786`, so the old history is still
  reachable. The old miel **code** is not in the tree. See section 4.

## 2. How to merge

```powershell
git fetch origin
git checkout project-brave-nico
git merge origin/project-brave-miel
```

Checked with `git merge-tree` against `bbe9664`: merge base is `de7182d`, **no conflicts**, and the result is identical to the
miel tree. If you added commits after `bbe9664`, conflicts are only possible in the files listed below.

Local setup: `composer install --ignore-platform-req=php` is needed on PHP 8.5 (phpspreadsheet is locked below 8.5), then
`npm install` and `npm run build`. No migrations were added.

## 3. What changed

| Area | What | Files |
|---|---|---|
| Print Asset Stickers | Branch filter next to search. The header checkbox now selects only the rows on the current page; the button is now **Select All / Deselect All** and covers every match on every page. A branch filter makes the page grow to fit all matches, like the Asset List. | `AssetStickers.jsx` |
| Sticker PDF | QR is about 20% larger and its box lines are gone (the box was only a placement hint). Blank padding inside the code was cut to 1 module; the white label is the quiet zone. Cat, name, tag and footer unchanged. | `AssetStickerPdfService.php`, `tests/Unit/AssetStickerPdfServiceTest.php` |
| Asset List | New **Photo** column ("With photo" / "No photo") and a **Photo** filter (All / With / Without) next to Category. "With photo" means `image_path` is set, so a photo still pending IT approval counts as No photo. | `Assets.jsx` |
| Pagination | The Masterlist had no paging: it now pages like the Asset List (10 rows, grows while filtering, same footer). Archived Assets and Asset Settings drop their copied pager for the shared `PaginationControls`. | `AssetMasterlist.jsx`, `ArchivedAssets.jsx`, `AssetSettings.jsx` |
| Asset Entry | Tabs: **Register New Asset** and **Submit Photo** (both stay mounted so a half-filled form survives a switch; opening with `?asset_id=` goes to Submit Photo). The Rejected photo history block was removed from this page. | `AssetEntry.jsx` |
| Asset History | New **Rejected** tab (see 3.1). | `AssetHistoryController.php`, `AssetHistory.jsx`, `tests/Feature/AssetAccessControlTest.php` |

### 3.1 Rejected tab (Asset History)

Holds every rejected approval in Asset Management, newest first, 15 per page, with search and From/To dates:

- rejected **asset requests** of any action (add, edit, archive, transfer, assign, import, reverse import, confirm return);
- rejected **photo submissions** (existing assets and new assets entered with a photo), with a "Retake this photo" link to Asset Entry
  for people who can open it.

Who sees what (decided with Jamiero from `AssetAccess`: executives and the IT Supervisor act directly, so nothing of theirs
can be rejected):

| Who | Sees | Switch |
|---|---|---|
| Executive tier (President, Chairman, EVP, Executive Assistant, Director) and IT Supervisor | everyone's | none |
| IT Associate, IT Intern, IT Admin | their own (default) or everyone's | **Mine / Everyone** |
| Inventory, Procurement | only their own, even if `?scope=all` is sent | none |

The server decides the scope; the switch is only shown to IT staff. `rejectedApprovals()` builds both sources and merges them
in PHP (volumes are small); the controller returns `rejected`, `rejectedScope` and `canSwitchRejectedScope`.

## 4. What is NOT in this branch (please read)

1. **Excel import fix (`10e6493`, merged in old miel as `b124786`).** "Keep stored values, accept more headers, report skipped
   data" (changes in `AssetController`, `AssetImportHeaderMatcher`, `AssetImportTest`, `AssetImportHeaderMatcherTest`). Because the miel
   branch was reset to your tree, that code is **not** in the files; it only exists in git history (`git show 10e6493`). Jamiero asked
   for your branch as-is because the earlier merge of the two had many bugs. Decide whether to re-apply the fix on top of yours.
2. **Department-wide shared accountability** (worked on earlier this week, never committed). Rule agreed with Jamiero: *personal* =
   exactly one person; *shared* = the whole department in the asset's branch, with the list showing only the team leader or
   supervisor and the asset details showing everyone accountable. Departments whose staff move between branches
   (Information Technology, Audit, Accounting, Human Resources, Marketing, Procurement, Executive) cover every branch; clinic
   departments follow the branches on each profile. It is saved as a patch plus four new files on Jamiero's PC
   (`_backup_before_nico_2026-12-16\accountability-work`), **not in the repo**. Ask Jamiero if you want it applied on top of yours.

## 5. Open decisions

- **Server-side page sizes:** Asset History lists page 15 at a time and Asset Approvals 25, while every client-side list is 10.
  Left as you set them; tell us if they should all be 10.
- **Audit:** `ASSET_MANAGEMENT_AND_ACCOUNTABILITY.md` says Audit users can do asset entry and photo submission, but
  `AssetAccess::allows()` does not give the finance/audit tier `ADD` or `SUBMIT_PHOTOS`. Code left as is. Which is right?
- **IT staff on the Approvals page** can see every rejected photo; the History tab now matches that for them (Mine / Everyone).

## 6. Tests

- Full suite on this code: 45 failed, 217 passed. 44 of the failures are the other-module failures in
  `HANDOVER_failing_tests_other_modules.md` (ACL permission levels, ticketing, tasks, auth screens). The 45th was the sticker test,
  which asserted the QR's frame; it now asserts that no QR frame is drawn and passes on its own. The full suite was **not** rerun
  after that fix; it should now be 44 failed, 218 passed.
- New tests (`AssetAccessControlTest`): the Rejected tab holds both kinds and follows who sent them; scope rules per role.
  The whole file passes (14 tests).
- `npm run build` passes. Not clicked through in a browser: Asset Entry tabs, the Rejected tab, Masterlist paging, the Photo
  column and filter. Stickers were rendered to an image and checked by eye, not scanned with a phone, so please scan one printed sticker.