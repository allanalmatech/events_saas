<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('payments.edit');
enforce_tenant_lock_for_write();

$tenantId = (int) current_tenant_id();
$paymentId = (int) post_str('payment_id', '0');
require_tenant_record('payments', $paymentId, 'payment', 'modules/payments/index.php');

$payment = action_transaction(function () use ($tenantId, $paymentId): array {
    $reason = post_reason();
    $payment = db_row('SELECT id, invoice_id, amount, payment_date, payment_status FROM payments WHERE id = ? AND tenant_id = ?', [$paymentId, $tenantId]);
    lock_invoice((int) $payment['invoice_id']);
    $changed = db_run(
        'UPDATE payments SET payment_status = "void", voided_at = NOW(), voided_by = ?, void_reason = ? WHERE id = ? AND tenant_id = ? AND payment_status = "recorded"',
        [(int) auth_user()['id'], $reason, $paymentId, $tenantId]
    );
    if ($changed === 0) {
        throw new RecordError('That payment was already cancelled.');
    }
    refresh_invoice_balance((int) $payment['invoice_id']);

    return $payment;
}, 'modules/payments/index.php');

audit_log('payments', 'void', 'payments', $paymentId, $payment, ['reason' => post_str('reason')]);
flash('success', 'Payment of ' . money($payment['amount']) . ' cancelled. It is owed on the invoice again, and its receipt now prints as cancelled.');
action_redirect_back('modules/payments/index.php');
