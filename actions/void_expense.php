<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('expenses.edit');
enforce_tenant_lock_for_write();

$tenantId = (int) current_tenant_id();
$expenseId = (int) post_str('expense_id', '0');
require_tenant_record('expenses', $expenseId, 'expense', 'modules/expenses/index.php');

$expense = action_transaction(function () use ($tenantId, $expenseId): array {
    $reason = post_reason();
    $changed = db_run(
        'UPDATE expenses SET expense_status = "void", voided_at = NOW(), voided_by = ?, void_reason = ? WHERE id = ? AND tenant_id = ? AND expense_status = "recorded"',
        [(int) auth_user()['id'], $reason, $expenseId, $tenantId]
    );
    if ($changed === 0) {
        throw new RecordError('That expense was already cancelled.');
    }

    return db_row('SELECT expense_no, amount, void_reason FROM expenses WHERE id = ? AND tenant_id = ?', [$expenseId, $tenantId]);
}, 'modules/expenses/index.php');

audit_log('expenses', 'void', 'expenses', $expenseId, null, $expense);
flash('success', 'Expense ' . $expense['expense_no'] . ' cancelled. It no longer counts in your totals.');
action_redirect_back('modules/expenses/index.php');
