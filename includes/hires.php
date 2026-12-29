<?php
declare(strict_types=1);

require_once __DIR__ . '/stock.php';

/**
 * Hiring between two businesses.
 *
 * hire_requests, hire_request_lines, hire_request_events and hire_ratings are
 * the only records two businesses share. Nothing private goes into them: no
 * staff names, stock counts, customers or booking references. Always read a
 * request through hire_request_for(), which checks that the business is part of
 * it and hides the other side's booking.
 */

/** SQL for the name a business shows to others. Needs tenants t and marketplace_profiles mp. */
const PARTNER_NAME_SQL = 'COALESCE(NULLIF(mp.public_name, ""), t.business_name)';

/** The shared name of a business. */
function partner_name(int $tenantId): string
{
    return (string) db_value('SELECT ' . PARTNER_NAME_SQL . ' FROM tenants t LEFT JOIN marketplace_profiles mp ON mp.tenant_id = t.id WHERE t.id = ?', [$tenantId]);
}

/** Businesses that can be asked to hire something out: public, active and on a plan with the marketplace. */
function hire_partners(int $tenantId): array
{
    $rows = db_rows(
        'SELECT t.id, ' . PARTNER_NAME_SQL . ' AS name, mp.location_text, mp.about_text, t.currency_code
         FROM tenants t INNER JOIN marketplace_profiles mp ON mp.tenant_id = t.id
         WHERE t.id <> ? AND t.account_status = "active" AND mp.is_public = 1 ORDER BY name LIMIT 500',
        [$tenantId]
    );
    return array_values(array_filter($rows, function (array $row): bool {
        return canUseFeature((int) $row['id'], 'has_marketplace');
    }));
}

/** A request as one of its two businesses may see it, or null when it is not theirs. */
function hire_request_for(int $tenantId, int $requestId, bool $lock = false): ?array
{
    $row = db_row('SELECT * FROM hire_requests WHERE id = ? AND (from_tenant_id = ? OR to_tenant_id = ?)' . ($lock ? ' FOR UPDATE' : ''), [$requestId, $tenantId, $tenantId]);
    return $row ? hire_request_view($row, $tenantId) : null;
}

/** Adds this business's side of a request, and drops the other side's booking. */
function hire_request_view(array $row, int $tenantId): array
{
    $asked = (int) $row['from_tenant_id'] === $tenantId;
    $row['asked'] = $asked;
    $row['partner_id'] = (int) $row[$asked ? 'to_tenant_id' : 'from_tenant_id'];
    $row['partner'] = partner_name($row['partner_id']);
    $row['booking_id'] = (int) $row[$asked ? 'from_booking_id' : 'to_booking_id'];
    $row['my_turn'] = $row['status'] === 'open' && (int) $row['waiting_tenant_id'] === $tenantId;
    $row['last_day'] = $row['return_date'] ?? $row['event_date'];
    $row['past'] = $row['last_day'] < date('Y-m-d');
    unset($row['from_booking_id'], $row['to_booking_id']);

    return $row;
}

function hire_requests(int $tenantId): array
{
    $rows = db_rows('SELECT * FROM hire_requests WHERE from_tenant_id = ? OR to_tenant_id = ? ORDER BY updated_at DESC, id DESC LIMIT 200', [$tenantId, $tenantId]);
    return array_map(function (array $row) use ($tenantId): array {
        return hire_request_view($row, $tenantId);
    }, $rows);
}

function hire_lines(int $requestId): array
{
    return db_rows('SELECT id, description, quantity, unit_price FROM hire_request_lines WHERE request_id = ? ORDER BY id', [$requestId]);
}

/** Null until every line has a price. */
function hire_total(array $lines): ?float
{
    $total = 0.0;
    foreach ($lines as $line) {
        if ($line['unit_price'] === null) {
            return null;
        }
        $total += round((int) $line['quantity'] * (float) $line['unit_price'], 2);
    }
    return round($total, 2);
}

function hire_status_label(array $request): string
{
    if ($request['status'] === 'open') {
        if ($request['past']) {
            return 'Date has passed';
        }
        return $request['my_turn'] ? 'Waiting for you' : 'Waiting for ' . $request['partner'];
    }
    return ['accepted' => 'Agreed', 'declined' => 'Declined', 'withdrawn' => 'Withdrawn', 'cancelled' => 'Cancelled'][$request['status']];
}

function add_hire_event(int $requestId, int $tenantId, string $action, ?float $total, string $note): void
{
    db_insert('hire_request_events', [
        'request_id' => $requestId, 'tenant_id' => $tenantId, 'action_key' => $action,
        'total' => $total === null ? null : (string) $total, 'note' => $note === '' ? null : text_limit($note, 500),
    ]);
}

