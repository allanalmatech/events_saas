<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('expenses.create');
enforce_tenant_lock_for_write();

/** Records money paid out, optionally against a booking or an item hired from a provider. */

$tenantId = (int) current_tenant_id();
$fallback = 'modules/expenses/index.php';
$bookingId = (int) post_str('booking_id', '0');
$providerItemId = (int) post_str('outsourced_item_id', '0');
if ($bookingId > 0) {
    require_tenant_record('bookings', $bookingId, 'booking', $fallback);
}
if ($providerItemId > 0) {
    require_tenant_record('outsourced_items', $providerItemId, 'hired item', $fallback);
}

$expense = action_transaction(function () use ($tenantId, $bookingId, $providerItemId): array {
    $key = post_submission_key('expenses');
    $amount = post_money('amount', 'Amount');
    $date = post_past_date('expense_date', 'Expense date');
    $method = post_payment_method();
    $category = post_str('category_key');
    $description = text_limit(post_str('description'), 255);
    $payee = text_limit(post_str('payee_name'), 150);

    if ($providerItemId > 0) {
        $item = db_row('SELECT * FROM outsourced_items WHERE id = ? AND tenant_id = ? FOR UPDATE', [$providerItemId, $tenantId]);
        $paid = (float) db_value('SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE outsourced_item_id = ? AND tenant_id = ? AND expense_status = "recorded"', [$providerItemId, $tenantId]);
        $left = round((float) $item['source_cost'] - $paid, 2);
        if ($amount > $left) {
            throw new RecordError('Only ' . money(max($left, 0)) . ' is still owed to ' . $item['provider_name'] . ' for this.');
        }
        $category = 'supplier_hire';
        $bookingId = (int) $item['booking_id'];
        $payee = (string) $item['provider_name'];
        $description = $description !== '' ? $description : $item['quantity'] . ' x ' . $item['item_name'];
    }
    if (!isset(expense_categories()[$category])) {
        throw new RecordError('Choose what the money was spent on.');
    }
    if ($description === '') {
        throw new RecordError('Describe the expense in a few words.');
    }

    $row = [
        'tenant_id' => $tenantId, 'expense_no' => next_document_number('EXP'), 'expense_date' => $date, 'category_key' => $category,
        'description' => $description, 'payee_name' => $payee, 'amount' => (string) $amount, 'payment_method' => $method,
        'payment_reference' => text_limit(post_str('payment_reference'), 80), 'booking_id' => $bookingId ?: null,
        'outsourced_item_id' => $providerItemId ?: null, 'submission_key' => $key, 'created_by' => (int) auth_user()['id'],
    ];

    return ['id' => db_insert('expenses', $row)] + $row;
}, $fallback);

unset($expense['submission_key']);
audit_log('expenses', 'create', 'expenses', $expense['id'], null, $expense);
flash('success', 'Expense ' . $expense['expense_no'] . ' of ' . money($expense['amount']) . ' recorded.');
action_redirect_back($fallback);
