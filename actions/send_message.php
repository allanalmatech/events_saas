<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('messages.message');
enforce_tenant_lock_for_write();
enforceFeatureForCurrentTenant('has_internal_messaging', 'subscriptions');

$fromTenantId = (int) current_tenant_id();
$toTenantId = (int) post_str('to_tenant_id', '0');
$subject = text_limit(post_str('subject'), 180);
$message = text_limit(post_str('message'), 4000);

if ($toTenantId <= 0 || $message === '') {
    flash('error', 'Choose a business and write a message.');
    action_redirect_back('modules/messages/index.php');
}

if (!in_array($toTenantId, array_map('intval', array_column(contactable_tenants($fromTenantId), 'id')), true)) {
    flash('error', 'That business is not open to messages.');
    action_redirect_back('modules/messages/index.php');
}

$mysqli = db();
$stmt = $mysqli->prepare('INSERT INTO tenant_messages (from_tenant_id, to_tenant_id, subject, message, is_read, created_at) VALUES (?, ?, ?, ?, 0, NOW())');
$stmt->bind_param('iiss', $fromTenantId, $toTenantId, $subject, $message);
$stmt->execute();
$id = (int) $stmt->insert_id;
$stmt->close();

audit_log('messages', 'message', 'tenant_messages', $id, null, ['to_tenant_id' => $toTenantId]);
redirect('modules/messages/index.php?with=' . $toTenantId);
