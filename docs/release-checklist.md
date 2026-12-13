# AgriSphere local acceptance and deployment checklist

Record the build, tester, date, browser and pass/fail evidence for each group. Use fictitious data and a test mailbox. Keep passwords, recovery codes and cookies out of screenshots. This checklist includes manual work beyond the automated tests.

## 1. Isolated local installation

- [ ] Install PHP 8.2 with mongodb 2.x, BCMath, mbstring and Argon2id, Chrome and Node 22+. Run `php -m` and `php -r "print_r(password_algos());"`. Use a MongoDB replica set with transactions or a dedicated disposable Atlas project.
- [ ] From the project root prepare an **empty disposable** database. Set AIES_MONGODB_URI explicitly in both shells. An unset value falls back to the configured private Atlas file. Do not run fixtures against your normal database.
- [ ] Example for an already initialized local replica set called aies on port 37149. Use the same environment in the server and test shells. Generate a separate test passphrase and stable key, then substitute them below locally.

```powershell
$env:AIES_MONGODB_URI='mongodb://127.0.0.1:37149/?replicaSet=aies'
$env:AIES_DB='aies_test'
$env:AIES_ADMIN_EMAIL='admin@example.test'
$env:AIES_ADMIN_PASSWORD='<unique disposable passphrase of 15+ characters>'
$env:AIES_KEY='<random test secret at least 32 bytes>'
$env:AIES_SECURE='0'
```

- [ ] Run `php bin/migrate.php` once, then `php bin/check.php` and confirm zero missing collections. Run `php bin/admin.php` once. Confirm that port 18491 is free. Start `php -S 127.0.0.1:18491 -t public` in the first shell.
- [ ] In the second shell run `node tests/flows.mjs` **once per fresh installation**. It creates and changes records. Expect 185 HTTP checks. Run `npm install --no-save --package-lock=false playwright`, then `node tests/navigation.cjs` using the same fixtures. The browser runner expects Chrome. Run `php bin/scheduled.php` twice and check for duplicate notifications and work orders.
- [ ] For manual checks open http://127.0.0.1:18491/. Use separate browser profiles per role. The fixture usernames are admin and staff_ followed by the role code from tests/navigation.cjs. Sales has an extra x appended to its test password after recovery. Use new unique records for repeat testing.

## 2. Identity and navigation

- [ ] Open a fresh browser. Confirm login appears. Follow Request an account, Forgot password, Use recovery code, Email access help and each Back link. Confirm dashboard content requires sign-in.
- [ ] In Admin → Reference Data add an employee. Register using its employee number, matching branch, work email, username and role. Check required fields, duplicate ID, duplicate email, weak password and confirmation mismatch. Pending users must wait for approval.
- [ ] Approve one request and reject another. Verify rejected users cannot sign in. Create a user directly and privately hand over the temporary password. Verify mandatory password change, sign-in again, copy/download five recovery codes, acknowledge and open the correct dashboard.
- [ ] Enter five incorrect passwords for a test account. Verify lockout, administrator unlock, and separately automatic unlock after 15 minutes. Confirm successful login resets the count.
- [ ] Request email reset against a configured test mail transport. Check receipt, resend, invalid code, ten-minute expiry, successful reset and old-password rejection. Test a single-use recovery code and confirm reuse fails. Submit email-access help and check employee, branch, role and email values in the admin queue. Verify both identity checks are required, then issue the 24-hour temporary password and complete the change.
- [ ] For sales, warehouse, supervisor, procurement, quality, CSR, technician, HR, manager, maintenance, management and admin, visit every sidebar link and dashboard card. Verify correct destination, counts, tabs and return to dashboard. Repeat using mobile Menu. Management should see summaries and audit only. Test notifications, mark all read, branch selection, password change, refresh, logout and browser Back. Wait 30 minutes without activity and confirm login appears.
- [ ] Verify a branch change requires a grant and that read-only users have no write controls. Verify role changes or deactivation end existing sessions. Check protection of the last active administrator.

## 3. Transaction acceptance

