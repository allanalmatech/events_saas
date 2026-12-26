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
                COALESCE(SUM(ri.qty_returned), 0) returned, COALESCE(SUM(ri.qty_missing), 0) missing, COALESCE(SUM(ri.qty_damaged), 0) damaged
         FROM returns r
         INNER JOIN bookings b ON b.id = r.booking_id AND b.tenant_id = r.tenant_id
         LEFT JOIN return_items ri ON ri.return_id = r.id AND ri.tenant_id = r.tenant_id
         LEFT JOIN tenant_users u ON u.id = r.processed_by AND u.tenant_id = r.tenant_id
         WHERE r.tenant_id = ? GROUP BY r.id, r.return_status, r.processed_at, r.notes, b.booking_ref, u.full_name ORDER BY r.id DESC LIMIT 30',
        [$tenantId]
    );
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

    <section class="card">
        <h2 style="margin-top:0;">Recorded returns</h2>
        <table class="table table-cards">
            <thead><tr><th>Date</th><th>Booking</th><th>Result</th><th class="num">Back</th><th class="num">Damaged</th><th class="num">Missing</th><th>Counted by</th><th>Notes</th></tr></thead>
            <tbody>
            <?php foreach ($recent as $row): ?>
                <tr>
                    <td data-label="Date"><?php echo e($row['processed_at']); ?></td>
                    <td data-label="Booking"><?php echo e($row['booking_ref']); ?></td>
                    <td data-label="Result"><?php echo e($labels[$row['return_status']] ?? $row['return_status']); ?></td>
                    <td data-label="Back" class="num"><?php echo (int) $row['returned']; ?></td>
                    <td data-label="Damaged" class="num"><?php echo (int) $row['damaged']; ?></td>
                    <td data-label="Missing" class="num"><?php echo (int) $row['missing']; ?></td>
                    <td data-label="Counted by"><?php echo e($row['counted_by']); ?></td>
                    <td data-label="Notes"><?php echo e($row['notes']); ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$recent): ?><tr><td colspan="8" class="muted empty">No returns recorded yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>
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
