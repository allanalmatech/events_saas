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

/** How many of an item are free on a date, leaving one booking out of the count. */
function stock_available(int $tenantId, int $itemId, string $eventDate, int $exceptBookingId = 0): int
{
    $usable = (int) db_value('SELECT quantity_in_store + quantity_hired_out FROM items WHERE id = ? AND tenant_id = ?', [$itemId, $tenantId]);
    $taken = (int) db_value(
        'SELECT COALESCE(SUM(GREATEST(bi.quantity - COALESCE(done.qty, 0), 0)), 0)
         FROM booking_items bi
         INNER JOIN bookings b ON b.id = bi.booking_id AND b.tenant_id = bi.tenant_id
         LEFT JOIN (SELECT booking_item_id, SUM(qty_returned + qty_missing + qty_damaged) qty FROM return_items WHERE tenant_id = ? GROUP BY booking_item_id) done ON done.booking_item_id = bi.id
         WHERE bi.tenant_id = ? AND bi.item_id = ? AND b.id <> ?
           AND ((b.status = "confirmed" AND b.event_date = ?) OR b.status IN ("in_progress", "awaiting_return", "partially_returned"))',
        [$tenantId, $tenantId, $itemId, $exceptBookingId, $eventDate]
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

/** Changes a booking's status and keeps the history of who changed it. */
function set_booking_status(int $tenantId, int $bookingId, string $from, string $to, string $notes = ''): void
{
    if ($from === $to) {
        return;
    }
    db_run('UPDATE bookings SET status = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ?', [$to, $bookingId, $tenantId]);
    db_insert('event_status_history', [
        'tenant_id' => $tenantId, 'booking_id' => $bookingId, 'from_status' => $from, 'to_status' => $to,
        'changed_by' => (int) auth_user()['id'], 'notes' => $notes,
    ]);
}
