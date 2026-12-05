# Margin LMS: demo commands

Everything here runs in **PowerShell**. Paste one block at a time, in order. Each block says what it does.

The demo password for every account is `MARGIN_SEED_ADMIN_PASSWORD` in `deploy\local\.env` (never written here).
The three administrator accounts also need a code from an authenticator app (see 1.5a).
Accounts: `admin@margin.test`, `university-admin@margin.test`, `department-admin@margin.test`, `lecturer@margin.test`, `teaching-assistant@margin.test`, `student@margin.test` (plus `student2@` and `other-admin@ / other-lecturer@ / other-student@margin.test` in a second university, used by the security tests).

---

## 1. Demo day, start to finish

### 1.1 Start Docker Desktop
Open Docker Desktop from the Start menu and wait until it says it is running. Then check:

```powershell
docker info --format "{{.ServerVersion}}"
```
Prints a version number when Docker is ready. An error means Docker Desktop is not running yet.

### 1.2 Go to the deployment folder

```powershell
cd "C:\Users\hanaa\Desktop\uni\sems 7\security\MarginSecureLMS\deploy\local"
```
All commands in sections 1 and 2 run from this folder.

### 1.3 Start everything online, with fresh demo data

```powershell
.\start.ps1 -Seed
```
Starts the database, runs migrations, **re-seeds the demo data** and starts the Cloudflare tunnel, firewall and app. At the end it prints the public address: `Margin LMS is online at: https://<something>.trycloudflare.com`. Takes a few minutes.

Re-seeding resets the demo accounts' passwords to the one in `.env` and moves the assignment due dates to count from today, so students can submit again. It does not delete anything.

Without `-Seed` it starts the same way but keeps the data as it is.

### 1.4 Show the demo password (if you need it)

```powershell
Select-String -Path .env -Pattern '^MARGIN_SEED_ADMIN_PASSWORD='
```

### 1.5 Show the public address again (if you lose it)

