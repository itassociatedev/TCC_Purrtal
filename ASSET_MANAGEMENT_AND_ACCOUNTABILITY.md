# Asset Management and Accountability Guide

This guide describes the Asset Management module in the `project-brave-merge` branch of TCC Purrtal. It is based on the current routes, controllers, models, React pages, services, migrations, and tests. It is intended for administrators, IT reviewers, inventory staff, and future developers.

## Purpose

The module tracks one database record per physical asset. It supports branch-based asset tags, inventory details, personal and shared accountability, staff accountability forms, imports and exports, photo submission from Asset Entry, photo review, and OneDrive storage for approved photos.

Asset tags, serial numbers, and model numbers are separate values:

- **Asset tag** identifies the inventory record, for example `GH-00456`.
- **Serial number** identifies the manufacturer unit when available.
- **Model number** identifies the product model.

## Main workflows

### Create assets

Open **Asset Entry** or **Asset Overview**, depending on the user's access.

The standard asset fields are name, tag, category, classification, branch, department, area, supplier, purchase date, warranty expiration, condition, unit value, status, model, serial number, color, and remarks.

Both Add Asset entry points support **Personal** and **Shared** accountability. Shared accountability preselects employees matching the selected branch and department scope; employees can still be removed or added from any department, and one selected employee must be the team leader. Assets entered with a photo keep these assignments pending and receive them when IT approves and creates the asset. The photo controls separately offer choosing from gallery/files or taking a picture.

When the branch is Greenhills, Makati, or Alabang, the system can generate the next tag automatically:

| Branch | Tag prefix |
|---|---|
| Greenhills | `GH` |
| Makati | `MKT` |
| Alabang | `ALB` |

The tag generator checks saved records and pending new-asset photo submissions. It also understands existing tag ranges such as `GH-00004-00022`, so it does not create a tag inside an already-covered range.

### Quantity creates individual records

Quantity represents the number of physical items being entered. A quantity greater than one does **not** create one database row with a larger quantity. It creates one asset record per unit, each with quantity `1` and a consecutive tag.

For example, entering three Greenhills monitors can create `GH-00456`, `GH-00457`, and `GH-00458`. Each unit can have its own serial number, model number, color, condition, remarks, and photo. The maximum quantity per entry is 50.

### Edit assets

Edits without a photo update the live asset record immediately. The system recalculates total value and, when both dates exist, warranty deviation in days.

An edit with a photo is staged for IT review. The current asset details and approved photo remain live until the IT reviewer approves the submitted update.

### Assign, transfer, and unassign

Assets can be assigned through the accountability editor or bulk transfer action.

- **Personal accountability** assigns one employee.
- **Shared accountability** assigns multiple employees and requires one selected team leader.
- In Add Asset, shared accountability preselects employees matching the selected branch/department. The employee list can be adjusted across departments before saving.
- **Bulk transfer** applies the selected accountability, leader, branch, and department to all selected assets. Without a chosen person the current holder stays, and a shared asset goes to the same department in its new branch.
- **Unassign** removes all accountability-pivot rows, clears the linked employee fields, and changes the asset status to `In Storage`.

The legacy `assets.user_id` and `assigned_personnel` fields remain in use for compatibility. The authoritative multi-person accountability relationship is the `asset_user` pivot table.

## Accountability

### Personal accountability

A personal asset has one accountable employee. The employee is saved as the legacy primary assignee and as one pivot record with `accountability_type = personal`.

### Shared accountability

A shared asset has one or more accountable employees. The selected team leader is always included in the shared set and is recorded with `is_team_leader = true`. The team leader is also stored as the legacy primary assignee for table and compatibility views.

The accountability modal can replace its selected team from a branch and department scope. It matches users by normalized department and branch values. A user's branch can come from their direct branch field or assigned branch memberships. Candidate leaders are prioritized by position title:

1. Team Leader or TL
2. Supervisor
3. Manager or Head
4. Other selected employee

Directory data must use consistent branch and department names. A user whose organizational-directory fields do not match the selected scope will not be included by auto-selection.

### Staff My Assets view

`/my-assets` retrieves assets assigned through either `user_id` or the `asset_user` pivot relation. It separates assets into personal and shared sections for the signed-in staff member.

### Staff accountability PDF

`/my-assets/accountability-pdf` produces a PDF for the signed-in employee.

The form includes:

- Employee name, department, branch, and issue date
- Personal accountability assets
- Shared accountability assets
- Asset name, tag, serial or model, condition, and remarks
- Acknowledgment text
- Employee and IT representative signature lines

The service paginates long lists and keeps the acknowledgment/signature block together.

### Administrator accountability PDF export

The selected-assets PDF flow uses `AssetAccountabilityFormPdfService` to create an A4 form for each accountable employee. Each employee begins on a new page; long lists continue with repeated headers. It can include a final unassigned-assets section without signature fields.

## Imports, templates, and exports

### Workbook import

