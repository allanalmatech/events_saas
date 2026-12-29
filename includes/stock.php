<?php
declare(strict_types=1);

require_once __DIR__ . '/bookkeeping.php';

/**
 * Where stock is.
 *
 * quantity_total = in store + hired out + damaged + lost, always. Adding an
 * item to a booking only reserves it. Stock leaves the store when the booking
 * starts, and comes back, or is written off, when a return is recorded.
 */

/** Statuses in which a booking's items are away from the store. */
function booking_out_statuses(): array
{
    return ['in_progress', 'awaiting_return', 'partially_returned'];
}

/** How many of an item are free from one day to another, leaving one booking out of the count. */
function stock_available(int $tenantId, int $itemId, string $from, string $to, int $exceptBookingId = 0): int
{
    $usable = (int) db_value('SELECT quantity_in_store + quantity_hired_out FROM items WHERE id = ? AND tenant_id = ?', [$itemId, $tenantId]);
    $taken = (int) db_value(
        'SELECT COALESCE(SUM(GREATEST(bi.quantity - COALESCE(done.qty, 0), 0)), 0)
         FROM booking_items bi
         INNER JOIN bookings b ON b.id = bi.booking_id AND b.tenant_id = bi.tenant_id
         LEFT JOIN (SELECT booking_item_id, SUM(qty_returned + qty_missing + qty_damaged) qty FROM return_items WHERE tenant_id = ? GROUP BY booking_item_id) done ON done.booking_item_id = bi.id
         WHERE bi.tenant_id = ? AND bi.item_id = ? AND b.id <> ?
           AND ((b.status = "confirmed" AND b.event_date <= ? AND COALESCE(b.return_date, b.event_date) >= ?) OR b.status IN ("in_progress", "awaiting_return", "partially_returned"))',
        [$tenantId, $tenantId, $itemId, $exceptBookingId, $to, $from]
    );

    return max($usable - $taken, 0);
}

/** A booking's items, with how many are still away. */
function booking_stock_lines(int $tenantId, int $bookingId): array
{
    return db_rows(
        'SELECT bi.id, bi.item_id, i.item_name, bi.quantity, bi.dispatched_at,
                bi.quantity - COALESCE(SUM(ri.qty_returned + ri.qty_missing + ri.qty_damaged), 0) AS outstanding
         FROM booking_items bi
         INNER JOIN items i ON i.id = bi.item_id AND i.tenant_id = bi.tenant_id
         LEFT JOIN return_items ri ON ri.booking_item_id = bi.id AND ri.tenant_id = bi.tenant_id
         WHERE bi.tenant_id = ? AND bi.booking_id = ?
         GROUP BY bi.id, bi.item_id, i.item_name, bi.quantity, bi.dispatched_at
         ORDER BY bi.id',
        [$tenantId, $bookingId]
    );
}

/** Stops when a booking needs more than is free on its dates. Lines that already left are not counted again. */
function require_free_stock(int $tenantId, int $bookingId, string $from, string $to): void
{
    $needed = db_rows(
        'SELECT bi.item_id, i.item_name, SUM(bi.quantity) qty FROM booking_items bi INNER JOIN items i ON i.id = bi.item_id AND i.tenant_id = bi.tenant_id
         WHERE bi.tenant_id = ? AND bi.booking_id = ? AND bi.dispatched_at IS NULL GROUP BY bi.item_id, i.item_name',
        [$tenantId, $bookingId]
    );
    foreach ($needed as $line) {
        $free = stock_available($tenantId, (int) $line['item_id'], $from, $to, $bookingId);
        if ((int) $line['qty'] > $free) {
            throw new RecordError('This booking needs ' . (int) $line['qty'] . ' of "' . $line['item_name'] . '", but only ' . $free . ' are free on ' . ($from === $to ? 'that date.' : 'those dates.'));
        }
    }
}

function record_stock_movement(int $tenantId, int $itemId, string $type, int $quantity, int $bookingId, string $notes): void
{
    if ($quantity > 0) {
        db_insert('item_stock_movements', [
            'tenant_id' => $tenantId, 'item_id' => $itemId, 'movement_type' => $type, 'quantity' => $quantity,
            'reference_type' => 'booking', 'reference_id' => $bookingId, 'notes' => $notes, 'created_by' => (int) auth_user()['id'],
        ]);
    }
}

