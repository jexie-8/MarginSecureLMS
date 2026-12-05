# Margin LMS

A learning management system for universities, built and evaluated for security. Flutter web and Android apps use one Laravel 13 API with PostgreSQL 17.

```
Internet -> Cloudflare quick tunnel (HTTPS) -> ModSecurity firewall (OWASP CRS) -> app (nginx + PHP-FPM + Flutter web) -> PostgreSQL
```

## Roles

| Role | Main functions |
|---|---|
| Platform administrator | Universities, user accounts, system settings, audit log |
| University administrator | Departments, programmes, accounts, announcements and calendar |
| Department administrator | Courses, teaching staff, enrolments |
| Lecturer | Assignments, materials, attendance, publishing and revising grades, CSV export |
| Teaching assistant | Reviewing and grading submissions, attendance; cannot publish grades |
| Student | Courses, materials, submissions, published grades, attendance, own data export |

Administrators do not see private grades or submissions by default.

## Main security measures

* Role and resource checks in the application, repeated by PostgreSQL Row-Level Security.
* TOTP two-step sign-in, mandatory for all three administrator roles.
* Breached-password check, sign-in throttling, session idle and absolute limits.
* Uploads: type allow-list, ClamAV scan, ZIP-bomb check, private storage.
* Web application firewall, TLS to the database, no database port published, containers without root.
* Append-only audit log, retention jobs, personal-data export.
* Daily encrypted backups with restore tests.

## Run it

Needs Windows with PowerShell, [Docker Desktop](https://www.docker.com/products/docker-desktop/) running, and Flutter 3.44.7 (to build the web app).

```powershell
cd deploy\local
```

```powershell
.\start.ps1 -Seed
```

The script creates `deploy\local\.env` with random secrets, builds, migrates, loads demonstration data and prints a public `https://...trycloudflare.com` address. Open that address: the web app needs HTTPS. Stop with `.\stop.ps1`.

* **Accounts:** `admin@margin.test`, `university-admin@margin.test`, `department-admin@margin.test`, `lecturer@margin.test`, `teaching-assistant@margin.test`, `student@margin.test`.
* **Password:** the generated `MARGIN_SEED_ADMIN_PASSWORD` in `.env`.
* **Administrators:** the first sign-in asks you to add the account to an authenticator app. Keep the recovery codes.
* **Email (optional):** password-reset mail needs `RESEND_API_KEY` and `MAIL_ALWAYS_TO` in `.env`.
* **Backups:** keep a copy of `BACKUP_PASSPHRASE` somewhere other than this PC.

## Tests

| Suite | Where | Command |
|---|---|---|
| Backend (176 tests), needs a local PostgreSQL | `backend` | `php artisan test -c phpunit.margin.xml` |
| Flutter (35 tests) | `frontend` | `flutter test` |
| Security and role tests against the running stack | `deploy\local` | see [demo commands](DEMO-COMMANDS.md#3-tests) |

CI ([.github/workflows/ci.yml](.github/workflows/ci.yml)) runs the dependency audit, backend tests, Flutter analysis and Flutter tests.

## Where things are

| Path | Contents |
|---|---|
| `backend/` | Laravel API, policies, migrations, tests |
| `frontend/` | Flutter web and Android app |
| `deploy/local/` | Containers, firewall, database access rules, start, stop and backup scripts |
| `docs/` | Report, presentation, risk register, ASVS checklist, data inventory, ERD |
| `docs/security-testing/` | Vulnerability log, test harness, results and scan reports |

More detail: [deployment](deploy/local/README.md) and [all demo commands](DEMO-COMMANDS.md).

## Limits

This is a demonstration deployment on one PC with synthetic data. It is online only while that PC, Docker and the tunnel run, and the tunnel address changes on restart. Do not put real student data on it.
