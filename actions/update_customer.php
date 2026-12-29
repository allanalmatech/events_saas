<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('customers.edit');
enforce_tenant_lock_for_write();

$tenantId = (int) current_tenant_id();
$customerId = (int) post_str('customer_id', '0');
$fallback = 'modules/customers/index.php';
require_tenant_record('customers', $customerId, 'customer', $fallback);

$new = [
    'full_name' => text_limit(post_str('full_name'), 150),
    'phone' => text_limit(post_str('phone'), 50),
    'email' => text_limit(post_str('email'), 150),
    'address' => post_str('address'),
    'notes' => post_str('notes'),
    'status' => post_str('status') === 'inactive' ? 'inactive' : 'active',
];
if ($new['full_name'] === '' || $new['phone'] === '') {
    flash('error', 'Customer name and phone are required.');
    action_redirect_back($fallback);
}
if ($new['email'] !== '' && !filter_var($new['email'], FILTER_VALIDATE_EMAIL)) {
    flash('error', 'That email address does not look right.');
    action_redirect_back($fallback);
}

$old = db_row('SELECT full_name, phone, email, address, notes, status FROM customers WHERE id = ? AND tenant_id = ?', [$customerId, $tenantId]);
db_run(
    'UPDATE customers SET full_name = ?, phone = ?, email = ?, address = ?, notes = ?, status = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ?',
    array_merge(array_values($new), [$customerId, $tenantId])
);

audit_log('customers', 'edit', 'customers', $customerId, $old, $new);
flash('success', $new['full_name'] . ' updated.');
action_redirect_back($fallback);
