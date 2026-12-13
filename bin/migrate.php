<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../config/database.php';

$db = connect(false);
$name = databaseName();
$check = $db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
$check->execute([$name]);
if ($check->fetchColumn()) throw new RuntimeException("Refusing nonempty database $name");

// The bundled installer uses single statements ending at a line break.
$sql = file_get_contents(__DIR__.'/../database.sql');
$sql = str_replace('`agrisphere`', "`$name`", $sql);
foreach (preg_split('/;[ \t]*(?:\R|$)/', trim($sql), -1, PREG_SPLIT_NO_EMPTY) as $statement) {
    if (trim($statement) !== '') $db->exec($statement);
}
echo "Initialized $name with tables, roles and permissions.\n";
