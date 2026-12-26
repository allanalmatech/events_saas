<?php
declare(strict_types=1);

/** Apply database updates from the command line: php tools/migrate.php */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/migrator.php';

$messages = [];
try {
    runMigrations(db(), __DIR__ . '/../migrations', $messages);
    $code = 0;
} catch (Throwable $exception) {
    $messages[] = 'Stopped: ' . $exception->getMessage();
    $code = 1;
}
echo implode(PHP_EOL, $messages) . PHP_EOL;
exit($code);
