<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();

/** Creates a draft invoice, or replaces the contents of one that is still a draft. */

$invoiceId = (int) post_str('invoice_id', '0');
require_permission($invoiceId > 0 ? 'invoices.edit' : 'invoices.create');
enforce_tenant_lock_for_write();

$tenantId = (int) current_tenant_id();
$customerId = (int) post_str('customer_id', '0');
$bookingId = (int) post_str('booking_id', '0');
$issueDate = post_str('issue_date', date('Y-m-d'));
$dueDate = post_str('due_date');
$taxAmount = parse_money(post_str('tax_amount', '0'));
if ($taxAmount === null || !is_date($issueDate) || ($dueDate !== '' && !is_date($dueDate))) {
    flash('error', 'Check the dates and the tax amount, then save again.');
    action_redirect_back('modules/invoices/index.php');
}
if ($dueDate !== '' && $dueDate < $issueDate) {
    flash('error', 'The due date cannot be before the issue date.');
    action_redirect_back('modules/invoices/index.php');
}

$lineTypes = isset($_POST['line_type']) && is_array($_POST['line_type']) ? $_POST['line_type'] : [];
$lineItemIds = isset($_POST['item_id']) && is_array($_POST['item_id']) ? $_POST['item_id'] : [];
$lineServiceIds = isset($_POST['service_id']) && is_array($_POST['service_id']) ? $_POST['service_id'] : [];
$lineDescriptions = isset($_POST['line_description']) && is_array($_POST['line_description']) ? $_POST['line_description'] : [];
$lineChargeTypes = isset($_POST['item_charge_type']) && is_array($_POST['item_charge_type']) ? $_POST['item_charge_type'] : [];
$lineQuantities = isset($_POST['quantity']) && is_array($_POST['quantity']) ? $_POST['quantity'] : [];
$lineRates = isset($_POST['rate']) && is_array($_POST['rate']) ? $_POST['rate'] : [];

if ($customerId <= 0) {
    flash('error', 'Customer is required to create invoice.');
    action_redirect_back('modules/invoices/index.php');
}

require_tenant_record('customers', $customerId, 'customer', 'modules/invoices/index.php');
if ($bookingId > 0) {
    require_tenant_record('bookings', $bookingId, 'booking', 'modules/invoices/index.php');
}

if (!$lineTypes) {
    flash('error', 'Add at least one invoice line item.');
    action_redirect_back('modules/invoices/index.php');
}

$mysqli = db();
$lines = [];
$subtotal = 0.0;

for ($idx = 0; $idx < count($lineTypes); $idx++) {
    $type = strtolower(trim((string) ($lineTypes[$idx] ?? 'custom')));
    if (!in_array($type, ['item', 'service', 'custom'], true)) {
        $type = 'custom';
    }

    $qty = (int) ($lineQuantities[$idx] ?? 0);
    $rate = (float) parse_money((string) ($lineRates[$idx] ?? '0'));
    if ($qty <= 0) {
        continue;
    }

    $referenceId = null;
    $description = trim((string) ($lineDescriptions[$idx] ?? ''));

    if ($type === 'item') {
        $itemId = (int) ($lineItemIds[$idx] ?? 0);
        if ($itemId <= 0) {
            continue;
        }
        $itemStmt = $mysqli->prepare('SELECT item_name FROM items WHERE id = ? AND tenant_id = ? LIMIT 1');
        $itemStmt->bind_param('ii', $itemId, $tenantId);
        $itemStmt->execute();
        $item = $itemStmt->get_result()->fetch_assoc();
        $itemStmt->close();
        if (!$item) {
            continue;
        }
        $chargeType = strtolower(trim((string) ($lineChargeTypes[$idx] ?? 'hire')));
        if (!in_array($chargeType, ['hire', 'buy'], true)) {
            $chargeType = 'hire';
        }
        $referenceId = $itemId;
        $description = (string) $item['item_name'] . ' (' . ucfirst($chargeType) . ')';
    } elseif ($type === 'service') {
        $serviceId = (int) ($lineServiceIds[$idx] ?? 0);
        if ($serviceId <= 0) {
            continue;
        }
        $serviceStmt = $mysqli->prepare('SELECT service_name FROM services WHERE id = ? AND tenant_id = ? LIMIT 1');
        $serviceStmt->bind_param('ii', $serviceId, $tenantId);
        $serviceStmt->execute();
        $service = $serviceStmt->get_result()->fetch_assoc();
        $serviceStmt->close();
        if (!$service) {
            continue;
        }
        $referenceId = $serviceId;
        if ($description === '') {
            $description = (string) $service['service_name'];
        }
    } elseif ($description === '') {
        continue;
    }

    $amount = round($qty * $rate, 2);
    $subtotal = round($subtotal + $amount, 2);
    $lines[] = [
        'type' => $type,
        'reference_id' => $referenceId,
        'description' => $description,
        'quantity' => $qty,
        'rate' => $rate,
        'amount' => $amount,
    ];
}

