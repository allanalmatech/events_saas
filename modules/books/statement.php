<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();
require_permission('books.view');
enforce_tenant_hard_lock_for_module('books');

$tenantId = (int) current_tenant_id();
$customer = db_row('SELECT id, full_name, phone, email, address FROM customers WHERE id = ? AND tenant_id = ?', [(int) get_str('customer', '0'), $tenantId]);
if (!$customer) {
    stop_with_page(404, 'Customer not found', 'Go back to Customers and choose one from the list.');
}
$business = db_row('SELECT business_name, email, phone, address, logo_path, currency_code FROM tenants WHERE id = ?', [$tenantId]);
$rows = customer_statement($tenantId, (int) $customer['id']);
$balance = $rows ? (float) end($rows)['balance'] : 0.0;
$documentTitle = 'Statement for ' . $customer['full_name'];
include __DIR__ . '/../../templates/document_open.php';
?>
    <header class="doc-head">
        <?php include __DIR__ . '/../../templates/document_business.php'; ?>
        <div class="doc-title"><h1>Statement</h1><p><?php echo e(date('j F Y')); ?></p></div>
    </header>
    <section class="doc-meta">
        <div><h2>Customer</h2><p><strong><?php echo e($customer['full_name']); ?></strong><br><?php echo e($customer['phone']); ?></p></div>
        <div class="doc-amount"><h2><?php echo $balance < 0 ? 'In credit' : 'Balance to pay'; ?></h2><p><?php echo e($business['currency_code']) . ' ' . money(abs($balance)); ?></p></div>
    </section>
    <table>
        <thead><tr><th>Date</th><th>Details</th><th>Number</th><th class="num">Billed</th><th class="num">Paid</th><th class="num">Balance</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr><td><?php echo e($row['day']); ?></td><td><?php echo e($row['kind']); ?></td><td><?php echo e($row['document_no']); ?></td><td class="num"><?php echo (float) $row['billed'] > 0 ? money($row['billed']) : ''; ?></td><td class="num"><?php echo (float) $row['paid'] > 0 ? money($row['paid']) : ''; ?></td><td class="num"><?php echo money($row['balance']); ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="6">No issued invoices or payments yet.</td></tr><?php endif; ?>
        </tbody>
    </table>
<?php include __DIR__ . '/../../templates/document_close.php'; ?>
