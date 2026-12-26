<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();

$pageTitle = 'Receipts';
$moduleKey = 'receipts';
$modulePermission = 'receipts.view';
$moduleDescription = 'Every receipt you have given. New ones are made when you record a payment.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $q = get_str('q');
    $like = '%' . $q . '%';
    $rows = db_rows(
        'SELECT r.id, r.receipt_no, r.receipt_date, r.amount_paid, r.payment_method, r.balance_after, i.invoice_no, i.balance_amount, i.invoice_status, c.full_name, p.id AS payment_id, p.payment_status
         FROM receipts r
         INNER JOIN invoices i ON i.id = r.invoice_id AND i.tenant_id = r.tenant_id
         INNER JOIN customers c ON c.id = i.customer_id AND c.tenant_id = i.tenant_id
         LEFT JOIN payments p ON p.receipt_id = r.id AND p.tenant_id = r.tenant_id
         WHERE r.tenant_id = ? AND (r.receipt_no LIKE ? OR i.invoice_no LIKE ? OR c.full_name LIKE ? OR ? = "")
         ORDER BY p.id IS NOT NULL, r.receipt_date DESC, r.id DESC LIMIT 100',
        [$tenantId, $like, $like, $like, $q]
    );
    $uncounted = (int) db_value('SELECT COUNT(*) FROM receipts r WHERE r.tenant_id = ? AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.receipt_id = r.id AND p.tenant_id = r.tenant_id)', [$tenantId]);
    ?>
    <?php if ($uncounted > 0): ?>
        <section class="card notice" style="margin-bottom:14px;">
            <h2 style="margin-top:0;"><?php echo $uncounted === 1 ? '1 receipt has' : $uncounted . ' receipts have'; ?> no matching payment</h2>
            <p style="margin-bottom:0;">Receipts and payments used to be entered separately, so this money is missing from your totals. Choose "Count as payment" if the money was received and never entered under Payments. If it was entered there with a different amount or date, leave the receipt as it is.</p>
        </section>
    <?php endif; ?>
    <section class="card">
        <div class="page-actions">
            <form method="get" class="filters">
                <div class="field"><label>Find a receipt</label><input name="q" value="<?php echo e($q); ?>" placeholder="Receipt, customer or invoice"></div>
                <button class="btn btn-ghost" type="submit">Search</button>
            </form>
            <?php if (can('payments.create')): ?><button class="btn btn-primary" type="button" data-modal-open="payment-dialog">Record payment</button><?php endif; ?>
        </div>
        <table class="table table-cards">
            <thead><tr><th>Receipt</th><th>Date</th><th>Customer</th><th>Invoice</th><th class="num">Amount</th><th class="num">Left after</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr<?php echo $row['payment_status'] === 'void' ? ' class="is-void"' : ''; ?>>
                    <td data-label="Receipt"><?php echo e($row['receipt_no']); ?></td>
                    <td data-label="Date"><?php echo e($row['receipt_date']); ?></td>
                    <td data-label="Customer"><?php echo e($row['full_name']); ?></td>
                    <td data-label="Invoice"><?php echo e($row['invoice_no']); ?></td>
                    <td data-label="Amount" class="num"><?php echo money($row['amount_paid']); ?></td>
                    <td data-label="Left after" class="num"><?php echo money($row['balance_after']); ?></td>
                    <td data-label=""><div class="actions-cell">
                        <?php if ($row['payment_status'] === 'void'): ?><span class="status">Cancelled</span><?php endif; ?>
                        <?php if (can('receipts.print')): ?><a class="btn btn-ghost btn-small" href="<?php echo e(app_url('modules/receipts/print.php?id=' . (int) $row['id'])); ?>" target="_blank" rel="noopener">Print</a><?php endif; ?>
                        <?php if (!$row['payment_id'] && can('payments.create')): ?>
                            <form method="post" action="<?php echo e(app_url('actions/count_receipt.php')); ?>"><?php echo csrf_input(); ?><input type="hidden" name="receipt_id" value="<?php echo (int) $row['id']; ?>"><button class="btn btn-ghost btn-small" type="submit">Count as payment</button></form>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="7" class="muted empty"><?php echo $q !== '' ? 'No receipt matches that search.' : 'No receipts yet. They appear here when you record a payment.'; ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>
    <?php
    include __DIR__ . '/../../templates/payment_dialog.php';
};

include __DIR__ . '/../../templates/module_page.php';
