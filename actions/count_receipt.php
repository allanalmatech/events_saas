<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('payments.create');
enforce_tenant_lock_for_write();

/** Adds the missing payment behind a receipt that was written before the two were joined. */

$tenantId = (int) current_tenant_id();
$receiptId = (int) post_str('receipt_id', '0');
require_tenant_record('receipts', $receiptId, 'receipt', 'modules/receipts/index.php');

$payment = action_transaction(function () use ($tenantId, $receiptId): array {
    $receipt = db_row('SELECT * FROM receipts WHERE id = ? AND tenant_id = ? FOR UPDATE', [$receiptId, $tenantId]);
    if (db_value('SELECT id FROM payments WHERE receipt_id = ? AND tenant_id = ?', [$receiptId, $tenantId])) {
        throw new RecordError('That receipt is already counted.');
    }
    $invoice = lock_invoice((int) $receipt['invoice_id']);
    $balance = round((float) $invoice['total_amount'] - (float) $invoice['amount_paid'], 2);
    if ($invoice['invoice_status'] === 'void' || (float) $receipt['amount_paid'] > $balance) {
        throw new RecordError('Invoice ' . $invoice['invoice_no'] . ' has only ' . money(max($balance, 0)) . ' left to pay, so this receipt was probably entered as a payment already.');
    }
    issue_invoice((int) $receipt['invoice_id']);
    $paymentId = db_insert('payments', [
        'tenant_id' => $tenantId, 'invoice_id' => (int) $receipt['invoice_id'], 'receipt_id' => $receiptId, 'amount' => $receipt['amount_paid'],
        'payment_date' => $receipt['receipt_date'], 'payment_method' => $receipt['payment_method'], 'payment_reference' => $receipt['payment_reference'],
        'created_by' => (int) auth_user()['id'],
    ]);
    refresh_invoice_balance((int) $receipt['invoice_id']);

    return ['id' => $paymentId, 'receipt_no' => $receipt['receipt_no'], 'amount' => $receipt['amount_paid']];
}, 'modules/receipts/index.php');

audit_log('payments', 'create', 'payments', $payment['id'], null, $payment);
flash('success', 'Receipt ' . $payment['receipt_no'] . ' now counts as a payment of ' . money($payment['amount']) . '.');
action_redirect_back('modules/receipts/index.php');