The workbook importer accepts CSV, TXT, XLSX, and XLS files up to 20 MB. It scans the first 60 rows for an asset-name column plus either a Tag column or recognizable asset details such as Branch, Area, or Serial No. For Excel workbooks, a worksheet whose name contains "Corrected" is preferred when it has a valid masterlist header; otherwise, the first matching worksheet is used. Tags are optional; missing tags are generated automatically, using the branch prefix when a branch can be determined.

For each row, the importer:

1. Finds or creates the asset by case-insensitive asset tag.
2. Determines branch from the tag prefix, row branch, workbook metadata, or a chosen fallback branch.
3. Imports common inventory fields and totals.
4. Matches `Assigned Personnel` to an existing user by case-insensitive full name. If that fails, it links the user only when the first and last names match exactly and identify one employee; ambiguous or unmatched names stay as text and are reported without assigning a user.
5. Records the import batch, source file, before-values, and an after-import hash.

Only full managers can view or download recorded import batches. The Saved Imports list shows 10 workbooks per page. Its two-step **Delete** action reverses imported asset changes: assets created by the batch are removed and updated assets are restored, while the original Excel workbook remains available. Reversal stops if an asset was changed after import, which prevents overwriting later work.

### Legacy CSV import

A separate legacy CSV importer is still present for compatibility. It does not create reversible import batches. Prefer the workbook import for regular inventory work.

### Exports

The module supports:

- Excel masterlist export for selected assets
- CSV record export
- PDF masterlist export
- Asset import template download
- Export logging through System Logs

Depreciation values shown in exports and the overview use a 60-month straight-line calculation in the current implementation. Confirm this against the approved finance policy before treating the generated values as final accounting figures.

## Asset photos and OneDrive

### Submission

Asset photos accept JPG/JPEG, PNG, and WebP. The photo-capture workflow accepts files up to 10 MB; the asset create/edit form accepts up to 5 MB.

New assets created with a photo become pending drafts. Their asset record is created only after IT approves the submission. When IT staff add one, approving their request only moves it to Photo Submissions; the approval message says so and the approvers are notified. Existing-asset photo updates and edits with a photo also remain pending until approval.

Pending images are private Laravel files under `storage/app/private/asset-photos/pending`.

### Review

Photo review is integrated into **Asset Approvals → Photo Submissions**; the legacy review URL redirects to that section. All IT users can view pending photo submissions. Only IT Supervisors, full managers, and IT Associates or IT Interns with an active approval delegation can preview and decide submissions. Delegated decisions record both the delegate who acted and the Supervisor represented. A rejection requires feedback, removes the temporary image, retains submission metadata and the reason, and sends the submitter an in-app notification. Submitters can view the feedback in their rejected-photo history.

Approval:

1. Uploads the approved image to the configured OneDrive branch folder through Microsoft Graph.
2. Saves the Graph drive-item ID and browser URL with the submission.
3. Sets the asset image path to the authenticated Purrtal photo endpoint.
4. Deletes the temporary local image.
5. Removes the previously approved OneDrive file after a successful replacement.

Approved images are displayed through `/assets/{asset}/photo`; the browser does not receive Graph credentials or a persistent public Graph download URL.

Authorized users can select assets from the **Print Asset Stickers** page to download A4 sticker sheets, or download a single sticker from an asset's detail modal. Stickers include the asset name, asset tag, Cat Clinic mark, and a QR code when an image is linked. The QR points to a signed, non-expiring `/assets/{asset}/public-view` page that works without a Purrtal login. It displays the asset photo, name, tag, branch, location, and assigned personnel, but no price or other financial details. The page loads image bytes from the separate signed `/assets/{asset}/public-image-file` endpoint. Previously printed QR links to `/assets/{asset}/public-image` redirect to the new card. Assets without images retain a blank QR box. Sticker downloads remain restricted to authorized asset managers, IT, and inventory users.

### Branch routing

OneDrive routing supports Greenhills, Makati, and Alabang folders. Branch is resolved from the asset branch first, then the tag prefix. An unknown branch remains pending rather than uploading to an uncertain folder.

See [ONEDRIVE_ASSET_PHOTOS.md](ONEDRIVE_ASSET_PHOTOS.md) for Entra application and environment setup. Keep Microsoft secrets only in the ignored local `.env` or a deployment secret store.

## Access model

All asset routes require an authenticated user. Feature access is evaluated by `App\Support\AssetAccess` and the admin middleware.

| Capability | Current rule |
|---|---|
| Asset entry | Full manager, IT, Inventory, Procurement, or Audit user |
| Asset overview | Full manager or IT user, including Associates and Interns |
| Photo submission | Same access as asset entry |
| Photo review visibility | IT user in Asset Approvals; submitters can see their own rejection history |
| Photo review/approval | IT Supervisor, full manager, or IT Associate/Intern with an active approval delegation |
| Import batch list and download | Full manager or IT user |
| Saved-import reversal | Full manager or IT Supervisor; Associate/Intern requests require approval |
| Staff assets/PDF | Signed-in employee's own assignments |

