<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../app/core.php';

$dbName = getenv('AIES_DB') ?: 'agrisphere';
if ($dbName === 'agrisphere' || !str_contains(strtolower($dbName), 'test')) {
    fwrite(STDERR, "Refusing to seed non-test database '$dbName'. Set AIES_DB=aies_test.\n");
    exit(1);
}

$db = connect();
if (one('audit_events', ['action_code' => 'SAMPLE_DATA_SEEDED'], ['projection' => ['id' => 1]])) {
    fwrite(STDOUT, "Sample company records are already seeded; no changes made.\n");
    exit(0);
}
if (one('audit_events', ['action_code' => 'SAMPLE_DATA_SEEDED'], ['projection' => ['id' => 1]])) {
    fwrite(STDOUT, "Sample company records are already seeded; no changes made.\n");
    exit(0);
}

// 1. Backup existing test database before resetting
$backupDir = dirname(__DIR__, 3) . '/private/AgriSphere2/backups';
if (!is_dir($backupDir) && !@mkdir($backupDir, 0770, true)) {
    $backupDir = sys_get_temp_dir();
}
$backupFile = $backupDir . '/agrisphere_backup_' . $dbName . '_' . gmdate('Ymd_His') . '.json';
$existingCollections = array_column($db->command(['listCollections' => 1, 'nameOnly' => true]), 'name');
$snapshot = [];
foreach ($existingCollections as $col) {
    if ($col === '_counters') continue;
    $snapshot[$col] = $db->find($col, []);
}
file_put_contents($backupFile, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo "Backup saved: $backupFile\n";

// 2. Ensure schema collections/indexes exist and reset data repeatably
$schemaCols = array_keys($db->schema['collections']);
foreach ($existingCollections as $col) {
    if ($col === '_counters' || in_array($col, $schemaCols, true)) {
        $db->command(['delete' => $col, 'deletes' => [['q' => new stdClass(), 'limit' => 0]]]);
    }
}
foreach (array_merge(['_counters'], $schemaCols) as $col) {
    if (!in_array($col, $existingCollections, true)) {
        $spec = ['create' => $col];
        if ($col !== '_counters') {
            $fields = $db->schema['collections'][$col]['fields'];
            $spec['validator'] = [
                '$jsonSchema' => [
                    'bsonType' => 'object',
                    'required' => array_merge(['id'], array_keys($fields)),
                    'properties' => ['id' => ['bsonType' => ['int', 'long'], 'minimum' => 1]],
                ],
            ];
        }
        $db->command($spec);
    }
    if ($col === '_counters') continue;
    $indexes = [];
    foreach (['id' => true] + $db->schema['collections'][$col]['indexes'] as $fields => $unique) {
        $idx = ['key' => array_fill_keys(explode(',', $fields), 1), 'name' => str_replace(',', '_', $fields) . '_idx', 'unique' => $unique];
        if (in_array($fields, ['work_email', 'username', 'employee_no', 'sku', 'serial_no', 'code'], true)) {
            $idx['collation'] = ['locale' => 'en', 'strength' => 2];
        }
        $indexes[] = $idx;
    }
    $db->command(['createIndexes' => $col, 'indexes' => $indexes]);
}

$zone = 'Asia/Manila';
$today = today();
$relDate = static fn(int $days): string => gmdate('Y-m-d', strtotime($today . " {$days} days"));
$relTime = static fn(int $days, string $hhmmss = '08:00:00'): string => $relDate($days) . ' ' . $hhmmss;

// Phase 1: Roles, Permissions, Organization (4 provincial branches, 2 central warehouses, 165 personnel), Catalog
$db->beginTransaction();

$perms = [];
foreach ($db->schema['roles'] as $role) {
    $permissions = $role['permissions'];
    unset($role['permissions']);
    $r = add('roles', $role);
    foreach ($permissions as $code) {
        $p = $perms[$code] ??= add('permissions', ['code' => $code]);
        add('role_permissions', ['role_id' => $r, 'permission_id' => $p]);
    }
}

$provBranches = [];
foreach ([
    ['code' => 'BCD', 'name' => 'Bacolod Main', 'timezone_name' => 'Asia/Manila'],
    ['code' => 'SGY', 'name' => 'Sagay Northern', 'timezone_name' => 'Asia/Manila'],
    ['code' => 'KBK', 'name' => 'Kabankalan Southern', 'timezone_name' => 'Asia/Manila'],
    ['code' => 'BGO', 'name' => 'Bago Central', 'timezone_name' => 'Asia/Manila'],
] as $b) {
    $provBranches[] = add('branches', $b + ['active' => 1]);
}
$warehouses = [
    add('branches', ['code' => 'CW-N', 'name' => 'Negros North Central Warehouse', 'timezone_name' => 'Asia/Manila', 'active' => 1]),
    add('branches', ['code' => 'CW-S', 'name' => 'Negros South Central Warehouse', 'timezone_name' => 'Asia/Manila', 'active' => 1]),
];
$allLocations = array_merge($provBranches, $warehouses);

// 165 fictional personnel across the 6 Negros Island locations
$firstNames = ['Mateo', 'Clara', 'Rafael', 'Elena', 'Diego', 'Sofia', 'Andres', 'Lucia', 'Gabriel', 'Isabel', 'Tomas', 'Carmen', 'Marco', 'Teresa', 'Lucas'];
$lastNames = ['Reyes', 'Mendoza', 'Villanueva', 'Torres', 'Castro', 'Navarro', 'Ramos', 'Bautista', 'Salazar', 'Aquino', 'Morales'];
$empRows = [];
for ($i = 1; $i <= 165; $i++) {
    $fullName = $firstNames[($i - 1) % count($firstNames)] . ' ' . $lastNames[(int)(($i - 1) / count($firstNames)) % count($lastNames)];
    $branchId = $allLocations[($i - 1) % count($allLocations)];
    $empRows[] = [
        'employee_no' => sprintf('EMP-%04d', $i),
        'full_name' => $fullName,
        'branch_id' => $branchId,
        'active' => 1,
    ];
}
$employees = addMany('employees', $empRows);

$adminEmail = getenv('AIES_ADMIN_EMAIL') ?: 'admin@example.test';
$adminPass = getenv('AIES_ADMIN_PASSWORD') ?: 'AgriSphere-Test-Admin-2026!';
$adminId = add('users', [
    'employee_id' => $employees[0],
    'username' => 'admin',
    'work_email' => strtolower($adminEmail),
    'role_id' => must('roles', ['code' => 'admin'])['id'],
    'branch_id' => $provBranches[0],
    'state' => 'active',
    'password_hash' => policyPassword($adminPass),
    'codes_saved_at' => now(),
]);

// Technicians & Skills
$skillIds = [];
foreach (['Tractor', 'Harvester', 'Irrigation', 'Thresher', 'Diesel Engine'] as $sk) {
    $skillIds[] = add('skills', ['name' => $sk]);
}
$techIds = [];
for ($i = 0; $i < 15; $i++) {
    $tid = add('technicians', ['employee_id' => $employees[$i + 1], 'active' => 1]);
    $techIds[] = $tid;
    add('technician_skills', [
        'technician_id' => $tid,
        'skill_id' => $skillIds[$i % count($skillIds)],
        'valid_from' => $relDate(-180),
        'valid_until' => $relDate(180),
        'renewal_on' => $relDate(30),
        'recorded_by' => $adminId,
    ]);
    add('technician_shifts', [
        'technician_id' => $tid,
        'branch_id' => $allLocations[($i + 1) % count($allLocations)],
        'starts_at' => $relTime(0, '00:00:00'),
        'ends_at' => $relTime(14, '23:59:59'),
    ]);
    add('attendance', [
        'technician_id' => $tid,
        'work_date' => $today,
        'status' => 'present',
        'checked_in_at' => now(),
        'recorded_by' => $adminId,
    ]);
}

// Customers: farmers, cooperatives, commercial farms, agricultural retailers, local government institutions
$customerSpecs = [
    ['C-FRM-01', 'Mang Kanor Rice Farm'],
    ['C-FRM-02', 'Silay Smallholders Farm'],
    ['C-FRM-03', 'Talisay Upland Growers'],
    ['C-COP-01', 'Negros Occidental Cane Cooperative'],
    ['C-COP-02', 'Sagay Farmers Multi-Purpose Coop'],
    ['C-COP-03', 'Bago Irrigators Association'],
    ['C-COM-01', 'Hacienda San Isidro Commercial Farm'],
    ['C-COM-02', 'Kabankalan Agro-Industrial Estate'],
    ['C-COM-03', 'Victorias Golden Harvest Plantation'],
    ['C-RET-01', 'Panay-Negros Agri Supply Retail'],
    ['C-RET-02', 'Hinobaan Farm & Seed Depot'],
    ['C-RET-03', 'La Carlota Rural Hardware & Agri'],
    ['C-LGU-01', 'Municipality of Murcia Agriculture Office'],
    ['C-LGU-02', 'City of Bago LGU Agri-Extension'],
    ['C-LGU-03', 'Province of Negros Occidental Demo Farm'],
];
$customerIds = [];
foreach ($customerSpecs as $idx => [$code, $name]) {
    $customerIds[] = add('customers', [
        'code' => $code,
        'name' => $name,
        'email' => strtolower($code) . '@example.test',
        'phone' => sprintf('+63-917-555-%04d', 100 + $idx),
        'delivery_address' => 'Negros Occidental, Negros Island',
        'active' => 1,
    ]);
}

// Suppliers
$supplierIds = [];
foreach ([
    ['SUP-01', 'Visayas Agro-Machinery Corp.'],
    ['SUP-02', 'Negros Crop Nutrition Supply'],
    ['SUP-03', 'Philippine Hybrid Seeds Co.'],
    ['SUP-04', 'Pacific Irrigation & Parts'],
] as $idx => [$code, $name]) {
    $supplierIds[] = add('suppliers', [
        'code' => $code,
        'name' => $name,
        'email' => strtolower($code) . '@example.test',
        'phone' => sprintf('+63-34-433-%04d', 200 + $idx),
        'active' => 1,
    ]);
}

// Products across all 7 categories
$productSpecs = [
    ['MCH-KUB-4018', 'Kubota L4018 Tractor', 'machinery', 'unit', 0, 1, 24],
    ['MCH-YAN-850', 'Yanmar YH850 Combine Harvester', 'machinery', 'unit', 0, 1, 24],
    ['IRR-DRP-500', 'Solar Drip Irrigation Kit 500m', 'irrigation', 'set', 0, 1, 12],
    ['IRR-PMP-300', 'Centrifugal Water Pump 3HP', 'irrigation', 'unit', 0, 1, 12],
    ['FRT-UREA-50', 'Granular Urea 46-0-0 (50kg)', 'fertilizer', 'bag', 1, 0, 0],
    ['FRT-NPK-14', 'Complete Fertilizer 14-14-14 (50kg)', 'fertilizer', 'bag', 1, 0, 0],
    ['SED-RICE-20', 'Hybrid Rice Seed NSIC Rc222 (20kg)', 'seeds', 'sack', 1, 0, 0],
    ['SED-CORN-18', 'Yellow Hybrid Corn Seed (18kg)', 'seeds', 'sack', 1, 0, 0],
    ['PPE-SPR-01', 'Chemical Spraying Respirator & Suit', 'ppe', 'set', 0, 0, 0],
    ['PPE-BOT-02', 'Heavy-Duty Paddy Boots', 'ppe', 'pair', 0, 0, 0],
    ['TLS-BOLO-01', 'Forged Cane Harvesting Bolo', 'tools', 'piece', 0, 0, 0],
    ['TLS-PRN-02', 'Orchard Pruning Shear Set', 'tools', 'set', 0, 0, 0],
    ['PRT-HYD-01', 'Hydraulic Filter Kit', 'parts', 'kit', 0, 0, 6],
    ['PRT-INJ-02', 'Fuel Injector Assembly', 'parts', 'piece', 0, 0, 6],
];
$productIds = [];
foreach ($productSpecs as [$sku, $name, $cat, $unit, $exp, $ser, $war]) {
    $productIds[] = add('products', [
        'sku' => $sku, 'name' => $name, 'category' => $cat, 'unit' => $unit,
        'expiry_tracked' => $exp, 'serialized' => $ser, 'warranty_months' => $war, 'active' => 1,
    ]);
}

// 6 Mobile Service Units (not overdue) + 18 Overdue Equipment Maintenance Activities
$msuRows = [];
for ($i = 1; $i <= 6; $i++) {
    $msuRows[] = [
        'code' => sprintf('MSU-%02d', $i),
        'name' => sprintf('Mobile Service Unit %02d', $i),
        'branch_id' => $provBranches[($i - 1) % count($provBranches)],
        'asset_type' => 'vehicle',
        'interval_days' => 90,
        'last_service_on' => $relDate(-45),
        'next_due_on' => $relDate(45),
        'active' => 1,
    ];
}
addMany('assets', $msuRows);

$ovrRows = []; $ovrDues = [];
for ($i = 1; $i <= 18; $i++) {
    $due = $relDate(-($i + 1));
    $ovrRows[] = [
        'code' => sprintf('EQP-MAINT-%02d', $i),
        'name' => sprintf('Branch Service Equipment %02d', $i),
        'branch_id' => $provBranches[($i - 1) % count($provBranches)],
        'asset_type' => 'equipment',
        'interval_days' => 90,
        'last_service_on' => $relDate(-110),
        'next_due_on' => $due,
        'active' => 1,
    ];
    $ovrDues[] = $due;
}
$ovrIds = addMany('assets', $ovrRows);
$woRows = [];
foreach ($ovrIds as $idx => $aid) {
    $woRows[] = [
        'code' => sprintf('WO-SEED-%03d', $idx + 1),
        'asset_id' => $aid,
        'due_on' => $ovrDues[$idx],
        'state' => 'open',
    ];
}
addMany('work_orders', $woRows);

$db->commit();

// Phase 2: 29 Near-Expiry Batches, 35 Transfers, 42 Urgent Procurement Requests, 780 Monthly Orders (96 pending)
$db->beginTransaction();

$poId = add('purchase_orders', [
    'code' => 'PO-SEED-001',
    'supplier_id' => $supplierIds[1],
    'branch_id' => $warehouses[0],
    'expected_on' => $relDate(-5),
    'state' => 'received',
    'created_by' => $adminId,
]);
$poLineId = add('purchase_lines', [
    'po_id' => $poId,
    'product_id' => $productIds[4],
    'qty' => '5000.000',
]);

$batchRows = []; $batchBranches = [];
// 29 product batches nearing expiration (expiry within 5..28 days from today)
for ($i = 1; $i <= 29; $i++) {
    $batchRows[] = [
        'batch_no' => sprintf('EXP-BCH-%03d', $i),
        'product_id' => $productIds[4 + ($i % 4)],
        'supplier_id' => $supplierIds[1 + ($i % 2)],
        'expiry_on' => $relDate(3 + ($i % 25)),
    ];
    $batchBranches[] = $provBranches[($i - 1) % count($provBranches)];
}
$batchIds = addMany('batches', $batchRows);
$receiptRows = [];
foreach ($batchIds as $idx => $bid) {
    $receiptRows[] = [
        'code' => sprintf('RCV-EXP-%03d', $idx + 1),
        'po_line_id' => $poLineId,
        'batch_id' => $bid,
        'branch_id' => $batchBranches[$idx],
        'qty' => '25.000',
        'received_by' => $adminId,
        'quality_state' => 'approved',
    ];
}
$receiptIds = addMany('receipts', $receiptRows);
$balRows = [];
foreach ($receiptIds as $idx => $rid) {
    $balRows[] = [
        'receipt_id' => $rid,
        'branch_id' => $batchBranches[$idx],
        'on_hand' => '25.000',
        'reserved' => '0.000',
    ];
}
addMany('stock_balances', $balRows);

// Non-expiring stock for transfers & spare parts
$partsBatchId = add('batches', [
    'batch_no' => 'PRT-BCH-001',
    'product_id' => $productIds[12],
    'supplier_id' => $supplierIds[0],
    'expiry_on' => null,
]);
$partsReceiptId = add('receipts', [
    'code' => 'RCV-PRT-001',
    'po_line_id' => $poLineId,
    'batch_id' => $partsBatchId,
    'branch_id' => $warehouses[0],
    'qty' => '500.000',
    'received_by' => $adminId,
    'quality_state' => 'approved',
]);
add('stock_balances', [
    'receipt_id' => $partsReceiptId,
    'branch_id' => $warehouses[0],
    'on_hand' => '500.000',
    'reserved' => '0.000',
]);

// 35 branch inventory transfers awaiting confirmation
$transferRows = [];
for ($i = 1; $i <= 35; $i++) {
    $transferRows[] = [
        'code' => sprintf('TRF-SEED-%03d', $i),
        'source_id' => $warehouses[$i % 2],
        'destination_id' => $provBranches[($i - 1) % count($provBranches)],
        'product_id' => $productIds[12],
        'batch_id' => $partsBatchId,
        'qty' => '10.000',
        'state' => 'in_transit',
        'requested_by' => $adminId,
        'dispatched_by' => $adminId,
        'dispatched_at' => $relTime(-1, '09:00:00'),
    ];
}
addMany('transfers', $transferRows);

// 42 urgent procurement requests
$prRows = [];
for ($i = 1; $i <= 42; $i++) {
    $prRows[] = [
        'code' => sprintf('PR-URG-%03d', $i),
        'branch_id' => $provBranches[($i - 1) % count($provBranches)],
        'product_id' => $productIds[$i % count($productIds)],
        'reason' => 'Peak planting season urgent stock replenishment',
        'qty' => '20.000',
        'state' => 'open',
    ];
}
addMany('purchase_requests', $prRows);

// 780 monthly customer orders (last 30 days), of which 96 are pending fulfillment
$orderRows = [];
for ($i = 1; $i <= 780; $i++) {
    $pending = $i <= 96;
    $daysAgo = -($i % 28);
    $orderRows[] = [
        'code' => sprintf('SO-PEAK-%04d', $i),
        'customer_id' => $customerIds[($i - 1) % count($customerIds)],
        'branch_id' => $provBranches[($i - 1) % count($provBranches)],
        'delivery_note' => $pending ? 'Pending peak season dispatch' : 'Delivered to farm',
        'state' => $pending ? 'reserved' : 'delivered',
        'created_by' => $adminId,
        'created_at' => $relTime($daysAgo, '10:00:00'),
    ];
}
addMany('sales_orders', $orderRows);

$db->commit();

// Phase 3: 124 Repair Requests (47 unresolved), 21 Schedule Conflicts (flagged), 32 Quality Complaints
$db->beginTransaction();

// Create 15 approved leaves for the next 7 days so 21 existing visits can be flagged as conflicting
$leaveRows = [];
for ($i = 0; $i < 15; $i++) {
    $leaveRows[] = [
        'technician_id' => $techIds[$i],
        'starts_at' => $relTime(1, '00:00:00'),
        'ends_at' => $relTime(3, '23:59:59'),
        'state' => 'approved',
        'recorded_by' => $adminId,
    ];
}
addMany('leave_periods', $leaveRows);

$unresolvedStates = ['pending', 'ready', 'assigned', 'in_repair', 'awaiting_parts'];
$models = ['Kubota L4018 Tractor', 'Yanmar YH850 Combine Harvester', 'Solar Drip Irrigation Kit 500m', 'Centrifugal Water Pump 3HP'];
$cats = ['Tractor', 'Harvester', 'Irrigation', 'Irrigation'];

$ticketRows = [];
for ($i = 1; $i <= 124; $i++) {
    $unresolved = $i <= 47;
    $state = $unresolved ? $unresolvedStates[($i - 1) % count($unresolvedStates)] : 'closed';
    $mIdx = ($i - 1) % count($models);
    $ticketRows[] = [
        'code' => sprintf('REP-SEED-%03d', $i),
        'branch_id' => $provBranches[($i - 1) % count($provBranches)],
        'customer_id' => $customerIds[($i - 1) % count($customerIds)],
        'serial_no' => sprintf('NEG-%s-%04d', strtoupper(substr($cats[$mIdx], 0, 3)), $i),
        'equipment_model' => $models[$mIdx],
        'equipment_category' => $cats[$mIdx],
        'service_type' => $i % 3 === 0 ? 'Preventive Maintenance' : ($i % 2 === 0 ? 'Out-of-Warranty Repair' : 'Warranty Repair'),
        'urgent' => $i <= 25 ? 1 : 0,
        'problem' => 'Field equipment inspection and repair request #' . $i,
        'warranty_result' => $i % 2 === 0 ? 'expired' : 'valid',
        'coverage' => $i % 2 === 0 ? 'non_warranty' : 'warranty',
        'state' => $state,
        'opened_by' => $adminId,
        'completed_at' => $state === 'closed' ? $relTime(-2, '15:00:00') : null,
        'closed_by' => $state === 'closed' ? $adminId : null,
        'closed_at' => $state === 'closed' ? $relTime(-1, '16:00:00') : null,
    ];
}
$ticketIds = addMany('tickets', $ticketRows);

// 21 conflicting field technician schedules flagged for resolution
$visitRows = [];
for ($i = 1; $i <= 21; $i++) {
    $techId = $techIds[($i - 1) % count($techIds)];
    $conflictDate = $relDate(1 + ($i % 2)); // overlaps approved HR leave_periods above
    $visitRows[] = [
        'code' => sprintf('VIS-CNF-%03d', $i),
        'ticket_id' => $ticketIds[$i - 1],
        'technician_id' => $techId,
        'vehicle_id' => null,
        'msu_unit' => sprintf('MSU-%02d', 1 + (($i - 1) % 6)),
        'scheduled_date' => $conflictDate,
        'starts_at' => $conflictDate . ' 08:00:00',
        'ends_at' => $conflictDate . ' 12:00:00',
        'state' => 'assigned',
        'assigned_by' => $adminId,
        'conflict_flagged' => 1,
        'conflict_reason' => 'Overlaps approved HR leave or concurrent branch visit on ' . $conflictDate,
    ];
}
addMany('visits', $visitRows);

// 32 open product quality complaints
$cmpRows = [];
for ($i = 1; $i <= 32; $i++) {
    $cmpRows[] = [
        'code' => sprintf('CMP-SEED-%03d', $i),
        'ticket_id' => $ticketIds[$i - 1],
        'customer_id' => $customerIds[($i - 1) % count($customerIds)],
        'batch_id' => $batchIds[($i - 1) % count($batchIds)],
        'branch_id' => $provBranches[($i - 1) % count($provBranches)],
        'issue' => 'Field quality complaint #' . $i . ' regarding batch performance',
        'state' => 'open',
        'opened_by' => $adminId,
    ];
}
addMany('complaints', $cmpRows);

add('audit_events', [
    'actor_id' => $adminId,
    'actor_label' => 'admin',
    'role_label' => 'admin',
    'branch_id' => $provBranches[0],
    'action_code' => 'SAMPLE_DATA_SEEDED',
    'screen' => 'SCR-03',
    'entity_type' => 'seed',
    'record_key' => 'case-study-v1',
    'outcome' => 'success',
]);

$db->commit();

// 3. Dynamic verification summary
$summary = [
    'branches' => count(many('branches', ['active' => 1])),
    'personnel' => count(many('employees', ['active' => 1])),
    'mobile_service_units' => count(many('assets', ['asset_type' => 'vehicle', 'active' => 1])),
    'monthly_orders' => count(many('sales_orders', ['created_at' => ['$gte' => gmdate('Y-m-d H:i:s', time() - 2592000)]])),
    'orders_pending_fulfillment' => count(many('sales_orders', ['state' => ['$nin' => ['cancelled', 'delivered']]])),
    'urgent_procurement_requests' => count(many('purchase_requests', ['state' => 'open'])),
    'transfers_awaiting_confirmation' => count(many('transfers', ['state' => ['$ne' => 'received']])),
    'batches_nearing_expiration' => count(array_unique(array_map(
        static fn($r) => $r['batch_id'],
        array_filter(many('receipts', ['quality_state' => 'approved']), static function ($r) use ($today, $relDate) {
            $b = one('batches', ['id' => $r['batch_id']]);
            return $b && !empty($b['expiry_on']) && $b['expiry_on'] > $today && $b['expiry_on'] <= $relDate(30);
        })
    ))),
    'overdue_maintenance_activities' => count(many('assets', ['active' => 1, 'next_due_on' => ['$lt' => $today]])),
    'repair_requests_total' => count(many('tickets')),
    'repair_requests_unresolved' => count(many('tickets', ['state' => ['$ne' => 'closed']])),
    'conflicting_technician_schedules' => count(many('visits', ['conflict_flagged' => 1, 'state' => ['$in' => ['assigned', 'started']]])),
    'quality_complaints_open' => count(many('complaints', ['state' => 'open'])),
];
echo json_encode($summary, JSON_PRETTY_PRINT) . "\n";
