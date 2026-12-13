<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
foreach (['mongodb', 'bcmath', 'mbstring', 'openssl'] as $extension) {
    if (!extension_loaded($extension)) throw new RuntimeException("Missing PHP extension: $extension");
}
if (PHP_VERSION_ID < 80200 || (int)phpversion('mongodb') !== 2 || !in_array('argon2id', password_algos(), true)) {
    throw new RuntimeException('Requires PHP 8.2+, MongoDB driver 2.x and Argon2id');
}
if (!class_exists(PHPMailer\PHPMailer\PHPMailer::class)) throw new RuntimeException('Missing PHPMailer');
foreach (['database/migrations/mongo.json', 'resources/home.html', 'resources/stitch/01.html',
          'public/index.php', 'public/assets/app.js', 'public/assets/images/image.png'] as $file) {
    if (!is_readable("$root/$file")) throw new RuntimeException("Missing application file: $file");
}
echo "Runtime requirements satisfied.\n";
