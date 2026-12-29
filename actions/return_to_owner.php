<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('returns.create');
enforce_tenant_lock_for_write();

/** Records that something hired from another business went back to it, or undoes that. */

$tenantId = (int) current_tenant_id();
$itemId = (int) post_str('outsourced_item_id', '0');
$undo = post_str('undo') === '1';
$fallback = 'modules/returns/index.php';
require_tenant_record('outsourced_items', $itemId, 'item', $fallback);

if ($undo) {
    db_run('UPDATE outsourced_items SET return_to_owner_status = "pending", returned_at = NULL, returned_by = NULL WHERE id = ? AND tenant_id = ?', [$itemId, $tenantId]);
} else {
    db_run('UPDATE outsourced_items SET return_to_owner_status = "returned", returned_at = NOW(), returned_by = ? WHERE id = ? AND tenant_id = ? AND return_to_owner_status = "pending"', [(int) auth_user()['id'], $itemId, $tenantId]);
}
$item = db_row('SELECT item_name, provider_name FROM outsourced_items WHERE id = ? AND tenant_id = ?', [$itemId, $tenantId]);

audit_log('returns', $undo ? 'undo_return_to_owner' : 'return_to_owner', 'outsourced_items', $itemId);
flash('success', $undo ? $item['item_name'] . ' is back on the list of things to give back.' : $item['item_name'] . ' was given back to ' . $item['provider_name'] . '.');
action_redirect_back($fallback);
