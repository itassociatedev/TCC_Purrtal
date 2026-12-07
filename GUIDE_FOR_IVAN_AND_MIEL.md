# Guide for Ivan and Miel: your branches after the Project Brave merge

From Nico, 2026-12-07. For you **and your AI agents**: give your agent this file first.

Your two branches were merged into **`project-brave-merge`**, which is now the **shared team branch**. A few fixes
were added on top. Neither of you has commits that are missing from it, so updating your branch is clean (no conflicts).

## Do this first (about 10 minutes)

1. **Update your own branch** to the shared branch (section 2).
2. **Install and migrate** (section 3).
3. **Set up `.env` and PHP** for photo upload: `ONEDRIVE_PHOTO_SETUP.md` (section 4 below summarizes it).
4. **Check what changed in your code** (section 1), then try it in the browser (section 5).
5. From now on, work the way `TEAM_GIT_WORKFLOW.md` describes: **push only your own branch; Nico merges into
   `project-brave-merge`. Never push to `main` (it deploys the live site).**

## 1. What happened to your code

Full detail, file by file: `MERGE_LOG_ivan_miel.md`. The short version:

### The one real clash: delete vs archive

Ivan replaced "delete asset" with **archive**; Miel's approval workflow still called delete. **Archive won.** Miel's
approvals now queue **archive** and **bulk archive**. The `DELETE /assets/{asset}` and `POST /assets/bulk-delete` routes
and `destroy()` / `bulkDelete()` are gone.

### Ivan

- **Kept:** archive / bulk archive / restore and the Archived Assets page; Asset Settings (dropdown options,
  **configurable sub-locations** `3362460`, merged after the main merge); condition and status dropdowns from Asset
  Settings (instead of hardcoded lists); `changeAssetBranch`; `branchCodeMap()` in imports; sticker pagination;
  your sidebar structure and `isAction` sidebar buttons.
