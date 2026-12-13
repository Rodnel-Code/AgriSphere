# AIES | Project Folder Architecture

AgriSphere2 is a modular PHP 8.2 + MongoDB application with a single HTTP entry point (`public/index.php`), Stitch HTML templates (`resources/stitch/`), compiled Tailwind CSS (`public/assets/theme.css`), and a vanilla ES module frontend (`public/assets/app.js`).

```text
AgriSphere2/
├── public/                          Apache document root
│   ├── index.php                    Single HTTP entry point & JSON API router
│   ├── .htaccess                    Apache rewrite / security rules
│   └── assets/                      Built CSS (theme.css, app.css), app.js & local fonts
├── config/
│   └── database.php                 MongoDB connection & private secret loader
├── app/
│   ├── MongoStore.php               MongoDB driver wrapper, transactions, schema & bulkInsert
│   ├── core.php                     Validation, permissions, audit & alert helpers
│   ├── auth.php                     Identity, sessions, registration & recovery
│   ├── mail.php                     PHPMailer Gmail SMTP & local test mail transport
│   ├── resources.php                Read endpoints, dashboard KPIs & directory CRUD
│   ├── operations.php               Orders, FEFO stock, transfers & procurement
│   └── service.php                  Repairs, dispatch, scheduling, quality, assets & seeding
├── resources/
│   ├── home.html                    SPA shell
│   ├── tailwind.cjs                 Tailwind configuration
│   └── stitch/                      26 Stitch HTML screen templates (01–10)
├── database/
│   └── migrations/
│       ├── mongo.json               MongoDB collections, fields, refs, indexes & roles
│       └── 001_initial.sql          Historical SQL reference
├── bin/
│   ├── check.php                    MongoDB connectivity & collection check
│   ├── migrate.php                  One-time MongoDB collection, index & role initializer
│   ├── admin.php                    Initial HQ & admin bootstrap
│   ├── scheduled.php                Daily maintenance, expiry & session cleanup job
│   ├── seed-case-study.php          Repeatable test-DB case study seeder (with backup)
│   └── setup-gmail.ps1              Private Gmail app password setup
├── tests/
│   ├── flows.mjs                    End-to-end API workflow tests
│   └── navigation.cjs               Playwright UI navigation & permission tests
├── docs/                            requirements.md, architecture.md, release-checklist.md, schema.sql
├── vendor/                          Composer dependencies (PHPMailer)
├── .htaccess
├── .gitignore
├── composer.json
├── composer.lock
└── README.md
```

For XAMPP, use a local virtual host pointing to AgriSphere2/public. Prevent access through the parent htdocs URL to private directories, environment files and SQL. Keep real credentials outside version control. Run scheduled tasks via CLI using Windows Task Scheduler. Use a transactional mail provider or SMTP for SCR-01A. Assisted temporary credentials are handed over manually.

## Module boundaries

For example, Inventory/Http/TransferController.php validates the request shape, Inventory/Policies/TransferPolicy.php checks authority, Inventory/Services/TransferService.php owns the transaction, and Inventory/Repositories/StockRepository.php performs parameterized queries. Dashboard queries reuse the same scope and filters as module lists. JavaScript may preview eligibility. The server makes the final decision.

Start with [schema.sql](schema.sql) as the baseline for an empty database. It does not create or select a database, seed users or install jobs. Use an explicit migration history for later changes. See [requirements.md](requirements.md) for role grants and screen mappings.

## Relational model and invariants

- One employee has at most one user account. The current role and home branch live on users. Additional branch_grants narrow access to view or work within role limits. Use role_permissions for actions such as receive, inspect, transfer.dispatch and transfer.receive. Seed operational, management and system admin roles separately. Do not infer privileges from job titles.
- One sales order has many lines. Each line may reserve multiple receipt/location balances. A reservation belongs to a sales line or transfer. Split quantities into separate reservations when individual lots move. One shipment groups items from the same order. Each serialized sale traces through one shipment item to the source batch.
- One request can be split between PO lines and one line can consolidate multiple requests through request_allocations. Enforce matching product, destination and quantity limits. Multiple receipts per PO line support partial delivery. A batch is identified by supplier, product and batch number. Reject inconsistent expiry dates for the same batch. Receipt quality protects separate deliveries of the same lot.
- Each receipt has one balance per location. Quantities use DECIMAL(16,3) in the product base unit. Require integer units for serialized equipment. on_hand includes physical held or blocked stock. reserved is a maintained subtotal of active reservations. Reconcile ledger inflows less outflows against on_hand. Reservation changes affect availability only. Unique movement event keys make repeated dispatch and receipt submissions safe when reused consistently.
- A complaint identifies its supplier through its batch. A nonconformance originates from one complaint or inspection. Require matching references across ticket, customer, serial, sales line and batch. A warranty decision records a coverage exception, independent of subsequent repair status.
- One ticket may have multiple visits. Each visit has at most one service report. Compute suggestions from technician_shifts minus approved leave and bookings, valid skills, estimated duration, branch and eligible vehicle availability. Prefer earliest fit, then stable IDs. A suggestion does not hold a slot. Recheck on confirmation. Require an estimated duration before suggesting times.
- Store UTC instants and branch-local calendar dates. Derive expiry, warranty and maintenance flags at read time. Scheduled reminders supplement transaction checks. Store workflow states as short codes and enforce allowed transitions in domain services. Keep audit_events append-only for application accounts. Use archive flags instead of deleting historical references.

## Transaction and acceptance checks for implementation

| Scenario | Expected result |
|---|---|
| Two orders compete for 100 kg, each requests 70 kg | Lock the branch/product policy row then eligible balances in stable order. Reserve 100 kg total and raise 40 kg uncovered demand. |
| A transfer confirmation is retried | Lock transfer and balances, verify destination and dispatched state. Exactly one credit. |
| Two receipts against the same PO line | Lock line and check outstanding quantity. Held stock contributes zero available units. Reject excess intake. |
| New dated stock has 30 days left | Cannot pass. An already approved lot with 30 days left remains eligible and triggers an alert. |
| A manager rejects an exception | Preserve decision and route to non-warranty scheduling. |
| Two managers accept the same suggestion | Lock technician and vehicle rows, recheck overlaps and eligibility. Only one conflicting visit commits. |
| An HR change or overdue vehicle affects an existing visit | Flag for review and prevent dispatch until eligible. |
| Closing maintenance twice | One completion and a single next-due calculation. |
| A user opens another branch or role URL directly | Deny outside scope. Recheck privileges on every change. |
| Fifth login failure, code reuse, last admin demotion | Lock for 15 minutes unless admin unlocks, reject reused codes, preserve an active administrator. |

Commit related state changes, audit records and notifications together. Roll back the whole operation on failure. SQL enforces keys, uniqueness and selected checks. Cross-table rules, workflows and concurrency checks above require implementation and tests.
