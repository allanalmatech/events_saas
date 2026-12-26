<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/migrator.php';

action_require_post();
require_director();

$messages = [];
try {
    runMigrations(db(), __DIR__ . '/../migrations', $messages);
    audit_log('settings', 'database_update', 'migrations', null, null, $messages);
    flash('success', 'The database is up to date.');
} catch (Throwable $exception) {
    error_log('Database update failed: ' . $exception->getMessage());
    flash('error', 'The database update stopped. ' . $exception->getMessage());
}

redirect('dashboard.php');
