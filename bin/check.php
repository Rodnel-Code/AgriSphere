<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../config/database.php';
try {
    $db = connect();
    $columns = tableColumns();
    foreach ($columns as $table => $fields) {
        $names = implode(',', array_map(fn($key) => identifier($table, $key), $fields));
        $db->query("SELECT $names FROM ".identifier($table)." LIMIT 0");
    }
    echo "Connected to MySQL database ".databaseName().". Verified ".count($columns)." tables and their columns.\n";
    foreach (['roles','permissions','role_permissions'] as $table) {
        $count = $db->query('SELECT COUNT(*) FROM '.identifier($table))->fetchColumn();
        echo "$table = $count\n";
        if (!$count) exit(2);
    }
} catch (PDOException $e) {
    fwrite(STDERR, "MySQL check failed (".($e->errorInfo[1] ?? $e->getCode())."). Check the server, credentials and database.sql import.\n");
    exit(1);
}
