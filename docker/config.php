<?php
declare(strict_types=1);

/** Container settings, read from environment variables. */

function container_setting(string $name, ?string $default = null): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        if ($default === null) {
            throw new RuntimeException('Missing environment variable: ' . $name);
        }
        return $default;
    }
    return $value;
}

define('APP_NAME', container_setting('APP_NAME', 'EventSaaS'));
define('APP_URL', rtrim(container_setting('APP_URL'), '/'));
define('APP_TIMEZONE', container_setting('APP_TIMEZONE', 'Africa/Kampala'));
define('APP_CURRENCY', container_setting('APP_CURRENCY', 'UGX'));

define('DB_HOST', container_setting('DB_HOST'));
define('DB_PORT', (int) container_setting('DB_PORT', '3306'));
define('DB_NAME', container_setting('DB_NAME'));
define('DB_USER', container_setting('DB_USER'));
define('DB_PASS', container_setting('DB_PASS'));

date_default_timezone_set(APP_TIMEZONE);
