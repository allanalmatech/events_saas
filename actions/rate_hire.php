<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('bookings.create');
enforce_tenant_lock_for_write();

/** One rating by each side of an agreed hire, once its last day is over. */

$tenantId = (int) current_tenant_id();
$requestId = (int) post_str('request_id', '0');

action_transaction(function () use ($tenantId, $requestId): void {
    $request = hire_request_for($tenantId, $requestId, true);
    if (!$request || $request['status'] !== 'accepted' || !$request['past']) {
        throw new RecordError('A hire can be rated the day after it ends.');
    }
    $stars = (int) post_str('stars', '0');
    if ($stars < 1 || $stars > 5) {
        throw new RecordError('Choose from 1 to 5 stars.');
    }
    if (db_value('SELECT id FROM hire_ratings WHERE request_id = ? AND from_tenant_id = ?', [$requestId, $tenantId])) {
        throw new RecordError('You have already rated this hire.');
    }
    db_insert('hire_ratings', [
        'request_id' => $requestId, 'from_tenant_id' => $tenantId, 'to_tenant_id' => $request['partner_id'],
        'stars' => $stars, 'comment' => text_limit(post_str('comment'), 500),
    ]);
    notify_partner($request, partner_name($tenantId) . ' rated a hire with you', $stars . ' out of 5.');
}, 'modules/hires/index.php');

audit_log('hires', 'rate', 'hire_requests', $requestId);
flash('success', 'Thank you. Your rating is saved.');
action_redirect_back('modules/hires/index.php');
