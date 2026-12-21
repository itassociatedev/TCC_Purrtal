# QA handover: Asset Management and My Assets (Profile)

Branch under test: `project-brave-nico` (commit `bbe9664` or later). Written 2026-12-16.
Goal: verify every feature of the Asset Management module and the **My Assets** section of the Profile page, as each kind of user.

Report format for every problem: page, user position tested, steps, expected, actual, screenshot. Do not fix code; log findings.

---

## 1. Environment

| Item | Value |
|---|---|
| App | `php artisan serve --host=0.0.0.0 --port=8000` then open `http://localhost:8000` |
| Database | MySQL 8.4 on port 3306, database `tccportal_backup_2026_11_10`. **Not a Windows service**; start by hand: `"C:\Program Files\MySQL\MySQL Server 8.4\bin\mysqld.exe" --datadir="C:/Users/Nico/mysql-data"` |
| Frontend | Compiled build is used (`npm run build`). If `public/hot` exists but Vite is not running, pages go blank: delete `public/hot` or run `npm run dev`. |
| Automated tests | `php artisan test --filter=Asset` (expect all to pass; 166 at time of writing) and `php artisan test --filter="MyAccountab|Acknowledg|Pdf"` |
| Known unrelated failures | `ProfileTest > user can delete their account` and most of `TaskModuleEmailTest` fail on a clean checkout too. Ignore. |

Test users: access is decided by the user's **position** (not role). Create one local test user per position below (set your own password; do not reuse real credentials):

```
php artisan tinker
>>> $pos = fn($n) => App\Models\Position::where('name',$n)->first();
>>> $u = App\Models\User::factory()->create(['name'=>'QA IT Supervisor','position_id'=>$pos('IT Team Leader')->id, 'branch_id'=>1]);
```

Repeat for: `IT Team Leader`, `Executive Vice President`, `President`, `IT Intern`, `IT Associate`, `Inventory Assistant`, `Procurement Assistant`, `Operations Manager`, `Veterinary Technician Team Leader`, `Marketing Manager`, `Audit Team Leader`, and one plain `Veterinary Technician` (staff). Put Inventory, Procurement, Operations Manager and Vet Tech TL in **Makati**; create a second Inventory user in **Alabang** to test branch limits.

---

## 2. What each user should see (access matrix)

Sidebar entries under Asset Management: Asset Overview, Asset Entry, Asset Approvals, Asset History, Print Asset Stickers, Archived Assets, Asset Settings.

| Position | Sidebar entries | Changes | Scope |
|---|---|---|---|
| IT Team Leader (Supervisor) | all 7 | All **direct**; approves; hands off tasks; delegates | every branch |
| EVP, President, Chairman, Executive Assistant, Director of Corporate Services and Operations (exact position names) | Overview, Entry, Approvals, History, Stickers, Archived (no Settings) | Direct. Only the EVP approves and restores; the other executives cannot restore at all (403) | every branch |
| IT Associate / Intern / Admin | Overview, Entry, Approvals, History, Stickers, Settings (no Archived) | Add, edit, assign, import, archive, restore are all **requests** | every branch |
| Inventory | Overview, Entry, Approvals, History, Stickers | Add, edit, archive, restore are **requests**; no transfer/assign/import (no Transfer or Unassign buttons) | own branch |
| Procurement | Overview, Entry, Approvals, History (no Stickers) | Add, edit, archive are **requests**; no assign/import/restore | own branch |
| Finance (incl. Audit Team Leader), Operations Manager, team leaders, department heads (incl. Marketing Manager) | Overview only (view + export) | none | Finance: every branch; Operations Manager: own branch; team leader: own team; department head: own department |
| Everyone else (e.g. Veterinary Technician) | none; **My Assets in Profile only** | none | own assigned assets |

Verify: a forbidden page redirects to the dashboard; a forbidden action returns 403; a user never sees another branch's assets (Inventory Makati vs Alabang).

---

## 3. Feature checklist

