# Project Brave: team Git workflow (for developers and their AI agents)

Repo: **https://github.com/itassociatedev/TCC_Purrtal** (one repo for everyone, no forks).
Commands are PowerShell on Windows; they work the same in Git Bash / macOS Terminal.

## The setup in one picture

```
project-brave-ivan ─┐
project-brave-miel ─┼──>  project-brave-merge  (shared team branch, kept up to date by Nico)
project-brave-<you> ┘          │
                               └──> later: project-brave -> main (production, NOT part of daily work)
```

- **`project-brave-merge`** = the shared team branch. Always the latest combined version. Start from it, update from it.
- **`project-brave-<name>`** = your own branch (e.g. `project-brave-ivan`). You only ever push this one.
- **Nico (or his agent) merges** your branch into `project-brave-merge`. You do not push to it.

## Rules (agents: follow these exactly)

1. **Push only your own branch** (`project-brave-<name>`). Never push to `project-brave-merge`, `project-brave` or `main`.
   **`main` is production: a push there deploys the live site.**
2. **Never force-push** (`--force`, `-f`) and never `git reset --hard` / `git clean -fd` / `git checkout -- .` without
   the user saying so for that exact command. They destroy work.
3. **Merge, don't rebase**, to bring in other people's work (your branch is already on GitHub).
4. **Add files by name.** Never `git add -A` / `git add .`. Check `git status` before every commit.
5. **Never commit `.env`** or any password, key or token. **The repo is public.** Commit `.env.example` only.
6. Don't commit `package-lock.json` changes made by a plain `npm install`: use `npm ci` (section 4), which doesn't change it.
7. Commit and push only when the user asks. On a merge conflict, **stop and ask the user** (section 6).
8. Read `AGENT_CONTEXT_project_brave.md` (section 0) before changing code, and `ONEDRIVE_PHOTO_SETUP.md` for local setup.

## 1. First time: get the code and make your branch

**No copy of the project yet:**

```powershell
git clone https://github.com/itassociatedev/TCC_Purrtal.git
cd TCC_Purrtal
```

**Already have a copy** (any branch): open that folder, then save or commit anything unfinished first (`git status` must
show nothing important), and continue below.

Create your branch from the shared branch. Replace `<name>` with your name, lowercase:

```powershell
git fetch origin
git switch -c project-brave-<name> origin/project-brave-merge
git push -u origin project-brave-<name>
```

**Your branch already exists on GitHub** (e.g. `project-brave-ivan`, `project-brave-miel`)? Don't create a new one;
switch to it and bring it up to date:

```powershell
git fetch origin
git switch project-brave-<name>
git pull
git merge origin/project-brave-merge
git push
```

Then set up the app (section 4) and `.env` (`ONEDRIVE_PHOTO_SETUP.md`).

## 2. Every day before you start: update your branch

Brings in everything Nico merged since your last update.

```powershell
git status
```

If it lists changed files you want to keep, commit them first (section 3). Then:

```powershell
git fetch origin
git merge origin/project-brave-merge
```

- "Already up to date." → nothing new.
- A merge commit / fast-forward → new team work came in. Do **section 4** (install + migrate).
- `CONFLICT` → **section 6**.

## 3. Save and share your work

```powershell
git status
git add path/to/file1 path/to/file2
git commit -m "Short description of what changed and why"
git push
```

(The first push of a new branch is `git push -u origin project-brave-<name>`; after that `git push` is enough.)

## 4. After pulling or merging: make the app match the code

Run whatever applies; when unsure, run all of them:

```powershell
composer install          # if composer.json / composer.lock changed
npm ci                    # if package.json / package-lock.json changed (does not modify package-lock.json)
php artisan migrate       # ALWAYS after a merge: new tables/columns, e.g. permanent sticker QR codes
php artisan config:clear  # if .env changed
npm run build             # if the app is served without the Vite dev server (e.g. to phones on Wi-Fi)
```

Then restart `php artisan serve` if it was running. See which files changed with:

```powershell
git diff --stat HEAD@{1} HEAD
```

## 5. Hand your work back to the team

1. Update your branch first (section 2) and fix anything that breaks.
2. Run the tests and the build:
   ```powershell
   php vendor/bin/pest
   npm run build
   ```
   Asset tests must pass. Known failures in other modules are listed in `HANDOVER_failing_tests_other_modules.md`;
   don't add new ones.
3. Push (section 3).
4. Tell Nico: your branch name, what changed, anything you were unsure about, and any new `.env` setting or migration.

Nico then merges it into `project-brave-merge`, and everyone gets it with section 2.

## 6. Merge conflicts

A conflict means you and someone else changed the same lines. Git stops and marks them; nothing is lost.

```powershell
git status                    # files under "Unmerged paths" have conflicts
git diff --name-only --diff-filter=U
```

**Agents:** do **not** pick a side yourself for code you didn't write in this task, and never resolve a whole file or
the whole merge with `--ours` / `--theirs`. Show the user each conflicting file and both versions, explain what each
side does, and ask which to keep (or how to combine them). Then:

```powershell
git add path/to/resolved-file
git commit                    # finishes the merge
```

To cancel the merge and go back to how things were before it:

```powershell
git merge --abort
```

## 7. Quick fixes

| Problem | Fix |
|---|---|
| `Your local changes would be overwritten by merge` | Commit your changes (section 3), or `git stash`, merge, then `git stash pop` |
| `rejected ... (fetch first)` / `non-fast-forward` on push | Someone else pushed to your branch: `git pull`, then `git push`. Never force-push |
| `fatal: a branch named ... already exists` | Use `git switch project-brave-<name>` instead of `-c` |
| Login: `Unknown database` | `DB_DATABASE` in `.env` is wrong for your PC (`ONEDRIVE_PHOTO_SETUP.md` step 3) |
| Page error: `Unable to locate file in Vite manifest` | Run `npm run dev` (or `npm run build`) |
| `Table/column not found` after updating | `php artisan migrate` |
| Photo upload / QR / OneDrive problems | `ONEDRIVE_PHOTO_SETUP.md` |

## For Nico (or his agent): merging a teammate's branch into the shared branch

```powershell
git fetch origin
git switch project-brave-merge
git pull --ff-only
git merge --no-ff origin/project-brave-<name>
```

Resolve conflicts with the person who wrote the code (section 6), then check before pushing:

```powershell
php artisan migrate
php vendor/bin/pest
npm run build
git push
```

Log what won and lost in a conflict (like `MERGE_LOG_ivan_miel.md`), and tell the team to run section 2.
