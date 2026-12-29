<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/query.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/tenant.php';
require_once __DIR__ . '/bookkeeping.php';
require_once __DIR__ . '/stock.php';
require_once __DIR__ . '/hires.php';
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/subscription.php';
require_once __DIR__ . '/feature_limits.php';
require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/marketplace.php';
require_once __DIR__ . '/mail.php';

set_exception_handler(function (Throwable $exception): void {
    error_log((string) $exception);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $exception->getMessage() . PHP_EOL);
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    include __DIR__ . '/../templates/error_page.php';
    exit;
});

function app_boot(): void
{
    start_secure_session();
    auth_refresh();

    $tz = $_SESSION['auth_user']['timezone'] ?? null;
    if (is_string($tz) && $tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
        date_default_timezone_set($tz);
    }
}

app_boot();
