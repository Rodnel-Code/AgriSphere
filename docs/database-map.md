# AgriSphere database map

All 52 application collections map to the same table and field names. Each table has an unsigned BIGINT auto-increment primary key named id. The internal document identifier and counter collection are replaced by this key. The [installer](../database.sql) defines types, nullability, indexes, constraints and the initial role grants. The PHP field allowlist lives in database/columns.json.

## Queries

| PHP entry point | PDO implementation |
| --- | --- |
| many, one, must | SELECT with explicit projections, equality, ranges, OR groups, IN lists, NULL checks, ordering and pagination |
| add, addMany | INSERT with bound values and lastInsertId per row |
| change, modify | UPDATE by ID or validated filter with matched row counts |
| removeRows | DELETE limited to grants, ticket skills and expired request counters |
| totalQty | SUM over filtered DECIMAL values |

The API, scheduled job and seeders share app/SqlStore.php. Authentication uses case-insensitive identifiers. The transaction wraps both workflow changes and audit writes. The SQL schema adds a foreign key for tickets.assigned_technician_id to technicians.id. Sample transfers use the dispatched state expected by the receiving workflow.

## Tables

Each relationship points to the referenced table's id. The final column lists PHP modules with direct table references. Generic CRUD and resource queries also use table names selected at runtime.

