<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('bookings.edit');
enforce_tenant_lock_for_write();

$tenantId = (int) current_tenant_id();
$bookingId = (int) post_str('booking_id', '0');
$customerId = (int) post_str('customer_id', '0');
$fallback = 'modules/bookings/index.php';
require_tenant_record('bookings', $bookingId, 'booking', $fallback);
require_tenant_record('customers', $customerId, 'customer', $fallback);

$change = action_transaction(function () use ($tenantId, $bookingId, $customerId): array {
    $booking = db_row('SELECT * FROM bookings WHERE id = ? AND tenant_id = ? FOR UPDATE', [$bookingId, $tenantId]);
    $eventDate = post_str('event_date');
    $status = post_str('status', (string) $booking['status']);

    if (!is_date($eventDate)) {
        throw new RecordError('Enter the event date.');
    }
    // A past event still has to be finished off, so only a new date has to be ahead.
    if ($eventDate !== $booking['event_date'] && $eventDate < date('Y-m-d')) {
        throw new RecordError('An event cannot be moved to a date in the past.');
    }
    if (!in_array($status, ['draft', 'confirmed', 'in_progress', 'awaiting_return', 'partially_returned', 'completed', 'cancelled'], true)) {
        throw new RecordError('Choose a status from the list.');
    }

    $goingOut = in_array($status, booking_out_statuses(), true);
    if (!$goingOut) {
        $away = booking_items_away($tenantId, $bookingId);
        if ($away > 0) {
            throw new RecordError($away . ' items are still out for this booking. Record them on the Returns page first.');
        }
        $wasOut = db_value('SELECT id FROM booking_items WHERE booking_id = ? AND tenant_id = ? AND dispatched_at IS NOT NULL LIMIT 1', [$bookingId, $tenantId]);
        if ($wasOut && in_array($status, ['draft', 'confirmed'], true)) {
            throw new RecordError('This booking has already been out and back, so it cannot return to an earlier stage.');
        }
    }
    if ($goingOut || $status === 'confirmed') {
        $needed = db_rows(
            'SELECT bi.item_id, i.item_name, SUM(bi.quantity) qty FROM booking_items bi INNER JOIN items i ON i.id = bi.item_id AND i.tenant_id = bi.tenant_id
             WHERE bi.tenant_id = ? AND bi.booking_id = ? AND bi.dispatched_at IS NULL GROUP BY bi.item_id, i.item_name',
            [$tenantId, $bookingId]
        );
        foreach ($needed as $line) {
            $free = stock_available($tenantId, (int) $line['item_id'], $eventDate, $bookingId);
            if ((int) $line['qty'] > $free) {
                throw new RecordError('This booking needs ' . (int) $line['qty'] . ' of "' . $line['item_name'] . '", but only ' . $free . ' are free on that date.');
            }
        }
    }
    if ($goingOut) {
        dispatch_booking_stock($tenantId, $bookingId);
    }

    db_run(
        'UPDATE bookings SET customer_id = ?, event_date = ?, event_location = ?, event_type = ?, notes = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ?',
        [$customerId, $eventDate, text_limit(post_str('event_location'), 255), text_limit(post_str('event_type'), 120), post_str('notes'), $bookingId, $tenantId]
    );
    set_booking_status($tenantId, $bookingId, (string) $booking['status'], $status);

    return [
        ['customer_id' => $booking['customer_id'], 'event_date' => $booking['event_date'], 'status' => $booking['status']],
        ['customer_id' => $customerId, 'event_date' => $eventDate, 'status' => $status],
    ];
}, $fallback);

audit_log('bookings', 'edit', 'bookings', $bookingId, $change[0], $change[1]);
flash('success', 'Booking updated.');
action_redirect_back($fallback);