/** Tells the other business that something changed. */
function notify_partner(array $request, string $title, string $message): void
{
    notify_user($request['partner_id'], null, text_limit($title, 180), $message, 'in_app', 'hire', 'hire_requests', (int) $request['id']);
}

/** The owner's choice of which of its own items or services covers each line: [line id => 'item:5']. */
function hire_stock(int $tenantId, int $requestId): array
{
    $chosen = [];
    $rows = db_rows('SELECT s.line_id, s.item_id, s.service_id FROM hire_request_stock s INNER JOIN hire_request_lines l ON l.id = s.line_id WHERE l.request_id = ? AND s.tenant_id = ?', [$requestId, $tenantId]);
    foreach ($rows as $row) {
        $chosen[(int) $row['line_id']] = $row['item_id'] ? 'item:' . $row['item_id'] : 'service:' . $row['service_id'];
    }
    return $chosen;
}

/** Saves the owner's choices. $chosen comes from a form, so each one is checked. */
function save_hire_stock(int $tenantId, array $lines, array $chosen): void
{
    foreach ($lines as $line) {
        $lineId = (int) $line['id'];
        [$kind, $id] = array_pad(explode(':', (string) ($chosen[$lineId] ?? ''), 2), 2, '0');
        if (!in_array($kind, ['item', 'service'], true) || !tenant_owns($kind . 's', (int) $id)) {
            throw new RecordError('Choose which of your items or services covers "' . $line['description'] . '".');
        }
        db_run('DELETE FROM hire_request_stock WHERE line_id = ?', [$lineId]);
        db_insert('hire_request_stock', ['tenant_id' => $tenantId, 'line_id' => $lineId, $kind . '_id' => (int) $id]);
    }
}

/** Saves a price for every line and returns the new total. */
function save_hire_prices(array $lines, array $prices): float
{
    foreach ($lines as $i => $line) {
        $price = parse_money(trim((string) ($prices[$line['id']] ?? '')));
        if ($price === null) {
            throw new RecordError('Enter a price for one of "' . $line['description'] . '".');
        }
        db_run('UPDATE hire_request_lines SET unit_price = ? WHERE id = ?', [(string) $price, (int) $line['id']]);
        $lines[$i]['unit_price'] = $price;
    }
    return (float) hire_total($lines);
}

/**
 * Turns an agreed request into a confirmed booking for the owner and a hired
 * item on the asking business's own booking. This is the one place where one
 * business's action writes to another's records, so it takes nothing from the
 * browser: only what both sides already agreed. Call inside a transaction, with
 * the request locked.
 */
