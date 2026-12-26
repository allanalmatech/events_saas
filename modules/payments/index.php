<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();

$pageTitle = 'Payments';
$moduleKey = 'payments';
$modulePermission = 'payments.view';
$moduleDescription = 'Money received from customers. Each payment lowers the invoice balance and makes its own receipt.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $q = get_str('q');
    $like = '%' . $q . '%';
    $rows = db_rows(
        'SELECT p.*, i.invoice_no, c.full_name, r.receipt_no
         FROM payments p
         INNER JOIN invoices i ON i.id = p.invoice_id AND i.tenant_id = p.tenant_id
         INNER JOIN customers c ON c.id = i.customer_id AND c.tenant_id = i.tenant_id
         LEFT JOIN receipts r ON r.id = p.receipt_id AND r.tenant_id = p.tenant_id
         WHERE p.tenant_id = ? AND (i.invoice_no LIKE ? OR c.full_name LIKE ? OR r.receipt_no LIKE ? OR p.payment_reference LIKE ? OR ? = "")
         ORDER BY p.payment_date DESC, p.id DESC LIMIT 100',
        [$tenantId, $like, $like, $like, $like, $q]
    );
    ?>
    <section class="card">
        <div class="page-actions">
            <form method="get" class="filters">
                <div class="field"><label>Find a payment</label><input name="q" value="<?php echo e($q); ?>" placeholder="Customer, invoice or receipt"></div>
                <button class="btn btn-ghost" type="submit">Search</button>
            </form>
            <?php if (can('payments.create')): ?><button class="btn btn-primary" type="button" data-modal-open="payment-dialog">Record payment</button><?php endif; ?>
        </div>

        <table class="table table-cards">
            <thead><tr><th>Date</th><th>Customer</th><th>Invoice</th><th class="num">Amount</th><th>Paid by</th><th>Receipt</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): $isVoid = $row['payment_status'] === 'void'; ?>
                <tr<?php echo $isVoid ? ' class="is-void"' : ''; ?>>
                    <td data-label="Date"><?php echo e($row['payment_date']); ?></td>
                    <td data-label="Customer"><?php echo e($row['full_name']); ?></td>
                    <td data-label="Invoice"><?php echo e($row['invoice_no']); ?></td>
                    <td data-label="Amount" class="num"><?php echo money($row['amount']); ?></td>
                    <td data-label="Paid by"><span><?php echo e(payment_method_label($row['payment_method'])); ?><?php if ((string) $row['payment_reference'] !== ''): ?><br><span class="muted"><?php echo e($row['payment_reference']); ?></span><?php endif; ?></span></td>
                    <td data-label="Receipt">
                        <?php if ($row['receipt_id']): ?>
                            <a href="<?php echo e(app_url('modules/receipts/print.php?id=' . (int) $row['receipt_id'])); ?>" target="_blank" rel="noopener" style="color:inherit"><?php echo e($row['receipt_no']); ?></a>
                        <?php elseif (!$isVoid && can('receipts.create')): ?>
                            <form method="post" action="<?php echo e(app_url('actions/generate_receipt.php')); ?>"><?php echo csrf_input(); ?><input type="hidden" name="payment_id" value="<?php echo (int) $row['id']; ?>"><button class="btn btn-ghost btn-small" type="submit">Make receipt</button></form>
                        <?php endif; ?>
                    </td>
                    <td data-label="">
                        <?php if ($isVoid): ?>Cancelled: <?php echo e($row['void_reason']); ?>
                        <?php elseif (can('payments.edit')): ?><button class="btn btn-ghost btn-small" type="button" data-modal-open="void-dialog" data-void-id="<?php echo (int) $row['id']; ?>" data-void-name="<?php echo e(money($row['amount']) . ' from ' . $row['full_name'] . ' on ' . $row['payment_date']); ?>">Cancel</button><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="7" class="muted empty"><?php echo $q !== '' ? 'No payment matches that search.' : 'No payments yet. Record one when a customer pays an invoice.'; ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>
    <?php
    include __DIR__ . '/../../templates/payment_dialog.php';
    $voidAction = 'actions/void_payment.php';
    $voidField = 'payment_id';
    $voidTitle = 'Cancel payment';
    $voidText = 'The amount goes back onto the invoice balance. The payment stays in this list, marked as cancelled.';
    include __DIR__ . '/../../templates/void_dialog.php';
};

include __DIR__ . '/../../templates/module_page.php';
