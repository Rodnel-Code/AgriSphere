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
