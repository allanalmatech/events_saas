<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();
require_permission('invoices.print');

$tenantId = (int) current_tenant_id();
$invoice = db_row(
    'SELECT i.*, c.full_name, c.phone, c.email, c.address, b.booking_ref, b.event_date, b.event_type, b.event_location, s.invoice_footer
     FROM invoices i
     INNER JOIN customers c ON c.id = i.customer_id AND c.tenant_id = i.tenant_id
     LEFT JOIN bookings b ON b.id = i.booking_id AND b.tenant_id = i.tenant_id
     LEFT JOIN tenant_settings s ON s.tenant_id = i.tenant_id
     WHERE i.id = ? AND i.tenant_id = ?',
    [(int) get_str('id', '0'), $tenantId]
);
if (!$invoice) {
    stop_with_page(404, 'Invoice not found', 'Go back to Invoices and choose one from the list.');
}
$lines = db_rows('SELECT line_description, quantity, rate, amount FROM invoice_items WHERE invoice_id = ? AND tenant_id = ? ORDER BY id', [(int) $invoice['id'], $tenantId]);
$business = db_row('SELECT business_name, email, phone, address, logo_path, currency_code FROM tenants WHERE id = ?', [$tenantId]);
$documentTitle = 'Invoice ' . $invoice['invoice_no'];
include __DIR__ . '/../../templates/document_open.php';
?>
    <?php if ($invoice['invoice_status'] === 'void'): ?><p class="doc-stamp">Cancelled. Do not pay this invoice.</p><?php endif; ?>
    <?php if ($invoice['invoice_status'] === 'draft'): ?><p class="doc-stamp draft">Draft, not yet issued</p><?php endif; ?>
    <header class="doc-head">
        <?php include __DIR__ . '/../../templates/document_business.php'; ?>
        <div class="doc-title">
            <h1>Invoice</h1>
            <p><strong><?php echo e($invoice['invoice_no']); ?></strong><br>Issued <?php echo e(date('j F Y', strtotime($invoice['issue_date']))); ?><?php if ($invoice['due_date']): ?><br>Due <?php echo e(date('j F Y', strtotime($invoice['due_date']))); ?><?php endif; ?></p>
        </div>
    </header>
    <section class="doc-meta">
        <div><h2>Bill to</h2><p><strong><?php echo e($invoice['full_name']); ?></strong><?php foreach (['phone', 'email', 'address'] as $field): if ((string) $invoice[$field] !== ''): ?><br><?php echo e($invoice[$field]); ?><?php endif; endforeach; ?></p></div>
        <?php if ($invoice['booking_ref']): ?>
        <div><h2>Event</h2><p><?php echo e(implode(', ', array_filter([$invoice['event_type'], date('j F Y', strtotime($invoice['event_date']))]))); ?><?php if ((string) $invoice['event_location'] !== ''): ?><br><?php echo e($invoice['event_location']); ?><?php endif; ?><br>Booking <?php echo e($invoice['booking_ref']); ?></p></div>
        <?php endif; ?>
    </section>
    <table>
        <thead><tr><th>Description</th><th class="num">Quantity</th><th class="num">Rate</th><th class="num">Amount</th></tr></thead>
        <tbody>
        <?php foreach ($lines as $line): ?>
            <tr><td><?php echo e($line['line_description']); ?></td><td class="num"><?php echo (int) $line['quantity']; ?></td><td class="num"><?php echo money($line['rate']); ?></td><td class="num"><?php echo money($line['amount']); ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <table class="doc-totals">
        <tr><th scope="row">Subtotal</th><td class="num"><?php echo money($invoice['subtotal']); ?></td></tr>
        <?php if ((float) $invoice['tax_amount'] > 0): ?><tr><th scope="row">Tax</th><td class="num"><?php echo money($invoice['tax_amount']); ?></td></tr><?php endif; ?>
        <tr><th scope="row">Total</th><td class="num"><?php echo money($invoice['total_amount']); ?></td></tr>
        <tr><th scope="row">Paid</th><td class="num"><?php echo money($invoice['amount_paid']); ?></td></tr>
        <tr><th scope="row">Balance to pay</th><td class="num"><?php echo e($business['currency_code']) . ' ' . money($invoice['balance_amount']); ?></td></tr>
    </table>
    <?php foreach (['terms', 'invoice_footer'] as $field): if (trim((string) $invoice[$field]) !== ''): ?><p class="doc-note"><?php echo e(trim((string) $invoice[$field])); ?></p><?php endif; endforeach; ?>
<?php include __DIR__ . '/../../templates/document_close.php'; ?>