function agree_hire(array $request): void
{
    $id = (int) $request['id'];
    $asker = (int) $request['from_tenant_id'];
    $owner = (int) $request['to_tenant_id'];
    $lines = hire_lines($id);
    $total = hire_total($lines);
    $stock = hire_stock($owner, $id);
    $byOwner = !$request['asked'];

    if ($request['event_date'] < date('Y-m-d')) {
        throw new RecordError('The date has passed, so this can no longer be agreed.');
    }
    if ($total === null) {
        throw new RecordError('Agree a price first.');
    }
    if (count($stock) !== count($lines)) {
        throw new RecordError($byOwner ? 'Choose which of your items or services covers each line.' : $request['partner'] . ' needs to send you a new offer first.');
    }
    if (tenant_lock_state($owner)['locked'] || db_value('SELECT account_status FROM tenants WHERE id = ?', [$owner]) !== 'active') {
        throw new RecordError($request['partner'] . ' cannot take bookings right now.');
    }
    $askerBooking = (int) db_value('SELECT b.id FROM hire_requests h INNER JOIN bookings b ON b.id = h.from_booking_id AND b.tenant_id = h.from_tenant_id WHERE h.id = ? AND b.status NOT IN ("completed", "cancelled") FOR UPDATE', [$id]);
    if ($askerBooking === 0) {
        throw new RecordError($byOwner ? $request['partner'] . ' no longer needs this.' : 'Your booking for this is closed.');
    }

    // The asking business becomes a customer of the owner, once.
    $customerId = (int) db_value('SELECT id FROM customers WHERE tenant_id = ? AND linked_tenant_id = ?', [$owner, $asker]);
    if ($customerId === 0) {
        $customerId = db_insert('customers', [
            'tenant_id' => $owner, 'linked_tenant_id' => $asker, 'full_name' => text_limit(partner_name($asker), 150),
            'phone' => (string) db_value('SELECT COALESCE(phone, "") FROM tenants WHERE id = ?', [$asker]), 'customer_type' => 'Business',
        ]);
    }
    $bookingId = db_insert('bookings', [
        'tenant_id' => $owner, 'booking_ref' => 'BK-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))), 'customer_id' => $customerId,
        'event_date' => $request['event_date'], 'return_date' => $request['return_date'], 'event_location' => $request['location_text'],
        'event_type' => 'Hire to a business', 'notes' => 'Agreed on the Hire requests page, request ' . $id . '.', 'status' => 'confirmed',
        'created_by' => $byOwner ? (int) auth_user()['id'] : null,
    ]);

    $items = [];
    foreach ($lines as $line) {
        [$kind, $recordId] = explode(':', $stock[(int) $line['id']]);
        db_insert('booking_' . $kind . 's', [
            'tenant_id' => $owner, 'booking_id' => $bookingId, $kind . '_id' => (int) $recordId, 'quantity' => (int) $line['quantity'],
            'rate' => (string) $line['unit_price'], 'amount' => (string) round((int) $line['quantity'] * (float) $line['unit_price'], 2),
        ]);
        if ($kind === 'item') {
            $items[] = (int) $recordId;
        }
    }
    // Hold the item rows in one order, so two agreements cannot both take the last ones.
    sort($items);
    foreach ($items as $itemId) {
        db_row('SELECT id FROM items WHERE id = ? AND tenant_id = ? FOR UPDATE', [$itemId, $owner]);
    }
    try {
        require_free_stock($owner, $bookingId, (string) $request['event_date'], (string) $request['last_day']);
    } catch (RecordError $exception) {
        // Stock counts belong to the owner, so the other business only learns that it is not possible.
        throw $byOwner ? $exception : new RecordError($request['partner'] . ' no longer has enough free on those dates. Send them a message, or ask for another date.');
    }
    refresh_booking_totals($bookingId, $owner);
    db_insert('event_status_history', ['tenant_id' => $owner, 'booking_id' => $bookingId, 'from_status' => 'draft', 'to_status' => 'confirmed', 'changed_by' => $byOwner ? (int) auth_user()['id'] : null, 'notes' => 'Agreed with ' . partner_name($asker)]);

    $phone = (string) db_value('SELECT COALESCE(contact_phone, "") FROM marketplace_profiles WHERE tenant_id = ?', [$owner]);
    foreach ($lines as $line) {
        db_insert('outsourced_items', [
            'tenant_id' => $asker, 'booking_id' => $askerBooking, 'hire_request_id' => $id, 'item_name' => $line['description'],
            'provider_name' => text_limit(partner_name($owner), 150), 'provider_phone' => $phone, 'quantity' => (int) $line['quantity'],
            'source_cost' => (string) round((int) $line['quantity'] * (float) $line['unit_price'], 2),
        ]);
    }

    db_run('UPDATE hire_requests SET status = "accepted", waiting_tenant_id = NULL, to_booking_id = ?, updated_at = NOW() WHERE id = ?', [$bookingId, $id]);
}

/** Calls off an agreed hire on both sides. Call inside a transaction, with the request locked. */
function cancel_hire(array $request): void
{
    $id = (int) $request['id'];
    $owner = (int) $request['to_tenant_id'];
    $asker = (int) $request['from_tenant_id'];
    $booking = db_row('SELECT b.id, b.status FROM hire_requests h INNER JOIN bookings b ON b.id = h.to_booking_id AND b.tenant_id = h.to_tenant_id WHERE h.id = ? FOR UPDATE', [$id]);
    if ($booking && !in_array($booking['status'], ['draft', 'confirmed', 'cancelled'], true)) {
        throw new RecordError('This hire has already gone out, so it can no longer be cancelled.');
    }
    if ($booking) {
        set_booking_status($owner, (int) $booking['id'], (string) $booking['status'], 'cancelled', 'Hire cancelled by ' . partner_name((int) current_tenant_id()));
    }
    // What was already paid stays on record. Nothing more is owed.
    foreach (db_rows('SELECT id FROM outsourced_items WHERE hire_request_id = ? AND tenant_id = ?', [$id, $asker]) as $item) {
        $itemId = (int) $item['id'];
        if (db_value('SELECT id FROM expenses WHERE outsourced_item_id = ? AND tenant_id = ? LIMIT 1', [$itemId, $asker])) {
            $paid = (string) db_value('SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE outsourced_item_id = ? AND tenant_id = ? AND expense_status = "recorded"', [$itemId, $asker]);
            db_run('UPDATE outsourced_items SET source_cost = ?, return_to_owner_status = "returned", notes = "Hire cancelled" WHERE id = ? AND tenant_id = ?', [$paid, $itemId, $asker]);
        } else {
            db_run('DELETE FROM outsourced_items WHERE id = ? AND tenant_id = ?', [$itemId, $asker]);
        }
    }
    db_run('UPDATE hire_requests SET status = "cancelled", waiting_tenant_id = NULL, updated_at = NOW() WHERE id = ?', [$id]);
}

