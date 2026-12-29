<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('bookings.edit');
enforce_tenant_lock_for_write();

$tenantId = (int) current_tenant_id();
$bookingId = (int) post_str('booking_id', '0');
$itemId = (int) post_str('item_id', '0');
$quantity = (int) post_str('quantity', '0');
$fallback = 'modules/bookings/index.php';
require_tenant_record('bookings', $bookingId, 'booking', $fallback);
require_tenant_record('items', $itemId, 'item', $fallback);

$lineId = action_transaction(function () use ($tenantId, $bookingId, $itemId, $quantity): int {
    if ($quantity <= 0) {
        throw new RecordError('Enter how many are needed.');
    }
    $rate = post_money('rate', 'Rate', true);
    $booking = db_row('SELECT event_date, COALESCE(return_date, event_date) AS last_day, status FROM bookings WHERE id = ? AND tenant_id = ? FOR UPDATE', [$bookingId, $tenantId]);
    if (in_array($booking['status'], ['completed', 'cancelled'], true)) {
        throw new RecordError('This booking is closed, so items can no longer be added.');
    }
    // Hold the item row, so two bookings cannot both take the last ones.
    db_row('SELECT id FROM items WHERE id = ? AND tenant_id = ? FOR UPDATE', [$itemId, $tenantId]);
    $already = (int) db_value('SELECT COALESCE(SUM(quantity), 0) FROM booking_items WHERE booking_id = ? AND item_id = ? AND tenant_id = ? AND dispatched_at IS NULL', [$bookingId, $itemId, $tenantId]);
    $free = stock_available($tenantId, $itemId, (string) $booking['event_date'], (string) $booking['last_day'], $bookingId) - $already;
    if ($booking['status'] !== 'draft' && $quantity > $free) {
        throw new RecordError('Only ' . max($free, 0) . ' more are free on that date.');
    }

    $lineId = db_insert('booking_items', [
        'tenant_id' => $tenantId, 'booking_id' => $bookingId, 'item_id' => $itemId, 'quantity' => $quantity,
        'rate' => (string) $rate, 'amount' => (string) round($quantity * $rate, 2),
    ]);
    if (in_array($booking['status'], booking_out_statuses(), true)) {
        dispatch_booking_stock($tenantId, $bookingId);
    }
    refresh_booking_totals($bookingId);

    return $lineId;
}, $fallback);

audit_log('bookings', 'assign', 'booking_items', $lineId, null, ['booking_id' => $bookingId, 'item_id' => $itemId, 'quantity' => $quantity]);
flash('success', 'Item added to the booking.');
action_redirect_back($fallback);
