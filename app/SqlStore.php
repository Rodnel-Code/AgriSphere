<?php
declare(strict_types=1);

function tableColumns(): array {
    static $columns;
    return $columns ??= json_decode(file_get_contents(__DIR__.'/../database/columns.json'), true, 16, JSON_THROW_ON_ERROR);
}

// Identifiers cannot be bound as PDO parameters. Only permit names in the schema.
function identifier(string $table, ?string $field = null): string {
    $columns = tableColumns()[$table] ?? throw new LogicException('Unknown table');
    if ($field !== null && !in_array($field, $columns, true)) {
        throw new InvalidArgumentException("Unknown column in $table");
    }
    return '`'.($field ?? $table).'`';
}

function sqlConditions(string $table, array $filter, array &$params): string {
    $parts = [];
    foreach ($filter as $field => $value) {
        if ($field === 'OR') {
            $choices = [];
            foreach ($value as $group) {
                $choices[] = '('.sqlConditions($table, $group, $params).')';
            }
            $parts[] = $choices ? '('.implode(' OR ', $choices).')' : 'FALSE';
            continue;
        }
        $column = identifier($table, $field);
        $conditions = is_array($value) ? $value : ['=' => $value];
        if (!$conditions) throw new LogicException('Empty condition');
        foreach ($conditions as $operator => $arg) {
            if ($operator === 'IN' || $operator === 'NOT IN') {
                $parts[] = $arg
                    ? "$column $operator (".implode(',', array_fill(0, count($arg), '?')).')'
                    : ($operator === 'IN' ? 'FALSE' : 'TRUE');
                array_push($params, ...array_values($arg));
                continue;
            }
            if (!in_array($operator, ['=', '<>', '<', '>', '<=', '>='], true)) {
                throw new LogicException('Invalid operator');
            }
            if ($arg === null) {
                $parts[] = $column.($operator === '<>' ? ' IS NOT NULL' : ' IS NULL');
            } else {
                $parts[] = "$column $operator ?";
                $params[] = $arg;
            }
        }
    }
    return implode(' AND ', $parts) ?: 'TRUE';
}

function jsonColumn(string $table): ?string {
    return match ($table) {
        'sold_units' => 'maintenance_logbook',
        'audit_events' => 'details',
        default => null
    };
}

function many(string $table, array $filter = [], array $options = []): array {
    global $db;
    $name = identifier($table);
    $fields = '*';
    if (isset($options['projection'])) {
        $fields = implode(',', array_map(fn($key) => identifier($table, $key), array_keys($options['projection'])));
    }
    $params = [];
    $where = sqlConditions($table, $filter, $params);
    $order = [];
    foreach ($options['sort'] ?? ['id' => 1] as $key => $direction) {
        $order[] = identifier($table, $key).($direction === -1 ? ' DESC' : ' ASC');
    }
    $sql = "SELECT $fields FROM $name WHERE $where ORDER BY ".implode(',', $order);
    if (isset($options['limit'])) {
        $sql .= ' LIMIT '.max(0, (int)$options['limit']).' OFFSET '.max(0, (int)($options['skip'] ?? 0));
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if ($key = jsonColumn($table)) {
        foreach ($rows as &$row) {
            if (isset($row[$key])) $row[$key] = json_decode($row[$key], true, 512, JSON_THROW_ON_ERROR);
        }
    }
    return $rows;
}

function one(string $table, array $filter = [], array $options = []): ?array {
    return many($table, $filter, ['limit' => 1] + $options)[0] ?? null;
}

function must(string $table, int|array $filter, array $options = []): array {
    $row = one($table, is_int($filter) ? ['id' => $filter] : $filter, $options);
    check($row, 'Record unavailable', 404);
    return $row;
}

function writableTable(string $table): string {
    global $db;
    if (!$db->inTransaction()) throw new LogicException('Transaction required');
    return identifier($table);
}

function rowValues(string $table, array $data): array {
    if (!$data || array_key_exists('id', $data)) throw new LogicException('Invalid write');
    $key = jsonColumn($table);
    if (isset($data[$key])) $data[$key] = json_encode($data[$key], JSON_THROW_ON_ERROR);
    return array_values($data);
}

function add(string $table, array $data): int {
    return addMany($table, [$data])[0];
}

function addMany(string $table, array $rows): array {
    global $db;
    $name = writableTable($table);
    $ids = [];
    $keys = null;
    foreach ($rows as $data) {
        if ($keys !== array_keys($data)) {
            $keys = array_keys($data);
            $columns = implode(',', array_map(fn($key) => identifier($table, $key), $keys));
            $marks = implode(',', array_fill(0, count($keys), '?'));
            $stmt = $db->prepare("INSERT INTO $name ($columns) VALUES ($marks)");
        }
        $stmt->execute(rowValues($table, $data));
        $ids[] = (int)$db->lastInsertId();
    }
    return $ids;
}

function change(string $table, int $id, array $data): void {
    check(modify($table, ['id' => $id], $data) === 1, 'Record unavailable', 404);
}

function modify(string $table, array $filter, array $data): int {
    global $db;
    if (!$filter || $table === 'audit_events') throw new LogicException('Update denied');
    $name = writableTable($table);
    $params = rowValues($table, $data);
    $set = implode(',', array_map(fn($key) => identifier($table, $key).' = ?', array_keys($data)));
    $where = sqlConditions($table, $filter, $params);
    $stmt = $db->prepare("UPDATE $name SET $set WHERE $where");
    $stmt->execute($params);
    return $stmt->rowCount();
}

function removeRows(string $table, array $filter): void {
    global $db;
    if (!$filter || !in_array($table, ['request_limits', 'branch_grants', 'ticket_skills'], true)) {
        throw new LogicException('Delete denied');
    }
    $name = writableTable($table);
    $params = [];
    $where = sqlConditions($table, $filter, $params);
    $stmt = $db->prepare("DELETE FROM $name WHERE $where");
    $stmt->execute($params);
}

function totalQty(string $table, array $filter): string {
    global $db;
    $name = identifier($table);
    $params = [];
    $where = sqlConditions($table, $filter, $params);
    $stmt = $db->prepare("SELECT COALESCE(SUM(qty),0) FROM $name WHERE $where");
    $stmt->execute($params);
    return (string)$stmt->fetchColumn();
}
