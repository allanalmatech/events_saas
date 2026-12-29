<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('bookings.assign');
enforce_tenant_lock_for_write();

/** Puts a worker on a booking, or takes one off before the team has left. */

$tenantId = (int) current_tenant_id();
$fallback = 'modules/workers/index.php';

if (post_str('remove') !== '') {
    $assignmentId = (int) post_str('remove');
    require_tenant_record('booking_workers', $assignmentId, 'assignment', $fallback);
    $gone = action_transaction(function () use ($tenantId, $assignmentId): array {
        $row = db_row('SELECT bw.*, u.full_name FROM booking_workers bw INNER JOIN tenant_users u ON u.id = bw.worker_user_id AND u.tenant_id = bw.tenant_id WHERE bw.id = ? AND bw.tenant_id = ? FOR UPDATE', [$assignmentId, $tenantId]);
        if ($row['dispatch_at'] !== null) {
            throw new RecordError($row['full_name'] . ' has already left for this event, so the record stays.');
        }
        db_run('DELETE FROM booking_workers WHERE id = ? AND tenant_id = ?', [$assignmentId, $tenantId]);
        return $row;
    }, $fallback);
    audit_log('workers', 'unassign', 'booking_workers', $assignmentId, ['booking_id' => $gone['booking_id'], 'worker_user_id' => $gone['worker_user_id']], null);
    flash('success', $gone['full_name'] . ' was taken off the booking.');
    action_redirect_back($fallback);
}

$bookingId = (int) post_str('booking_id', '0');
$workerId = (int) post_str('worker_user_id', '0');
require_tenant_record('bookings', $bookingId, 'booking', $fallback);
require_tenant_record('tenant_users', $workerId, 'worker', $fallback);

$saved = action_transaction(function () use ($tenantId, $bookingId, $workerId): array {
    $booking = db_row('SELECT event_date, status FROM bookings WHERE id = ? AND tenant_id = ? FOR UPDATE', [$bookingId, $tenantId]);
    if (in_array($booking['status'], ['completed', 'cancelled'], true)) {
        throw new RecordError('This booking is closed, so its team can no longer change.');
    }
    $worker = db_row('SELECT full_name, account_status FROM tenant_users WHERE id = ? AND tenant_id = ?', [$workerId, $tenantId]);
    if ($worker['account_status'] !== 'active') {
        throw new RecordError($worker['full_name'] . ' does not have an active account.');
    }
    if (db_value('SELECT id FROM booking_workers WHERE booking_id = ? AND worker_user_id = ? AND tenant_id = ?', [$bookingId, $workerId, $tenantId])) {
        throw new RecordError($worker['full_name'] . ' is already on this booking.');
    }
    $row = ['tenant_id' => $tenantId, 'booking_id' => $bookingId, 'worker_user_id' => $workerId, 'duty' => text_limit(post_str('duty'), 80)];
    if (in_array($booking['status'], booking_out_statuses(), true)) {
        $row['dispatch_at'] = date('Y-m-d H:i:s');
    }
    $id = db_insert('booking_workers', $row);
    $others = workers_busy($tenantId, (string) $booking['event_date'], (string) $booking['event_date'], $bookingId)[$workerId] ?? [];

    return ['id' => $id, 'name' => $worker['full_name'], 'others' => $others];
}, $fallback);

audit_log('workers', 'assign', 'booking_workers', $saved['id'], null, ['booking_id' => $bookingId, 'worker_user_id' => $workerId]);
flash('success', $saved['name'] . ' is on the team.' . ($saved['others'] ? ' They are also on ' . implode(', ', $saved['others']) . ' that day.' : ''));
action_redirect_back($fallback);
