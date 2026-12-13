# AgriSphere Integrated Enterprise System

Open [AgriSphere on XAMPP](http://localhost/AgriSphere2/public/) with Apache running, or follow the [Vercel deployment guide](docs/vercel.md). The application uses the 27 templates in `resources/stitch`, the compiled Tailwind theme, locally hosted fonts and the JavaScript module in `public/assets`. No Node process is required at runtime.

For first access, sign in with the administrator credentials. If using a temporary password, enter it again as the current password, select a new passphrase, sign in again and save the five recovery codes. Under Administration & Audit → Reference Data, create employee records before users register. Administrators can also provision users directly. Populate products, suppliers and customers before creating orders.

The XAMPP recovery verifier uses AIES_KEY or the private `recovery.key` alongside the default URI file. Keep that key stable. The session endpoint restores unfinished first-login and password-change screens. The bundle endpoint reads multiple resources with each resource's existing access checks.

PHP 8.2 with the native MongoDB extension 2.x, mbstring, BCMath and Argon2id. Use MongoDB Atlas or a replica set with transactions. PHP serves JSON from public/index.php.

## Installation

1. Configure AIES_MONGODB_URI privately for both CLI and Apache. Alternatively store one URI line in the file named by AIES_MONGODB_FILE. The local XAMPP default is C:\xampp\private\AgriSphere2\mongodb.uri outside the web root. Restrict access to the local application and operator. Use the Atlas database user's connection string, URL-encoding special characters in credentials. Set AIES_DB to the target database name (default agrisphere). Configure an independent, persistent AIES_KEY of at least 32 random bytes for code verification. Never commit these values.
2. Run `php bin/check.php` to confirm connectivity. Use `php bin/migrate.php` once on a fresh target with collection and index creation privileges. The initializer creates 51 business collections, request_limits and _counters and seeds permissions and roles. It refuses populated application collections. Database definitions are in database/migrations/mongo.json. The SQL migration and previous planning documents are historical references. There is no automatic import of legacy data.
3. Use a runtime account limited to the application database. Limit audit_events to find and insert privileges when provisioning the runtime account. In the CLI environment set AIES_ADMIN_EMAIL and AIES_ADMIN_PASSWORD, then run `php bin/admin.php` once on a new installation. Remove those two variables afterward. This creates HQ in Asia/Singapore and username admin.
4. Serve only public/ with HTTPS. For isolated local HTTP tests only, set AIES_SECURE=0 and use `php -S 127.0.0.1:8000 -t public`. Start with GET /index.php?r=options. Configure Gmail SMTP via `bin/setup-gmail.ps1` (or `AIES_GMAIL_APP_PASSWORD`) and optionally `AIES_LOGIN_URL` (HTTPS) for account emails. Check `*_MAIL_FAILED` audit events if delivery fails.
5. Schedule `php bin/scheduled.php` daily against the same database. It opens upcoming work orders, sends expiry notices, checks reorder points, expires idle sessions and removes old request counters.

## Data model

MongoDB documents retain numeric IDs to preserve API compatibility. Each request runs in a snapshot transaction. The native driver uses majority writes and per-collection counters. Quantities use fixed-precision decimal strings and BCMath. Dates are ISO calendar strings and timestamps are UTC text. The store validates required fields and reference IDs. Unique indexes protect identifiers. Mutations of audit records are denied by the application. Refer to the Atlas permission guidance above for enforcement outside PHP.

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

Other GET resources include roles, users, registrations, reset_requests, audit_events, stock, sales_orders, sales_lines, reservations, shipments, sold_units, transfers, stock_movements, purchase_requests, purchase_orders, purchase_lines, receipts, inspections, supplier_returns, complaints, nonconformances, tickets, ticket_history, ticket_skills, warranty_decisions, visits, service_reports and work_orders. Role and branch rules are enforced on the server in app/resources.php and app/auth.php. MongoStore checks linked records and quantity rules. This design uses application-level row filtering.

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
