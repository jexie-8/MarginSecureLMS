# Margin LMS: personal-data inventory

**Date:** 2026-12-03, updated 2026-12-05 (backups, administrator MFA). **Source:** the live schema of the local Docker deployment (`information_schema.columns` in `margin_db`), the models and controllers in `backend/app`, the scheduler in `backend/routes/console.php` and the privacy notice (`PrivacyController::notice`).
**Purpose:** ASVS V14 (data protection) and the GDPR principles in section 1.3 of the report: record what personal data the LMS holds, why, who can see it, how long it is kept and how it is protected. GDPR guides the design; full legal compliance is not claimed.

## 1. What is collected, and what is not

The LMS holds only what running courses and securing accounts needs: name, email address, role, university and department, enrolments, submitted work, grades and feedback, attendance, notifications, an optional profile photo, and security records (sign-ins, IP address, browser details).

**Not collected:** date of birth, national or student ID numbers, phone numbers, postal addresses, payment details, location, contacts, or special-category data (health, religion and so on). The mobile and web apps contain no analytics, advertising or crash-reporting SDKs, and no tracking cookies. The only cookies are the session cookie and the XSRF token.

## 2. Inventory

Access is enforced twice: by Laravel policies and by PostgreSQL Row-Level Security (Table 2 of the report). "Course staff" means the lecturers and teaching assistants assigned to that course.

| Data | Where (table / store) | Data subject | Purpose | Who can see it | Kept for | Protection |
|---|---|---|---|---|---|---|
| Name, email, role, university, department, account status | `users` | Every user | Account, sign-in, tenant and role scoping | The user; administrators within their scope; course staff see names and emails of their students | While the account exists. Accounts are suspended (`account_status`) rather than deleted; removal on request (section 5) | Tenant scoping (RLS); mass-assignment guards; changes audited with old and new values |
| Password | `users.password` | Every user | Authentication | Nobody (hash only) | While the account exists | bcrypt hash; never returned by the API (`#[Hidden]`); breach-list check on change |
| MFA secret and recovery codes | `users.mfa_secret`, `mfa_recovery_codes` | Users who enrol | Second factor | Nobody (never returned) | Until MFA is turned off (administrators cannot turn it off) or reset by the operator | Encrypted with `APP_KEY` (`encrypted` cast); hidden from the API |
| Last sign-in time | `users.last_login_at` | Every user | Security monitoring | The user (export); platform administrators | While the account exists | Same as the account |
| Profile photo | private disk `avatars/{id}/`; `users.avatar_path` | Users who upload one | Recognition in course lists | Signed-in users who share a course or scope | Replaced on re-upload (old file deleted); while the account exists | Image type and size checks; ClamAV scan; private disk served only through an authorised route |
| Enrolments | `enrollments` | Students | Course membership | The student; course staff; administrators of the course's department or university | While the account exists | RLS; imports checked against tenant (V-12) and audited |
| Teaching assignments | `course_staff` | Lecturers, teaching assistants | Course staffing | Course members; administrators in scope | While the account exists | Policies; changes audited |
| Submissions (text and files) | `submissions`, `submission_files`; private disk | Students | Coursework and grading | The student; course staff | While the course exists | RLS; file type, ZIP-bomb and ClamAV checks; stored base name only; downloads audited |
| Grades, feedback, rubric scores | `grades` | Students | Assessment | The student (published grades only); course staff | While the course exists | RLS; only course staff grade; publishing is separate |
| Grade history | `grade_revisions` | Students, graders | Integrity and accountability of grade changes | Course staff; platform administrators | While the grade exists | Append-only revisions with reason, old and new values |
| Attendance | `attendance_records` | Students | Attendance tracking | The student; course staff | While the course exists | RLS; changes audited |
| Notifications | `lms_notifications` | Every user | In-app notices | The recipient only | Until the user's account is removed | Scoped to `user_id` |
| Authored content (announcements, events, materials, assignments) | `announcements`, `calendar_events`, `course_materials`, `assignments` (`created_by`, `uploaded_by`) | Staff and administrators | Teaching; accountability for published content | Members of the course or university | While the course or university exists | Tenant scoping (V-09); uploads scanned |
| Browser sessions (IP address, user agent) | `sessions` | Signed-in users | Session management; "your sessions" list | The user | Idle expiry 120 min, absolute 12 h (configurable); expired rows removed by Laravel's session clean-up | HttpOnly, Secure, SameSite cookie; ended at logout and password reset |
| Mobile tokens | `personal_access_tokens` | Mobile users | Mobile sign-in | Nobody (SHA-256 hash only) | Expire after 8 h (configurable); deleted 24 h after expiry by `sanctum:prune-expired` | Hashed; revoked at logout and password reset |
| Password-reset tokens | `password_reset_tokens` | Users who ask for a reset | Password recovery | Nobody (hash only) | Valid 60 min, single use; expired rows deleted daily by `auth:clear-resets` | Hashed; neutral reply whether or not the address exists (V-04) |
| Security audit log (actor, event, target, IP address, user agent, metadata) | `audit_logs`, `audit_log_holds` | Every user | Accountability and incident investigation | Platform administrators only (V-10) | 365 days by default (setting, minimum 30), deleted daily by `audit:prune`; records under a hold are kept until released | Append-only at the database level; deletion only through the restricted `prune_audit_logs` function; reset requests stored as a keyed hash of the email, never in clear |
| Failed background jobs | `failed_jobs` | Notification recipients | Diagnosing mail failures | Operators with database access | Deleted after 30 days by `queue:prune-failed --hours=720` | Database not exposed outside the container network |
| Bulk-import files (CSV of users or enrolments) | Read in memory, not stored | Imported users | Creating accounts and enrolments | The importing administrator | Not kept | Scanned; each created record audited |
| Personal-data export | Generated on request, not stored | The requesting user | Right of access | The user only | Not kept | Requires the current password; rate limited to 5 an hour; audited |

