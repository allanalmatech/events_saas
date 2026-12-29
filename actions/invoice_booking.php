<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('invoices.create');
enforce_tenant_lock_for_write();

/** Drafts an invoice from everything on a booking, so nothing is typed twice. */

$tenantId = (int) current_tenant_id();
$bookingId = (int) post_str('booking_id', '0');
require_tenant_record('bookings', $bookingId, 'booking', 'modules/bookings/index.php');

$invoice = action_transaction(function () use ($tenantId, $bookingId): array {
    $booking = db_row('SELECT * FROM bookings WHERE id = ? AND tenant_id = ? FOR UPDATE', [$bookingId, $tenantId]);
    if ($booking['status'] === 'cancelled') {
        throw new RecordError('This booking was cancelled, so it cannot be invoiced.');
    }
    $existing = db_value('SELECT invoice_no FROM invoices WHERE booking_id = ? AND tenant_id = ? AND invoice_status <> "void" AND return_id IS NULL LIMIT 1', [$bookingId, $tenantId]);
    if ($existing) {
        throw new RecordError('This booking is already on invoice ' . $existing . '. For extra charges, create an invoice by hand and choose this booking.');
    }

    $lines = db_rows(
        'SELECT "item" AS line_type, bi.item_id AS reference_id, CONCAT(i.item_name, " (Hire)") AS line_description, bi.quantity, bi.rate, bi.amount
         FROM booking_items bi INNER JOIN items i ON i.id = bi.item_id AND i.tenant_id = bi.tenant_id WHERE bi.booking_id = ? AND bi.tenant_id = ? ORDER BY bi.id',
        [$bookingId, $tenantId]
    );
    $lines = array_merge($lines, db_rows(
        'SELECT "service" AS line_type, bs.service_id AS reference_id, s.service_name AS line_description, bs.quantity, bs.rate, bs.amount
         FROM booking_services bs INNER JOIN services s ON s.id = bs.service_id AND s.tenant_id = bs.tenant_id WHERE bs.booking_id = ? AND bs.tenant_id = ? ORDER BY bs.id',
        [$bookingId, $tenantId]
    ));
    if (!$lines) {
        throw new RecordError('Add items or services to this booking first, so there is something to invoice.');
    }

    $subtotal = round(array_sum(array_column($lines, 'amount')), 2);
    $taxPercent = (float) db_value('SELECT default_tax_percent FROM tenant_settings WHERE tenant_id = ?', [$tenantId]);
    $tax = round($subtotal * $taxPercent / 100, 2);
    $total = round($subtotal + $tax, 2);
    $number = next_document_number('INV');
    $invoiceId = db_insert('invoices', [
        'tenant_id' => $tenantId, 'booking_id' => $bookingId, 'customer_id' => (int) $booking['customer_id'], 'invoice_no' => $number,
        'issue_date' => date('Y-m-d'), 'due_date' => max($booking['event_date'], date('Y-m-d')), 'subtotal' => (string) $subtotal, 'tax_amount' => (string) $tax,
        'total_amount' => (string) $total, 'balance_amount' => (string) $total, 'created_by' => (int) auth_user()['id'],
    ]);
    foreach ($lines as $line) {
        db_insert('invoice_items', ['tenant_id' => $tenantId, 'invoice_id' => $invoiceId] + $line);
    }

    return ['id' => $invoiceId, 'invoice_no' => $number, 'booking_id' => $bookingId, 'total' => $total];
}, 'modules/bookings/index.php');

audit_log('invoices', 'create', 'invoices', $invoice['id'], null, $invoice);
flash('success', 'Draft invoice ' . $invoice['invoice_no'] . ' made from the booking. Check it, then issue it.');
redirect('modules/invoices/index.php?q=' . urlencode($invoice['invoice_no']));
