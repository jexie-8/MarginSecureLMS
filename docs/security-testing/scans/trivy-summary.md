# Trivy image scans (4 December 2026)

Scanner: `aquasec/trivy`, vulnerability database of 4 December 2026, HIGH and CRITICAL only. The firewall image was scanned for operating-system packages only (the scan of its Java libraries needs a second database that was not downloaded).

| Image | Before: high+critical (of which critical, with a fix) | After: high+critical (critical, with a fix) | What remains |
|---|---|---|---|
| App (margin-app) | 390 (9, 8) | 123 (3, 0) | No fix published by Debian yet |
| Database (PostgreSQL 17.12) | 40 (1, 40) | 26 (1, 26) | All in the Go library of gosu, which only drops root at start-up and opens no network connection |
| Firewall (ModSecurity/CRS) | 133 (1, 63) | 70 (1, 0) | No fix published by Debian yet (operating-system packages scanned) |
| Tunnel (cloudflared) | 4 (0, 4) | 4 (0, 4) | Vendor image, left unchanged; a newer release is needed |
| Certificate helper (alpine/openssl) | 9 (0, 9) | 9 (0, 9) | Runs once to create certificates, with no network service; left unchanged |

## Backup image (added 5 December 2026)

The backup image (`deploy/local/backup.Dockerfile`: PostgreSQL 17 Alpine with GnuPG, security updates applied, `gosu` removed, running as an unprivileged user) was scanned on 5 December 2026: no high or critical advisories.

Fixes: the app image applies Debian security updates and removes the compiler and `-dev` packages (`backend/Dockerfile`); the database and firewall images are built from `deploy/local/db.Dockerfile` and `deploy/local/waf.Dockerfile`, which apply the distribution updates.
