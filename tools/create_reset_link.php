<?php
declare(strict_types=1);

/** Create a password reset link when email is not available: php tools/create_reset_link.php person@example.com */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/functions.php';

$accounts = auth_accounts_by_email((string) ($argv[1] ?? ''));
if (!$accounts) {
    echo 'No account uses that email.' . PHP_EOL;
    exit(1);
}
foreach ($accounts as $account) {
    echo $account['workspace'] . ': ' . auth_create_reset_link($account) . PHP_EOL;
}
