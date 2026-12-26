<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/tenant_links.php';

/**
 * Bookkeeping: expenses, cancelled payments, invoice stages and document
 * numbers. Each step checks first, so it can run again after a partial failure.
 */
return function (mysqli $mysqli): void {
    $run = function (string $sql) use ($mysqli): void {
        if (!$mysqli->query($sql)) {
            throw new RuntimeException('Bookkeeping update failed: ' . $mysqli->error);
        }
    };
    $addColumns = function (string $table, array $columns) use ($mysqli, $run): void {
        foreach ($columns as $name => $definition) {
            if ($mysqli->query("SHOW COLUMNS FROM `$table` LIKE '$name'")->num_rows === 0) {
                $run("ALTER TABLE `$table` ADD COLUMN `$name` $definition");
            }
        }
    };

    $addColumns('invoices', [
        'finalized_at' => 'DATETIME DEFAULT NULL',
        'finalized_by' => 'INT UNSIGNED DEFAULT NULL',
        'voided_at' => 'DATETIME DEFAULT NULL',
        'voided_by' => 'INT UNSIGNED DEFAULT NULL',
        'void_reason' => 'VARCHAR(255) DEFAULT NULL',
    ]);
    $addColumns('payments', [
        'payment_status' => "ENUM('recorded','void') NOT NULL DEFAULT 'recorded'",
        'voided_at' => 'DATETIME DEFAULT NULL',
        'voided_by' => 'INT UNSIGNED DEFAULT NULL',
        'void_reason' => 'VARCHAR(255) DEFAULT NULL',
        'submission_key' => 'CHAR(32) DEFAULT NULL',
    ]);
    if ($mysqli->query("SHOW INDEX FROM payments WHERE Key_name = 'uq_payments_submission'")->num_rows === 0) {
        $run('ALTER TABLE payments ADD UNIQUE KEY uq_payments_submission (tenant_id, submission_key), ADD KEY idx_payments_tenant_date (tenant_id, payment_date)');
    }
    $addColumns('booking_items', ['dispatched_at' => 'DATETIME DEFAULT NULL']);

    $run("CREATE TABLE IF NOT EXISTS document_counters (
        tenant_id INT UNSIGNED NOT NULL,
        prefix VARCHAR(10) NOT NULL,
        counter_year SMALLINT UNSIGNED NOT NULL,
        last_number INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (tenant_id, prefix, counter_year),
        CONSTRAINT fk_document_counters_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $run("CREATE TABLE IF NOT EXISTS expenses (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT UNSIGNED NOT NULL,
        expense_no VARCHAR(80) NOT NULL,
        expense_date DATE NOT NULL,
        category_key VARCHAR(40) NOT NULL,
        description VARCHAR(255) NOT NULL,
        payee_name VARCHAR(150) DEFAULT NULL,
        amount DECIMAL(14,2) NOT NULL,
        payment_method VARCHAR(50) NOT NULL,
        payment_reference VARCHAR(80) DEFAULT NULL,
        booking_id INT UNSIGNED DEFAULT NULL,
        outsourced_item_id INT UNSIGNED DEFAULT NULL,
        expense_status ENUM('recorded','void') NOT NULL DEFAULT 'recorded',
        voided_at DATETIME DEFAULT NULL,
        voided_by INT UNSIGNED DEFAULT NULL,
        void_reason VARCHAR(255) DEFAULT NULL,
        submission_key CHAR(32) DEFAULT NULL,
        created_by INT UNSIGNED DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_expenses_no (tenant_id, expense_no),
        UNIQUE KEY uq_expenses_submission (tenant_id, submission_key),
        KEY idx_expenses_tenant_date (tenant_id, expense_date),
        CONSTRAINT fk_expenses_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    apply_tenant_links($mysqli);

    $run("INSERT INTO permissions (permission_key, module_key, action_key, permission_label) VALUES
        ('books.view', 'books', 'view', 'View money overview and customer statements'),
        ('expenses.view', 'expenses', 'view', 'View expenses'),
        ('expenses.create', 'expenses', 'create', 'Record expenses'),
        ('expenses.edit', 'expenses', 'edit', 'Cancel expenses')
        ON DUPLICATE KEY UPDATE permission_label = VALUES(permission_label)");
    $run("UPDATE permissions SET permission_label = 'Cancel payments' WHERE permission_key = 'payments.edit'");
    $run("UPDATE permissions SET permission_label = 'Edit and issue invoices' WHERE permission_key = 'invoices.edit'");
    $run("UPDATE permissions SET permission_label = 'Cancel invoices' WHERE permission_key = 'invoices.delete'");

    // There was no way to issue an invoice before, so one with money against it counts as issued.
    $run("UPDATE invoices SET invoice_status = 'finalized', finalized_at = NOW() WHERE invoice_status = 'draft' AND amount_paid > 0");

    // A receipt and a payment used to be typed in separately. Pair the ones that
    // plainly describe the same money: same invoice, amount and day. The rest are
    // left alone and listed on the Receipts page for a person to decide.
    $pairs = $mysqli->query('SELECT r.id AS receipt_id, p.id AS payment_id
        FROM receipts r
        INNER JOIN payments p ON p.tenant_id = r.tenant_id AND p.invoice_id = r.invoice_id AND p.amount = r.amount_paid AND p.payment_date = r.receipt_date AND p.receipt_id IS NULL
        WHERE NOT EXISTS (SELECT 1 FROM payments x WHERE x.receipt_id = r.id)
        ORDER BY r.id, p.id')->fetch_all(MYSQLI_ASSOC);
    $used = [];
    foreach ($pairs as $pair) {
        if (isset($used['r' . $pair['receipt_id']]) || isset($used['p' . $pair['payment_id']])) {
            continue;
        }
        $used['r' . $pair['receipt_id']] = $used['p' . $pair['payment_id']] = true;
        $run('UPDATE payments SET receipt_id = ' . (int) $pair['receipt_id'] . ' WHERE id = ' . (int) $pair['payment_id']);
    }

    $run("UPDATE bookings b SET
        total_amount = (SELECT COALESCE(SUM(amount), 0) FROM booking_items WHERE booking_id = b.id) + (SELECT COALESCE(SUM(amount), 0) FROM booking_services WHERE booking_id = b.id),
        amount_paid = (SELECT COALESCE(SUM(amount_paid), 0) FROM invoices WHERE booking_id = b.id AND invoice_status <> 'void'),
        updated_at = updated_at");
    $run('UPDATE bookings SET balance_amount = GREATEST(total_amount - amount_paid, 0), updated_at = updated_at');
};
