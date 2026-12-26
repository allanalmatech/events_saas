<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();

$pageTitle = 'Expenses';
$moduleKey = 'expenses';
$modulePermission = 'expenses.view';
$moduleDescription = 'Money you pay out. Link an expense to a booking to see what that job really earned.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    [$from, $to] = report_period();
    $category = get_str('category');
    $categories = expense_categories();
    $rows = db_rows(
        'SELECT x.*, b.booking_ref FROM expenses x LEFT JOIN bookings b ON b.id = x.booking_id AND b.tenant_id = x.tenant_id
         WHERE x.tenant_id = ? AND x.expense_date BETWEEN ? AND ? AND (x.category_key = ? OR ? = "")
         ORDER BY x.expense_date DESC, x.id DESC LIMIT 500',
        [$tenantId, $from, $to, $category, $category]
    );
    $total = 0.0;
    foreach ($rows as $row) {
        $total += $row['expense_status'] === 'recorded' ? (float) $row['amount'] : 0;
    }
    $bookings = db_rows('SELECT b.id, b.booking_ref, b.event_date, c.full_name FROM bookings b INNER JOIN customers c ON c.id = b.customer_id AND c.tenant_id = b.tenant_id WHERE b.tenant_id = ? AND b.status <> "cancelled" ORDER BY b.event_date DESC LIMIT 200', [$tenantId]);
    $owed = unpaid_provider_items($tenantId);
    $canCreate = can('expenses.create');
    ?>
    <?php if ($owed): ?>
    <section class="card" style="margin-bottom:14px;">
        <h2 style="margin-top:0;">You owe other businesses <?php echo money(array_sum(array_column($owed, 'unpaid'))); ?></h2>
        <table class="table table-cards">
            <thead><tr><th>Business</th><th>Hired</th><th>Booking</th><th class="num">Agreed</th><th class="num">Still owed</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($owed as $item): ?>
                <tr>
                    <td data-label="Business"><?php echo e($item['provider_name']); ?></td>
                    <td data-label="Hired"><?php echo (int) $item['quantity'] . ' x ' . e($item['item_name']); ?></td>
                    <td data-label="Booking"><?php echo e($item['booking_ref'] ?? 'None'); ?></td>
                    <td data-label="Agreed" class="num"><?php echo money($item['source_cost']); ?></td>
                    <td data-label="Still owed" class="num"><?php echo money($item['unpaid']); ?></td>
                    <td data-label=""><?php if ($canCreate): ?><button class="btn btn-ghost btn-small" type="button" data-modal-open="provider-dialog" data-provider-item="<?php echo (int) $item['id']; ?>" data-provider-name="<?php echo e($item['provider_name'] . ', ' . $item['quantity'] . ' x ' . $item['item_name']); ?>" data-provider-owed="<?php echo e((string) (float) $item['unpaid']); ?>">Record payment</button><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php endif; ?>

    <section class="card">
        <div class="page-actions">
            <form method="get" class="filters">
                <div class="field"><label>From</label><input type="date" name="from" value="<?php echo e($from); ?>"></div>
                <div class="field"><label>To</label><input type="date" name="to" value="<?php echo e($to); ?>"></div>
                <div class="field"><label>Spent on</label><select name="category"><option value="">Everything</option><?php foreach ($categories as $key => $label): ?><option value="<?php echo e($key); ?>"<?php echo $category === $key ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></div>
                <button class="btn btn-ghost" type="submit">Show</button>
            </form>
            <?php if ($canCreate): ?><button class="btn btn-primary" type="button" data-modal-open="expense-dialog">Record expense</button><?php endif; ?>
        </div>
        <p><strong><?php echo e(tenant_currency()) . ' ' . money($total); ?></strong> spent in this period.</p>
        <table class="table table-cards">
            <thead><tr><th>Date</th><th>Number</th><th>What for</th><th>Paid to</th><th>Booking</th><th class="num">Amount</th><th>Paid by</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): $isVoid = $row['expense_status'] === 'void'; ?>
                <tr<?php echo $isVoid ? ' class="is-void"' : ''; ?>>
                    <td data-label="Date"><?php echo e($row['expense_date']); ?></td>
                    <td data-label="Number"><?php echo e($row['expense_no']); ?></td>
                    <td data-label="What for"><span><?php echo e($row['description']); ?><br><span class="muted"><?php echo e($categories[$row['category_key']] ?? $row['category_key']); ?></span></span></td>
                    <td data-label="Paid to"><?php echo e($row['payee_name']); ?></td>
                    <td data-label="Booking"><?php echo e($row['booking_ref']); ?></td>
                    <td data-label="Amount" class="num"><?php echo money($row['amount']); ?></td>
                    <td data-label="Paid by"><?php echo e(payment_method_label($row['payment_method'])); ?></td>
                    <td data-label="">
                        <?php if ($isVoid): ?>Cancelled: <?php echo e($row['void_reason']); ?>
                        <?php elseif (can('expenses.edit')): ?><button class="btn btn-ghost btn-small" type="button" data-modal-open="void-dialog" data-void-id="<?php echo (int) $row['id']; ?>" data-void-name="<?php echo e($row['expense_no'] . ', ' . money($row['amount']) . ' for ' . $row['description']); ?>">Cancel</button><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="8" class="muted empty">No expenses in this period.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>

    <div class="modal-backdrop" id="expense-dialog">
        <div class="card modal-card">
            <div class="modal-header"><h2>Record expense</h2><button class="btn btn-ghost" type="button" data-modal-close>Close</button></div>
            <form method="post" action="<?php echo e(app_url('actions/save_expense.php')); ?>">
                <?php echo csrf_input(); echo submission_input(); ?>
                <div class="form-pair">
                    <div class="field"><label>Amount (<?php echo e(tenant_currency()); ?>)</label><input name="amount" inputmode="decimal" autocomplete="off" required></div>
                    <div class="field"><label>Date paid</label><input type="date" name="expense_date" value="<?php echo e(date('Y-m-d')); ?>" max="<?php echo e(date('Y-m-d')); ?>" required></div>
                </div>
                <div class="field"><label>Spent on</label><select name="category_key" required><option value="">Choose one</option><?php foreach ($categories as $key => $label): ?><option value="<?php echo e($key); ?>"><?php echo e($label); ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>Description</label><input name="description" maxlength="255" required placeholder="For example: fuel for the Entebbe delivery"></div>
                <div class="field"><label>Booking (optional)</label><select name="booking_id"><option value="0">Not for one booking</option><?php foreach ($bookings as $booking): ?><option value="<?php echo (int) $booking['id']; ?>"><?php echo e($booking['event_date'] . ', ' . $booking['full_name'] . ', ' . $booking['booking_ref']); ?></option><?php endforeach; ?></select></div>
                <div class="form-pair">
                    <div class="field"><label>Paid to (optional)</label><input name="payee_name" maxlength="150"></div>
                    <div class="field"><label>Paid by</label><select name="payment_method" required><?php foreach (payment_methods() as $key => $label): ?><option value="<?php echo e($key); ?>"><?php echo e($label); ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="field"><label>Reference (optional)</label><input name="payment_reference" maxlength="80" placeholder="Transaction ID or cheque number"></div>
                <button class="btn btn-primary" type="submit">Record expense</button>
            </form>
        </div>
    </div>

    <div class="modal-backdrop" id="provider-dialog">
        <div class="card modal-card">
            <div class="modal-header"><h2>Pay a business you hired from</h2><button class="btn btn-ghost" type="button" data-modal-close>Close</button></div>
            <p><strong id="provider-name"></strong></p>
            <form method="post" action="<?php echo e(app_url('actions/save_expense.php')); ?>">
                <?php echo csrf_input(); echo submission_input(); ?>
                <input type="hidden" name="outsourced_item_id" id="provider-item" value="">
                <div class="form-pair">
                    <div class="field"><label>Amount (<?php echo e(tenant_currency()); ?>)</label><input name="amount" id="provider-amount" inputmode="decimal" autocomplete="off" required></div>
                    <div class="field"><label>Date paid</label><input type="date" name="expense_date" value="<?php echo e(date('Y-m-d')); ?>" max="<?php echo e(date('Y-m-d')); ?>" required></div>
                    <div class="field"><label>Paid by</label><select name="payment_method" required><?php foreach (payment_methods() as $key => $label): ?><option value="<?php echo e($key); ?>"><?php echo e($label); ?></option><?php endforeach; ?></select></div>
                    <div class="field"><label>Reference (optional)</label><input name="payment_reference" maxlength="80"></div>
                </div>
                <button class="btn btn-primary" type="submit">Record payment</button>
            </form>
        </div>
    </div>
    <script>
        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-provider-item]');
            if (button) {
                document.getElementById('provider-item').value = button.getAttribute('data-provider-item');
                document.getElementById('provider-name').textContent = button.getAttribute('data-provider-name');
                document.getElementById('provider-amount').value = button.getAttribute('data-provider-owed');
            }
        });
        if (location.hash === '#new') {
            document.getElementById('expense-dialog').classList.add('open');
        }
    </script>
    <?php
    $voidAction = 'actions/void_expense.php';
    $voidField = 'expense_id';
    $voidTitle = 'Cancel expense';
    $voidText = 'It stops counting in your totals, and stays in this list marked as cancelled.';
    include __DIR__ . '/../../templates/void_dialog.php';
};

include __DIR__ . '/../../templates/module_page.php';