### 3.1 Asset Overview (list)
- [ ] List loads; search by name/tag/branch/department; filters (branch, category, **photo (with/without)**, department, condition, warranty, personnel, date range, clearance); column picker.
- [ ] Pagination: Previous / **Page [n] of N** / Next. Typing a page number + Enter jumps. Same control on every list (see 3.12).
- [ ] Select rows, "Select visible", "show only selected". Selection survives paging.
- [ ] Export Excel: overview popup (stats, search, paging), download opens with the clinic logo, text cells are not formulas.
- [ ] View asset details modal: photo preview, depreciation, accountability history panel.
- [ ] Row Actions: **Transfer**, **Edit**, **Archive** (and nothing called "Trans" or "Acc" anymore).
- [ ] Bulk bar: Bulk Transfer, Unassign Selected, Archive Selected (button reads "Request ..." for users whose changes need approval).
- [ ] The Acknowledgment column/filter and "Mark Paper Acknowledged" button must **not** exist.

### 3.2 Transfer dialog (single asset)
- [ ] Individual vs Shared; choose employees, team leader; searchable list; shared team auto-fills from branch/department.
- [ ] Branch, Department, Area fields: changing Branch resets an Area that does not belong to it; saved values appear on the asset.
- [ ] **Unassign** clears all holders.
- [ ] A disabled employee who holds the asset shows the warning and is removed on save.
- [ ] As IT Supervisor/EVP it applies immediately; as IT Intern/Associate it creates a pending request instead and the asset is unchanged. Inventory and Procurement cannot transfer (403).

### 3.3 Edit / Add (Asset Entry)
- [ ] Tag is automatic and locked; changing branch changes the tag prefix (preview via next-tag).
- [ ] Quantity 2 to 50 creates that many separate assets with consecutive tags; above 50 is rejected. Serial, model, color, remarks, condition, photo are per unit.
- [ ] Asset Entry has two tabs, **Register New Asset** and **Submit Photo**; a half-filled form survives switching tabs; `?asset_id=` opens Submit Photo.
- [ ] Photo upload (max 5 MB; larger shows an error) goes to photo review.
- [ ] Inventory in Makati cannot create or edit an Alabang asset (403).
- [ ] Edit: change fields as direct user (applies) vs request user (pending).

### 3.4 Import (workbook and CSV)
- [ ] Import template downloads. Workbook with Sticker Code + T-Number + no Asset Tag column imports with new numbered tags (e.g. `GH-00378`).
- [ ] **Regression to check:** a sheet whose branch is `Back Office (Makati)` must give `MBO-xxxxx` tags, not random `AST-XXXXXXXX`. Also `FPV Facility (Makati)` gives `MPF-`.
- [ ] A sheet with an unknown branch and no fallback branch still gets `AST-` tags (the fallback). A branch written `Something (Makati)` that is not a configured sub-location gets the parent's `MKT-` tags.
- [ ] Re-importing the same list updates rows and keeps values the list leaves blank; renumbered or other-branch rows are not matched.
- [ ] Saved Imports modal: list, download original, **reverse** (archives the imported assets; only IT Supervisor/Executives). Its pager matches the others.
- [ ] As IT Intern the import becomes a pending request with the file attached.

### 3.5 Asset Approvals (heart of the module)
Tabs at the top: **Asset Changes**, **Photo Submissions**, **Staff Requests** (Staff Requests only for users who can handle them).

