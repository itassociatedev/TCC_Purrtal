# OneDrive asset photo upload: local setup (for teammates and their agents)

Asset photos (Asset Entry → photo capture/upload, sticker QR codes that open the photo) are stored in the company
OneDrive / SharePoint through Microsoft Graph (`app/Services/OneDriveAssetPhotoService.php`, `config/services.php` → `onedrive`).
Every machine needs three things: the OneDrive values in `.env`, the right local values in `.env`, and a PHP that can make HTTPS calls.

> **Agents:** do not commit `.env`, do not print or echo secret values, and do not ask the user to paste the client secret into chat.
> The user edits `.env` themselves (or tells you the file is ready). You may read key names and check whether a value is set.

## 1. Create `.env` (first time only)

```powershell
Copy-Item .env.example .env
php artisan key:generate
```

## 2. Fill in the OneDrive values (from the team, privately)

Get these from Nico or Miel through a private channel (direct message / in person), **never through GitHub**:

| Key | Notes |
|---|---|
| `ONEDRIVE_ENABLED` | `true` |
| `ONEDRIVE_TENANT_ID` | Microsoft 365 tenant |
| `ONEDRIVE_CLIENT_ID` | App registration |
| `ONEDRIVE_CLIENT_SECRET` | Secret. Treat like a password |
| `ONEDRIVE_SITE_ID` | SharePoint site that holds the `Asset management` folder |
| `ONEDRIVE_USER_ID` | **Leave empty** when `ONEDRIVE_SITE_ID` is set |

`ONEDRIVE_FOLDER_PATH` and the `ONEDRIVE_BRANCH_FOLDER_*` values in `.env.example` are already correct.

When an asset is archived with a proof photo, the app keeps its local copy for the Archived Assets and Asset History
screens and also uploads a permanent copy to the configured OneDrive branch folder. The filename starts with the asset
tag and `-archive-proof-`; unique suffixes prevent overwriting earlier archive proofs. Archiving will stop with an
error if OneDrive is disabled or its settings are wrong.

If OneDrive cannot be reached (no internet, or Microsoft is busy or down), the asset is still archived. The photo is held
on this server, listed in `held_archive_proofs`, and `assets:upload-held-proofs` uploads it when the connection returns.
An archive that goes through an approval always holds its photo first, so the approval never waits for OneDrive.
Laravel's scheduler runs that command every five minutes, so the server must run `php artisan schedule:run` every minute.
On a development PC, run `php artisan assets:upload-held-proofs` yourself. Photo approvals are different: the photo stays
pending and must be approved again.
 Existing archived proof photos are not backfilled by this
change and remain available from their existing local paths. There is no automatic 30-day deletion; these OneDrive
copies are retained permanently.

## 3. Set the values that are different on every PC

Do **not** copy these from someone else's `.env`. They are specific to each machine:

- `DB_DATABASE`: the name of *your* local MySQL database. List them with:
  ```powershell
  php artisan tinker --execute="config(['database.connections.mysql.database' => null]); DB::purge('mysql'); foreach (DB::select('select schema_name s from information_schema.schemata') as `$r) echo `$r->s, PHP_EOL;"
  ```
  Unknown database errors on login (`SQLSTATE[HY000] [1049] Unknown database ...`) mean this value is wrong.
- `DB_USERNAME` / `DB_PASSWORD`: your MySQL login (team default: `root`, blank password).
- `APP_URL`: `http://localhost:8000`, or `http://<this PC's Wi-Fi IPv4>:8000` if phones on the Wi-Fi must open the app.
  Find the IP with `ipconfig` ("IPv4 Address"). Sticker QR codes print `APP_URL` + `/a/<asset code>` (each asset has a
  permanent code), so `APP_URL` must be an address phones can open: with `localhost` the phone opens *itself*, and a
  teammate's IP makes the QR codes point at *their* PC. Phones must be on the same Wi-Fi. If the PC's IP changes, update
  `APP_URL` and reprint. On a deployed server, `APP_URL` is the real `https://` domain, and stickers printed before
  deployment must be reprinted once.

Then:

```powershell
php artisan config:clear
php artisan migrate
php artisan storage:link
```

`migrate` also gives every existing asset its permanent sticker QR code. Run it again after every `git pull`.

## 4. Make sure PHP can make HTTPS calls (the most common failure)

If uploads fail with **`cURL error 60: SSL certificate problem: unable to get local issuer certificate`**, PHP has no
CA certificate bundle. This is a PHP install problem, not a code or `.env` problem. Fix (Windows, PHP from winget or zip):

1. Find the loaded `php.ini`:
   ```powershell
   php --ini
   ```