## 3. Data that leaves the system

| Recipient | What is sent | Why | Note |
|---|---|---|---|
| Cloudflare (quick tunnel) | All HTTPS traffic between users and the LMS | Public access without opening inbound ports | TLS ends at Cloudflare's edge, so Cloudflare can see request contents. Acceptable for a demonstration; a real deployment would terminate TLS on infrastructure the institution controls (R017, R025). |
| Resend (email API) | Recipient address, reset link, announcement mail | Sending email (outbound SMTP is blocked on the host network) | In the demonstration all mail is redirected to one owner-controlled inbox (`MAIL_ALWAYS_TO`), so no real user's address is sent (R019). |
| Have I Been Pwned (range API) | The first 5 characters of the SHA-1 hash of a new password | Rejecting breached passwords | The password and the full hash never leave the system (k-anonymity). Can be switched off in system settings. |
| Microsoft OneDrive | Encrypted backup files (database, uploaded files, application key) | Recovery if the host is lost | Encrypted with AES-256 before they leave the backup service; the passphrase is not stored in OneDrive. The 14 newest files are kept |

No other third party receives personal data in readable form. Dependabot and GitHub Actions see source code only, never production data.

## 4. Backups

One encrypted backup is written whenever the newest is 24 hours old while the stack runs, and the 14 newest are kept. Data deleted from the live system therefore remains in older backups until 14 newer ones have replaced them.

## 5. Rights and requests

- **Access and portability:** every user can download their data as JSON from the Profile page (`POST /profile/export`).
- **Correction:** users edit their own name and photo; administrators correct the other account fields within their scope, and every change is audited.
- **Erasure and objection:** by request to the privacy contact shown in the notice (`PRIVACY_CONTACT_EMAIL`). There is no self-service account deletion: grades and the audit log must stay intact for academic and security accountability, so a platform administrator handles each request, suspending the account and removing data that does not have to be kept.
- **Transparency:** the privacy notice (`GET /privacy-notice`) lists what is collected, why, who can see it and how long it is kept, and links to the export.

## 6. Known limits

- Account, course and academic data have no automatic end date. They are kept while the account or course exists, and suspended accounts are not deleted automatically. A real deployment would need an institutional retention schedule, for example removing records some years after a student leaves.
- Encryption at rest relies on the host's BitLocker full-disk encryption (R009). Only the MFA secret and recovery codes are encrypted inside the database.
- The demonstration database holds seeded test accounts only (`*@margin.test`); no real personal data has been processed.