Asset Changes, inner tabs **Pending (n)**, **My requests**, **History**:
- [ ] Table columns Type / Request / From / When; type labels New, Edit, Archive, Restore, Transfer, Unassign, Return, Import, Undo import with colours.
- [ ] Active inner tab is plain text with an underline (not a black box).
- [ ] Click a row or its arrow to expand: summary, files, details panel (asset, location, assignment, condition, value, specs), photo preview of an attached image, affected assets (with photo if they have one), people involved, hand-off control.
- [ ] Details must **not** show internal user data (device IDs, login attempts, password flags), QR code, "Created By", "Needs New Leader", "Acknowledgment Status".
- [ ] **Approve** (green) applies the change in one click. **Reject** (red) opens a required reason field; rejection needs a reason; the requester is notified.
- [ ] Bulk: header checkbox selects the page; a bar appears with "n selected", "Select all N", "Clear", "Approve n". Approve many at once; a failing request is reported without blocking the others; already-handled ones are skipped.
- [ ] Only IT Supervisor, EVP, a date-range delegate, or a handed-off task holder can approve. Others see "View only".
- [ ] Hand off one task to an IT Associate/Intern; they see only that task; Supervisor can **Take back**.
- [ ] Temporary approval delegation (Supervisor only): create with start/end, appears Active, revoke works, delegate sees the whole queue in the window.
- [ ] My requests shows the user's own submissions with status and rejection feedback. History shows who approved/rejected, when, and the note.
- [ ] Pending, My requests and History each page with Previous / Page / Next.
- [ ] After approval, the real change exists (asset created/edited/archived/transferred) and the Asset History shows it.

Photo Submissions: submit a photo as a permitted user; reviewer approves/rejects (bulk too); rejected tab shows reason; approved photo shows on the asset and the sticker QR.

Staff Requests: see 3.9.

### 3.6 Asset History
- [ ] Four lists: Added, Archived, Requests, **Rejected**. Rejected holds every rejected asset request and photo submission (search, From/To dates, 15 per page): Executives and IT Supervisor see everyone's; IT staff get a **Mine / Everyone** switch; Inventory and Procurement see only their own (even with `?scope=all`).
- [ ] Added, Archived, Requests: Requests lists only add, archive and restore requests (edits and transfers are in Asset Approvals > History). IT staff and Inventory restore from the Archived list here. Filters work. Same pager (Previous / Page [n] / Next) on each list.
- [ ] Visible only to Executives, IT, Inventory, Procurement.

### 3.7 Print Asset Stickers
- [ ] Search and **branch filter**; per-row checkboxes. The **header checkbox selects only the rows on the current page** (partial state when some are ticked).
- [ ] **Select All / Deselect All** selects every asset matching the search and branch across all pages (every active asset with no filter); button shows `Download PDF (n)`.
- [ ] PDF downloads with QR codes (about 20% larger than before, no box lines around them; scan a printed sticker with a phone). Scanning a QR opens `APP_URL/a/{qr_code}` public view; assets with a photo show it.
- [ ] Procurement has no access to this page.

### 3.8 Archived Assets
- [ ] Only IT Supervisor and Executives. List, export, view proof photo, restore (direct for Supervisor/EVP).
- [ ] Archive requires a proof photo; without it the request is refused.
- [ ] Restore as IT staff/Inventory (from Asset History > Archived, since they have no Archived Assets page) creates a request instead.

### 3.9 Staff Requests (employee issue and return reports, handled by IT)
- [ ] Employee reports an issue and requests a return from My Assets (see 4).
- [ ] The IT Supervisor, EVP or an active delegate sees them in Asset Approvals with an open count; update status; **confirm return** with a condition. IT Associates/Interns without a delegation cannot see or update them, unless the Supervisor **hands off** one request to them (Hand off control on the open request): they then see only that request, update it and confirm the return directly. Take back removes it again; resolving, rejecting or confirming closes the hand-off.
- [ ] Return is refused if the employee no longer holds the asset; a second open request of the same kind is refused.

### 3.10 Asset Settings (IT only)
- [ ] Dropdown options (condition, status, category, etc.): add, rename, delete.
- [ ] Sub-locations (e.g. Back Office, FPV Facility) with their codes; branch tag prefixes editable.
- [ ] List pager matches the others. Non-IT users cannot open it.

### 3.11 Accountability PDFs and notifications
- [ ] Profile > Download Accountability Form, and the admin masterlist PDF: heading **Accountability Statement** (no "Acknowledgment" anywhere, no "Acknowledged on paper/electronically" in remarks), one signature line **Approved by: IT Supervisor** with a date, "Date issued" is the assignment date. Multi-page lists keep the signature block together.
- [ ] The assigned-asset notification to an employee says "See it under My Assets" (no acknowledge wording). Assigning an asset to yourself sends no notification.

