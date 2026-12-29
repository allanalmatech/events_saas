<?php
declare(strict_types=1);

/**
 * Every place where one tenant-owned row points at another.
 *
 * The database enforces each of these as a (tenant_id, id) foreign key, so a
 * row can only ever point at a record of the same tenant, even if a page or
 * action forgets to check. When you add a table that references another
 * tenant-owned table, add it here and add a migration that calls
 * apply_tenant_links().
 *
 * [child table, child column, parent table, on delete, child tenant column]
 */
function tenant_links(): array
{
    return [
        ['item_categories', 'parent_id', 'item_categories', 'RESTRICT', 'tenant_id'],
        ['items', 'category_id', 'item_categories', 'RESTRICT', 'tenant_id'],
        ['item_stock_movements', 'item_id', 'items', 'CASCADE', 'tenant_id'],
        ['bookings', 'customer_id', 'customers', 'RESTRICT', 'tenant_id'],
        ['booking_items', 'booking_id', 'bookings', 'CASCADE', 'tenant_id'],
        ['booking_items', 'item_id', 'items', 'RESTRICT', 'tenant_id'],
        ['booking_services', 'booking_id', 'bookings', 'CASCADE', 'tenant_id'],
        ['booking_services', 'service_id', 'services', 'RESTRICT', 'tenant_id'],
        ['booking_workers', 'booking_id', 'bookings', 'CASCADE', 'tenant_id'],
        ['booking_workers', 'worker_user_id', 'tenant_users', 'RESTRICT', 'tenant_id'],
        ['worker_accountability', 'booking_id', 'bookings', 'CASCADE', 'tenant_id'],
        ['worker_accountability', 'worker_user_id', 'tenant_users', 'RESTRICT', 'tenant_id'],
        ['event_status_history', 'booking_id', 'bookings', 'CASCADE', 'tenant_id'],
        ['outsourced_items', 'booking_id', 'bookings', 'RESTRICT', 'tenant_id'],
        ['returns', 'booking_id', 'bookings', 'CASCADE', 'tenant_id'],
        ['return_items', 'return_id', 'returns', 'CASCADE', 'tenant_id'],
        ['return_items', 'booking_item_id', 'booking_items', 'RESTRICT', 'tenant_id'],
        ['invoices', 'customer_id', 'customers', 'RESTRICT', 'tenant_id'],
        ['invoices', 'booking_id', 'bookings', 'RESTRICT', 'tenant_id'],
        ['invoices', 'return_id', 'returns', 'RESTRICT', 'tenant_id'],
        ['invoice_items', 'invoice_id', 'invoices', 'CASCADE', 'tenant_id'],
        ['receipts', 'invoice_id', 'invoices', 'CASCADE', 'tenant_id'],
        ['payments', 'invoice_id', 'invoices', 'CASCADE', 'tenant_id'],
        ['payments', 'receipt_id', 'receipts', 'RESTRICT', 'tenant_id'],
        ['expenses', 'booking_id', 'bookings', 'RESTRICT', 'tenant_id'],
        ['expenses', 'outsourced_item_id', 'outsourced_items', 'RESTRICT', 'tenant_id'],
        ['ticket_replies', 'ticket_id', 'support_tickets', 'CASCADE', 'tenant_id'],
        ['tenant_users', 'role_id', 'roles', 'RESTRICT', 'tenant_id'],
        ['user_roles', 'user_id', 'tenant_users', 'CASCADE', 'tenant_id'],
        ['user_roles', 'role_id', 'roles', 'CASCADE', 'tenant_id'],
        ['role_permissions', 'role_id', 'roles', 'CASCADE', 'tenant_id'],
        ['user_permissions', 'user_id', 'tenant_users', 'CASCADE', 'tenant_id'],
        ['marketplace_catalogue', 'item_id', 'items', 'RESTRICT', 'tenant_id'],
        ['marketplace_catalogue', 'service_id', 'services', 'RESTRICT', 'tenant_id'],
        ['hire_requests', 'from_booking_id', 'bookings', 'RESTRICT', 'from_tenant_id'],
        ['hire_requests', 'to_booking_id', 'bookings', 'RESTRICT', 'to_tenant_id'],
        ['hire_request_stock', 'item_id', 'items', 'CASCADE', 'tenant_id'],
        ['hire_request_stock', 'service_id', 'services', 'CASCADE', 'tenant_id'],
        ['marketplace_listing_images', 'listing_id', 'marketplace_catalogue', 'CASCADE', 'tenant_id'],
        ['marketplace_listing_comments', 'user_id', 'tenant_users', 'CASCADE', 'tenant_id'],
        ['marketplace_listing_likes', 'user_id', 'tenant_users', 'CASCADE', 'tenant_id'],
        ['marketplace_listing_views', 'viewer_user_id', 'tenant_users', 'CASCADE', 'viewer_tenant_id'],
        ['tenant_billing_invoices', 'subscription_id', 'tenant_subscriptions', 'RESTRICT', 'tenant_id'],
        ['tenant_billing_payments', 'billing_invoice_id', 'tenant_billing_invoices', 'CASCADE', 'tenant_id'],
        ['tenant_billing_reminders', 'billing_invoice_id', 'tenant_billing_invoices', 'RESTRICT', 'tenant_id'],
    ];
}

