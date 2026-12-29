<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('bookings.assign');
enforce_tenant_lock_for_write();

/** Marks one worker as back from an event. */

$tenantId = (int) current_tenant_id();
$assignmentId = (int) post_str('assignment_id', '0');
require_tenant_record('booking_workers', $assignmentId, 'assignment', 'modules/dispatch/index.php');

$changed = db_run(
    'UPDATE booking_workers SET handover_return_at = NOW() WHERE id = ? AND tenant_id = ? AND dispatch_at IS NOT NULL AND handover_return_at IS NULL',
    [$assignmentId, $tenantId]
);
if ($changed === 0) {
    flash('error', 'That worker has not left yet, or is already back.');
    action_redirect_back('modules/dispatch/index.php');
}

audit_log('workers', 'handover', 'booking_workers', $assignmentId);
flash('success', 'Marked as back.');
action_redirect_back('modules/dispatch/index.php');
