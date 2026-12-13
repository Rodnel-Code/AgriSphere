<?php
declare(strict_types=1);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
$secret = getenv('CRON_SECRET');
if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !$secret || strlen($secret) < 16 ||
    !hash_equals('Bearer '.$secret, $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    http_response_code(403);
    exit;
}
define('AIES_SCHEDULED_REQUEST', true);
try {
    require __DIR__.'/../bin/scheduled.php';
} catch (Throwable $error) {
    error_log('Scheduled checks failed: '.get_class($error).' in '.basename($error->getFile()).':'.$error->getLine());
    http_response_code(500);
    echo "Scheduled checks failed.\n";
}
