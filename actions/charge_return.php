<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('invoices.create');
enforce_tenant_lock_for_write();

/** Drafts an invoice for what a return found damaged or missing. */

$tenantId = (int) current_tenant_id();
$returnId = (int) post_str('return_id', '0');
$fallback = 'modules/returns/index.php';
require_tenant_record('returns', $returnId, 'return', $fallback);
$rates = isset($_POST['rate']) && is_array($_POST['rate']) ? $_POST['rate'] : [];

$invoice = action_transaction(function () use ($tenantId, $returnId, $rates): array {
    $return = db_row('SELECT r.id, r.booking_id, b.customer_id FROM returns r INNER JOIN bookings b ON b.id = r.booking_id AND b.tenant_id = r.tenant_id WHERE r.id = ? AND r.tenant_id = ? FOR UPDATE', [$returnId, $tenantId]);
    $existing = db_value('SELECT invoice_no FROM invoices WHERE return_id = ? AND tenant_id = ? AND invoice_status <> "void" LIMIT 1', [$returnId, $tenantId]);
    if ($existing) {
        throw new RecordError('This was already charged on invoice ' . $existing . '.');
    }

    $lines = [];
    foreach (return_losses($tenantId, $returnId) as $loss) {
        foreach (['damaged' => $loss['qty_damaged'], 'missing' => $loss['qty_missing']] as $kind => $quantity) {
            $typed = $rates[$kind][$loss['id']] ?? '';
            $typed = is_string($typed) ? trim($typed) : 'x';
            if ((int) $quantity === 0 || $typed === '') {
                continue;
            }
            $rate = parse_money($typed);
            if ($rate === null) {
                throw new RecordError('The charge for "' . $loss['item_name'] . '" must be a number.');
            }
            if ($rate > 0) {
                $lines[] = [
                    'line_type' => 'custom', 'line_description' => text_limit($loss['item_name'], 240) . ' (' . $kind . ')',
                    'quantity' => (int) $quantity, 'rate' => (string) $rate, 'amount' => (string) round((int) $quantity * $rate, 2),
                ];
            }
        }
    }
    if (!$lines) {
        throw new RecordError('Enter what to charge for at least one item.');
    }
    $total = round(array_sum(array_column($lines, 'amount')), 2);
    if ($total > MONEY_MAX) {
        throw new RecordError('That total is too large. Check the charges.');
    }

    $number = next_document_number('INV');
    $invoiceId = db_insert('invoices', [
        'tenant_id' => $tenantId, 'booking_id' => (int) $return['booking_id'], 'return_id' => $returnId, 'customer_id' => (int) $return['customer_id'],
        'invoice_no' => $number, 'issue_date' => date('Y-m-d'), 'subtotal' => (string) $total, 'total_amount' => (string) $total, 'balance_amount' => (string) $total,
        'created_by' => (int) auth_user()['id'],
    ]);
    foreach ($lines as $line) {
        db_insert('invoice_items', ['tenant_id' => $tenantId, 'invoice_id' => $invoiceId] + $line);
    }

    return ['id' => $invoiceId, 'invoice_no' => $number, 'return_id' => $returnId, 'total' => $total];
}, $fallback);

audit_log('invoices', 'create', 'invoices', $invoice['id'], null, $invoice);
flash('success', 'Draft invoice ' . $invoice['invoice_no'] . ' made for the damaged and missing items. No tax was added. Check it, then issue it.');
redirect('modules/invoices/index.php?q=' . urlencode($invoice['invoice_no']));