if (!$lines) {
    flash('error', 'Please add valid line items before saving the invoice.');
    action_redirect_back('modules/invoices/index.php');
}

$total = round($subtotal + $taxAmount, 2);
if ($total > MONEY_MAX) {
    flash('error', 'That total is too large. Check the quantities and rates.');
    action_redirect_back('modules/invoices/index.php');
}

$isNew = $invoiceId <= 0;
$saved = action_transaction(function () use ($tenantId, $invoiceId, $isNew, $customerId, $bookingId, $issueDate, $dueDate, $subtotal, $taxAmount, $total, $lines): array {
    $details = [
        'booking_id' => $bookingId ?: null, 'customer_id' => $customerId, 'issue_date' => $issueDate, 'due_date' => $dueDate !== '' ? $dueDate : null,
        'subtotal' => (string) $subtotal, 'tax_amount' => (string) $taxAmount, 'total_amount' => (string) $total, 'balance_amount' => (string) $total,
        'terms' => post_str('terms'),
    ];
    if ($isNew) {
        $number = next_document_number('INV');
        $invoiceId = db_insert('invoices', $details + ['tenant_id' => $tenantId, 'invoice_no' => $number, 'created_by' => (int) auth_user()['id']]);
        $old = null;
    } else {
        $old = lock_invoice($invoiceId);
        if ($old['invoice_status'] !== 'draft') {
            throw new RecordError('Invoice ' . $old['invoice_no'] . ' has been issued, so it cannot be edited. Cancel it and create a new one instead.');
        }
        $number = (string) $old['invoice_no'];
        $set = implode(', ', array_map(function (string $column): string {
            return $column . ' = ?';
        }, array_keys($details)));
        db_run('UPDATE invoices SET ' . $set . ', updated_at = NOW() WHERE id = ? AND tenant_id = ?', array_merge(array_values($details), [$invoiceId, $tenantId]));
        db_run('DELETE FROM invoice_items WHERE invoice_id = ? AND tenant_id = ?', [$invoiceId, $tenantId]);
    }
    foreach ($lines as $line) {
        db_insert('invoice_items', [
            'tenant_id' => $tenantId, 'invoice_id' => $invoiceId, 'line_type' => $line['type'], 'reference_id' => $line['reference_id'],
            'line_description' => text_limit($line['description'], 255), 'quantity' => $line['quantity'], 'rate' => (string) $line['rate'], 'amount' => (string) $line['amount'],
        ]);
    }

    return ['id' => $invoiceId, 'invoice_no' => $number, 'total' => $total, 'old' => $old];
}, 'modules/invoices/index.php');

$old = $saved['old'] ? ['total' => $saved['old']['total_amount'], 'customer_id' => $saved['old']['customer_id']] : null;
audit_log('invoices', $isNew ? 'create' : 'edit', 'invoices', $saved['id'], $old, ['invoice_no' => $saved['invoice_no'], 'total' => $total]);
flash('success', $isNew ? 'Invoice ' . $saved['invoice_no'] . ' saved as a draft. Issue it when it is ready for the customer.' : 'Invoice ' . $saved['invoice_no'] . ' updated.');
action_redirect_back('modules/invoices/index.php');
