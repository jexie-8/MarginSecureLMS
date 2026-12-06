# Margin LMS: commands dictionary

The password for every account (demo) is `MARGIN_SEED_ADMIN_PASSWORD` in `deploy\local\.env`.
Accounts: `admin@margin.test`, `university-admin@margin.test`, 
`department-admin@margin.test`, `teaching-assistant@margin.test`, 
`student@margin.test` 
(plus `student2@` and `other-admin@ / other-lecturer@ / 
other-student@margin.test` in a second university, used by the security tests).

---
### 1. Start Docker Desktop

### 2. Start everything online, with fresh demo data (cd to deploy/local):
```powershell
.\start.ps1 -Seed
```
Starts the database, runs migrations, **re-seeds the demo data** and starts the Cloudflare tunnel, firewall and app. At the end it prints the public address: `Margin LMS is online at: https://<something>.trycloudflare.com`. Takes a few minutes.
Re-seeding resets the demo accounts' passwords to the one in `.env` and moves the assignment due dates to count from today, so students can submit again. It does not delete anything.
Without `-Seed` it starts the same way but keeps the data as it is.

### 3. Build the Android app (cd to frontend)

```powershell
.\scripts\build_android.ps1 -Docker
```

### 4. Open the app:

### 4.1. Start the Android emulator then install & run the app on emulator:
```powershell
& "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe" install -r "C:\Users\hanaa\Desktop\uni\sems 7\security\MarginSecureLMS\frontend\build\app\outputs\flutter-apk\app-release.apk"
```
### 4.2. On browser: 
Once the stack is running (.\start.ps1 from deploy\local), you can open the site in a browser two ways.
On this computer: http://localhost:8088
ON any device (through public tunnel): start.ps1 prints the address at the end (Margin LMS is online at: https://….trycloudflare.com).

### 5.  Stop the tunnel (takes the site offline and stops every container) from deploy/local:
```powershell
.\stop.ps1
```

### 6. Why the firewall blocked a request (shows the OWASP rule number):

```powershell
docker compose logs waf | Select-String ruleId
```

### 7. The site says "You appear to be offline" or the address stopped working. Get a new one:

```powershell
docker compose rm -sf tunnel
```
```powershell
.\start.ps1
```
Then rebuild and reinstall the APK (1.7 to 1.9), because the address changed.

### 8. Start completely from scratch (erases all data)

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


## 9. Back up now:

```powershell
.backup.ps1
```

List the backups:

```powershell
.backup.ps1 -List
```

Test that the newest one restores (changes nothing):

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

## 10. Tests

### 10.1. Backend tests (176) (cd backend and must have postgres running)
```powershell
php artisan test -c phpunit.margin.xml
```

### 10.2. Flutter tests (35) (cd frontend)
```powershell
flutter test
```

### 10.3. Full OWASP WSTG run (195 checks, about 182 pass, 13 info, 0 fail) (cd deploy/local)
It deletes everything created during the run. It sets the administrators' authenticator enrolment aside while it runs and puts it back at the end. It rewrites the result files in `docs\security-testing`. Run from `deploy\local`.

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

### 10.4. Role test (95 checks, all pass), signs in as all six roles and checks what each can and cannot do.

```powershell
python ..\..\docs\security-testing
ole_test.py
```

### Go back online after testing
New address, so rebuild the APK:

```powershell
.\start.ps1
```
```powershell
docker compose restart waf
```