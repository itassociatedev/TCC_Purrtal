# Asset PDF in the Accountability Module: new format (mockup + spec)

Status: **mockup only. No application code has been changed.** Hand this folder to the agent that
will implement it.

Open `index.html` in a browser to see the mockup (five A4 pages, sample data with fictional
employees). Use Print > Save as PDF to get a PDF copy. The yellow notes at the top of each page are
screen-only and disappear when printed.

Reference form: `~/Downloads/asset-accountability-carlo-jamiero-a-miel.pdf`
(A4 portrait, 595 x 842 pt, "Asset Accountability Form").

## Goal

The **Asset PDF** button on the Asset Overview (Accountability Module) should produce the same
"Asset Accountability Form" as the reference, one form per employee, and stay tidy when there are
many assets.

## What exists today (do not assume it is the target)

| What | Where | Notes |
|---|---|---|
| Asset PDF button | `resources/js/Pages/Admin/Assets.jsx`, `handlePdfOutput` (sends the ids of the assets currently shown, `ids[]=...`, to `route('masterlist.pdf')`) | Opens a new tab. |
| Current output | `AssetExportController::pdf()` renders `resources/views/exports/asset-masterlist-pdf.blade.php` | A4 **landscape** masterlist table with a Photo column. Auto-prints. Not an accountability form. |
| Staff form (My Accountability) | `app/Services/AccountabilityPdfService.php`, used by `Staff/MyAssetController::accountabilityPdf` | Same sections as the reference and already paginates, but on US Letter (612 x 792) with upper-case headers. Closest existing code to reuse. |
| Unused HTML form | `resources/views/exports/accountability-form-pdf.blade.php` | Same wording as the reference. Check whether anything still routes to it. |

## Target layout (per employee form)

Page: **A4 portrait**, about 12 mm side margins. Font like the reference (DejaVu Sans style), 9 pt
body, tables 8.5 pt. Colors: headings and title `#2d4a73`, table header fill `#eef2f7`, cell
borders `#c9d3de`, label text `#4b5d73`.

First page of each employee:
1. Centered logo (`resources/js/Assets/tcc_logo.png`), then "The Cat Clinic" in small grey text.
2. Title **Asset Accountability Form**, centered, bold.
3. **Employee Information**: Name, Department, Branch, Date (the date the PDF is generated, `n/j/y`
   like `11/24/26`).
4. **Personal Accountability** table, then **Shared Accountability** table.
5. **Acknowledgment** paragraph and two signature lines (Employee Signature, IT Dept.
   Representative), each with a Date line. Wording is exactly as in the reference form.

Table columns and widths: Item 24%, Tag 18%, Serial Number / Model 23%, Condition 13%,
Remarks 22%. Header labels are Title Case, as in the reference (not upper case). Tags must not
wrap (range tags such as `GH-00250-00260` are common), so use a monospace font, no wrapping. An
empty section shows one row, "No assets listed."

## Multi-asset and multi-page rules

1. **One form per employee. Each employee starts on a new page.**
2. **Never split a row across pages.** Long names wrap inside the row.
3. **Repeat the table header row** at the top of the table on every page.
4. A table continuing on the next page gets its section title repeated with "(continued)".
5. **Continuation pages use a compact header** (small logo, "Asset Accountability Form", employee
   name and "continued"), not the big first-page header. The Employee Information block appears only
   once per employee.
6. **Keep Acknowledgment and the signature lines together as one block.** If they do not fit under
   the last table they move, as a block, to the next page (page 3 of the mockup). Never leave the
   signature lines alone without the acknowledgment text, and never let them overlap the footer.
7. **Footer on every page:** employee name (left), "Page X of Y" (center), "Generated <date>" (right).
   X and Y count the whole PDF, not each employee.
8. Quantity-style tags and names such as "Cage (11 units)" are shown as one row; do not expand them.

CSS hints if it stays HTML: `@page { size: A4 portrait; margin: ... }`,
`thead { display: table-header-group; }`, `tr { break-inside: avoid; }`,
`.signoff { break-inside: avoid; }`, `.employee { break-after: page; }`. Page X of Y needs a PDF
engine that supports page counters (or the existing hand-written PDF writer in
`AccountabilityPdfService`, which already tracks pages).

## Data mapping

| Form field | Source |
|---|---|
| Employee Name / Department | `users.name`; `users.department->name` |
| Employee Branch | `users.branches` first, as `AccountabilityPdfService` does (reference shows the employee's branch, not the asset's) |
| Item | `assets.name` |
| Tag | `assets.asset_tag` |
| Serial Number / Model | `serial_no / model_no`, `—` for a missing part (the mockup shows `serial / model`; the old service showed serial or else model) |
| Condition | `assets.condition` |
| Remarks | `assets.remarks` (nullable text, added on branch project-brave-nico). Editable in Add Asset and Edit Asset, shown in the details modal. `AccountabilityPdfService` already reads `$asset->remarks`. |
| Personal vs Shared | per employee: `asset_user.accountability_type` for that employee, else `assets.accountability_type` (same logic as `Staff/MyAssetController::isSharedForUser`) |
| Sort order | by `asset_tag`; for shared assets show the team leader first |

Group the selected assets by accountable employee: the `asset_user` pivot rows, plus
`assets.user_id` when there is no pivot row. A shared asset appears on every assigned employee's form.

## Decisions for the project owner (not decided yet)

1. **Unassigned assets** (about 31 in the current data, plus assets whose assignee cannot be
   found). The mockup's page 5 lists them with no acknowledgment or signatures, as a proposal.
   Alternative: leave them out of the PDF.
2. **Photos.** The old masterlist PDF had a photo column (an earlier checklist item asked for it).
   The reference form has none, and the mockup follows the reference. If photos are still wanted,
   add a thumbnail or a separate appendix. Photos need OneDrive, which is not configured locally.
3. **Remarks:** keep it blank, or add a real field.
4. **Very large selections** (for example all 282 assets, spread over many employees): confirm
   that one combined PDF is acceptable or whether to cap or zip it.
5. **Paper size:** the reference is A4, while `AccountabilityPdfService` uses US Letter. Pick one.

## Sample data

The mockup uses fictional employees (Juan Dela Cruz, Maria Santos) and asset names and tags copied
from the portal data. Nothing in this folder contains real employee records.
