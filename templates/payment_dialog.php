<?php
/** "Record payment" pop-up, shared by Payments, Invoices and Money overview. Needs $tenantId. */
$payable = db_rows(
    'SELECT i.id, i.invoice_no, i.balance_amount, c.full_name FROM invoices i INNER JOIN customers c ON c.id = i.customer_id AND c.tenant_id = i.tenant_id
     WHERE i.tenant_id = ? AND i.invoice_status <> "void" AND i.balance_amount > 0 ORDER BY i.id DESC LIMIT 500',
    [$tenantId]
);
?>
<div class="modal-backdrop" id="payment-dialog">
    <div class="card modal-card">
        <div class="modal-header"><h2>Record payment</h2><button class="btn btn-ghost" type="button" data-modal-close>Close</button></div>
        <?php if (!$payable): ?>
            <p class="muted">No invoice has anything left to pay. Create an invoice first.</p>
        <?php else: ?>
        <form method="post" action="<?php echo e(app_url('actions/save_payment.php')); ?>">
            <?php echo csrf_input(); echo submission_input(); ?>
            <div class="field"><label>Invoice</label>
                <select name="invoice_id" id="payment-invoice" required>
                    <?php foreach ($payable as $invoice): ?><option value="<?php echo (int) $invoice['id']; ?>" data-balance="<?php echo e($invoice['balance_amount']); ?>"><?php echo e($invoice['full_name'] . ', ' . $invoice['invoice_no'] . ', ' . money($invoice['balance_amount']) . ' left'); ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="form-pair">
                <div class="field"><label>Amount (<?php echo e(tenant_currency()); ?>)</label><input name="amount" id="payment-amount" inputmode="decimal" autocomplete="off" required></div>
                <div class="field"><label>Date received</label><input name="payment_date" type="date" value="<?php echo e(date('Y-m-d')); ?>" max="<?php echo e(date('Y-m-d')); ?>" required></div>
                <div class="field"><label>Paid by</label><select name="payment_method" required><?php foreach (payment_methods() as $key => $label): ?><option value="<?php echo e($key); ?>"><?php echo e($label); ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>Reference (optional)</label><input name="payment_reference" maxlength="80" placeholder="Transaction ID or cheque number"></div>
            </div>
            <button class="btn btn-primary" type="submit">Record payment</button>
            <p class="muted" style="margin-bottom:0;">A receipt is made at the same time.</p>
        </form>
        <script>
            (function () {
                var select = document.getElementById('payment-invoice');
                var amount = document.getElementById('payment-amount');
                function suggest() {
                    amount.value = String(parseFloat(select.options[select.selectedIndex].getAttribute('data-balance')));
                }
                select.addEventListener('change', suggest);
                document.addEventListener('click', function (event) {
                    var button = event.target.closest('[data-pay-invoice]');
                    if (button) {
                        select.value = button.getAttribute('data-pay-invoice');
                        suggest();
                    }
                });
                suggest();
            })();
        </script>
        <?php endif; ?>
    </div>
</div>
