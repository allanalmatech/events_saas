<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('payments.create');
enforce_tenant_lock_for_write();

/** Records money received. The receipt is made at the same time, so the two can never disagree. */

$tenantId = (int) current_tenant_id();
$invoiceId = (int) post_str('invoice_id', '0');

$saved = action_transaction(function () use ($tenantId, $invoiceId): array {
    $key = post_submission_key('payments');
    $amount = post_money('amount', 'Amount');
    $date = post_past_date('payment_date', 'Payment date');
    $method = post_payment_method();
    $reference = text_limit(post_str('payment_reference'), 80);
    $invoice = lock_invoice($invoiceId);

    if ($invoice['invoice_status'] === 'void') {
        throw new RecordError('Invoice ' . $invoice['invoice_no'] . ' was cancelled, so it cannot take payments.');
    }
    $balance = round((float) $invoice['total_amount'] - (float) $invoice['amount_paid'], 2);
    if ($balance <= 0) {
        throw new RecordError('Invoice ' . $invoice['invoice_no'] . ' is already fully paid.');
    }
    if ($amount > $balance) {
        throw new RecordError('That is more than the ' . money($balance) . ' left on invoice ' . $invoice['invoice_no'] . '. Enter ' . money($balance) . ' or less.');
    }

    // Taking money against a draft is what makes it a real invoice.
    issue_invoice($invoiceId);

    $userId = (int) auth_user()['id'];
    $receiptNo = next_document_number('RCT');
    $receiptId = db_insert('receipts', [
        'tenant_id' => $tenantId, 'invoice_id' => $invoiceId, 'receipt_no' => $receiptNo, 'receipt_date' => $date,
        'amount_paid' => (string) $amount, 'payment_method' => $method, 'payment_reference' => $reference,
        'balance_after' => (string) round($balance - $amount, 2), 'received_by' => $userId,
    ]);
    $paymentId = db_insert('payments', [
        'tenant_id' => $tenantId, 'invoice_id' => $invoiceId, 'receipt_id' => $receiptId, 'amount' => (string) $amount,
        'payment_date' => $date, 'payment_method' => $method, 'payment_reference' => $reference,
        'notes' => text_limit(post_str('notes'), 255), 'submission_key' => $key, 'created_by' => $userId,
    ]);
    refresh_invoice_balance($invoiceId);

    return ['id' => $paymentId, 'invoice_id' => $invoiceId, 'receipt_no' => $receiptNo, 'amount' => $amount, 'left' => round($balance - $amount, 2)];
}, 'modules/payments/index.php');

audit_log('payments', 'create', 'payments', $saved['id'], null, $saved);
flash('success', 'Payment of ' . money($saved['amount']) . ' recorded. Receipt ' . $saved['receipt_no'] . ' is ready to print. ' . ($saved['left'] > 0 ? money($saved['left']) . ' is still to be paid.' : 'The invoice is fully paid.'));
action_redirect_back('modules/payments/index.php');