### 3.12 Pagination consistency
Every list below must show the same control, Previous / **Page [n] of N** / Next (type a page and press Enter): Overview, Stickers, Archived, Settings, Saved Imports modal, Export Overview modal, History (3 tabs), Approvals (Pending / My requests / History), Profile My Assets. Check keyboard entry out of range snaps to first/last page.

---

## 4. My Assets (Profile page)

Log in as a plain employee with assets assigned (assign one personal and one shared via the Transfer dialog as the Supervisor).
- [ ] Summary tiles: **Individual, Shared, Open requests** (no "Pending acknowledgment" tile).
- [ ] **No acknowledge banner, no Acknowledge button, no Acknowledged/Pending badge** anywhere, including the asset details modal and the holders list of a shared asset.
- [ ] Tabs for Individual and Shared, search box, list paginated (Previous / Page / Next).
- [ ] Open an asset: details modal with photo preview, "Your accountability" panel (type, leader, assigned date), holders of a shared asset.
- [ ] **Report an issue** (type + description + optional photo) creates a staff request visible to IT; button disables while one is open.
- [ ] **Request return** is offered for personal assets and for the shared-asset leader only; disabled while one is open.
- [ ] **Download Excel** and **Download Accountability Form** (see 3.11) work and contain only this user's assets.
- [ ] A user with no assets sees the empty state. A user cannot open another user's asset (403/404 on the photo and details URLs).
- [ ] Posting to `my-assets/assignments/{id}/acknowledge` returns 404 (feature retired).

---

## 5. Retired behavior (confirm it is really gone)

Employee and paper acknowledgment is switched off (`config('asset-accountability.acknowledgment_enabled')`, default false). Nothing should be "pending acknowledgment". The IT Supervisor's **Approve** in Asset Approvals replaces it. The switch exists only to restore the old flow; do not test it as a feature.

## 6. Known data issues (not bugs in code)

- The local database holds **303 assets with random `AST-xxxxxxxx` tags**. 302 of them have branch `PIF (Makati)`, a sub-location not set up in Asset Settings. Since the 2026-12-16 fix an unknown `Name (Branch)` falls back to its parent branch: these assets are now visible to Makati staff, and new imports with that branch get `MKT-` tags. To give PIF its own prefix, add it as a sub-location in Asset Settings. Existing `AST-` tags are not renamed automatically.
- Two assets have no branch (`00138-00139`, `AST-41C0611D`); they show under Unassigned and only all-branch users see them.
- The Overview "Total Assets" tile counts asset records; when some records have a quantity above 1 it also shows the unit count. Per-branch figures are units.
- Some positions exist twice in the positions table (different departments); access resolves by name, so both behave the same.
- Human Resources Assistant positions fall in the "everyone else" tier (My Assets only).

## 7. Source map (for locating things)

| Area | Files |
|---|---|
| Access rules | `app/Support/AssetAccess.php`, `app/Http/Middleware/AdminMiddleware.php`, `QueueAssetChangesForApproval.php` |
| Approvals | `app/Http/Controllers/Admin/AssetApprovalController.php`, `resources/js/Pages/Admin/AssetApprovals.jsx`, `app/Services/AssetChangeApprovalService.php` |
| List, import, tags | `Admin/AssetController.php`, `resources/js/Pages/Admin/Assets.jsx`, `app/Services/AssetTagGenerator.php`, `AssetBranchLocationService.php` |
| Transfer | `resources/js/Pages/Admin/AssetsAccountabilityModal.jsx` |
| My Assets | `resources/js/Pages/Profile/Edit.jsx`, `Components/Assets/MyAssetDetailsModal.jsx`, `app/Support/MyAccountability.php`, `Staff/MyAssetController.php` |
| PDFs | `app/Services/AccountabilityPdfService.php`, `AssetAccountabilityFormPdfService.php` |
| Pagination | `resources/js/Components/PaginationControls.jsx` |
| Role/access reference | `docs/role-access-matrix.md` |
