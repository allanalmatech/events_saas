<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();

$pageTitle = 'Money overview';
$moduleKey = 'books';
$modulePermission = 'books.view';
$moduleDescription = 'What came in, what went out, and who still owes you.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    [$from, $to] = report_period();
    $totals = money_totals($tenantId, $from, $to);
    $currency = tenant_currency();
    $categories = expense_categories();

    $months = [];
    $monthEnd = new DateTime(date('Y-m-01', strtotime($to)));
    for ($i = 5; $i >= 0; $i--) {
        $month = (clone $monthEnd)->modify('-' . $i . ' months');
        $months[] = ['label' => $month->format('M'), 'title' => $month->format('F Y')] + money_totals($tenantId, $month->format('Y-m-01'), $month->format('Y-m-t'));
    }
    $peak = max(1, max(array_column($months, 'in')), max(array_column($months, 'out')));

    $spending = db_rows('SELECT category_key, SUM(amount) total FROM expenses WHERE tenant_id = ? AND expense_status = "recorded" AND expense_date BETWEEN ? AND ? GROUP BY category_key ORDER BY total DESC', [$tenantId, $from, $to]);
    $methods = db_rows('SELECT payment_method, SUM(amount) total FROM payments WHERE tenant_id = ? AND payment_status = "recorded" AND payment_date BETWEEN ? AND ? GROUP BY payment_method ORDER BY total DESC', [$tenantId, $from, $to]);
    $unpaid = unpaid_invoices($tenantId);
    $late = 0.0;
    foreach ($unpaid as $invoice) {
        $late += $invoice['days_late'] > 0 ? (float) $invoice['balance_amount'] : 0;
    }
    $drafts = (int) db_value('SELECT COUNT(*) FROM invoices WHERE tenant_id = ? AND invoice_status = "draft"', [$tenantId]);
    $providersOwed = array_sum(array_column(unpaid_provider_items($tenantId), 'unpaid'));
    $jobs = db_rows(
        'SELECT b.id, b.booking_ref, b.event_date, c.full_name,
                (SELECT COALESCE(SUM(i.subtotal), 0) FROM invoices i WHERE i.booking_id = b.id AND i.tenant_id = b.tenant_id AND i.invoice_status = "finalized") AS billed,
                (SELECT COALESCE(SUM(x.amount), 0) FROM expenses x WHERE x.booking_id = b.id AND x.tenant_id = b.tenant_id AND x.expense_status = "recorded") AS spent
         FROM bookings b INNER JOIN customers c ON c.id = b.customer_id AND c.tenant_id = b.tenant_id
         WHERE b.tenant_id = ? AND b.status <> "cancelled" AND b.event_date BETWEEN ? AND ?
         HAVING billed > 0 OR spent > 0 ORDER BY b.event_date DESC LIMIT 50',
        [$tenantId, $from, $to]
    );
    $presets = [
        'This month' => [date('Y-m-01'), date('Y-m-t')],
        'Last month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
        'This year' => [date('Y-01-01'), date('Y-12-31')],
    ];
    $period = date('j M Y', strtotime($from)) . ' to ' . date('j M Y', strtotime($to));
    ?>
    <div class="page-actions">
        <form method="get" class="filters">
            <div class="field"><label>From</label><input type="date" name="from" value="<?php echo e($from); ?>"></div>
            <div class="field"><label>To</label><input type="date" name="to" value="<?php echo e($to); ?>"></div>
            <button class="btn btn-ghost" type="submit">Show</button>
            <?php foreach ($presets as $label => [$start, $end]): ?>
                <a class="btn btn-ghost" href="?from=<?php echo $start; ?>&amp;to=<?php echo $end; ?>"<?php echo [$from, $to] === [$start, $end] ? ' aria-current="true" style="border-color:var(--primary)"' : ''; ?>><?php echo $label; ?></a>
            <?php endforeach; ?>
        </form>
        <div class="filters">
            <?php if (can('expenses.create')): ?><a class="btn btn-ghost" href="<?php echo e(app_url('modules/expenses/index.php#new')); ?>">Record expense</a><?php endif; ?>
            <?php if (can('payments.create')): ?><button class="btn btn-primary" type="button" data-modal-open="payment-dialog">Record payment</button><?php endif; ?>
        </div>
    </div>

    <section class="card money-lead" aria-label="Totals for <?php echo e($period); ?>">
        <div>
            <div class="muted"><?php echo $totals['left'] < 0 ? 'Spent more than came in' : 'Left after expenses'; ?>, <?php echo e($period); ?></div>
            <div class="money-left"><?php echo e($currency) . ' ' . money($totals['left']); ?></div>
            <ul class="ledger">
                <li><span>Money in, <?php echo $totals['in_count'] . ($totals['in_count'] === 1 ? ' payment' : ' payments'); ?></span><b><?php echo money($totals['in']); ?></b></li>
                <li><span>Money out, <?php echo $totals['out_count'] . ($totals['out_count'] === 1 ? ' expense' : ' expenses'); ?></span><b><?php echo money($totals['out']); ?></b></li>
            </ul>
        </div>
        <figure class="money-chart">
            <figcaption class="chart-key"><span><i style="background:var(--chart-in)"></i>Money in</span><span><i style="background:var(--chart-out)"></i>Money out</span></figcaption>
            <svg viewBox="0 0 444 184" role="img" aria-label="Money in and out for the six months to <?php echo e($monthEnd->format('F Y')); ?>. The figures are in the table below.">
                <?php foreach ($months as $i => $month): $x = $i * 74; ?>
                <g>
                    <title><?php echo e($month['title'] . ': in ' . money($month['in']) . ', out ' . money($month['out'])); ?></title>
                    <rect class="hit" x="<?php echo $x; ?>" y="0" width="74" height="184" rx="6"/>
                    <?php foreach (['in' => 13, 'out' => 38] as $side => $offset):
                        $height = round($month[$side] / $peak * 144, 1);
                        if ($height > 0):
                            $corner = min(4, $height); ?>
                    <path class="<?php echo $side; ?>" d="M<?php echo $x + $offset; ?> 154v-<?php echo $height - $corner; ?>q0-<?php echo $corner; ?> <?php echo $corner; ?>-<?php echo $corner; ?>h<?php echo 23 - 2 * $corner; ?>q<?php echo $corner; ?> 0 <?php echo $corner; ?> <?php echo $corner; ?>v<?php echo $height - $corner; ?>z"/>
                    <?php endif; endforeach; ?>
                    <text x="<?php echo $x + 37; ?>" y="175"><?php echo e($month['label']); ?></text>
                </g>
                <?php endforeach; ?>
                <line x1="0" x2="444" y1="154.5" y2="154.5"/>
            </svg>
            <details style="margin-top:8px;">
                <summary class="muted">Show these figures as a table</summary>
                <table class="table"><thead><tr><th>Month</th><th class="num">In</th><th class="num">Out</th><th class="num">Left</th></tr></thead><tbody>
                <?php foreach ($months as $month): ?><tr><td><?php echo e($month['title']); ?></td><td class="num"><?php echo money($month['in']); ?></td><td class="num"><?php echo money($month['out']); ?></td><td class="num"><?php echo money($month['left']); ?></td></tr><?php endforeach; ?>
                </tbody></table>
            </details>
        </figure>
    </section>

    <div class="money-columns">
        <section class="card">
            <h2>Customers owe you <?php echo money(array_sum(array_column($unpaid, 'balance_amount'))); ?></h2>
            <?php if ($late > 0): ?><p class="late" style="margin:0;"><?php echo money($late); ?> is past its due date</p><?php endif; ?>
            <ul class="ledger">
                <?php foreach (array_slice($unpaid, 0, 8) as $invoice): ?>
                    <li><span><a href="<?php echo e(app_url('modules/books/statement.php?customer=' . (int) $invoice['customer_id'])); ?>" style="color:var(--text)"><?php echo e($invoice['full_name']); ?></a>, <?php
                        if ($invoice['days_late'] > 0) {
                            echo '<span class="late">' . $invoice['days_late'] . ($invoice['days_late'] === 1 ? ' day' : ' days') . ' late</span>';
                        } else {
                            echo $invoice['due_date'] ? 'due ' . e(date('j M', strtotime($invoice['due_date']))) : 'no due date';
                        } ?></span><b><?php echo money($invoice['balance_amount']); ?></b></li>
                <?php endforeach; ?>
                <?php if (!$unpaid): ?><li><span>Every issued invoice is paid.</span></li><?php endif; ?>
            </ul>
            <?php if ($drafts > 0): ?><p class="muted" style="margin-bottom:0;"><?php echo $drafts === 1 ? '1 draft invoice is' : $drafts . ' draft invoices are'; ?> not counted here. <a href="<?php echo e(app_url('modules/invoices/index.php?status=draft')); ?>" style="color:var(--text)">Check and issue drafts</a></p><?php endif; ?>
        </section>
        <section class="card">
            <h2>Where the money went</h2>
            <ul class="ledger">
                <?php foreach ($spending as $row): ?><li><span><?php echo e($categories[$row['category_key']] ?? $row['category_key']); ?></span><b><?php echo money($row['total']); ?></b></li><?php endforeach; ?>
                <?php if (!$spending): ?><li><span>No expenses in this period.</span></li><?php endif; ?>
            </ul>
            <?php if ($providersOwed > 0): ?><p style="margin-bottom:0;">You still owe other businesses <strong><?php echo money($providersOwed); ?></strong>. <a href="<?php echo e(app_url('modules/expenses/index.php')); ?>" style="color:var(--text)">See who</a></p><?php endif; ?>
        </section>
        <section class="card">
            <h2>How customers paid</h2>
            <ul class="ledger">
                <?php foreach ($methods as $row): ?><li><span><?php echo e(payment_method_label($row['payment_method']) ?: 'Not stated'); ?></span><b><?php echo money($row['total']); ?></b></li><?php endforeach; ?>
                <?php if (!$methods): ?><li><span>No payments in this period.</span></li><?php endif; ?>
            </ul>
        </section>
    </div>

    <section class="card" style="margin-bottom:14px;">
        <h2 style="margin-top:0;">What each event earned</h2>
        <table class="table table-cards">
            <thead><tr><th>Event date</th><th>Customer</th><th>Booking</th><th class="num">Billed before tax</th><th class="num">Spent</th><th class="num">Earned</th></tr></thead>
            <tbody>
            <?php foreach ($jobs as $job): ?>
                <tr>
                    <td data-label="Event date"><?php echo e($job['event_date']); ?></td><td data-label="Customer"><?php echo e($job['full_name']); ?></td><td data-label="Booking"><?php echo e($job['booking_ref']); ?></td>
                    <td data-label="Billed before tax" class="num"><?php echo money($job['billed']); ?></td><td data-label="Spent" class="num"><?php echo money($job['spent']); ?></td><td data-label="Earned" class="num"><?php echo money((float) $job['billed'] - (float) $job['spent']); ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$jobs): ?><tr><td colspan="6" class="muted empty">No events in this period have an issued invoice or an expense.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>

    <section class="card">
        <h2 style="margin-top:0;">For your accountant</h2>
        <p class="muted">These files open in Excel or Google Sheets.</p>
        <div class="filters">
            <a class="btn btn-ghost" href="<?php echo e(app_url('modules/books/export.php?type=cashbook&from=' . $from . '&to=' . $to)); ?>">Download cash book for this period</a>
            <a class="btn btn-ghost" href="<?php echo e(app_url('modules/books/export.php?type=unpaid')); ?>">Download unpaid invoices</a>
        </div>
    </section>
    <?php
    include __DIR__ . '/../../templates/payment_dialog.php';
};

include __DIR__ . '/../../templates/module_page.php';
