# Project Brave: Project Overview

Asset Accountability module for the TCC Purrtal Employee Portal (Laravel 12, Inertia + React, Vite, Tailwind, MySQL).
Last updated: 2026-11-25. Written from branch `project-brave-nico` (14 commits ahead of `main`).

> **Branches changed on 2026-12-07:** the shared team branch is now `project-brave-merge` (each developer works on
> `project-brave-<name>` cut from it). Branch names and commit counts below are from 2026-11-25. Current workflow:
> `TEAM_GIT_WORKFLOW.md`; current state: section 0 of `AGENT_CONTEXT_project_brave.md`.

## 1. What Project Brave is

An asset management and accountability module inside the existing portal. IT can register assets, assign them to
employees (personal or shared), collect photos through a review workflow, and print signed accountability forms.
Staff can see what they are accountable for.

It is its own module: `main` has not changed since the branch was created (see the merge guide), so the work is
mostly additive.

## 2. Branches

| Branch | Purpose |
|---|---|
| `main` | Production. **A push to `main` deploys to the live site** (`.github/workflows/deploy.yml`). |
| `project-brave` | Shared team branch for the module (Nico and a coworker work here). |
| `project-brave-nico` | Nico's work on top of `project-brave`. Pushed. Not yet merged into `project-brave`. |

Plan agreed with the lead: merge everything into `project-brave`, present it for 1 to 2 months, then merge into `main`.

## 3. Features

| Area | What it does | Main code |
|---|---|---|
| Asset overview | List, filter, search, details modal, edit, delete | `resources/js/Pages/Admin/Assets.jsx`, `Admin/AssetController.php` |
| Add Asset | Modal form. Blank tag auto-generates (`GH-00378`) from the branch | `AssetsAddAssetModal.jsx`, `app/Services/AssetTagGenerator.php` |
| Remarks | Editable note per asset (add, edit, details, PDF) | `assets.remarks` column, migration `2026_11_24_000001` |
| Excel/CSV import | Bulk import with batches; blank tags are generated; batches are recorded for reversal | `AssetController`, `AssetImportBatchController`, `AssetImportBatch`/`Item` models |
| Accountability | Assign employees to assets, personal vs shared, team leader | `asset_user` pivot (`accountability_type`, `is_team_leader`), `AssetsAccountabilityModal.jsx` |
| Photo workflow | Staff submit photos, IT approves, stored in OneDrive, named after the asset tag | `AssetPhotoController`, `OneDriveAssetPhotoService`, `PhotoCapture.jsx`, `PhotoReview.jsx` |
| Asset PDF | One A4 "Asset Accountability Form" per employee, multi-page, signature block kept together, unassigned assets listed last | `AssetAccountabilityFormPdfService` |
| My Accountability | Staff view and PDF of their own assets (still the older US Letter layout) | `Staff/MyAssetController`, `AccountabilityPdfService` |
| Access rules | Who may see or change which assets | `app/Support/AssetAccess.php`, `AdminMiddleware` |
| Audit logging | Asset changes recorded automatically | `AuditObserver` (registered in `AppServiceProvider`) |
| Dev account switcher | Local/testing only, one allowed email | `DevelopmentAccountSwitcherController` |

## 4. Database changes (7 migrations, all idempotent)

- `2026_11_22_000001` add codes to `branches`
- `2026_11_22_000002` create asset accountability table
- `2026_11_22_000003` create asset import batches (and items) tables
- `2026_11_22_000004` create asset photo submissions table
- `2026_11_22_000005` add `accountability_type` to `asset_user`
- `2026_11_23_000001` stage photo submissions for review
- `2026_11_24_000001` add `remarks` to `assets`

They check for existing tables/columns first, so they are safe on a database restored from a backup that already has them.

## 5. Configuration

New environment variables (all optional locally; OneDrive is off by default):

```
ONEDRIVE_ENABLED=false
ONEDRIVE_TENANT_ID=
ONEDRIVE_CLIENT_ID=
ONEDRIVE_CLIENT_SECRET=
ONEDRIVE_USER_ID=
ONEDRIVE_SITE_ID=
ONEDRIVE_FOLDER_PATH="TCC Purrtal/Asset Photos"
ONEDRIVE_BRANCH_FOLDER_GH=Greenhills
ONEDRIVE_BRANCH_FOLDER_MKT=Makati
ONEDRIVE_BRANCH_FOLDER_ALB=Alabang
DEV_ACCOUNT_SWITCHER_EMAIL=
```

Details: `ONEDRIVE_ASSET_PHOTOS.md`. The OneDrive values must come from IT (Microsoft Graph app registration).

## 6. Local setup (macOS)

1. Homebrew: PHP 8.5 (`brew link --force php@8.5`), Node 22, Composer, MySQL.
2. `composer install --ignore-platform-req=php` (phpspreadsheet 1.30 requires PHP below 8.5; production uses its own PHP).
3. `npm install`
4. Copy `.env`, set `APP_ENV=local`, `DB_*`, `php artisan key:generate`.
5. Import the database backup, then `php artisan migrate`.
6. Run `php artisan serve --port=8000` and `npm run dev` in two terminals. Site: http://localhost:8000.

## 7. Testing

Pest tests live in `tests/Unit` (tag generator, OneDrive service, accountability PDF, asset form PDF). phpunit uses
in-memory sqlite. Run: `php vendor/bin/pest tests/Unit`. Some Feature tests fail on sqlite because of older
migrations (not related to this module).

## 8. Known gaps and open decisions

- OneDrive upload and rename are unit-tested but **not verified against a real OneDrive**.
- Import batch reversal may always be blocked by an `after_hash` mismatch. Untested with a real reversal.
- Asset PDF: confirm the unassigned-assets page, A4 vs US Letter, and whether photos belong in the PDF.
- The staff "My Accountability" PDF still uses the old layout.
- Other roles' views were not checked.
- Repo clutter on the branch: `.agents/skills/`, `Project_Brave_Development_Handoff (1).md`, and an unused view
  `asset-masterlist-pdf.blade.php`. Decide whether they ship to `main`.

## 9. Related documents

- `PROJECT_BRAVE_MERGE_TO_MAIN_GUIDE.md` (how to ship this to `main`)
- `ONEDRIVE_ASSET_PHOTOS.md` (photo storage setup)
- `mockups/asset-pdf/README.md` (PDF spec and mockup)
- `HANDOFF_prompt_for_lead_dev_agent.md` (briefing prompt for the lead's AI agent)
