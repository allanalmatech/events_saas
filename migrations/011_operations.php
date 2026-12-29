<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/tenant_links.php';

/**
 * Operations: team duties, return dates, items given back to their owners,
 * closed worker issues, and invoices for damaged or missing items. Each step
 * checks first, so it can run again after a partial failure.
 */
return function (mysqli $mysqli): void {
    $columns = [
        'bookings' => ['return_date' => 'DATE DEFAULT NULL AFTER event_date'],
        'booking_workers' => ['duty' => 'VARCHAR(80) DEFAULT NULL AFTER worker_user_id'],
        'worker_accountability' => [
            'resolved_at' => 'DATETIME DEFAULT NULL',
            'resolved_by' => 'INT UNSIGNED DEFAULT NULL',
            'resolution' => 'VARCHAR(255) DEFAULT NULL',
        ],
        'outsourced_items' => [
            'returned_at' => 'DATETIME DEFAULT NULL',
            'returned_by' => 'INT UNSIGNED DEFAULT NULL',
        ],
        // Set only on an invoice that charges for what a return found damaged or missing.
        'invoices' => ['return_id' => 'INT UNSIGNED DEFAULT NULL AFTER booking_id'],
    ];
    foreach ($columns as $table => $added) {
        foreach ($added as $name => $definition) {
            if ($mysqli->query("SHOW COLUMNS FROM `$table` LIKE '$name'")->num_rows === 0
                && !$mysqli->query("ALTER TABLE `$table` ADD COLUMN `$name` $definition")) {
                throw new RuntimeException('Operations update failed: ' . $mysqli->error);
            }
        }
    }

    apply_tenant_links($mysqli);
};