| Table | Columns besides id | Foreign keys | Direct references |
| --- | --- | --- | --- |
| branches | code, name, timezone_name, active | — | app/auth.php, app/operations.php, app/resources.php, app/service.php, bin/scheduled.php, bin/seed-case-study.php, public/index.php, bin/admin.php, app/mail.php |
| roles | code, name, privileged | — | app/auth.php, app/resources.php, bin/check.php, bin/seed-case-study.php, public/index.php, bin/admin.php, app/mail.php |
| permissions | code | — | app/auth.php, app/core.php, app/resources.php, bin/check.php, bin/seed-case-study.php |
| role_permissions | role_id, permission_id | role_id → roles, permission_id → permissions | app/auth.php, app/core.php, app/resources.php, bin/check.php, bin/seed-case-study.php |
| employees | employee_no, full_name, branch_id, active | branch_id → branches | app/auth.php, app/resources.php, app/service.php, bin/seed-case-study.php, bin/admin.php, app/mail.php |
| users | employee_id, username, work_email, password_hash, role_id, branch_id, state, failed_attempts, locked_until, last_login_at, codes_saved_at, created_at | employee_id → employees, role_id → roles, branch_id → branches | app/auth.php, app/core.php, app/resources.php, bin/seed-case-study.php, bin/admin.php, app/mail.php |
| branch_grants | user_id, branch_id, access_level | user_id → users, branch_id → branches | app/auth.php, app/resources.php |
| registrations | user_id, submitted_name, employee_no, username, work_email, password_hash, requested_role_id, requested_branch_id, submitted_at, state, decided_by, decided_at, reason | user_id → users, requested_role_id → roles, requested_branch_id → branches, decided_by → users | app/auth.php, app/resources.php |
| user_sessions | user_id, token_digest, scope, started_at, last_activity, expires_at, ended_at | user_id → users | app/auth.php, bin/scheduled.php |
| reset_requests | user_id, submitted_name, employee_no, branch_id, role_id, registered_email, contact_email, state, requested_at, id_checked, identity_verified, reviewed_by, reviewed_at | user_id → users, branch_id → branches, role_id → roles, reviewed_by → users | app/auth.php, app/resources.php |
| credentials | user_id, kind, secret_hash, request_id, issued_by, issued_at, expires_at, consumed_at, revoked_at, attempts | user_id → users, request_id → reset_requests, issued_by → users | app/auth.php, app/resources.php |
| audit_events | occurred_at, actor_id, actor_label, role_label, branch_id, action_code, screen, entity_type, record_key, outcome, details | actor_id → users, branch_id → branches | app/core.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| notifications | user_id, branch_id, title, message, screen, tab_name, record_key, created_at, read_at | user_id → users, branch_id → branches | app/core.php, app/resources.php, bin/scheduled.php |
| customers | code, name, email, phone, delivery_address, active | — | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| suppliers | code, name, email, phone, active | — | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| products | sku, name, category, unit, expiry_tracked, serialized, warranty_months, active | — | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| stock_policies | branch_id, product_id, reorder_point, target_qty | branch_id → branches, product_id → products | app/operations.php, app/resources.php, bin/scheduled.php |
| sales_orders | code, customer_id, branch_id, delivery_note, state, created_by, created_at, confirmed_at, cancelled_at | customer_id → customers, branch_id → branches, created_by → users | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| sales_lines | order_id, product_id, qty | order_id → sales_orders, product_id → products | app/operations.php, app/resources.php, app/service.php |
| purchase_requests | code, branch_id, product_id, sales_line_id, reason, qty, state, created_at | branch_id → branches, product_id → products, sales_line_id → sales_lines | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| purchase_orders | code, supplier_id, branch_id, expected_on, state, created_by, created_at | supplier_id → suppliers, branch_id → branches, created_by → users | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| purchase_lines | po_id, product_id, qty | po_id → purchase_orders, product_id → products | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| request_allocations | request_id, po_line_id, qty | request_id → purchase_requests, po_line_id → purchase_lines | app/operations.php |
| batches | batch_no, product_id, supplier_id, expiry_on | product_id → products, supplier_id → suppliers | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| receipts | code, po_line_id, batch_id, branch_id, qty, received_by, received_at, quality_state | po_line_id → purchase_lines, batch_id → batches, branch_id → branches, received_by → users | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| inspections | receipt_id, inspector_id, packaging_ok, specifications_ok, expiry_ok, functionality_ok, result, rejection_reason, inspected_at | receipt_id → receipts, inspector_id → users | app/operations.php, app/resources.php |
| stock_balances | receipt_id, branch_id, on_hand, reserved | receipt_id → receipts, branch_id → branches | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| transfers | code, source_id, destination_id, product_id, batch_id, qty, state, requested_by, requested_at, dispatched_by, dispatched_at, received_by, received_at | source_id → branches, destination_id → branches, product_id → products, batch_id → batches, requested_by → users, dispatched_by → users, received_by → users | app/operations.php, app/resources.php, app/service.php, bin/seed-case-study.php |
| reservations | balance_id, sales_line_id, transfer_id, qty, state, reserved_at, released_at | balance_id → stock_balances, sales_line_id → sales_lines, transfer_id → transfers | app/operations.php, app/resources.php, app/service.php |
| shipments | code, order_id, state, delivery_note, packed_by, packed_at, dispatched_by, dispatched_at, delivered_at | order_id → sales_orders, packed_by → users, dispatched_by → users | app/operations.php, app/resources.php |
| shipment_items | shipment_id, reservation_id, qty | shipment_id → shipments, reservation_id → reservations | app/operations.php, app/resources.php |
| supplier_returns | receipt_id, inspection_id, qty, state, opened_at, returned_at, handled_by | receipt_id → receipts, inspection_id → inspections, handled_by → users | app/operations.php, app/resources.php |
| stock_movements | balance_id, event_type, qty, direction, reservation_id, shipment_item_id, transfer_id, return_id, actor_id, occurred_at, event_key | balance_id → stock_balances, reservation_id → reservations, shipment_item_id → shipment_items, transfer_id → transfers, return_id → supplier_returns, actor_id → users | app/operations.php, app/resources.php, app/service.php |
| sold_units | serial_no, shipment_item_id, sold_on, warranty_until, lastMaintenanceDate, nextMaintenanceDue, maintenance_logbook | shipment_item_id → shipment_items | app/operations.php, app/resources.php, app/service.php |
| tickets | estimated_minutes, code, branch_id, customer_id, serial_no, unit_id, sales_line_id, problem, service_type, equipment_model, equipment_category, urgent, msu_unit, scheduled_date, assigned_technician_id, resolution_notes, parts_used, warranty_result, coverage, state, opened_by, opened_at, completed_at, closed_by, closed_at | branch_id → branches, customer_id → customers, unit_id → sold_units, sales_line_id → sales_lines, opened_by → users, closed_by → users, assigned_technician_id → technicians | app/resources.php, app/service.php, bin/seed-case-study.php |
| warranty_decisions | ticket_id, manager_id, decision, reason, decided_at | ticket_id → tickets, manager_id → users | app/resources.php, app/service.php |
| ticket_history | ticket_id, state, changed_by, changed_at, note | ticket_id → tickets, changed_by → users | app/resources.php, app/service.php |
| complaints | code, ticket_id, customer_id, batch_id, branch_id, issue, state, opened_by, opened_at, closed_by, closed_at | ticket_id → tickets, customer_id → customers, batch_id → batches, branch_id → branches, opened_by → users, closed_by → users | app/resources.php, app/service.php, bin/seed-case-study.php |
| nonconformances | code, inspection_id, complaint_id, details, state, created_by, created_at, resolved_at | inspection_id → inspections, complaint_id → complaints, created_by → users | app/operations.php, app/resources.php, app/service.php |
| technicians | employee_id, active | employee_id → employees | app/resources.php, app/service.php, bin/seed-case-study.php |
| technician_shifts | technician_id, branch_id, starts_at, ends_at | technician_id → technicians, branch_id → branches | app/resources.php, app/service.php, bin/seed-case-study.php |
| attendance | technician_id, work_date, status, checked_in_at, recorded_by | technician_id → technicians, recorded_by → users | app/resources.php, app/service.php, bin/seed-case-study.php |
| leave_periods | technician_id, starts_at, ends_at, state, recorded_by | technician_id → technicians, recorded_by → users | app/resources.php, app/service.php, bin/seed-case-study.php |
| skills | name | — | app/resources.php, bin/seed-case-study.php |
| technician_skills | technician_id, skill_id, valid_from, valid_until, renewal_on, recorded_by | technician_id → technicians, skill_id → skills, recorded_by → users | app/resources.php, app/service.php, bin/seed-case-study.php |
| ticket_skills | ticket_id, skill_id | ticket_id → tickets, skill_id → skills | app/resources.php, app/service.php |
| assets | code, name, branch_id, asset_type, interval_days, last_service_on, next_due_on, active | branch_id → branches | app/resources.php, app/service.php, bin/scheduled.php, bin/seed-case-study.php |
| work_orders | code, asset_id, due_on, state, opened_at, work_performed, completed_on, closed_by, closed_at | asset_id → assets, closed_by → users | app/resources.php, app/service.php, bin/scheduled.php, bin/seed-case-study.php |
| visits | code, ticket_id, technician_id, vehicle_id, msu_unit, scheduled_date, starts_at, ends_at, state, assigned_by, assigned_at, dispatched_at, conflict_flagged, conflict_reason | ticket_id → tickets, technician_id → technicians, vehicle_id → assets, assigned_by → users | app/resources.php, app/service.php, bin/seed-case-study.php |
| service_reports | visit_id, parts_used, work_result, submitted_by, submitted_at | visit_id → visits, submitted_by → users | app/resources.php, app/service.php |
| report_parts | report_id, product_id, qty, movement_id | report_id → service_reports, product_id → products, movement_id → stock_movements | Generic queries |
| request_limits | bucket, hits, expires_at | — | app/auth.php, bin/scheduled.php |
