<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();

$pageTitle = 'Returns';
$moduleKey = 'returns';
$modulePermission = 'returns.view';
$moduleDescription = 'Count items back in after an event. Your stock updates by itself.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $open = db_rows(
        'SELECT b.id, b.booking_ref, b.event_date, b.status, c.full_name FROM bookings b INNER JOIN customers c ON c.id = b.customer_id AND c.tenant_id = b.tenant_id
         WHERE b.tenant_id = ? AND b.status IN ("in_progress", "awaiting_return", "partially_returned") ORDER BY b.event_date, b.id LIMIT 100',
        [$tenantId]
    );
    $selected = (int) get_str('booking', '0');
    $recent = db_rows(
        'SELECT r.id, r.return_status, r.processed_at, r.notes, b.booking_ref, u.full_name AS counted_by,
                COALESCE(SUM(ri.qty_returned), 0) returned, COALESCE(SUM(ri.qty_missing), 0) missing, COALESCE(SUM(ri.qty_damaged), 0) damaged,
                (SELECT i.invoice_no FROM invoices i WHERE i.return_id = r.id AND i.tenant_id = r.tenant_id AND i.invoice_status <> "void" LIMIT 1) AS charged_on
         FROM returns r
         INNER JOIN bookings b ON b.id = r.booking_id AND b.tenant_id = r.tenant_id
         LEFT JOIN return_items ri ON ri.return_id = r.id AND ri.tenant_id = r.tenant_id
         LEFT JOIN tenant_users u ON u.id = r.processed_by AND u.tenant_id = r.tenant_id
         WHERE r.tenant_id = ? GROUP BY r.id, r.return_status, r.processed_at, r.notes, b.booking_ref, u.full_name ORDER BY r.id DESC LIMIT 30',
        [$tenantId]
    );
    $hired = db_rows(
        'SELECT o.id, o.item_name, o.quantity, o.provider_name, o.provider_phone, o.return_to_owner_status, o.returned_at, b.booking_ref, b.event_date
         FROM outsourced_items o LEFT JOIN bookings b ON b.id = o.booking_id AND b.tenant_id = o.tenant_id
         WHERE o.tenant_id = ? AND (b.status IS NULL OR b.status <> "cancelled") AND (o.return_to_owner_status = "pending" OR o.returned_at >= ?)
         ORDER BY o.return_to_owner_status, b.event_date, o.id LIMIT 100',
        [$tenantId, date('Y-m-d', strtotime('-14 days'))]
    );
    $charges = [];
    if (can('invoices.create')) {
        foreach ($recent as $row) {
            if (!$row['charged_on'] && (int) $row['missing'] + (int) $row['damaged'] > 0) {
                $charges[(int) $row['id']] = ['ref' => $row['booking_ref'], 'losses' => return_losses($tenantId, (int) $row['id'])];
            }
        }
    }
    $labels = ['full' => 'All back', 'partial' => 'Some still out', 'pending' => 'Waiting', 'damaged' => 'Back, some damaged', 'lost' => 'Back, some missing'];
    ?>
    <section class="card" style="margin-bottom:14px;">
        <h2 style="margin-top:0;">Still out</h2>
        <?php if (!$open): ?><p class="muted" style="margin-bottom:0;">Nothing is out. Items appear here when a booking is set to "In progress".</p><?php endif; ?>
        <?php foreach ($open as $booking):
            $lines = array_filter(booking_stock_lines($tenantId, (int) $booking['id']), function (array $line): bool {
                return (int) $line['outstanding'] > 0;
            });
            $count = array_sum(array_column($lines, 'outstanding')); ?>
            <details class="return-booking"<?php echo $selected === (int) $booking['id'] || count($open) === 1 ? ' open' : ''; ?>>
                <summary><strong><?php echo e($booking['full_name']); ?></strong>, <?php echo e(date('j M Y', strtotime($booking['event_date']))); ?>, <?php echo e($booking['booking_ref']); ?>: <?php echo (int) $count; ?> items</summary>
                <?php if (!$lines): ?>
                    <p class="muted">This booking has no items to bring back. Set it to "Completed" on the Bookings page.</p>
                <?php elseif (can('returns.create')): ?>
                <form method="post" action="<?php echo e(app_url('actions/process_return.php')); ?>">
                    <?php echo csrf_input(); ?>
                    <input type="hidden" name="booking_id" value="<?php echo (int) $booking['id']; ?>">
                    <table class="table table-cards return-table">
                        <thead><tr><th>Item</th><th class="num">Out</th><th>Back and fine</th><th>Damaged</th><th>Missing</th></tr></thead>
                        <tbody>
                        <?php foreach ($lines as $line): $id = (int) $line['id']; $out = (int) $line['outstanding']; ?>
                            <tr>
                                <td data-label="Item"><?php echo e($line['item_name']); ?></td>
                                <td data-label="Out" class="num"><?php echo $out; ?></td>
                                <?php foreach (['returned' => 'back and fine', 'damaged' => 'damaged', 'missing' => 'missing'] as $kind => $words): ?>
                                <td data-label="<?php echo e(ucfirst($words)); ?>"><div class="field" style="margin:0;"><input type="number" inputmode="numeric" min="0" max="<?php echo $out; ?>" name="<?php echo $kind; ?>[<?php echo $id; ?>]" value="<?php echo $kind === 'returned' ? $out : 0; ?>" aria-label="<?php echo e($line['item_name'] . ', ' . $words); ?>"></div></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div class="field" style="margin-top:14px;"><label>Notes (optional)</label><input name="notes" maxlength="255" placeholder="For example: two chairs have broken legs"></div>
                    <button class="btn btn-primary" type="submit">Save return</button>
                    <p class="muted" style="margin-bottom:0;">Anything you do not count stays out, and you can record it later.</p>
                </form>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
    </section>

    <?php if ($hired): ?>
    <section class="card" style="margin-bottom:14px;">
        <h2 style="margin-top:0;">Give back to other businesses</h2>
        <table class="table table-cards">
            <thead><tr><th>Item</th><th class="num">Quantity</th><th>Owner</th><th>Booking</th><th>Event date</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($hired as $item): $done = $item['return_to_owner_status'] === 'returned'; ?>
                <tr>
                    <td data-label="Item"><?php echo e($item['item_name']); ?></td>
                    <td data-label="Quantity" class="num"><?php echo (int) $item['quantity']; ?></td>
                    <td data-label="Owner"><?php echo e(implode(', ', array_filter([$item['provider_name'], $item['provider_phone']]))); ?></td>
                    <td data-label="Booking"><?php echo e($item['booking_ref'] ?? 'None'); ?></td>
                    <td data-label="Event date"><?php echo e($item['event_date'] ?? ''); ?></td>
                    <td data-label="">
                        <?php if (can('returns.create')): ?>
                        <form method="post" action="<?php echo e(app_url('actions/return_to_owner.php')); ?>"><?php echo csrf_input(); ?><input type="hidden" name="outsourced_item_id" value="<?php echo (int) $item['id']; ?>">
                            <?php if ($done): ?><input type="hidden" name="undo" value="1"><span class="muted">Given back <?php echo e(date('j M', strtotime($item['returned_at']))); ?></span> <button class="btn btn-ghost btn-small" type="submit">Undo</button>
                            <?php else: ?><button class="btn btn-ghost btn-small" type="submit">Given back</button><?php endif; ?>
                        </form>
                        <?php else: ?><?php echo $done ? 'Given back' : 'Not yet'; ?><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php endif; ?>

    <section class="card">
        <h2 style="margin-top:0;">Recorded returns</h2>
        <table class="table table-cards">
            <thead><tr><th>Date</th><th>Booking</th><th>Result</th><th class="num">Back</th><th class="num">Damaged</th><th class="num">Missing</th><th>Counted by</th><th>Notes</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($recent as $row): ?>
                <tr>
                    <td data-label="Date"><?php echo e(substr((string) $row['processed_at'], 0, 16)); ?></td>
                    <td data-label="Booking"><?php echo e($row['booking_ref']); ?></td>
                    <td data-label="Result"><?php echo e($labels[$row['return_status']] ?? $row['return_status']); ?></td>
                    <td data-label="Back" class="num"><?php echo (int) $row['returned']; ?></td>
                    <td data-label="Damaged" class="num"><?php echo (int) $row['damaged']; ?></td>
                    <td data-label="Missing" class="num"><?php echo (int) $row['missing']; ?></td>
                    <td data-label="Counted by"><?php echo e($row['counted_by']); ?></td>
                    <td data-label="Notes"><?php echo e($row['notes']); ?></td>
                    <td data-label=""><?php if (isset($charges[(int) $row['id']])): ?><button class="btn btn-ghost btn-small" type="button" data-modal-open="charge-<?php echo (int) $row['id']; ?>">Charge customer</button><?php elseif ($row['charged_on']): ?>Charged on <?php echo e($row['charged_on']); ?><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$recent): ?><tr><td colspan="9" class="muted empty">No returns recorded yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>
    <?php foreach ($charges as $returnId => $charge): ?>
    <div class="modal-backdrop" id="charge-<?php echo $returnId; ?>">
        <div class="card modal-card">
            <div class="modal-header"><h2>Charge for <?php echo e($charge['ref']); ?></h2><button class="btn btn-ghost" type="button" data-modal-close>Close</button></div>
            <p class="muted">Enter the price for one. Leave a line empty to charge nothing for it.</p>
            <form method="post" action="<?php echo e(app_url('actions/charge_return.php')); ?>">
                <?php echo csrf_input(); ?>
                <input type="hidden" name="return_id" value="<?php echo $returnId; ?>">
                <?php foreach ($charge['losses'] as $loss): foreach (['damaged' => $loss['qty_damaged'], 'missing' => $loss['qty_missing']] as $kind => $quantity): if ((int) $quantity === 0) { continue; } ?>
                <div class="field"><label><?php echo (int) $quantity; ?> x <?php echo e($loss['item_name']); ?>, <?php echo $kind; ?>: price each</label><input name="rate[<?php echo $kind; ?>][<?php echo (int) $loss['id']; ?>]" inputmode="decimal"></div>
                <?php endforeach; endforeach; ?>
                <button class="btn btn-primary" type="submit">Make draft invoice</button>
            </form>
        </div>
    </div>
    <?php endforeach; ?>

    <script>
        /* Keep "back and fine" in step while damaged and missing are typed in. */
        document.querySelectorAll('.return-table tr').forEach(function (row) {
            var back = row.querySelector('input[name^="returned"]');
            var others = row.querySelectorAll('input[name^="damaged"], input[name^="missing"]');
            var edited = false;
            if (!back) { return; }
            back.addEventListener('input', function () { edited = true; });
            others.forEach(function (input) {
                input.addEventListener('input', function () {
                    if (!edited) {
                        back.value = Math.max(0, Number(back.max) - Number(others[0].value) - Number(others[1].value));
                    }
                });
            });
        });
    </script>
    <?php
};

include __DIR__ . '/../../templates/module_page.php';