```powershell
Select-String -Path .env -Pattern '^TUNNEL_HOST='
```
Open `https://<that host>` in the browser. The web app only runs over HTTPS, so use this address even on this PC (http://localhost:8088 serves the API for tests, but the app screen stays on loading there).

### 1.5a Set up the administrators' authenticator app (once, before demo day)
Open the site, sign in as `admin@margin.test`, scan the QR code with an authenticator app (Google Authenticator, Microsoft Authenticator, Authy), type the 6-digit code and save the recovery codes. Repeat for `university-admin@` and `department-admin@margin.test`. This is stored in the database, so it survives restarts, re-seeding and new tunnel addresses. `.\stop.ps1 -DeleteData` erases it.

If you lose the phone entry and the recovery codes, reset that account and set it up again:

```powershell
docker compose exec app php artisan margin:mfa-reset admin@margin.test
```

### 1.6 (Optional) Check the live site through the tunnel and the firewall

```powershell
$env:MARGIN_PUBLIC_URL = 'https://' + ((Select-String -Path .env -Pattern '^TUNNEL_HOST=').Line -split '=', 2)[1]
```
```powershell
python ..\..\docs\security-testing\deploy_smoke.py
```
Runs 17 checks: sign-in, secure cookies, upload with virus scan, ZIP-bomb refusal, firewall blocking, password reset. It should end with 17 passed. It deletes the test data it creates.

### 1.7 Build the Android app for today's address

```powershell
cd "C:\Users\hanaa\Desktop\uni\sems 7\security\MarginSecureLMS\frontend"
```
```powershell
.\scripts\build_android.ps1 -Docker
```
An APK built before 5 December 2026 does not have the administrator setup screen, so build it again. Builds the release APK inside Docker, pointed at the current tunnel address, and signs it with your keystore (it prints `SIGNING OK`). Needed every time the tunnel address changes, because the address is compiled into the app.

### 1.8 Start the Android emulator

```powershell
Start-Process "$env:LOCALAPPDATA\Android\Sdk\emulator\emulator.exe" -ArgumentList '-avd', 'Pixel_9_Pro'
```
```powershell
& "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe" wait-for-device
```
The second command returns once the emulator is up. Wait for the home screen before installing.

### 1.9 Install the app on the emulator

```powershell
& "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe" install -r "C:\Users\hanaa\Desktop\uni\sems 7\security\MarginSecureLMS\frontend\build\app\outputs\flutter-apk\app-release.apk"
```
Installs or updates the app. If it fails with `INSTALL_FAILED_UPDATE_INCOMPATIBLE` (an older build signed with a different key is installed), uninstall it and run the install again:

```powershell
& "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe" uninstall edu.margin.lms.margin_lms_frontend
```

### 1.10 During the demo
- **Do not** run `stop.ps1`, `start.ps1 -LocalOnly` or restart the tunnel. The address would change and the APK would stop working.
- Running `.\start.ps1` again while the tunnel is still running is safe. It keeps the same address.

### 1.11 After the demo

```powershell
cd "C:\Users\hanaa\Desktop\uni\sems 7\security\MarginSecureLMS\deploy\local"
```
```powershell
.\stop.ps1
```
Takes the site offline and stops every container. The data stays in Docker volumes for next time.

```powershell
& "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe" emu kill
```
Closes the emulator.

---

## 2. Everyday commands
Run from `deploy\local` (see 1.2).

| What | Command | Notes |
|---|---|---|
| Start online (keep data) | `.\start.ps1` | Prints the https address. |
| Start online with fresh demo data | `.\start.ps1 -Seed` | Same as 1.3. |
| Start on this PC only, nothing public | `.\start.ps1 -LocalOnly` | API and tests only, at http://localhost:8088 (the web app needs HTTPS and will not load). Stops the tunnel, so the next online start gets a **new** address (rebuild the APK). |
| Rebuild the web app after changing Flutter code | `.\start.ps1 -RebuildWeb` | Add `-LocalOnly` to stay private. |
| Re-seed only, change nothing else | `docker compose run --rm seed` | Same as `-Seed`, without restarting anything. |
| Stop, keep data | `.\stop.ps1` | |
| What is running | `docker compose ps` | Every service should say `running` (or `healthy`). |
| Follow the app's log | `docker compose logs -f app` | Ctrl+C stops following. The app keeps running. |
| Restart the app containers, same address | `docker compose restart app worker scheduler` | |

Why the firewall blocked a request (shows the OWASP rule number):

```powershell
docker compose logs waf | Select-String ruleId
```

### The site says "You appear to be offline" or the address stopped working
Cloudflare sometimes deletes a free quick tunnel (`docker compose logs tunnel` repeats `Tunnel not found`). Get a new one:

```powershell
docker compose rm -sf tunnel
```
```powershell
.\start.ps1
```
Then rebuild and reinstall the APK (1.7 to 1.9), because the address changed.

### Start completely from scratch (erases all data)

```powershell
.\stop.ps1 -DeleteData
```
Deletes the database, uploaded files and the database certificates. **Cannot be undone.**

```powershell
.\start.ps1
```
Creates everything again: new database and certificates, migrations, demo accounts.

```powershell
docker compose run --rm -v "$((Resolve-Path ..\..\docs\security-testing\seed_test_tenants.php).Path):/tmp/seed_test_tenants.php:ro" seed php /tmp/seed_test_tenants.php
```
Adds the second university and its accounts back (`student2@`, `other-*@margin.test`). The security tests need them. Safe to run twice.

---

## 2b. Backups
The stack makes an encrypted backup every day while it is running, into `OneDrive\MarginBackups` (`BACKUP_DIR` in `.env`). **Copy `BACKUP_PASSPHRASE` from `.env` to a password manager or your phone**: without it no backup can be opened. Run from `deploy\local`.

Back up now:

```powershell
.backup.ps1
```

List the backups:

```powershell
.backup.ps1 -List
```

Test that the newest one restores (changes nothing; good to show in the demo):

```powershell
.backup.ps1 -Verify
```

Replace all current data with a backup (it asks you to type `RESTORE`; use a file name from the list), then start again:

```powershell
.backup.ps1 -Restore margin-YYYYMMDD-HHMMSS.tar.gpg
```

```powershell
.\start.ps1
```

---

## 3. Tests

### Backend tests (176)
Needs the PostgreSQL installed on Windows (service `postgresql-x64-18`) running. Docker is not needed.

```powershell
cd "C:\Users\hanaa\Desktop\uni\sems 7\security\MarginSecureLMS\backend"
```
```powershell
php artisan test -c phpunit.margin.xml
```

### Flutter tests (35)

```powershell
cd "C:\Users\hanaa\Desktop\uni\sems 7\security\MarginSecureLMS\frontend"
```
```powershell
flutter test
```

### Full OWASP WSTG run (195 checks, about 182 pass, 13 info, 0 fail)
Run it when nobody is using the demo. It deletes everything created during the run. It sets the administrators' authenticator enrolment aside while it runs and puts it back at the end. It rewrites the result files in `docs\security-testing`. Run from `deploy\local`.

```powershell
.\start.ps1 -LocalOnly
```
```powershell
docker compose -f docker-compose.yml -f docker-compose.test.yml up -d app
```
Also puts the app alone (without the firewall) on 127.0.0.1:8089, so the tests can show the app defends itself.

```powershell
python ..\..\docs\security-testing\run_wstg.py
```
### Role test (95 checks, all pass)
Signs in as all six roles and checks what each can and cannot do. Run it straight after the WSTG run above, or on its own after `.\start.ps1 -LocalOnly`.

```powershell
python ..\..\docs\security-testingole_test.py
```

### Go back online after testing
New address, so rebuild the APK:

```powershell
.\start.ps1
```
```powershell
docker compose restart waf
```

### Remove leftover test data by hand
Normally not needed: the tests clean up after themselves. Always look first with `--dry-run`. Everything created after the given time is deleted, demo data included.

```powershell
python ..\..\docs\security-testing\cleanup.py --since "2026-12-04 10:00:00+00" --dry-run
```
Change the time to just before the test run. Remove `--dry-run` to really delete.
