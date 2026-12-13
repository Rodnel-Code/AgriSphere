# AgriSphere Integrated Enterprise System

Open [AgriSphere on XAMPP](http://localhost/AgriSphere2%20-%20Copy/public/) with Apache running, or follow the [Vercel deployment guide](docs/vercel.md). The application uses the 27 templates in `resources/stitch`, the compiled Tailwind theme, locally hosted fonts and the JavaScript module in `public/assets`. No Node process is required at runtime.

For first access, sign in with the administrator credentials. If using a temporary password, enter it again as the current password, select a new passphrase, sign in again and save the five recovery codes. Under Administration & Audit → Reference Data, create employee records before users register. Administrators can also provision users directly. Populate products, suppliers and customers before creating orders.

The XAMPP recovery verifier uses AIES_KEY or the private `recovery.key` in C:\xampp\private\AgriSphere2. Keep that key stable. The session endpoint restores unfinished first-login and password-change screens. The bundle endpoint reads multiple resources with each resource's existing access checks.

PHP 8.2+ requires pdo_mysql, mbstring, BCMath, OpenSSL and Argon2id. Use XAMPP MariaDB 10.4 or MySQL 8.0.16+ with InnoDB. Run `composer install` if vendor is missing.

## Installation

1. Start Apache and MySQL in XAMPP. Open [phpMyAdmin](http://localhost/phpmyadmin/), choose Import at server level, select [database.sql](database.sql) and click Import. Use a fresh installation only. The script creates and selects agrisphere and seeds roles, permissions and grants. Use `php bin/migrate.php` as a CLI alternative on a fresh database. Run only one installer. Existing external records are outside the import.
2. Run `php bin/check-runtime.php` and `php bin/check.php` from the project root. Expect 52 tables, 12 roles, 13 permissions and 20 grants. Local defaults are localhost, port 3306, database agrisphere, user root and an empty password. To override, set AIES_DB_HOST, AIES_DB_PORT, AIES_DB, AIES_DB_USER and AIES_DB_PASSWORD in both CLI and web environments. The .env.example file is documentation only. Use restricted credentials outside local development.
3. Set a persistent AIES_KEY of at least 32 random bytes or use the existing private recovery.key. In PowerShell, bootstrap a new installation once and start a loopback HTTP server as follows. Keep the key stable across restarts. For Apache configure the same variables in its local virtual host with public/ as the document root. Use HTTPS and secure cookies for deployment.

```powershell
# Only when a recovery key has not already been configured
$env:AIES_KEY = php -r "echo bin2hex(random_bytes(32));"
[Environment]::SetEnvironmentVariable('AIES_KEY',$env:AIES_KEY,'User')

$env:AIES_ADMIN_EMAIL = Read-Host 'Administrator email'
$env:AIES_ADMIN_PASSWORD = [Net.NetworkCredential]::new('',(Read-Host 'Passphrase of 15+ characters' -AsSecureString)).Password
php bin/admin.php
Remove-Item Env:AIES_ADMIN_PASSWORD, Env:AIES_ADMIN_EMAIL
$env:AIES_SECURE = '0'
$env:AIES_SAMPLE_DATA = '0'
php -S 127.0.0.1:8000 -t public
```

4. Open [options](http://127.0.0.1:8000/index.php?r=options) to check JSON, then [sign in](http://127.0.0.1:8000/) as admin. The bootstrap creates HQ and the administrator. Set AIES_SAMPLE_DATA=0 to keep business tables empty. The original dashboard automatically adds sample records when this flag is unset outside aies_test. For a separate populated test installation, use an empty database named aies_case_test, run the CLI installer, then run `php bin/seed-case-study.php` with AIES_ADMIN_PASSWORD set in place of the admin bootstrap. Configure optional email via bin/setup-gmail.ps1 and AIES_LOGIN_URL.

5. Schedule `php bin/scheduled.php` daily against the same database. It opens upcoming work orders, sends expiry notices, checks reorder points, expires idle sessions and removes old request counters.

## Data model

Each API request uses a serializable InnoDB transaction. Tables use numeric AUTO_INCREMENT keys, foreign keys, unique indexes and checks. PDO preserves fixed-point quantities as decimal strings and decodes JSON logbooks. Timestamps use UTC and calendar dates use the branch timezone. Audit triggers prevent edits and deletion. See [the database map](docs/database-map.md).

Some screens join related documents in PHP and load matching rows before pagination. For large deployments move these reads and dashboard totals into indexed aggregation pipelines and benchmark transaction duration. A 409 can indicate a concurrent write. Refresh affected records before resubmitting.

## Request conventions

Use /index.php?r=RESOURCE and append &id=123 for a record or action target. The default scope is the user's home branch. Append &branch=2 to select a permitted location. A branch_grants row can give view or work access within role permissions. The executive dashboard aggregates permitted summaries across locations when no branch is selected. Ordinary list endpoints return up to 100 rows, use &offset=100 for the next page. For users use &q= and &state= filters. Tickets and operational queues accept &state= where supported.

Every write requires Content-Type application/json and X-AIES 1 as a custom header (header name X-AIES, value 1). Use same-origin requests with the HttpOnly, SameSite=Strict session cookie. Do not enable unrestricted CORS. Send an empty JSON object for actions without fields. Send integer IDs, JSON booleans, positive decimal quantities as strings or integers, calendar dates YYYY-MM-DD and UTC times YYYY-MM-DD HH:MM:SS. Fields with ? below are optional. Responses wrap results in data. Check HTTP status first. Errors include 400 malformed JSON, 401 invalid credentials/session, 403 denied, 404 unavailable, 409 conflict, 422 invalid data and 429 rate limit. Failed sign-in returns a generic message inside data.error.

## Identity routes

| Method and r | Body or behavior |
|---|---|
| GET options | Public branch and nonprivileged role choices |
| POST register | full_name, employee_no, username, work_email, role_id, branch_id, password, confirm. Submits a pending account request for admin review and verification. |
| POST login | identifier (username or work email), password. Response scope is temporary, setup or full. Five failures lock for 15 minutes. |
| POST codes then ack | In setup, codes returns five codes once per issuance. Reissuing replaces the set. Save them, then ack with saved=true. Keep the new session cookie. |
| POST forgot then verify | identifier, then identifier and code as a six-digit string. Repeating forgot replaces the code. Valid for ten minutes. |
| POST recover | identifier and code. Consumes one saved code and starts reset scope. |
| POST password | password, confirm, current (omit current only in reset scope). Successful change signs out all sessions. |
| POST help | submitted_name, employee_no, branch_id, role_id, registered_email?, contact_email (accessible Gmail). |
| POST logout | Ends current session. Inactivity timeout is 30 minutes. |
| GET me, dashboard, notifications | Current identity and permissions, role counters, personal notices |
| POST read_all | Mark personal notifications read |
| POST create_user | Admin supplies employee_no, username, work_email, role_id, branch_id. Emails temporary credential when mail is configured, or returns it once when unconfigured. |
| POST approve, reject | id is registration ID. Approve verifies employee directory match, creates the user account, and sends notification email. Optional reason on review. |
| POST unlock, deactivate, role, resend_account | id is user ID. Role change requires role_id and branch_id. resend_account re-sends approval or re-issues a temporary credential. |
| POST temporary | id is user ID. Supply matching request_id, id_checked=true and identity_verified=true after manual verification. Return value must be handed over privately. |

## Directory CRUD

Use GET for list/detail, POST to create, PATCH with id for partial updates. DELETE with id archives active directory entries and removes branch grants. Historical documents use explicit workflow actions. The selected branch supplies the operating location unless noted.

| Resource | Writable fields |
|---|---|
| branches | code, name, timezone_name |
| employees | employee_no, full_name, branch_id |
| products | sku, name, category, unit, expiry_tracked, serialized, warranty_months |
| suppliers, customers | code, name, email?, phone?, customers also accept delivery_address? |
| branch_grants | user_id, branch_id, access_level (view or work) |
| stock_policies | product_id, reorder_point, target_qty |
| assets | code, name, asset_type (vehicle for scheduling), interval_days, last_service_on?, next_due_on |
| technicians | employee_id |
| skills | name |
| technician_shifts | technician_id, starts_at, ends_at |
| attendance | technician_id, work_date, status (present or absent), checked_in_at? |
| leave_periods | technician_id, starts_at, ends_at, state (approved or cancelled) |
| technician_skills | technician_id, skill_id, valid_from, valid_until?, renewal_on? |

Other GET resources include roles, users, registrations, reset_requests, audit_events, stock, sales_orders, sales_lines, reservations, shipments, sold_units, transfers, stock_movements, purchase_requests, purchase_orders, purchase_lines, receipts, inspections, supplier_returns, complaints, nonconformances, tickets, ticket_history, ticket_skills, warranty_decisions, visits, service_reports and work_orders. Role and branch rules are enforced on the server in app/resources.php and app/auth.php. InnoDB enforces relationships and quantity checks. This design uses application-level row filtering.

## Workflow commands (POST)

| r | Target and payload |
|---|---|
| order | customer_id, product_id, qty, delivery_note?. Confirmation is implicit. Reserves eligible lots by earliest expiry and requests any shortfall. |
| cancel, pack, dispatch, deliver | Sales order id. Dispatch serialized goods with serials array in FEFO allocation order. |
| transfer | destination_id, batch_id, qty. Selected branch is source. |
| send_transfer, receive_transfer | Transfer id. Select source then destination scope respectively. |
| purchase | supplier_id, expected_on and either request_ids array for one SKU or product_id and qty. Returns po_line_id. |
| receive | Warehouse only. po_line_id, qty, batch_no, expiry_on? (required for tracked goods). |
| inspect | Receipt id, packaging_ok, specifications_ok, functionality_ok, result (approved or rejected), rejection_reason required on rejection. Dated goods must have more than 30 days remaining for approval. |
| return | Supplier return id. Warehouse confirms physical return. |
| ticket | customer_id, serial_no, problem, sales_line_id?. Matches recorded sale or opens an exception. |
| warranty | Ticket id, decision (approve or reject), reason?. Rejection continues as non-warranty. |
| requirements | Ready ticket id, estimated_minutes, skill_ids array. |
| GET suggest | Ready ticket id. Searches next 14 days in 15-minute steps. A suggestion does not reserve resources. |
| assign | Ticket id, technician_id, vehicle_id, starts_at. Manager confirms and eligibility is rechecked. |
| unassign, start_visit, report | Visit id. Manager can unassign before starting. Assigned technician starts and reports with work_result and parts_used?. |
| close_ticket | Completed ticket id. Customer service closes. |
| complaint | ticket_id?, customer_id, batch_id, issue |
| nonconformance, close_complaint | Complaint id. Supply details for nonconformance. |
| resolve | Nonconformance id |
| open_work, close_work | Open with asset id. Close with work order id, work_performed and completed_on. |

## Verification and boundaries

Run tests/flows.mjs with Node 22+ only against a new disposable local installation on port 18491 using AIES_DB=aies_test and the matching bootstrap password in the test process. The test creates demo accounts and records, changes credentials and archives a supplier. Never run it on real data.

The initial workflow accepts a single product per order and consolidates whole requests for one product per PO. Parts are recorded as report text. Expired reservations block dispatch and require order cancellation/rebooking. Email delivery depends on PHP mail configuration. The password common-value check is a small local list. Before public deployment, expand the password denylist, review field visibility, configure trusted network rate limits and test concurrent transactions under expected production load. See docs/requirements.md for planning assumptions.
