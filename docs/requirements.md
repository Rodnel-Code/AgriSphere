# AgriSphere Integrated Enterprise System | Functional specification

Basis • [AgriSphere Editorial Dashboard](https://stitch.withgoogle.com/projects/2360373283256227812), 26 desktop designs, and 4.5 NI.docx, objectives SO-001–007, features F-001–008 and proposed swimlane. No separate screenshots accompanied the request. Screen references below come from the exported Stitch markup. The designs describe intended behavior, not working integrations. Sample names, dates, quantities, branch counts, notification badges and identifiers are illustrative.

Use the document for business rules and Stitch for controls. This describes the full target. The academic prototype may deliver a subset, with simulations explicitly identified. See [relational definitions](../database.sql) and [project layout](architecture.md). Proposed actions fill gaps where a workflow cannot finish with the visible controls alone.

## Entry, recovery and account lifecycle • F-008

| Screen | User journey and required behavior | Records |
|---|---|---|
| SCR-01 Login | Validate username or work email and password, allow password visibility toggle. Count failures, lock on five. Deny pending, locked, rejected and deactivated accounts. Resolve role and authorized branches on the server. A temporary credential leads only to 01B. First regular login leads to 01F, subsequent logins to 03. Forgot password opens 01A and Request an account opens 02. | users, employees, roles, branch_grants, credentials, user_sessions, audit_events |
| SCR-02 Registration | Collect full name, employee ID, work email, username, password, confirmation, requested role and branch. Username 4–30 characters without spaces or @. Enforce one account per employee and unique email and username. Match against employee directory, submit pending for admin review, return to login. Ten operational roles are requestable. Management and admin require SCR-10. | employees, users, registrations, roles, branches |
| SCR-01A Password Help | Enter username/email, send six-digit code to registered work email, continue to 01C. Offer recovery code, email access help and return to login. Use neutral responses. | users, credentials |
| SCR-01C Enter Code | Require six digits including leading zeros. Verify within ten minutes, reject expired or used codes. Resend invalidates prior code. Limit attempts and sends. Success consumes code and starts a short reset-only session for 01B. Back to 01A. | credentials, user_sessions |
| SCR-01D Recovery Code | Enter username and one 16-character code. Normalize display hyphens, verify and consume once atomically. Continue to 01B with reset-only access or return to 01A. | credentials, user_sessions |
| SCR-01E Email Access Help | Submit full name, employee ID, branch, role, optional registered email and required accessible Gmail. Queue the submitted values for review in 10 even when matching requires manual intervention. Provide acknowledgment and return to help/login. | reset_requests, users, employees |
| SCR-01B Set New Password | Support temporary, reset and signed-in menu contexts. Require current credential for temporary/menu changes, verified reset session for recovery. Require matching confirmation and a different new password with at least 15 characters, allow spaces, reject common passwords. Apply same policy at registration. Revoke outstanding reset credentials and sessions after saving, return to login. | users, credentials, user_sessions |
| SCR-01F First Login | Display five single-use codes of 16 characters each once. Support copy and text download. Require “I saved my codes” before dashboard. Back to Login ends session. If setup is abandoned, invalidate the unconfirmed set and issue a fresh set on next login. | credentials, users.codes_saved_at |

The state preview buttons on 01 are design aids. Production account states come from stored records. Never persist plaintext passwords, codes, confirmation values or raw session tokens. Store password hashes and one-way verifiers, including a server-keyed verifier for short codes. Do not include secrets in logs or notifications.

## SCR-03 • Dashboard, navigation and permissions

Every authenticated screen shows current identity, branch scope, permitted navigation and inactivity countdown. Expire server sessions after 30 idle minutes, log out explicitly, and route password changes to 01B. Derive module count from distinct permitted destinations including the dashboard. Bell opens permitted notifications only. Count unread rows, mark all read for current user, and link to authorized records. Recheck role, action, ownership and branch for every request, including direct links. Work access is limited to tasks below. View grants never allow mutation.

Each queue opens its destination with the same predicate, scope and reporting date as its count. Use distinct record IDs after joining line items. Refresh on committed changes. Each row below represents one dashboard design. Warehouse staff and supervisor share a design.

| Role | Cards, data and destinations | Access boundary |
|---|---|---|
| Warehouse staff / supervisor | 04 orders requiring pick/pack or dispatch, separate shortage flags, dispatched inbound transfers awaiting receipt. 08 approved stock within 30 days and held deliveries. 07 open inbound POs. | Fulfillment, transfers, receiving and batch lookup. Inspectors decide quality. PO terms read-only. |
| Sales representative | 04 open orders split by reserved and awaiting confirmation. Available stock for selected product and permitted locations. | Create, confirm and cancel eligible orders, read stock. No warehouse dispatch. |
| Procurement officer | 04 products below reorder threshold by branch. 07 open requests to consolidate, open and partially received POs, linked supplier issues. | Stock read, requests and PO work. |
| Quality inspector | 08 held receipts, rejected receipts awaiting return and nonconformances. 07 POs due this week. | Quality decisions, PO lookup only. |
| Customer service representative | 05 nonclosed tickets including completed awaiting closure. 08 open complaints. 04 recent sales and serial lookup. | Intake, tracking, complaints and final closure. Sales read-only. |
| Field technician | 05 own assigned or in-progress repairs. 06 own upcoming visits by customer/time, vehicle eligibility and report action. | Own assignments and reports only. |
| HR personnel | 06 present technicians today / active roster, approved leave covering today, qualifications renewing this month. | Maintain HR records, view schedules. |
| Branch manager | 05 pending exceptions. 06 ready tickets without active assignments. 09 overdue assets. | Decide exceptions, schedule, oversee maintenance, read branch orders and stock. |
| Maintenance personnel | 09 due and overdue assets, open work orders. | Maintain assigned branch assets, close work orders. |
| Authorized management | All-branch active orders plus pending transfers, distinct held/near-expiry/rejected or expired batches and audit event count. | Read summaries 04–09 and audit tab only in 10. No HR private details or writes. |
| System administrator | 10 pending registrations, pending assisted resets, audit events including login attempts. | Administer users, reference data and audit access. Read operational modules 04–09. |

Dashboard sources are the operational tables below plus notifications, role_permissions and branch_grants. Proposed defaults are branch-local today, Monday–Sunday weeks, rolling 30 days for recent sales, and all retained audit events. Never sum unlike units or products into a single stock figure. Example notification text mentions 36 days while 08 says 30. Use 30 pending confirmation.

## SCR-04 • Orders & Stock and Transfers • F-001, F-006

1. Select location and product. Join stock_balances → receipts → batches → products. Show available, reserved, held, expired and recommended batch. Available equals approved, unexpired on hand less active reservations. Show held and expired separately without double counting. Exclude rejected and in-transit units. Sort eligible lots by earliest expiry, undated last, then receipt time and ID. Split across eligible lots when needed.
2. Capture customer, product, positive quantity in product units, fulfillment branch and optional delivery instructions. Create & Check Stock records sales_orders and sales_lines. Recheck availability under lock. Confirm before allocating. Show order code, customer, item, quantity, FEFO lot, shortage, status and permitted actions. View SCR-07 opens the related request with a limited status view for sales.
3. Record reservations and generate purchase_requests for unmet quantities. Recheck pending orders after inspection release or transfer receipt. Avoid duplicate requests on refresh. Pick/Pack builds shipments and shipment_items. Revalidate eligibility at dispatch, debit stock once, consume reservations, create delivery note and record serialized sales in sold_units. Capture delivery confirmation. Cancel before dispatch releases reservations and reconciles open demand. A placed PO needs procurement review.
4. Request Transfer selects distinct source and destination, product, eligible batch and quantity. Validate at source, reserve, show route, code, quantity and status. Requested → dispatched → received. Source dispatch debits stock. Destination Confirm Receipt credits once against original receipt lineage. An expired lot remains blocked even if it expires in transit. Record stock_movements at both ends.
5. Sales lookup joins sold_units through shipment_items and reservations to the original order line, customer, batch, sale date and warranty end. Capture serial numbers at fulfillment for serialized items. No serial input or delivery confirmation screen is supplied.

## SCR-05 • Repair & Warranty • F-002

- Intake requires customer, serial and problem. Optionally link sale and verify ownership, serial and warranty dates. Show result before submission. Missing or conflicting sales stay unverified. Route exceptions to branch manager. Record approve/reject, manager, reason and time. A valid warranty proceeds directly to scheduling.
- Filter tickets by all, intake, pending approval, ready for assignment, assigned, in repair, completed and closed. Show ticket code, unit, issue, coverage and actions. Assign Tech opens 06 with ticket context. Raise SCR-08 creates a linked complaint after selecting affected batch. Service report completes work. CSR confirms customer follow-up and closes ticket. Retain ticket_history, warranty_decisions and reports.
- Sources include tickets, customers, sold_units, sales_lines, warranty_decisions, ticket_history, visits, service_reports and complaints.

## SCR-06 • Technician Scheduling • F-003

- Assignment opens a ready ticket. Enter expected duration and required skills. Suggest the earliest eligible interval within technician_shifts and an available vehicle for manager confirmation. If none exists, show blockers and allow another date. Display attendance, approved leave, schedule overlaps, valid qualifications and vehicle status per technician. Show block reason and link maintenance warnings to 09 when permitted. Recheck before Assign and dispatch. Reject overlapping visits for technician or vehicle, approved leave, missing or expired qualifications and overdue vehicles. Use half-open time intervals so adjacent visits are legal. Flag affected bookings after later HR or maintenance changes for manager reassignment.
- HR Records selects technician, effective date or leave interval, attendance/leave and skill with validity and renewal dates. Save HR Record updates the relevant dated records. Preserve history. My Visits lists own scheduled jobs. Confirm dispatch, start repair, select assigned ticket, enter optional parts and required work/result, submit once and show completed ticket in 05.
- Sources include employees, technicians, attendance, leave_periods, skills, technician_skills, ticket_skills, visits, assets, tickets, service_reports and optional report_parts. Free-text parts do not automatically deduct inventory.

## SCR-07 • Procurement & Receiving • F-004

- Generate requests from order shortfalls and stock_policies. Group compatible demand by SKU and location, subtract outstanding coverage and avoid duplicating an order shortage as reorder demand. Show request ID, originating order/customer, quantity and status. Consolidate selected requests into PO lines with traceable quantities in request_allocations.
- Use selected requests to supply the product or choose a product for a standalone order. Save Purchase Order requires supplier, product, positive quantity, destination and expected date. Show PO, supplier, items, expected date and open/partially received/received state. Compare cumulative receipts per line with ordered quantity and block excess by default.
- Only warehouse staff and supervisors may receive. Receive Delivery selects PO and line, batch number, quantity, expiry when applicable and location. Derive supplier and product from PO. Save receipts on hold with stock_balances and inbound stock_movements. Notify inspectors. A physical receipt counts toward delivery progress even while unavailable for sale.
- Sources include purchase_requests, purchase_orders, purchase_lines, request_allocations, suppliers, batches, receipts and stock_policies.

## SCR-08 • Quality, Batch & Complaints • F-005, F-006

- Show batch, supplier, expiry, quality state and near-expiry alert. Inspect a specific held receipt. Record packaging, specifications/lab certificate, expiry validity and functionality/moisture checks. Block approval of expiry-tracked receipts with 30 days or less remaining. Pass releases eligible stock to 04 and rechecks shortages. Reject requires reason, blocks issue, opens nonconformance and supplier return. Confirm physical return separately before debiting held stock.
- Monitor expiry independently of quality. Block expired inventory on every allocation and issue, invalidate affected picks and alert warehouse. Proposed date rule allows issue through the printed date. Count near-expiry positive approved stock from today through day 30 inclusive.
- Complaint log displays complaint ID, optional repair reference, issue, batch and supplier. Record customer and batch, derive supplier, raise nonconformance if needed, track resolution and close complaint separately from repair.
- Sources include batches, receipts, inspections, stock_balances, supplier_returns, complaints, nonconformances and tickets.

## SCR-09 • Asset Maintenance • F-007

Display asset code/name, interval days, last/next dates and OK, due or overdue. Generate one work order per asset and due date. Alert when due and block overdue vehicles in 06. Select open order, require work performed and completion date. Close once, append service history, recalculate next date from completion plus interval and reassess vehicle status. Use assets and work_orders. Proposed due window is seven days, overdue begins the day after due date.

## SCR-10 • Administration & Audit • F-008

- User Management searches name, username or employee ID and filters pending, active, locked or deactivated. Include rejected records in All. Show employee, role, branch, state and available actions. Verify employee and role, approve or reject registration. Create User provisions internal accounts including privileged roles. Change Role updates permissions and branch scope. Deactivate or change access invalidates sessions. Protect the last active administrator against removal or demotion under concurrency.
- Issue Temp Pwd opens reset_requests with employee details, work email, branch, role and proposed Gmail. Require company ID and identity checks, match the user and record reviewer. Generate a one-time temporary credential valid 24 hours. Display once with Copy for manual handoff after verification. Force 01B at next login. Record issuance without the secret.
- Reference Data shows counts from branches, products, customers and suppliers. Audit Log presents audit_events by timestamp, actor and role at event time, action, screen and record. Capture successes, failures, decisions and changes with safe detail. Provide read-only history and preserve labels after role changes.

## Confirmed decisions

The following choices were confirmed during design review.

| Missing or ambiguous action | Confirmed behavior |
|---|---|
| Create & Check Stock vs awaiting confirmation | Reserve available stock and request only the shortfall. |
| PO product and Receive Batch | Selected requests populate product, standalone picker allowed. Warehouse receives, procurement edits PO. |
| Transfer Dispatch | Source warehouse staff or supervisor dispatches, destination warehouse confirms. |
| Warranty Reject | Continue as non-warranty repair per swimlane. |
| Assign | System suggests an eligible slot and vehicle. Manager confirms before booking. |
| Approval within 30 days | Require more than 30 days at intake for dated products. Previously approved lots remain usable through expiry. |
| Locked account | Automatic 15-minute lock or admin unlock after five failed logins. |
| Reference cards and temporary credential handoff | Open editable admin directories with archive. Manual handoff after identity checks. |

## Additional design proposals

Assume full dispatch after order confirmation unless split delivery is approved.  Add confirmation, serial capture, delivery confirmation, return confirmation, schedule inputs, skill dates, asset registration and complaint creation to the relevant workflows.