- [ ] **SCR-10** Add two branches, employees, customers, suppliers and products. Edit and archive unused records. Search by name and employee ID and combine status filters. Verify audit timestamps, actors and affected records after each action.
- [ ] **SCR-04** Create a confirmed order for 10 units with only 4 approved. Verify 4 reserved and a request for 6. Try a second order and verify no double allocation. Cancel an undelivered order and check release. Confirm location and product selectors change stock totals.
- [ ] **SCR-07** Set a reorder point and target. Consolidate compatible requests and create a standalone PO. Reject mixed products or missing supplier/date. Receive part, then remainder as warehouse staff. Confirm excess quantities are rejected and the held balance is unavailable.
- [ ] **SCR-08** Review held receipts. Confirm approval requires all checks and tracked expiry beyond 30 days. Reject with a reason, review nonconformance and physically return stock. Release a valid lot, verify shortage allocation and earliest-expiring eligible lot selection. Confirm expired stock remains blocked.
- [ ] **SCR-04** Pick/pack, dispatch and deliver. For serialized products require one unique serial per unit. Verify stock movement once and subsequent sales lookup. Request a transfer, dispatch at source, confirm destination stock increases only upon receipt. Repeat confirmation and verify no double credit.
- [ ] **SCR-05** Submit a valid serial, a missing record and an expired warranty. Check customer matching, filters and ticket history. Approve one exception and reject another. Rejection must continue as non-warranty service. Raise a linked complaint.
- [ ] **SCR-08** Add a standalone complaint. Check supplier and affected batch. Raise and resolve a nonconformance, then close the complaint independently of the ticket.
- [ ] **SCR-06** Add technician, shifts, attendance, approved leave and qualifications. Verify absent, unqualified, overlapping or on-leave candidates are excluded. Select a ready ticket and duration, review a suggested slot and vehicle, confirm assignment and check My Visits. Verify only the assigned technician can start and report. Record parts and work result. CSR closes completed ticket.
- [ ] **SCR-09** Create vehicle and equipment assets. Verify due and overdue flags, blocked overdue vehicles, manual and scheduled work orders. Close with work and date. Confirm recalculated date and vehicle eligibility.
- [ ] Try blank forms, empty lists, delayed responses and disconnected service. Verify clear messages, no hidden duplicate writes and correct results after reload. Test two operators competing for stock or a visit. Repeat on narrow and desktop layouts. Check date boundaries in branch time and UTC visit displays.

## 4. Deployment and rollback

- [ ] Freeze the reviewed build. Save the previous release, take a database backup and restore it in staging. Record recovery time and data checks. Resolve failed acceptance tests before cutover.
- [ ] Install the PHP requirements on the host. Serve only the public directory through HTTPS. Include app, resources, database, config and bin outside the web root. Preserve local font licenses. Do not publish the project directory, private files, test fixtures or development server.
- [ ] Configure AIES_MONGODB_URI, AIES_DB and AIES_KEY for the web service and scheduled CLI process. Keep the recovery key stable across releases. Use separate migration and runtime accounts with only necessary database permissions. Rotate previously shared credentials. Restrict network access to deployment hosts. Remove AIES_SECURE=0 and disable displayed PHP errors.
- [ ] Run `php bin/check.php`. For a **new** database only, run the initializer and bootstrap administrator once as described in README.md. Skip both on the existing initialized Atlas installation. Clear bootstrap variables and securely remove any consumed temporary-password file. No SQL migration is needed.
- [ ] Configure PHP mail and verify delivery with a controlled mailbox. Schedule `php bin/scheduled.php` daily with nonoverlapping runs. Capture failures privately. Verify HTTPS sign-in, redirects, mobile menu, session expiry, dashboard, a permitted read, and audit logging using designated acceptance accounts.
- [ ] Monitor errors, mail failures, transaction conflicts and scheduled jobs. If a release fails, stop writes and jobs, restore the compatible previous application, reconcile new writes before any database restoration, repeat smoke tests and resume jobs.
