<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';

function action_require_post(): void
{
    if (!is_post()) {
        method_not_allowed();
    }
    verify_csrf_or_fail();
}

function action_redirect_back(string $fallback = 'dashboard.php'): void
{
    $target = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if (strpos($target, app_url() . '/') !== 0) {
        $target = app_url($fallback);
    }
    header('Location: ' . $target);
    exit;
}

/** Stops the action unless the record belongs to the signed-in tenant. */
function require_tenant_record(string $table, int $id, string $label, string $fallback): void
{
    if (!tenant_owns($table, $id)) {
        flash('error', 'That ' . $label . ' could not be found. Refresh the page and choose again.');
        action_redirect_back($fallback);
    }
}

/**
 * Saves everything in $work together. When it throws a RecordError, nothing is
 * saved and the person sees why.
 */
function action_transaction(callable $work, string $fallback)
{
    try {
        return db_transaction($work);
    } catch (RecordError $exception) {
        flash('error', $exception->getMessage());
        action_redirect_back($fallback);
    }
}