/** The links whose tables exist so far. Early updates run before later tables are created. */
function existing_tenant_links(mysqli $mysqli): array
{
    $columns = [];
    $result = $mysqli->query('SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()');
    while ($row = $result->fetch_assoc()) {
        $columns[$row['t'] . '.' . $row['c']] = true;
    }

    return array_values(array_filter(tenant_links(), function (array $link) use ($columns): bool {
        return isset($columns[$link[0] . '.' . $link[1]], $columns[$link[2] . '.id']);
    }));
}

/** Rows that already point at another tenant's record: ['table.column' => [row ids]]. */
function tenant_link_violations(mysqli $mysqli): array
{
    $found = [];
    foreach (existing_tenant_links($mysqli) as [$child, $column, $parent, , $tenantColumn]) {
        $result = $mysqli->query("SELECT c.id FROM `$child` c INNER JOIN `$parent` p ON p.id = c.`$column` WHERE p.tenant_id <> c.`$tenantColumn` ORDER BY c.id");
        if ($result && $result->num_rows > 0) {
            $found[$child . '.' . $column] = array_map('intval', array_column($result->fetch_all(MYSQLI_ASSOC), 'id'));
        }
    }

    return $found;
}

/** Adds any missing key or constraint. Safe to run again after a partial failure. */
function apply_tenant_links(mysqli $mysqli): void
{
    $violations = tenant_link_violations($mysqli);
    if ($violations) {
        $lines = [];
        foreach ($violations as $where => $ids) {
            $lines[] = $where . ' (row ' . implode(', ', array_slice($ids, 0, 20)) . (count($ids) > 20 ? ', and more' : '') . ')';
        }
        throw new RuntimeException('Some records point at another tenant\'s data and must be corrected first: ' . implode('; ', $lines));
    }

    $exists = function (string $view, string $column, string $table, string $name) use ($mysqli): bool {
        $stmt = $mysqli->prepare("SELECT 1 FROM information_schema.$view WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND $column = ? LIMIT 1");
        $stmt->bind_param('ss', $table, $name);
        $stmt->execute();
        $found = (bool) $stmt->get_result()->fetch_row();
        $stmt->close();
        return $found;
    };
    $run = function (string $sql) use ($mysqli): void {
        if (!$mysqli->query($sql)) {
            throw new RuntimeException('Could not add tenant protection: ' . $mysqli->error);
        }
    };

    foreach (array_unique(array_column(existing_tenant_links($mysqli), 2)) as $parent) {
        if (!$exists('STATISTICS', 'INDEX_NAME', $parent, 'uq_tenant_row')) {
            $run("ALTER TABLE `$parent` ADD UNIQUE KEY uq_tenant_row (tenant_id, id)");
        }
    }
    foreach (existing_tenant_links($mysqli) as [$child, $column, $parent, $onDelete, $tenantColumn]) {
        $name = 'fk_tenant_' . $child . '_' . $column;
        if (!$exists('TABLE_CONSTRAINTS', 'CONSTRAINT_NAME', $child, $name)) {
            $run("ALTER TABLE `$child` ADD CONSTRAINT `$name` FOREIGN KEY (`$tenantColumn`, `$column`) REFERENCES `$parent` (tenant_id, id) ON DELETE $onDelete");
        }
    }
}
