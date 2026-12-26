<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('receipts.create');
enforce_tenant_lock_for_write();

/** Makes the receipt for a payment recorded before receipts were automatic. */

$tenantId = (int) current_tenant_id();
$paymentId = (int) post_str('payment_id', '0');
require_tenant_record('payments', $paymentId, 'payment', 'modules/payments/index.php');

$receipt = action_transaction(function () use ($tenantId, $paymentId): array {
    $payment = db_row('SELECT * FROM payments WHERE id = ? AND tenant_id = ? FOR UPDATE', [$paymentId, $tenantId]);
    if ($payment['payment_status'] !== 'recorded') {
        throw new RecordError('That payment was cancelled, so it has no receipt.');
    }
    if ($payment['receipt_id'] !== null) {
        throw new RecordError('That payment already has a receipt.');
    }
    $invoice = lock_invoice((int) $payment['invoice_id']);
    $paidByThen = (float) db_value(
        'SELECT COALESCE(SUM(amount), 0) FROM payments WHERE tenant_id = ? AND invoice_id = ? AND payment_status = "recorded" AND (payment_date < ? OR (payment_date = ? AND id <= ?))',
        [$tenantId, (int) $payment['invoice_id'], $payment['payment_date'], $payment['payment_date'], $paymentId]
    );
    $receiptNo = next_document_number('RCT');
    $receiptId = db_insert('receipts', [
        'tenant_id' => $tenantId, 'invoice_id' => (int) $payment['invoice_id'], 'receipt_no' => $receiptNo, 'receipt_date' => $payment['payment_date'],
        'amount_paid' => $payment['amount'], 'payment_method' => $payment['payment_method'], 'payment_reference' => $payment['payment_reference'],
        'balance_after' => (string) max(round((float) $invoice['total_amount'] - $paidByThen, 2), 0), 'received_by' => (int) auth_user()['id'],
    ]);
    db_run('UPDATE payments SET receipt_id = ? WHERE id = ? AND tenant_id = ?', [$receiptId, $paymentId, $tenantId]);

    return ['id' => $receiptId, 'receipt_no' => $receiptNo, 'payment_id' => $paymentId];
}, 'modules/payments/index.php');

audit_log('receipts', 'create', 'receipts', $receipt['id'], null, $receipt);
flash('success', 'Receipt ' . $receipt['receipt_no'] . ' is ready to print.');
action_redirect_back('modules/payments/index.php');
