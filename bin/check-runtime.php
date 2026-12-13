<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
foreach (['pdo_mysql', 'bcmath', 'mbstring', 'openssl'] as $extension) {
    if (!extension_loaded($extension)) throw new RuntimeException("Missing PHP extension: $extension");
}
if (PHP_VERSION_ID < 80200 || !in_array('argon2id', password_algos(), true)) {
    throw new RuntimeException('Requires PHP 8.2+, PDO MySQL and Argon2id');
}
if (!class_exists(PHPMailer\PHPMailer\PHPMailer::class)) throw new RuntimeException('Missing PHPMailer');
foreach (['database/columns.json', 'resources/home.html', 'resources/stitch/01.html',
          'public/index.php', 'public/assets/app.js', 'public/assets/images/image.png'] as $file) {
    if (!is_readable("$root/$file")) throw new RuntimeException("Missing application file: $file");
}
echo "Runtime requirements satisfied.\n";
