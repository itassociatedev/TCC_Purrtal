# Project Brave: Merge Handoff Guide (to `main`)

**Status: plan only. Nothing in this guide has been run.** A push to `main` deploys to the live site, so follow the
steps in order and stop at any failed check.

> **Branches changed on 2026-12-07:** work now comes together on `project-brave-merge` (not `project-brave-nico`),
> so the path is `project-brave-<name>` -> `project-brave-merge` -> `project-brave` -> `main`. Commit counts below are
> from 2026-11-25; re-check them before following this plan. See `TEAM_GIT_WORKFLOW.md`.
> **The "7 migrations" below is also old:** on 2026-12-19 `project-brave-miel` has 59 that `main` lacks. Everyone who merges must run
> `php artisan migrate` on their own database; see section 0a of `AGENT_CONTEXT_project_brave.md`.

Last updated: 2026-11-25. Branch state checked against local refs (`origin/main` last fetched earlier; run
`git fetch origin` first, everything below must be re-checked after the fetch).

## 1. Where things stand

- Path: `project-brave-nico` -> `project-brave` -> (after the 1 to 2 month presentation) `main`.
- `project-brave-nico` is 14 commits ahead of `origin/main` and 0 behind it, with a merge base of `91abbad5`.
  `main`'s last commit was 2026-11-11. If nobody has touched `main` since, the merge is conflict-free. If it has,
  expect conflicts in shared files (see section 4).
- Size: 61 files, about 5,950 insertions and 830 deletions. Seven new migrations.

## 2. How production deploys (what a merge to `main` triggers)

`.github/workflows/deploy.yml` runs on every push to `main`: SSH to the server, `git reset --hard origin/main`, then
`deploy.sh`:

1. `git pull`, `composer install`, `npm install`
2. `npm run build` (site still online)
3. `php artisan down`
4. **`php artisan migrate --force`** (runs all 7 new migrations on the live database)
5. `optimize:clear`, `optimize`, `php artisan up`

`checks.yml` runs on pull requests into `main`/`beta`: merge-conflict markers, PHP syntax, class/file names, and more.
Use a pull request so these run before anything deploys.

## 3. Before you start (checklist)

- [ ] Lead dev and coworker agree on the date and are not pushing to `main`/`project-brave` meanwhile.
- [ ] `git fetch origin`, then compare: `git rev-list --left-right --count origin/main...origin/project-brave`
      (left number = commits on `main` the module does not have yet).
- [ ] **Back up the production database** (and note how to restore it). Migrations run automatically on deploy.
- [ ] Decide the repo clutter (section 5) and the open items in the overview (section 8 there).
- [ ] IT has the OneDrive values ready for production `.env` (or accept photos being disabled at launch).
- [ ] Pick a quiet time. The site is in maintenance mode for a couple of seconds during deploy.

## 4. Step 1: Merge `project-brave-nico` into `project-brave`

Preferred: a pull request (`gh pr create --base project-brave --head project-brave-nico`), reviewed by the coworker.
Or, if the team prefers direct: `git checkout project-brave && git pull && git merge project-brave-nico && git push`.
Either way, run `php vendor/bin/pest tests/Unit` and open the module locally afterwards.

## 5. Step 2: Prepare the branch for `main`

1. **Bring `main` into the module branch first** (so conflicts are solved on the module branch, not on `main`):
   ```bash
   git checkout project-brave
   git pull
   git merge origin/main
   ```
   Files most likely to conflict, because other modules also edit them: `routes/web.php`,
   `resources/js/Config/navigation.jsx`, `resources/js/Layouts/SidebarLayout.jsx`,
   `app/Http/Middleware/HandleInertiaRequests.php`, `app/Models/User.php`, `app/Providers/AppServiceProvider.php`,
   `app/Observers/AuditObserver.php`, `config/app.php`, `config/services.php`, `resources/js/Pages/Profile/Edit.jsx`.
   Keep both sides' additions. Search for leftover markers: `git grep -nE '^(<<<<<<<|>>>>>>>)'`.
2. **`package-lock.json` (important):** the branch changes it by about 456 deleted lines versus `main`, from a local
   `npm install`. `deploy.sh` runs `npm install`, so a bad lockfile can change production dependencies. Restore
   `main`'s file unless `package.json` really changed: `git checkout origin/main -- package-lock.json`.
3. **`vite.config.js`:** the branch sets `hmr.host: 'localhost'` and `host: '0.0.0.0'`. That is dev-only; confirm it
   does not affect the production build.
4. **Migration order:** the 7 migrations are dated 2026-11-22 to 11-24. If `main` gained migrations with later
   dates, that is fine; if it gained ones dated earlier that touch `branches`, `assets` or `asset_user`, review them.
5. **Clutter to decide on:** `.agents/skills/`, `Project_Brave_Development_Handoff (1).md`, unused
   `resources/views/exports/asset-masterlist-pdf.blade.php`, untracked `mockups/`. Remove or keep deliberately.
6. **Dev account switcher:** it is limited to `local`/`testing` environments. Confirm production has `APP_ENV=production`
   and that `DEV_ACCOUNT_SWITCHER_EMAIL` is not needed there.
7. Run locally: `composer install`, `npm run build`, `php vendor/bin/pest tests/Unit`, and click through: Asset
   Overview, Add Asset (blank tag), Edit with remarks, Accountability assign, Asset PDF, My Accountability.
8. Test migrations on a copy of production data: restore the latest production backup into a scratch database, point
   `.env` at it, run `php artisan migrate`. This is the most important safety check.

## 6. Step 3: Open the pull request into `main`

```bash
git push origin project-brave
gh pr create --base main --head project-brave --title "Project Brave: Asset Accountability module"
```

- Describe: features (overview doc section 3), the 7 migrations, new env vars, rollout steps below.
- Wait for the **Checks** workflow to pass and get the lead dev's approval.
- Merge with a normal merge commit or squash per team convention. Do not force-push to `main`.
- Merging triggers the deploy. Stay available while it runs (Actions tab in GitHub).

## 7. Production rollout

Before merging:
1. Add the OneDrive env vars to the production `.env` (or leave `ONEDRIVE_ENABLED=false`).
2. Confirm the DB backup from the checklist exists.

After the deploy finishes:
1. Open the site, sign in as IT, open Asset Overview: no 500s, migrations applied
   (`php artisan migrate:status` on the server).
2. Add a test asset with a blank tag and check the generated tag, then delete it.
3. Edit an asset, add a remark, confirm assignment is unchanged.
4. Download the Asset PDF for a few assets and for all assets.
5. If OneDrive is enabled: submit a photo, approve it, confirm the file name equals the asset tag.
6. Check `storage/logs/laravel.log` for new errors.

## 8. Rollback

- Deploy failed mid-way: `deploy.sh` brings the site back up automatically (trap). Read the Actions log.
- Code problem after deploy: revert the merge on `main` (`git revert -m 1 <merge-commit>`) and push; the deploy
  redeploys the old code. The new migrations will already have run. The new tables and columns are additive and
  harmless to old code, so do not roll them back unless instructed. Only restore the DB backup if data was damaged.
- Never `git reset --hard` or force-push `main`.

## 9. Who does what

| Step | Owner |
|---|---|
| Merge nico branch into `project-brave` | Nico + coworker |
| Present the module (1 to 2 months) | Nico |
| Production DB backup, `.env` values, OneDrive credentials | IT / lead dev |
| Conflict resolution and the PR into `main` | Nico, reviewed by lead dev |
| Approve and merge to `main` | Lead dev |
| Post-deploy checks | Nico + IT |
