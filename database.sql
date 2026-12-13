-- Fresh installation only. Import once through phpMyAdmin.
CREATE DATABASE IF NOT EXISTS `agrisphere` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `agrisphere`;
SET NAMES utf8mb4;
SET time_zone = '+00:00';
-- AIES | 001 | initial migration | MySQL 8.0.16+ / MariaDB 10.4
-- Organization, identity and access

CREATE TABLE branches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    timezone_name VARCHAR(255) NOT NULL,
    active BOOLEAN NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    privileged BOOLEAN NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(255) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role_permissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    role_id BIGINT UNSIGNED NOT NULL,
    permission_id BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (role_id) REFERENCES roles (id),
    FOREIGN KEY (permission_id) REFERENCES permissions (id),
    UNIQUE (role_id,permission_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employees (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    employee_no VARCHAR(48) NOT NULL UNIQUE,
    full_name VARCHAR(255) NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    active BOOLEAN NOT NULL,
    FOREIGN KEY (branch_id) REFERENCES branches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    employee_id BIGINT UNSIGNED NOT NULL UNIQUE,
    username VARCHAR(30) NOT NULL UNIQUE,
    work_email VARCHAR(254) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    state VARCHAR(48) NOT NULL,
    failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    last_login_at DATETIME NULL,
    codes_saved_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employee_id) REFERENCES employees (id),
    FOREIGN KEY (role_id) REFERENCES roles (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE branch_grants (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    access_level VARCHAR(48) NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    UNIQUE (user_id,branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE registrations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    employee_no VARCHAR(255) NULL,
    username VARCHAR(30) NULL,
    work_email VARCHAR(254) NULL,
    password_hash VARCHAR(255) NULL,
    INDEX (work_email,state),
    INDEX (username,state),
    submitted_name VARCHAR(255) NOT NULL,
    requested_role_id BIGINT UNSIGNED NOT NULL,
    requested_branch_id BIGINT UNSIGNED NOT NULL,
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    state VARCHAR(48) NOT NULL,
    decided_by BIGINT UNSIGNED NULL,
    decided_at DATETIME NULL,
    reason TEXT NULL,
    FOREIGN KEY (user_id) REFERENCES users (id),
    FOREIGN KEY (requested_role_id) REFERENCES roles (id),
    FOREIGN KEY (requested_branch_id) REFERENCES branches (id),
    FOREIGN KEY (decided_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_digest CHAR(64) NOT NULL UNIQUE,
    scope VARCHAR(48) NOT NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_activity DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    ended_at DATETIME NULL,
    FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reset_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    submitted_name VARCHAR(255) NOT NULL,
    employee_no VARCHAR(48) NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    registered_email VARCHAR(254) NULL,
    contact_email VARCHAR(254) NOT NULL,
    state VARCHAR(48) NOT NULL,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    id_checked BOOLEAN NOT NULL,
    identity_verified BOOLEAN NOT NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    FOREIGN KEY (user_id) REFERENCES users (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    FOREIGN KEY (role_id) REFERENCES roles (id),
    FOREIGN KEY (reviewed_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE credentials (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(48) NOT NULL,
    secret_hash VARCHAR(255) NOT NULL,
    request_id BIGINT UNSIGNED NULL,
    issued_by BIGINT UNSIGNED NULL,
    issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NULL,
    consumed_at DATETIME NULL,
    revoked_at DATETIME NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (user_id) REFERENCES users (id),
    FOREIGN KEY (request_id) REFERENCES reset_requests (id),
    FOREIGN KEY (issued_by) REFERENCES users (id),
    INDEX (user_id,kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actor_id BIGINT UNSIGNED NULL,
    actor_label VARCHAR(255) NOT NULL,
    role_label VARCHAR(255) NULL,
    branch_id BIGINT UNSIGNED NULL,
    action_code VARCHAR(255) NOT NULL,
    screen VARCHAR(48) NOT NULL,
    entity_type VARCHAR(48) NULL,
    record_key VARCHAR(255) NULL,
    outcome VARCHAR(48) NOT NULL,
    details JSON NULL,
    FOREIGN KEY (actor_id) REFERENCES users (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    INDEX (occurred_at),
    INDEX (entity_type,record_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NULL,
    title VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    screen VARCHAR(48) NOT NULL,
    tab_name VARCHAR(48) NULL,
    record_key VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at DATETIME NULL,
    FOREIGN KEY (user_id) REFERENCES users (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    INDEX (user_id,read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Catalog and sales

CREATE TABLE customers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(254) NULL,
    phone VARCHAR(48) NULL,
    delivery_address TEXT NULL,
    active BOOLEAN NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE suppliers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(254) NULL,
    phone VARCHAR(48) NULL,
    active BOOLEAN NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sku VARCHAR(48) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    category VARCHAR(48) NOT NULL,
    unit VARCHAR(48) NOT NULL,
    expiry_tracked BOOLEAN NOT NULL,
    serialized BOOLEAN NOT NULL,
    warranty_months INT UNSIGNED NOT NULL DEFAULT 0,
    active BOOLEAN NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_policies (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    branch_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    reorder_point DECIMAL(16,3) NOT NULL,
    target_qty DECIMAL(16,3) NOT NULL,
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    FOREIGN KEY (product_id) REFERENCES products (id),
    CHECK (reorder_point >= 0),
    CHECK (target_qty >= 0),
    UNIQUE (branch_id,product_id),
    CHECK (target_qty >= reorder_point)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sales_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    customer_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    delivery_note TEXT NULL,
    state VARCHAR(48) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    confirmed_at DATETIME NULL,
    cancelled_at DATETIME NULL,
    FOREIGN KEY (customer_id) REFERENCES customers (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    FOREIGN KEY (created_by) REFERENCES users (id),
    INDEX (branch_id,state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sales_lines (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    qty DECIMAL(16,3) NOT NULL,
    FOREIGN KEY (order_id) REFERENCES sales_orders (id),
    FOREIGN KEY (product_id) REFERENCES products (id),
    CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Purchasing and inbound quality

CREATE TABLE purchase_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    branch_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    sales_line_id BIGINT UNSIGNED NULL,
    reason VARCHAR(48) NOT NULL,
    qty DECIMAL(16,3) NOT NULL,
    state VARCHAR(48) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    FOREIGN KEY (product_id) REFERENCES products (id),
    FOREIGN KEY (sales_line_id) REFERENCES sales_lines (id),
    CHECK (qty > 0),
    INDEX (branch_id,state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE purchase_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    supplier_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    expected_on DATE NOT NULL,
    state VARCHAR(48) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (supplier_id) REFERENCES suppliers (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    FOREIGN KEY (created_by) REFERENCES users (id),
    INDEX (branch_id,state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE purchase_lines (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    po_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    qty DECIMAL(16,3) NOT NULL,
    FOREIGN KEY (po_id) REFERENCES purchase_orders (id),
    FOREIGN KEY (product_id) REFERENCES products (id),
    CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE request_allocations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    request_id BIGINT UNSIGNED NOT NULL,
    po_line_id BIGINT UNSIGNED NOT NULL,
    qty DECIMAL(16,3) NOT NULL,
    FOREIGN KEY (request_id) REFERENCES purchase_requests (id),
    FOREIGN KEY (po_line_id) REFERENCES purchase_lines (id),
    CHECK (qty > 0),
    UNIQUE (request_id,po_line_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE batches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    batch_no VARCHAR(48) NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    supplier_id BIGINT UNSIGNED NOT NULL,
    expiry_on DATE NULL,
    FOREIGN KEY (product_id) REFERENCES products (id),
    FOREIGN KEY (supplier_id) REFERENCES suppliers (id),
    UNIQUE (product_id,supplier_id,batch_no),
    INDEX (expiry_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE receipts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    po_line_id BIGINT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    qty DECIMAL(16,3) NOT NULL,
    received_by BIGINT UNSIGNED NOT NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    quality_state VARCHAR(48) NOT NULL,
    FOREIGN KEY (po_line_id) REFERENCES purchase_lines (id),
    FOREIGN KEY (batch_id) REFERENCES batches (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    CHECK (qty > 0),
    FOREIGN KEY (received_by) REFERENCES users (id),
    INDEX (quality_state,branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inspections (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    receipt_id BIGINT UNSIGNED NOT NULL,
    inspector_id BIGINT UNSIGNED NOT NULL,
    packaging_ok BOOLEAN NOT NULL,
    specifications_ok BOOLEAN NOT NULL,
    expiry_ok BOOLEAN NULL,
    functionality_ok BOOLEAN NOT NULL,
    result VARCHAR(48) NOT NULL,
    rejection_reason TEXT NULL,
    inspected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (receipt_id) REFERENCES receipts (id),
    FOREIGN KEY (inspector_id) REFERENCES users (id),
    CHECK (result <> 'rejected' OR CHAR_LENGTH(TRIM(COALESCE(rejection_reason,''))) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Location balances and fulfillment

CREATE TABLE stock_balances (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    receipt_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    on_hand DECIMAL(16,3) NOT NULL,
    reserved DECIMAL(16,3) NOT NULL,
    FOREIGN KEY (receipt_id) REFERENCES receipts (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    CHECK (on_hand >= 0),
    CHECK (reserved >= 0),
    UNIQUE (receipt_id,branch_id),
    CHECK (reserved <= on_hand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE transfers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    source_id BIGINT UNSIGNED NOT NULL,
    destination_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NOT NULL,
    qty DECIMAL(16,3) NOT NULL,
    state VARCHAR(48) NOT NULL,
    requested_by BIGINT UNSIGNED NOT NULL,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    dispatched_by BIGINT UNSIGNED NULL,
    dispatched_at DATETIME NULL,
    received_by BIGINT UNSIGNED NULL,
    received_at DATETIME NULL,
    FOREIGN KEY (source_id) REFERENCES branches (id),
    FOREIGN KEY (destination_id) REFERENCES branches (id),
    FOREIGN KEY (product_id) REFERENCES products (id),
    FOREIGN KEY (batch_id) REFERENCES batches (id),
    CHECK (qty > 0),
    FOREIGN KEY (requested_by) REFERENCES users (id),
    FOREIGN KEY (dispatched_by) REFERENCES users (id),
    FOREIGN KEY (received_by) REFERENCES users (id),
    CHECK (source_id <> destination_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reservations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    balance_id BIGINT UNSIGNED NOT NULL,
    sales_line_id BIGINT UNSIGNED NULL,
    transfer_id BIGINT UNSIGNED NULL,
    qty DECIMAL(16,3) NOT NULL,
    state VARCHAR(48) NOT NULL,
    reserved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    released_at DATETIME NULL,
    FOREIGN KEY (balance_id) REFERENCES stock_balances (id),
    FOREIGN KEY (sales_line_id) REFERENCES sales_lines (id),
    FOREIGN KEY (transfer_id) REFERENCES transfers (id),
    CHECK (qty > 0),
    INDEX (balance_id,state),
    CHECK ((sales_line_id IS NULL) <> (transfer_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE shipments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    order_id BIGINT UNSIGNED NOT NULL,
    state VARCHAR(48) NOT NULL,
    delivery_note TEXT NULL,
    packed_by BIGINT UNSIGNED NULL,
    packed_at DATETIME NULL,
    dispatched_by BIGINT UNSIGNED NULL,
    dispatched_at DATETIME NULL,
    delivered_at DATETIME NULL,
    FOREIGN KEY (order_id) REFERENCES sales_orders (id),
    FOREIGN KEY (packed_by) REFERENCES users (id),
    FOREIGN KEY (dispatched_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE shipment_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    shipment_id BIGINT UNSIGNED NOT NULL,
    reservation_id BIGINT UNSIGNED NOT NULL UNIQUE,
    qty DECIMAL(16,3) NOT NULL,
    FOREIGN KEY (shipment_id) REFERENCES shipments (id),
    FOREIGN KEY (reservation_id) REFERENCES reservations (id),
    CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE supplier_returns (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    receipt_id BIGINT UNSIGNED NOT NULL,
    inspection_id BIGINT UNSIGNED NOT NULL,
    qty DECIMAL(16,3) NOT NULL,
    state VARCHAR(48) NOT NULL,
    opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    returned_at DATETIME NULL,
    handled_by BIGINT UNSIGNED NULL,
    FOREIGN KEY (receipt_id) REFERENCES receipts (id),
    FOREIGN KEY (inspection_id) REFERENCES inspections (id),
    CHECK (qty > 0),
    FOREIGN KEY (handled_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_movements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    balance_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(48) NOT NULL,
    qty DECIMAL(16,3) NOT NULL,
    direction VARCHAR(48) NOT NULL,
    reservation_id BIGINT UNSIGNED NULL,
    shipment_item_id BIGINT UNSIGNED NULL,
    transfer_id BIGINT UNSIGNED NULL,
    return_id BIGINT UNSIGNED NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    event_key VARCHAR(255) NOT NULL UNIQUE,
    FOREIGN KEY (balance_id) REFERENCES stock_balances (id),
    CHECK (qty > 0),
    FOREIGN KEY (reservation_id) REFERENCES reservations (id),
    FOREIGN KEY (shipment_item_id) REFERENCES shipment_items (id),
    FOREIGN KEY (transfer_id) REFERENCES transfers (id),
    FOREIGN KEY (return_id) REFERENCES supplier_returns (id),
    FOREIGN KEY (actor_id) REFERENCES users (id),
    INDEX (balance_id,occurred_at),
    CHECK (direction IN ('in','out'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sold_units (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    serial_no VARCHAR(255) NOT NULL UNIQUE,
    shipment_item_id BIGINT UNSIGNED NOT NULL,
    sold_on DATE NOT NULL,
    warranty_until DATE NULL,
    lastMaintenanceDate DATE NULL,
    nextMaintenanceDue DATE NULL,
    maintenance_logbook JSON NULL,
    FOREIGN KEY (shipment_item_id) REFERENCES shipment_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Repairs and quality follow-up

CREATE TABLE tickets (
    estimated_minutes INT UNSIGNED NULL,
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    branch_id BIGINT UNSIGNED NOT NULL,
    customer_id BIGINT UNSIGNED NOT NULL,
    serial_no VARCHAR(255) NOT NULL,
    unit_id BIGINT UNSIGNED NULL,
    sales_line_id BIGINT UNSIGNED NULL,
    problem TEXT NOT NULL,
    service_type VARCHAR(48) NULL,
    equipment_model VARCHAR(255) NULL,
    equipment_category VARCHAR(255) NULL,
    urgent BOOLEAN NULL,
    msu_unit VARCHAR(255) NULL,
    scheduled_date DATE NULL,
    assigned_technician_id BIGINT UNSIGNED NULL,
    resolution_notes TEXT NULL,
    parts_used TEXT NULL,
    warranty_result VARCHAR(48) NOT NULL,
    coverage VARCHAR(48) NOT NULL,
    state VARCHAR(48) NOT NULL,
    opened_by BIGINT UNSIGNED NOT NULL,
    opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    closed_by BIGINT UNSIGNED NULL,
    closed_at DATETIME NULL,
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    FOREIGN KEY (customer_id) REFERENCES customers (id),
    FOREIGN KEY (unit_id) REFERENCES sold_units (id),
    FOREIGN KEY (sales_line_id) REFERENCES sales_lines (id),
    FOREIGN KEY (opened_by) REFERENCES users (id),
    FOREIGN KEY (closed_by) REFERENCES users (id),
    INDEX (branch_id,state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE warranty_decisions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,
    manager_id BIGINT UNSIGNED NOT NULL,
    decision VARCHAR(48) NOT NULL,
    reason TEXT NULL,
    decided_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (ticket_id) REFERENCES tickets (id),
    FOREIGN KEY (manager_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ticket_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,
    state VARCHAR(48) NOT NULL,
    changed_by BIGINT UNSIGNED NOT NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    note TEXT NULL,
    FOREIGN KEY (ticket_id) REFERENCES tickets (id),
    FOREIGN KEY (changed_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE complaints (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    ticket_id BIGINT UNSIGNED NULL,
    customer_id BIGINT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    issue TEXT NOT NULL,
    state VARCHAR(48) NOT NULL,
    opened_by BIGINT UNSIGNED NOT NULL,
    opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_by BIGINT UNSIGNED NULL,
    closed_at DATETIME NULL,
    FOREIGN KEY (ticket_id) REFERENCES tickets (id),
    FOREIGN KEY (customer_id) REFERENCES customers (id),
    FOREIGN KEY (batch_id) REFERENCES batches (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    FOREIGN KEY (opened_by) REFERENCES users (id),
    FOREIGN KEY (closed_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE nonconformances (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    inspection_id BIGINT UNSIGNED NULL,
    complaint_id BIGINT UNSIGNED NULL,
    details TEXT NOT NULL,
    state VARCHAR(48) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL,
    FOREIGN KEY (inspection_id) REFERENCES inspections (id),
    FOREIGN KEY (complaint_id) REFERENCES complaints (id),
    FOREIGN KEY (created_by) REFERENCES users (id),
    CHECK ((inspection_id IS NULL) <> (complaint_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Workforce, maintenance and field service

CREATE TABLE technicians (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    employee_id BIGINT UNSIGNED NOT NULL UNIQUE,
    active BOOLEAN NOT NULL,
    FOREIGN KEY (employee_id) REFERENCES employees (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE technician_shifts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    technician_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    UNIQUE (technician_id, starts_at),
    FOREIGN KEY (technician_id) REFERENCES technicians (id),
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    CHECK (ends_at > starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE attendance (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    technician_id BIGINT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    status VARCHAR(48) NOT NULL,
    checked_in_at DATETIME NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (technician_id) REFERENCES technicians (id),
    FOREIGN KEY (recorded_by) REFERENCES users (id),
    UNIQUE (technician_id,work_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE leave_periods (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    technician_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    state VARCHAR(48) NOT NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (technician_id) REFERENCES technicians (id),
    FOREIGN KEY (recorded_by) REFERENCES users (id),
    INDEX (technician_id,starts_at),
    CHECK (ends_at > starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE skills (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE technician_skills (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    technician_id BIGINT UNSIGNED NOT NULL,
    skill_id BIGINT UNSIGNED NOT NULL,
    valid_from DATE NOT NULL,
    valid_until DATE NULL,
    renewal_on DATE NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (technician_id) REFERENCES technicians (id),
    FOREIGN KEY (skill_id) REFERENCES skills (id),
    FOREIGN KEY (recorded_by) REFERENCES users (id),
    UNIQUE (technician_id,skill_id,valid_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ticket_skills (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,
    skill_id BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (ticket_id) REFERENCES tickets (id),
    FOREIGN KEY (skill_id) REFERENCES skills (id),
    UNIQUE (ticket_id,skill_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE assets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    asset_type VARCHAR(48) NOT NULL,
    interval_days INT UNSIGNED NOT NULL,
    last_service_on DATE NULL,
    next_due_on DATE NOT NULL,
    active BOOLEAN NOT NULL,
    FOREIGN KEY (branch_id) REFERENCES branches (id),
    INDEX (branch_id,next_due_on),
    CHECK (interval_days > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE work_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    asset_id BIGINT UNSIGNED NOT NULL,
    due_on DATE NOT NULL,
    state VARCHAR(48) NOT NULL,
    opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    work_performed TEXT NULL,
    completed_on DATE NULL,
    closed_by BIGINT UNSIGNED NULL,
    closed_at DATETIME NULL,
    FOREIGN KEY (asset_id) REFERENCES assets (id),
    FOREIGN KEY (closed_by) REFERENCES users (id),
    UNIQUE (asset_id,due_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE visits (
    msu_unit VARCHAR(255) NULL,
    scheduled_date DATE NULL,
    conflict_flagged BOOLEAN NULL,
    conflict_reason TEXT NULL,
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(48) NOT NULL UNIQUE,
    ticket_id BIGINT UNSIGNED NOT NULL,
    technician_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    state VARCHAR(48) NOT NULL,
    assigned_by BIGINT UNSIGNED NOT NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    dispatched_at DATETIME NULL,
    FOREIGN KEY (ticket_id) REFERENCES tickets (id),
    FOREIGN KEY (technician_id) REFERENCES technicians (id),
    FOREIGN KEY (vehicle_id) REFERENCES assets (id),
    FOREIGN KEY (assigned_by) REFERENCES users (id),
    INDEX (technician_id,starts_at),
    INDEX (vehicle_id,starts_at),
    CHECK (ends_at > starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE service_reports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    visit_id BIGINT UNSIGNED NOT NULL UNIQUE,
    parts_used TEXT NULL,
    work_result TEXT NOT NULL,
    submitted_by BIGINT UNSIGNED NOT NULL,
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (visit_id) REFERENCES visits (id),
    FOREIGN KEY (submitted_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE report_parts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    report_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    qty DECIMAL(16,3) NOT NULL,
    movement_id BIGINT UNSIGNED NULL,
    FOREIGN KEY (report_id) REFERENCES service_reports (id),
    FOREIGN KEY (product_id) REFERENCES products (id),
    CHECK (qty > 0),
    FOREIGN KEY (movement_id) REFERENCES stock_movements (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


ALTER TABLE users ADD CHECK(state IN ('pending','active','locked','rejected','deactivated')), ADD INDEX(state,branch_id);
ALTER TABLE user_sessions ADD INDEX(user_id,ended_at,expires_at);
ALTER TABLE stock_balances ADD INDEX(branch_id,receipt_id);
ALTER TABLE reservations ADD INDEX(sales_line_id,state), ADD INDEX(transfer_id,state);
ALTER TABLE tickets ADD FOREIGN KEY (assigned_technician_id) REFERENCES technicians (id);
ALTER TABLE credentials ADD INDEX(user_id,kind,revoked_at,expires_at);
ALTER TABLE transfers ADD INDEX(destination_id,state), ADD CHECK(state IN ('requested','dispatched','received'));
ALTER TABLE receipts ADD CHECK(quality_state IN ('hold','approved','rejected','returned'));
ALTER TABLE technician_skills ADD CHECK(valid_until IS NULL OR valid_until >= valid_from);
ALTER TABLE assets ADD CHECK(interval_days <= 36500);
ALTER TABLE tickets ADD CHECK(estimated_minutes BETWEEN 1 AND 1440);
CREATE TABLE request_limits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bucket CHAR(64) NOT NULL UNIQUE, hits INT UNSIGNED NOT NULL, expires_at DATETIME NOT NULL, INDEX(expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TRIGGER immutable_audit_update BEFORE UPDATE ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Audit is append only';
CREATE TRIGGER immutable_audit_delete BEFORE DELETE ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Audit is append only';

-- Fresh installations only. Skip when importing an existing database.
START TRANSACTION;
INSERT INTO roles (code,name,privileged) VALUES
('admin','System Administrator',1),
('management','Authorized Management',1),
('sales','Sales Representative',0),
('warehouse','Warehouse Staff',0),
('supervisor','Warehouse Supervisor',0),
('procurement','Procurement Officer',0),
('quality','Quality Inspector',0),
('csr','Customer Service Representative',0),
('technician','Field Technician',0),
('hr','HR Personnel',0),
('manager','Branch Manager',0),
('maintenance','Maintenance Personnel',0);
INSERT INTO permissions (code) VALUES ('admin'),('overview'),('audit'),('sales'),('stock'),('warehouse'),('buy'),('inspect'),('service'),('field'),('hr'),('manage'),('maintain');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='admin' AND p.code IN ('admin','overview');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='management' AND p.code IN ('overview','audit');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='sales' AND p.code IN ('sales','stock');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='warehouse' AND p.code IN ('warehouse','stock');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='supervisor' AND p.code IN ('warehouse','stock');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='procurement' AND p.code IN ('buy','stock');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='quality' AND p.code IN ('inspect');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='csr' AND p.code IN ('service');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='technician' AND p.code IN ('field');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='hr' AND p.code IN ('hr');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='manager' AND p.code IN ('manage','stock','maintain');
INSERT INTO role_permissions (role_id,permission_id) SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='maintenance' AND p.code IN ('maintain');
COMMIT;