/** Takes a booking's items out of the store. Lines that already left are skipped. */
function dispatch_booking_stock(int $tenantId, int $bookingId): void
{
    foreach (booking_stock_lines($tenantId, $bookingId) as $line) {
        if ($line['dispatched_at'] !== null) {
            continue;
        }
        $quantity = (int) $line['outstanding'];
        if ($quantity > 0) {
            $moved = db_run(
                'UPDATE items SET quantity_in_store = quantity_in_store - ?, quantity_hired_out = quantity_hired_out + ? WHERE id = ? AND tenant_id = ? AND quantity_in_store >= ?',
                [$quantity, $quantity, (int) $line['item_id'], $tenantId, $quantity]
            );
            if ($moved === 0) {
                $left = (int) db_value('SELECT quantity_in_store FROM items WHERE id = ? AND tenant_id = ?', [(int) $line['item_id'], $tenantId]);
                throw new RecordError('Only ' . $left . ' of "' . $line['item_name'] . '" are in the store, and this booking needs ' . $quantity . '. Record returns from earlier events, or correct the stock count.');
            }
            record_stock_movement($tenantId, (int) $line['item_id'], 'hire_out', $quantity, $bookingId, 'Sent out for booking');
        }
        db_run('UPDATE booking_items SET dispatched_at = NOW() WHERE id = ? AND tenant_id = ?', [(int) $line['id'], $tenantId]);
    }
}

/** How many items sent out for a booking have not been accounted for. */
function booking_items_away(int $tenantId, int $bookingId): int
{
    $away = 0;
    foreach (booking_stock_lines($tenantId, $bookingId) as $line) {
        if ($line['dispatched_at'] !== null) {
            $away += (int) $line['outstanding'];
        }
    }
    return $away;
}

/** Changes a booking's status, keeps the history of who changed it, and signs the team out or back in. */
function set_booking_status(int $tenantId, int $bookingId, string $from, string $to, string $notes = ''): void
{
    if ($from === $to) {
        return;
    }
    db_run('UPDATE bookings SET status = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ?', [$to, $bookingId, $tenantId]);
    if (in_array($to, booking_out_statuses(), true)) {
        db_run('UPDATE booking_workers SET dispatch_at = NOW() WHERE booking_id = ? AND tenant_id = ? AND dispatch_at IS NULL', [$bookingId, $tenantId]);
    } elseif ($to === 'completed') {
        db_run('UPDATE booking_workers SET handover_return_at = NOW() WHERE booking_id = ? AND tenant_id = ? AND dispatch_at IS NOT NULL AND handover_return_at IS NULL', [$bookingId, $tenantId]);
    }
    db_insert('event_status_history', [
        'tenant_id' => $tenantId, 'booking_id' => $bookingId, 'from_status' => $from, 'to_status' => $to,
        // A partner business can cancel an agreed hire. Its staff are not named here.
        'changed_by' => $tenantId === current_tenant_id() ? (int) auth_user()['id'] : null, 'notes' => $notes,
    ]);
}

/** What a return found damaged or missing, line by line. */
function return_losses(int $tenantId, int $returnId): array
{
    return db_rows(
        'SELECT ri.id, i.item_name, ri.qty_damaged, ri.qty_missing
         FROM return_items ri
         INNER JOIN booking_items bi ON bi.id = ri.booking_item_id AND bi.tenant_id = ri.tenant_id
         INNER JOIN items i ON i.id = bi.item_id AND i.tenant_id = bi.tenant_id
         WHERE ri.return_id = ? AND ri.tenant_id = ? AND ri.qty_damaged + ri.qty_missing > 0 ORDER BY ri.id',
        [$returnId, $tenantId]
    );
}

/** What can become of damaged or lost stock. A write-off also lowers the total. */
function stock_outcomes(): array
{
    return [
        'repaired' => ['label' => 'Repaired', 'from' => 'quantity_damaged', 'column' => 'quantity_in_store', 'sign' => '+', 'said' => 'repaired and back in the store.'],
        'scrapped' => ['label' => 'Damaged beyond repair', 'from' => 'quantity_damaged', 'column' => 'quantity_total', 'sign' => '-', 'said' => 'written off.'],
        'found' => ['label' => 'Found', 'from' => 'quantity_lost', 'column' => 'quantity_in_store', 'sign' => '+', 'said' => 'found and back in the store.'],
        'gone' => ['label' => 'Lost for good', 'from' => 'quantity_lost', 'column' => 'quantity_total', 'sign' => '-', 'said' => 'written off.'],
    ];
}

/** Who is on a booking between two days: [worker id => [booking references]]. */
function workers_busy(int $tenantId, string $from, string $to, int $exceptBookingId = 0): array
{
    $busy = [];
    $rows = db_rows(
        'SELECT bw.worker_user_id, b.booking_ref FROM booking_workers bw INNER JOIN bookings b ON b.id = bw.booking_id AND b.tenant_id = bw.tenant_id
         WHERE bw.tenant_id = ? AND b.id <> ? AND b.status <> "cancelled" AND b.event_date BETWEEN ? AND ? ORDER BY b.id',
        [$tenantId, $exceptBookingId, $from, $to]
    );
    foreach ($rows as $row) {
        $busy[(int) $row['worker_user_id']][] = $row['booking_ref'];
    }
    return $busy;
}
