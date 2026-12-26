<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();

/** Issues a draft invoice, or cancels one that has no payments. */

$issue = post_str('status') === 'finalized';
require_permission($issue ? 'invoices.edit' : 'invoices.delete');
enforce_tenant_lock_for_write();

$tenantId = (int) current_tenant_id();
$invoiceId = (int) post_str('invoice_id', '0');

$invoice = action_transaction(function () use ($tenantId, $invoiceId, $issue): array {
    $invoice = lock_invoice($invoiceId);
    if ($issue) {
        if ($invoice['invoice_status'] !== 'draft') {
            throw new RecordError('Only a draft can be issued.');
        }
        issue_invoice($invoiceId);
        return $invoice;
    }

    $reason = post_reason();
    if ($invoice['invoice_status'] === 'void') {
        throw new RecordError('That invoice was already cancelled.');
    }
    if ((float) $invoice['amount_paid'] > 0) {
        throw new RecordError('Invoice ' . $invoice['invoice_no'] . ' has payments. Cancel those first, then cancel the invoice.');
    }
    db_run(
        'UPDATE invoices SET invoice_status = "void", voided_at = NOW(), voided_by = ?, void_reason = ? WHERE id = ? AND tenant_id = ?',
        [(int) auth_user()['id'], $reason, $invoiceId, $tenantId]
    );
    refresh_invoice_balance($invoiceId);

    return $invoice;
}, 'modules/invoices/index.php');

audit_log('invoices', $issue ? 'finalize' : 'void', 'invoices', $invoiceId, ['invoice_status' => $invoice['invoice_status']], ['reason' => post_str('reason')]);
flash('success', 'Invoice ' . $invoice['invoice_no'] . ($issue ? ' issued. It now counts as money owed to you and can no longer be edited.' : ' cancelled. Its number stays in your records.'));
action_redirect_back('modules/invoices/index.php');