2. Copy a CA bundle next to PHP. Git for Windows ships one:
   ```powershell
   $phpDir = Split-Path (php -r "echo php_ini_loaded_file();")
   New-Item -ItemType Directory -Force "$phpDir\extras\ssl" | Out-Null
   Copy-Item "C:\Program Files\Git\usr\ssl\certs\ca-bundle.crt" "$phpDir\extras\ssl\cacert.pem"
   ```
   (If that file does not exist, check `C:\Program Files\Git\mingw64\etc\ssl\certs\ca-bundle.crt`.)
3. Back up `php.ini`, then set both lines (they are commented out by default; remove the leading `;`):
   ```ini
   curl.cainfo = "C:/path/to/php/extras/ssl/cacert.pem"
   openssl.cafile = "C:/path/to/php/extras/ssl/cacert.pem"
   ```
4. Check: `php -r "echo ini_get('curl.cainfo');"` prints the path.

Never "fix" this by turning off SSL verification in code.

Other PHP extensions needed: `gd` and `fileinfo` (image processing), `pdo_sqlite` (tests only). Check with `php -m`.

### 4b. Raise PHP's upload size limits

If choosing a photo shows **"The image failed to upload."**, PHP dropped the file before Laravel saw it because it was
bigger than `upload_max_filesize` (PHP's default is only **2 MB**; most phone photos are 3–8 MB). It never reaches OneDrive.
The app itself allows 5 MB asset images and 10 MB photo submissions, so PHP must allow more than that.

Check the current values:

```powershell
php -r "foreach (['upload_max_filesize','post_max_size','memory_limit'] as `$k) echo `$k, ' = ', ini_get(`$k), PHP_EOL;"
```

Back up `php.ini`, then set (these lines exist already; change the values):

```ini
upload_max_filesize = 12M
post_max_size = 64M
memory_limit = 256M
```

- `upload_max_filesize` 12M: above the app's 10 MB photo rule.
- `post_max_size` 64M: one form can carry several unit photos. Must be larger than `upload_max_filesize`.
- `memory_limit` 256M: the app resizes large photos with GD, which needs memory.

After this, an image over 5 MB shows the app's own "may not be greater than" message instead of "failed to upload",
which is expected. Restart the server (step 5) so the new limits apply.

## 5. Restart the server and verify

`.env` and `php.ini` are only read at start, so stop any running `php artisan serve` (Ctrl+C in its terminal) and start it again.
Make sure only **one** server listens on port 8000 (`netstat -ano | findstr :8000`); two at once makes requests behave randomly.

```powershell
php artisan serve --host=0.0.0.0 --port=8000
```

Connection check (prints no secrets; expects `token: OK`, `drive: HTTP 200`, `folder ...: HTTP 200`). Save as a file
outside the repo, e.g. `$env:TEMP\od_check.php`, then run it:

```php
<?php
$svc = app(App\Services\OneDriveAssetPhotoService::class);
$r = new ReflectionClass($svc);
$tok = $r->getMethod('token'); $tok->setAccessible(true);
$root = $r->getMethod('driveRoot'); $root->setAccessible(true);
try { $t = $tok->invoke($svc); echo "token: OK\n"; } catch (Throwable $e) { echo "token FAILED: ", substr($e->getMessage(), 0, 300), "\n"; return; }
$base = $root->invoke($svc, config('services.onedrive'));
$res = Illuminate\Support\Facades\Http::withToken($t)->get($base, ['$select' => 'name,driveType']);
echo "drive: HTTP ", $res->status(), "\n";
$folder = Illuminate\Support\Facades\Http::withToken($t)->get($base.'/root:/'.rawurlencode(config('services.onedrive.folder_path')));
echo "folder '", config('services.onedrive.folder_path'), "': HTTP ", $folder->status(), "\n";
```

```powershell
php artisan tinker --execute="require '$env:TEMP\od_check.php';"
```

| Result | Meaning |
|---|---|
| `cURL error 60` | Step 4 (CA bundle) |
| `token FAILED ... 400/401` (`invalid_client`, `AADSTS...`) | Wrong or expired `ONEDRIVE_CLIENT_SECRET` / IDs; ask the team for current values |
| `drive: HTTP 403/404` | Wrong `ONEDRIVE_SITE_ID`, or the app has no access to that site |
| `folder: HTTP 404` | `ONEDRIVE_FOLDER_PATH` does not match the folder name on SharePoint |
| all OK, but the page says "The image failed to upload." | PHP upload limit too small: step 4b, then restart |
| all OK, but the page still fails | Server not restarted, or old config cached: `php artisan config:clear`, restart |

Finally, have the user sign in and upload one photo in Asset Entry (agents must not type passwords).
