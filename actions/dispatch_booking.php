<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('bookings.edit');
enforce_tenant_lock_for_write();

/** Sends a confirmed booking out: its stock leaves the store and its team is signed out. */

$tenantId = (int) current_tenant_id();
$bookingId = (int) post_str('booking_id', '0');
$fallback = 'modules/dispatch/index.php';
require_tenant_record('bookings', $bookingId, 'booking', $fallback);

$booking = action_transaction(function () use ($tenantId, $bookingId): array {
    $booking = db_row('SELECT * FROM bookings WHERE id = ? AND tenant_id = ? FOR UPDATE', [$bookingId, $tenantId]);
    if ($booking['status'] !== 'confirmed') {
        throw new RecordError($booking['status'] === 'draft' ? 'Confirm this booking first.' : 'This booking has already gone out or is closed.');
    }
    require_free_stock($tenantId, $bookingId, (string) $booking['event_date'], (string) ($booking['return_date'] ?? $booking['event_date']));
    dispatch_booking_stock($tenantId, $bookingId);
    set_booking_status($tenantId, $bookingId, 'confirmed', 'in_progress', 'Sent out');
    return $booking;
}, $fallback);

audit_log('bookings', 'dispatch', 'bookings', $bookingId, ['status' => 'confirmed'], ['status' => 'in_progress']);
flash('success', $booking['booking_ref'] . ' is on its way. Its items are now counted as hired out.');
action_redirect_back($fallback);