/** Stops a booking being cancelled or deleted while another business counts on it. */
function require_no_live_hire(int $tenantId, int $bookingId, string $done): void
{
    foreach (booking_hires($tenantId, $bookingId) as $hire) {
        throw new RecordError('This booking has a hire ' . ($hire['status'] === 'open' ? 'request waiting' : 'agreed') . ' with ' . $hire['partner'] . '. Close it on the Hire requests page first, then this booking can be ' . $done . '.');
    }
}

/** An agreed hire fixes the days, so neither side can quietly move its booking away from them. */
function require_hire_dates(int $tenantId, int $bookingId, string $oldFrom, string $from, string $to): void
{
    foreach (booking_hires($tenantId, $bookingId) as $hire) {
        if ($hire['status'] !== 'accepted') {
            continue;
        }
        $moved = $hire['asked'] ? ($from !== $oldFrom && ($from < $hire['event_date'] || $from > $hire['last_day'])) : ($from !== $hire['event_date'] || $to < $hire['last_day']);
        if ($moved) {
            throw new RecordError('A hire with ' . $hire['partner'] . ' is agreed for ' . hire_days($hire) . '. Cancel it on the Hire requests page before moving this booking.');
        }
    }
}

/** Open and agreed requests on a booking of this business. */
function booking_hires(int $tenantId, int $bookingId): array
{
    $rows = db_rows('SELECT * FROM hire_requests WHERE status IN ("open", "accepted") AND ((from_tenant_id = ? AND from_booking_id = ?) OR (to_tenant_id = ? AND to_booking_id = ?))', [$tenantId, $bookingId, $tenantId, $bookingId]);
    return array_map(function (array $row) use ($tenantId): array {
        return hire_request_view($row, $tenantId);
    }, $rows);
}

function detach_closed_hires(int $tenantId, int $bookingId): void
{
    db_run('UPDATE hire_requests SET from_booking_id = NULL WHERE from_tenant_id = ? AND from_booking_id = ?', [$tenantId, $bookingId]);
    db_run('UPDATE hire_requests SET to_booking_id = NULL WHERE to_tenant_id = ? AND to_booking_id = ?', [$tenantId, $bookingId]);
}

function hire_days(array $request): string
{
    $from = date('j M Y', strtotime($request['event_date']));
    return $request['last_day'] === $request['event_date'] ? $from : $from . ' to ' . date('j M Y', strtotime($request['last_day']));
}

/**
 * Whether a listing can be hired between two days: true, false, or null when its
 * owner has not linked it to stock. Only ever yes or no, for the smallest order
 * the owner accepts. Asking for a chosen quantity would let others work out the
 * stock count.
 */
function listing_is_free(array $listing, string $from, string $to): ?bool
{
    if (empty($listing['item_id'])) {
        return null;
    }
    return stock_available((int) $listing['tenant_id'], (int) $listing['item_id'], $from, $to) >= max((int) $listing['min_quantity'], 1);
}

/** Average stars and number of ratings: [tenant id => ['stars' => 4.5, 'count' => 2]]. */
function hire_ratings(array $tenantIds): array
{
    $tenantIds = array_values(array_unique(array_map('intval', $tenantIds)));
    if (!$tenantIds) {
        return [];
    }
    $found = [];
    foreach (db_rows('SELECT to_tenant_id, AVG(stars) AS stars, COUNT(*) AS n FROM hire_ratings WHERE to_tenant_id IN (' . implode(',', $tenantIds) . ') GROUP BY to_tenant_id') as $row) {
        $found[(int) $row['to_tenant_id']] = ['stars' => round((float) $row['stars'], 1), 'count' => (int) $row['n']];
    }
    return $found;
}

function rating_words(?array $rating): string
{
    return $rating ? $rating['stars'] . ' out of 5, ' . $rating['count'] . ($rating['count'] === 1 ? ' rating' : ' ratings') : 'No ratings yet';
}

/** What others wrote. A business without a public profile is not named. */
function hire_reviews(int $tenantId): array
{
    return db_rows(
        'SELECT r.stars, r.comment, r.created_at, IF(mp.is_public = 1, ' . PARTNER_NAME_SQL . ', "A business") AS author
         FROM hire_ratings r INNER JOIN tenants t ON t.id = r.from_tenant_id LEFT JOIN marketplace_profiles mp ON mp.tenant_id = t.id
         WHERE r.to_tenant_id = ? ORDER BY r.id DESC LIMIT 5',
        [$tenantId]
    );
}
