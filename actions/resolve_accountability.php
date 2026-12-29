<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('bookings.assign');
enforce_tenant_lock_for_write();

/** Closes a worker issue with a note of how it ended. */

$tenantId = (int) current_tenant_id();
$issueId = (int) post_str('issue_id', '0');
require_tenant_record('worker_accountability', $issueId, 'issue', 'modules/workers/index.php');

action_transaction(function () use ($tenantId, $issueId): void {
    $resolution = post_str('reason');
    if ($resolution === '') {
        throw new RecordError('Say how it was settled.');
    }
    $changed = db_run(
        'UPDATE worker_accountability SET resolved = 1, resolved_at = NOW(), resolved_by = ?, resolution = ? WHERE id = ? AND tenant_id = ? AND resolved = 0',
        [(int) auth_user()['id'], text_limit($resolution, 255), $issueId, $tenantId]
    );
    if ($changed === 0) {
        throw new RecordError('That issue was already closed.');
    }
}, 'modules/workers/index.php');

audit_log('workers', 'resolve', 'worker_accountability', $issueId, null, ['resolution' => post_str('reason')]);
flash('success', 'Issue closed.');
action_redirect_back('modules/workers/index.php');
