<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('returns.create');
enforce_tenant_lock_for_write();

/** Records what came back from an event, line by line, and moves the stock to match. */

$tenantId = (int) current_tenant_id();
$bookingId = (int) post_str('booking_id', '0');
$notes = text_limit(post_str('notes'), 255);
require_tenant_record('bookings', $bookingId, 'booking', 'modules/returns/index.php');

$quantities = [];
foreach (['returned', 'missing', 'damaged'] as $kind) {
    $quantities[$kind] = isset($_POST[$kind]) && is_array($_POST[$kind]) ? $_POST[$kind] : [];
}

$return = action_transaction(function () use ($tenantId, $bookingId, $notes, $quantities): array {
    $booking = db_row('SELECT status FROM bookings WHERE id = ? AND tenant_id = ? FOR UPDATE', [$bookingId, $tenantId]);
    if (!in_array($booking['status'], booking_out_statuses(), true)) {
        throw new RecordError('Nothing is out for this booking. Set it to "In progress" when the items leave the store.');
    }
    // Bookings that started before stock was tracked have not been counted out yet.
    dispatch_booking_stock($tenantId, $bookingId);

    $known = [];
    $lines = [];
    foreach (booking_stock_lines($tenantId, $bookingId) as $line) {
        $id = (int) $line['id'];
        $known[$id] = true;
        $counts = [];
        foreach ($quantities as $kind => $values) {
            $value = trim((string) (is_array($values[$id] ?? '') ? 'x' : ($values[$id] ?? '')));
            if ($value !== '' && !ctype_digit($value)) {
                throw new RecordError('Enter whole numbers for "' . $line['item_name'] . '".');
            }
            $counts[$kind] = (int) $value;
        }
        $counted = array_sum($counts);
        if ($counted > (int) $line['outstanding']) {
            throw new RecordError('Only ' . (int) $line['outstanding'] . ' of "' . $line['item_name'] . '" are still out, but ' . $counted . ' were entered.');
        }
        if ($counted > 0) {
            $lines[] = $line + $counts;
        }
    }
    foreach ($quantities as $values) {
        if (array_diff_key($values, $known)) {
            throw new RecordError('One of those items is not on this booking. Refresh the page and try again.');
        }
    }
    if (!$lines) {
        throw new RecordError('Enter how many items came back, are missing or are damaged.');
    }

    $userId = (int) auth_user()['id'];
    $returnId = db_insert('returns', ['tenant_id' => $tenantId, 'booking_id' => $bookingId, 'processed_by' => $userId, 'return_status' => 'pending', 'notes' => $notes]);
    $missing = $damaged = 0;
    foreach ($lines as $line) {
        db_insert('return_items', [
            'tenant_id' => $tenantId, 'return_id' => $returnId, 'booking_item_id' => (int) $line['id'], 'qty_sent' => (int) $line['outstanding'],
            'qty_returned' => $line['returned'], 'qty_missing' => $line['missing'], 'qty_damaged' => $line['damaged'], 'notes' => $notes,
        ]);
        $counted = $line['returned'] + $line['missing'] + $line['damaged'];
        db_run(
            'UPDATE items SET quantity_hired_out = quantity_hired_out - ?, quantity_in_store = quantity_in_store + ?, quantity_damaged = quantity_damaged + ?, quantity_lost = quantity_lost + ? WHERE id = ? AND tenant_id = ?',
            [$counted, $line['returned'], $line['damaged'], $line['missing'], (int) $line['item_id'], $tenantId]
        );
        record_stock_movement($tenantId, (int) $line['item_id'], 'return', $line['returned'], $bookingId, 'Back from booking');
        record_stock_movement($tenantId, (int) $line['item_id'], 'damage', $line['damaged'], $bookingId, 'Damaged at booking');
        record_stock_movement($tenantId, (int) $line['item_id'], 'loss', $line['missing'], $bookingId, 'Missing after booking');

        $totals = db_row('SELECT SUM(qty_missing) missing, SUM(qty_damaged) damaged FROM return_items WHERE booking_item_id = ? AND tenant_id = ?', [(int) $line['id'], $tenantId]);
        $lineStatus = $counted < (int) $line['outstanding'] ? 'partial' : ((int) $totals['missing'] > 0 ? 'lost' : ((int) $totals['damaged'] > 0 ? 'damaged' : 'returned'));
        db_run('UPDATE booking_items SET return_status = ? WHERE id = ? AND tenant_id = ?', [$lineStatus, (int) $line['id'], $tenantId]);
        $missing += $line['missing'];
        $damaged += $line['damaged'];
    }

    $away = booking_items_away($tenantId, $bookingId);
    $status = $away > 0 ? 'partial' : ($missing > 0 ? 'lost' : ($damaged > 0 ? 'damaged' : 'full'));
    db_run('UPDATE returns SET return_status = ? WHERE id = ? AND tenant_id = ?', [$status, $returnId, $tenantId]);
    set_booking_status($tenantId, $bookingId, (string) $booking['status'], $away > 0 ? 'partially_returned' : 'completed', 'Return recorded');

    return ['id' => $returnId, 'booking_id' => $bookingId, 'status' => $status, 'still_out' => $away, 'qty_missing' => $missing, 'qty_damaged' => $damaged];
}, 'modules/returns/index.php');

audit_log('returns', 'create', 'returns', $return['id'], null, $return);
flash('success', 'Return saved and stock updated. ' . ($return['still_out'] > 0 ? $return['still_out'] . ' items are still out.' : 'Everything is accounted for, so the booking is completed.'));
action_redirect_back('modules/returns/index.php');
