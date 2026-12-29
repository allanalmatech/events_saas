<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('bookings.create');
enforce_tenant_lock_for_write();
enforceFeatureForCurrentTenant('has_marketplace', 'subscriptions');

/** Asks another business to hire something out for one of this business's own bookings. */

$tenantId = (int) current_tenant_id();
$partnerId = (int) post_str('to_tenant_id', '0');
$bookingId = (int) post_str('booking_id', '0');
$listingId = (int) post_str('listing_id', '0');
$fallback = 'modules/hires/ask.php';
require_tenant_record('bookings', $bookingId, 'booking', $fallback);

$requestId = action_transaction(function () use ($tenantId, $partnerId, $bookingId, $listingId): int {
    $partner = array_column(hire_partners($tenantId), null, 'id')[$partnerId] ?? null;
    if (!$partner) {
        throw new RecordError('That business is not open to requests.');
    }
    if ($partner['currency_code'] !== tenant_currency()) {
        throw new RecordError($partner['name'] . ' keeps its books in ' . $partner['currency_code'] . ' and yours are in ' . tenant_currency() . ', so a request cannot be priced here. Send them a message instead.');
    }
    if ((int) db_value('SELECT COUNT(*) FROM hire_requests WHERE from_tenant_id = ? AND to_tenant_id = ? AND status = "open" AND event_date >= ?', [$tenantId, $partnerId, date('Y-m-d')]) >= 20) {
        throw new RecordError('You already have 20 requests waiting with this business. Withdraw one first.');
    }
    $booking = db_row('SELECT status FROM bookings WHERE id = ? AND tenant_id = ? FOR UPDATE', [$bookingId, $tenantId]);
    if (in_array($booking['status'], ['completed', 'cancelled'], true)) {
        throw new RecordError('That booking is closed. Choose another one.');
    }
    $eventDate = post_str('event_date');
    if (!is_date($eventDate) || $eventDate < date('Y-m-d')) {
        throw new RecordError('Choose a date from today on.');
    }
    $returnDate = post_return_date($eventDate);

    $rows = [];
    foreach ((array) ($_POST['description'] ?? []) as $i => $description) {
        $description = text_limit(trim((string) $description), 150);
        $quantity = (int) ($_POST['quantity'][$i] ?? 0);
        $price = trim((string) ($_POST['unit_price'][$i] ?? ''));
        if ($description === '') {
            continue;
        }
        if ($quantity <= 0 || $quantity > 1000000) {
            throw new RecordError('Enter how many of "' . $description . '" you need.');
        }
        if ($price !== '' && parse_money($price) === null) {
            throw new RecordError('The price for "' . $description . '" must be a number, or empty.');
        }
        $rows[] = ['description' => $description, 'quantity' => $quantity, 'unit_price' => $price === '' ? null : (string) parse_money($price)];
    }
    if (!$rows || count($rows) > 20) {
        throw new RecordError($rows ? 'Ask for up to 20 things at a time.' : 'Say what you need.');
    }

    $listing = $listingId > 0 ? db_value('SELECT id FROM marketplace_catalogue WHERE id = ? AND tenant_id = ? AND is_active = 1', [$listingId, $partnerId]) : null;
    $requestId = db_insert('hire_requests', [
        'from_tenant_id' => $tenantId, 'to_tenant_id' => $partnerId, 'listing_id' => $listing ? (int) $listing : null, 'event_date' => $eventDate, 'return_date' => $returnDate,
        'location_text' => text_limit(post_str('location_text'), 255), 'currency_code' => tenant_currency(), 'waiting_tenant_id' => $partnerId, 'from_booking_id' => $bookingId,
        'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
    ]);
    foreach ($rows as $row) {
        db_insert('hire_request_lines', ['request_id' => $requestId] + $row);
    }
    add_hire_event($requestId, $tenantId, 'asked', hire_total($rows), post_str('note'));
    notify_partner(hire_request_for($tenantId, $requestId), 'New hire request from ' . partner_name($tenantId), 'Open Hire requests to answer it.');

    return $requestId;
}, $fallback);

audit_log('hires', 'ask', 'hire_requests', $requestId, null, ['to_tenant_id' => $partnerId, 'booking_id' => $bookingId]);
flash('success', 'Request sent. You will see the answer here.');
redirect('modules/hires/view.php?id=' . $requestId);