The current full-manager logic includes role checks and a name-based exception list. Treat backend authorization as the security boundary; frontend button visibility is only a user-interface convenience.

### IT asset change approvals

IT Associates and Interns see the Asset Management overview and can submit the same asset write actions as an IT Supervisor. Create, edit, remove, transfer, accountability, import, and saved-import reversal requests are stored as pending and do not alter assets until approved. Uploaded files are held in private local storage while pending and are available to authorized IT reviewers for download. Asset change requests and photo submissions appear together under Asset Approvals; requesters receive an in-app notification with the rejection feedback and can revisit it from their own submission history.

IT Supervisors can grant one or more IT Associates or IT Interns approval authority for a defined start/end period and revoke a delegation early. A delegate can approve or reject requests, including their own. The Asset Approvals History tab lists approved and rejected changes with reviewer feedback; approval records retain the acting delegate and the Supervisor on whose behalf they acted.

The Executive Vice President (EVP), including Ralph Rainie Saura, has IT Supervisor-equivalent Asset Management authority, including reviewing requests and managing temporary Associate/Intern delegations.

## Data model

| Table or relation | Purpose |
|---|---|
| `assets` | Core inventory record, including tag, condition, values, location, legacy assignee fields, remarks, image path, and accountability type |
| `asset_user` | Personal/shared accountable employees, team-leader flag, and timestamps |
| `asset_photo_submissions` | Pending, approved, and rejected photo/change submissions; stores staged asset data and OneDrive metadata |
| `asset_change_requests` | Pending, approved, and rejected asset write requests, payloads, private attachment metadata, and review attribution |
| `asset_approval_delegations` | Time-bounded Supervisor-to-IT Associate or IT Intern approval authority, including revocation time |
| `asset_import_batches` | Imported source file and batch status |
| `asset_import_items` | Per-asset import snapshot used for safe reversal |
| `users`, `departments`, `branches`, `positions` | Organizational directory data used for assignment and team selection |

Relevant migrations include the accountability pivot table, staged photo submissions, and asset remarks. Do not edit old migrations; add a new migration for future schema changes.

## Main code locations

| Area | Location |
|---|---|
| Asset overview, create, edit, transfer, imports, exports | `app/Http/Controllers/Admin/AssetController.php` |
| Photo capture, review, approval, streaming | `app/Http/Controllers/AssetPhotoController.php` |
| Staff asset view and staff PDF | `app/Http/Controllers/Staff/MyAssetController.php` |
| Asset model and accountability relation | `app/Models/Asset.php` |
| Tag generation | `app/Services/AssetTagGenerator.php` |
| Staff accountability PDF | `app/Services/AccountabilityPdfService.php` |
| Selected-assets accountability PDF | `app/Services/AssetAccountabilityFormPdfService.php` |
| OneDrive / Graph operations | `app/Services/OneDriveAssetPhotoService.php` |
| Import batch reversal | `app/Http/Controllers/Admin/AssetImportBatchController.php` |
| Asset approval queue and delegation | `app/Http/Controllers/Admin/AssetApprovalController.php`; `app/Services/AssetChangeApprovalService.php`; `app/Http/Middleware/QueueAssetChangesForApproval.php` |
| Main inventory page | `resources/js/Pages/Admin/Assets.jsx` |
| Approval dashboard | `resources/js/Pages/Admin/AssetApprovals.jsx` |
| New-asset modal | `resources/js/Pages/Admin/AssetsAddAssetModal.jsx` |
| Accountability editor | `resources/js/Pages/Admin/AssetsAccountabilityModal.jsx` |
| Photo entry and review pages | `resources/js/Pages/Admin/AssetEntry.jsx`, `resources/js/Pages/Assets/PhotoReview.jsx` |
| Routes | `routes/web.php` |

## Operational checklist

Before regular use:

1. Confirm organizational directory branch, department, and position data.
2. Confirm generated tags start at the expected branch sequence.
3. Confirm the intended full managers and IT reviewers have correct access.
4. Verify personal and shared assignment from the overview and staff My Assets view.
5. Generate an accountability PDF for an employee with personal and shared assets.
6. Test a workbook import using a copy of the source file and verify batch reversal on safe test data.
7. Confirm OneDrive folders, selected-site permission, and each branch upload path before approving real photos.
8. Verify an approved photo is visible only to authorized overview users.

## Current safeguards and follow-up points

- OneDrive upload failures leave photo submissions pending instead of approving incomplete records.
- Import reversal blocks when an imported asset changed after the batch completed.
- Asset deletion currently removes local public-storage images when present. Review OneDrive cleanup behavior before relying on deletion as photo-retention cleanup.
- Import-batch reversal restores asset columns but does not reconstruct accountability pivot history. Do not use it to undo accountability work performed after import.
- Use the workbook importer for routine work because the legacy CSV importer lacks the same reversal trail.
