<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('items.edit');
enforce_tenant_lock_for_write();

/** Settles damaged or lost stock: it goes back into the store, or is written off for good. */

$tenantId = (int) current_tenant_id();
$itemId = (int) post_str('item_id', '0');
$fallback = 'modules/items/index.php';
require_tenant_record('items', $itemId, 'item', $fallback);

$saved = action_transaction(function () use ($tenantId, $itemId): array {
    $outcome = stock_outcomes()[post_str('outcome')] ?? null;
    if (!$outcome) {
        throw new RecordError('Choose what happened to the items.');
    }
    $quantity = post_str('quantity');
    if (!ctype_digit($quantity) || (int) $quantity === 0) {
        throw new RecordError('Enter how many, as a whole number.');
    }
    $quantity = (int) $quantity;
    $item = db_row('SELECT item_name, quantity_damaged, quantity_lost FROM items WHERE id = ? AND tenant_id = ? FOR UPDATE', [$itemId, $tenantId]);
    // The column names come from stock_outcomes(), never from the form.
    $from = $outcome['from'];
    if ($quantity > (int) $item[$from]) {
        throw new RecordError('Only ' . (int) $item[$from] . ' of "' . $item['item_name'] . '" are ' . ($from === 'quantity_lost' ? 'lost.' : 'damaged.'));
    }
    db_run("UPDATE items SET $from = $from - ?, {$outcome['column']} = {$outcome['column']} {$outcome['sign']} ? WHERE id = ? AND tenant_id = ?", [$quantity, $quantity, $itemId, $tenantId]);
    db_insert('item_stock_movements', [
        'tenant_id' => $tenantId, 'item_id' => $itemId, 'movement_type' => 'adjustment', 'quantity' => $quantity,
        'notes' => text_limit(rtrim($outcome['label'] . ': ' . post_str('notes'), ': '), 255), 'created_by' => (int) auth_user()['id'],
    ]);

    return ['item' => $item['item_name'], 'outcome' => post_str('outcome'), 'quantity' => $quantity, 'said' => $outcome['said']];
}, $fallback);

audit_log('items', 'settle', 'items', $itemId, null, ['outcome' => $saved['outcome'], 'quantity' => $saved['quantity']]);
flash('success', $saved['quantity'] . ' x ' . $saved['item'] . ' ' . $saved['said']);
action_redirect_back($fallback);
