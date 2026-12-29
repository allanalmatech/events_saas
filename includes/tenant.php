<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function current_tenant_id(): ?int
{
    $user = auth_user();
    if (!$user || !isset($user['tenant_id']) || $user['tenant_id'] === null) {
        return null;
    }

    return (int) $user['tenant_id'];
}

function tenant_scope_sql(string $field = 'tenant_id'): string
{
    $tenantId = current_tenant_id();
    if ($tenantId === null) {
        return '1=0';
    }

    return $field . ' = ' . (int) $tenantId;
}

/** Whether a record in a tenant-owned table belongs to the tenant that is signed in. */
function tenant_owns(string $table, int $id): bool
{
    $tables = ['bookings', 'booking_items', 'booking_workers', 'customers', 'expenses', 'invoices', 'item_categories', 'items', 'marketplace_catalogue', 'outsourced_items', 'payments', 'receipts', 'returns', 'roles', 'services', 'support_tickets', 'tenant_users', 'worker_accountability'];
    if (!in_array($table, $tables, true)) {
        throw new InvalidArgumentException('Not a tenant-owned table: ' . $table);
    }

    $tenantId = current_tenant_id();
    if ($tenantId === null || $id <= 0) {
        return false;
    }

    $stmt = db()->prepare('SELECT 1 FROM ' . $table . ' WHERE id = ? AND tenant_id = ? LIMIT 1');
    $stmt->bind_param('ii', $id, $tenantId);
    $stmt->execute();
    $found = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();

    return $found;
}

/**
 * Businesses this tenant may message: those with a public marketplace profile,
 * and those that have already been in touch, by message or with a request to hire.
 * Others stay invisible.
 */
function contactable_tenants(int $tenantId): array
{
    $stmt = db()->prepare('SELECT t.id, COALESCE(NULLIF(mp.public_name, ""), t.business_name) AS business_name
        FROM tenants t
        LEFT JOIN marketplace_profiles mp ON mp.tenant_id = t.id
        WHERE t.id <> ? AND t.account_status = "active"
          AND (mp.is_public = 1 OR EXISTS (SELECT 1 FROM tenant_messages m WHERE m.from_tenant_id = t.id AND m.to_tenant_id = ?)
               OR EXISTS (SELECT 1 FROM hire_requests h WHERE (h.from_tenant_id = t.id AND h.to_tenant_id = ?) OR (h.status = "accepted" AND h.to_tenant_id = t.id AND h.from_tenant_id = ?)))
        ORDER BY business_name');
    $stmt->bind_param('iiii', $tenantId, $tenantId, $tenantId, $tenantId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

function current_tenant_branding(): array
{
    static $cache = [];

    $tenantId = current_tenant_id();
    if ($tenantId === null || $tenantId <= 0) {
        return [
            'business_name' => APP_NAME,
            'business_initials' => '',
            'logo_path' => '',
        ];
    }

    if (isset($cache[$tenantId])) {
        return $cache[$tenantId];
    }

    $branding = [
        'business_name' => APP_NAME,
        'business_initials' => '',
        'logo_path' => '',
    ];

    $stmt = db()->prepare('SELECT business_name, business_initials, logo_path FROM tenants WHERE id = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $tenantId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $branding['business_name'] = (string) ($row['business_name'] ?? APP_NAME);
            $branding['business_initials'] = (string) ($row['business_initials'] ?? '');
            $branding['logo_path'] = (string) ($row['logo_path'] ?? '');
        }
    }

    $cache[$tenantId] = $branding;
    return $branding;
}

function tenant_lock_state(int $tenantId): array
{
    $mysqli = db();
    $stmt = $mysqli->prepare('SELECT lock_mode, amount_due, due_date, grace_expires_at FROM tenant_account_locks WHERE tenant_id = ? AND is_active = 1 ORDER BY locked_at DESC LIMIT 1');
    if (!$stmt) {
        return ['locked' => false, 'mode' => null];
    }

    $stmt->bind_param('i', $tenantId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    if (!$row) {
        return ['locked' => false, 'mode' => null];
    }

    return [
        'locked' => true,
        'mode' => $row['lock_mode'],
        'amount_due' => $row['amount_due'],
        'due_date' => $row['due_date'],
        'grace_expires_at' => $row['grace_expires_at'],
    ];
}

function enforce_tenant_lock_for_write(): void
{
    $tenantId = current_tenant_id();
    if ($tenantId === null) {
        return;
    }

    $lock = tenant_lock_state($tenantId);
    if (!$lock['locked']) {
        return;
    }

    if ($lock['mode'] === 'hard') {
        flash('error', 'Account is hard-locked. Access billing/support only.');
        redirect('modules/billing/index.php');
    }

    flash('error', 'Account is soft-locked. New record creation is disabled until billing is cleared.');
    redirect('modules/subscriptions/index.php');
}

function enforce_tenant_hard_lock_for_module(string $moduleKey): void
{
    $tenantId = current_tenant_id();
    if ($tenantId === null) {
        return;
    }

    $lock = tenant_lock_state($tenantId);
    if (!$lock['locked'] || $lock['mode'] !== 'hard') {
        return;
    }

    $allowedModules = ['billing', 'subscriptions', 'tickets', 'notifications'];
    if (in_array($moduleKey, $allowedModules, true)) {
        return;
    }

    flash('error', 'Your account is hard-locked. Access is limited to billing and support modules.');
    redirect('modules/billing/index.php');
}