- **Changed:**
  - **Who can archive** (interim rule until the ACL module covers assets): archive, bulk archive, Archived Assets, its
    export and **restore** are now only for **IT Supervisors / Team Leaders and the EVP**
    (`AssetAccess::canArchiveAssets()` + `navigation.jsx`). Admins and the other full managers **cannot** any more.
    IT associates / interns can *request* an archive, which goes to approval.
  - **Sidebar:** the "Add Asset" sidebar action was removed. Admins see **Asset Entry** again (Miel's menu), and adding
    assets happens there.
  - **Register form:** your three-column Register New Asset form (multi-unit tags included) now also appears **inline on
    Asset Entry** (`AssetRegisterForm.jsx`).

### Miel

- **Kept:** the whole approval workflow (`AssetChangeApprovalService`, `QueueAssetChangesForApproval`, delegations,
  Asset Approvals page, who sees it); accountability fields (`user_ids`, `team_leader_id`, ...); required fields;
  department list without IT; image QR stickers; import header matching and personnel matching; photo workflow.
- **Changed:**
  - **Approvals wrap archive, not delete** (see the clash above). Labels: "Archive asset", "Bulk archive assets".
  - **`AssetsAddAssetModal.jsx` is deleted.** The Add Asset popup was replaced by the inline form in
    **`AssetRegisterForm.jsx`** on Asset Entry. Saving still posts to `admin.assets.store`, so approval queuing works
    the same. **Any further Add Asset work goes in `AssetRegisterForm.jsx`.**
  - **Hardcoded condition/status options** were replaced by the Asset Settings lists (Ivan's). If Asset Settings has no
    conditions, the dropdown only shows "Good".
  - **Sticker QR codes are now permanent:** each asset has a random 10-character `qr_code`, and stickers print
    `<APP_URL>/a/<code>`. It survives edits, transfers, archive → restore and `APP_KEY` changes. Your signed
    `/assets/{id}/public-view` links **still work**, so stickers printed before keep scanning. Don't switch the QR to
    asset ids or tags: the public page shows the assigned person and location, so guessable links would expose every
    asset.
  - The hardcoded `gh / mkt / alb` branch map in imports lost to Ivan's `branchCodeMap()`.

### Both of you (other fixes on top)

- Two old migrations used MySQL-only SQL, so the test database never built and **Feature tests never ran**. Fixed; Miel's
  `AssetAccountabilityCreationTest` now passes (13/13), and all asset tests pass. Failures left in other modules:
  `HANDOVER_failing_tests_other_modules.md`.
- Asset Approvals got its sidebar icon; branch-code lookups no longer break unit tests run after feature tests.

## 2. Update your branch

Your branches are `project-brave-ivan` and `project-brave-miel`. In your project folder:

```powershell
git status
```

Commit or save anything unfinished first. Then (replace `<name>` with `ivan` or `miel`):

```powershell
git fetch origin
git switch project-brave-<name>
git pull
git merge origin/project-brave-merge
git push
```

The merge should say **"Fast-forward"**. If it says `CONFLICT` instead, you have local work that isn't on GitHub: stop
and follow section 6 of `TEAM_GIT_WORKFLOW.md` (agents: ask the user, don't pick sides).

## 3. Install and migrate

```powershell
composer install
npm ci
php artisan migrate
php artisan config:clear
```

`migrate` adds the approval tables, archived assets, dropdown options, branch sub-locations, and gives every asset its
permanent QR code. Run it again after every update. Then restart `php artisan serve` and `npm run dev`.

## 4. `.env` and PHP (photo upload)

Full steps: **`ONEDRIVE_PHOTO_SETUP.md`**. In short:

- Start from `.env.example`. **Never commit `.env`: the GitHub repo is public.**
- **OneDrive values** (`ONEDRIVE_TENANT_ID`, `ONEDRIVE_CLIENT_ID`, `ONEDRIVE_CLIENT_SECRET`, `ONEDRIVE_SITE_ID`,
  `ONEDRIVE_ENABLED=true`, `ONEDRIVE_USER_ID` empty): Miel has them; Ivan gets them from Nico or Miel **privately**.
- **Set your own** `DB_DATABASE` (your local database name) and `APP_URL` (your PC's Wi-Fi IP, e.g.
  `http://192.168.x.x:8000`, so phones on the same Wi-Fi can open sticker QR codes). Don't copy these from someone else.
- **PHP fixes** if needed (in `php.ini`, then restart the server):
  - `cURL error 60` → set `curl.cainfo` and `openssl.cafile` to a CA bundle.
  - "The image failed to upload." → `upload_max_filesize = 12M`, `post_max_size = 64M`, `memory_limit = 256M`.

### Miel: one question for you

The **OneDrive client secret expires** (Microsoft allows 6 months to 2 years). When it does, photo upload stops for
everyone at once (`AADSTS7000222`). **Please tell Nico the expiry date** of the current secret and who can make a new
one in Microsoft 365 (App registrations), so it gets renewed before it breaks. A new secret is shared privately, never
through GitHub. Tenant, client and site IDs don't change.

## 5. Please check in the browser

These were tested with automated tests, **not clicked through by a person yet**:

- [ ] **Ivan:** archive and restore as an IT Supervisor; an Admin should **not** see Archive / Archived Assets.
- [ ] **Ivan:** Asset Settings → add a sub-location; it appears in the Branch / Area dropdowns of the register form.
- [ ] **Miel:** as an IT Associate, archive an asset → it lands in Asset Approvals; approve it as an IT Supervisor.
- [ ] **Miel:** Asset Entry → register an asset with the inline form (accountability fields, required fields, photo).
- [ ] **Both:** print a sticker for an asset with a photo, scan it with a phone on the same Wi-Fi → asset page opens.
- [ ] **Both:** upload a photo → it reaches OneDrive / Asset Approvals → photos.

Tell Nico what breaks (screenshot + steps). Agents: don't type passwords; the user signs in.

## 6. Open questions (tell Nico if you disagree)

- **Archive rule** (IT Supervisors / TLs + EVP only) is **temporary** until the ACL module covers assets.
- **Restore** is not routed through approval. Should it be?
- With conditions coming from Asset Settings, an empty settings table leaves only "Good" in the dropdown. Seed defaults?
