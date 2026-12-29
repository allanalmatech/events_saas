<?php
declare(strict_types=1);

/**
 * End-to-end test of booking between businesses, and of what each side can see.
 *
 *   DB_USER=root DB_PASS=secret php tests/partner_hires.php
 */

require __DIR__ . '/harness.php';

// Alpha asks. Gamma, which is public, owns the stock. Beta is a stranger.
$day = date('Y-m-d', strtotime('+5 days'));
$at = $a['tenant'];
$ct = $c['tenant'];
$mysqli->query("UPDATE tenants SET phone = 'ALPHA-PHONE' WHERE id = $at");
$mysqli->query("UPDATE bookings SET status = 'confirmed' WHERE id = " . $c['booking']); // 5 of Gamma's 50 chairs are taken that day
$listing = insert('marketplace_catalogue', ['tenant_id' => $ct, 'title' => 'Tiffany chairs', 'listing_type' => 'item', 'availability_status' => 'Usually', 'item_id' => $c['item'], 'min_quantity' => 45, 'price' => 200]);

$alpha = new Client($base);
$alpha->signIn('owner@alpha.test');
$gamma = new Client($base);
$gamma->signIn('owner@gamma.test');
$beta = new Client($base);
$beta->signIn('owner@beta.test');

function ask(array $more = []): int
{
    global $alpha, $a, $c, $day, $listing;
    $alpha->submit('actions/send_hire_request.php', $more + ['to_tenant_id' => $c['tenant'], 'booking_id' => $a['booking'], 'listing_id' => $listing, 'event_date' => $day, 'location_text' => 'By the lake', 'description' => ['Tiffany chairs'], 'quantity' => [10], 'unit_price' => [''], 'note' => 'Need them early']);
    return (int) scalar('SELECT MAX(id) FROM hire_requests');
}

function line(int $request): int
{
    return (int) scalar("SELECT id FROM hire_request_lines WHERE request_id = $request");
}

function status(int $request): string
{
    return (string) scalar("SELECT status FROM hire_requests WHERE id = $request");
}

function answer(Client $who, int $request, string $answer, array $more = []): string
{
    return $who->submit('actions/answer_hire_request.php', $more + ['request_id' => $request, 'answer' => $answer, 'total' => (string) scalar("SELECT SUM(quantity * unit_price) FROM hire_request_lines WHERE request_id = $request")]);
}

$stock = function (int $request) use ($c): array {
    return ['stock' => [line($request) => 'item:' . $c['item']]];
};
$view = function (Client $who, int $request): string {
    return $who->request("modules/hires/view.php?id=$request");
};

echo PHP_EOL . 'Availability' . PHP_EOL;
$market = 'modules/marketplace/index.php';
$page = $alpha->request("$market?from=$day");
check('45 of 50 chairs left covers a smallest order of 45', strpos($page, '>Free on your dates<') !== false);
$mysqli->query("UPDATE marketplace_catalogue SET min_quantity = 46 WHERE id = $listing");
check('46 is not free', strpos($alpha->request("$market?from=$day"), '>Not free on your dates<') !== false);
check('it is free the day after', strpos($alpha->request("$market?from=" . date('Y-m-d', strtotime('+6 days'))), '>Free on your dates<') !== false);
check('no link to the stock item reaches the page', strpos($page, 'item:' . $c['item'] . '"') === false || $a['item'] === $c['item']);
$mysqli->query("UPDATE marketplace_catalogue SET min_quantity = 1 WHERE id = $listing");

echo PHP_EOL . 'Asking and agreeing on a price' . PHP_EOL;
$one = ask();
check('the request is saved and waits for the owner', scalar("SELECT waiting_tenant_id FROM hire_requests WHERE id = $one") == $ct);
$page = $view($gamma, $one);
check('the owner sees who, what, where and the message', strpos($page, 'Alpha Events') !== false && strpos($page, 'Tiffany chairs') !== false && strpos($page, 'By the lake') !== false && strpos($page, 'Need them early') !== false);
check('but not the customer, the booking, the staff or the phone', strpos($page, 'Alpha Customer') === false && strpos($page, 'Alpha-BK') === false && strpos($page, 'Alpha Owner') === false && strpos($page, 'ALPHA-PHONE') === false);
check('the listing suggests the owner\'s own item, with its free count', strpos($page, 'value="item:' . $c['item'] . '" selected>Gamma Chairs (45 free)') !== false);
check('the owner is told about it', strpos($gamma->request('modules/notifications/index.php'), 'New hire request from Alpha Events') !== false);

answer($gamma, $one, 'accept', $stock($one));
check('it cannot be agreed without a price', status($one) === 'open');
answer($alpha, $one, 'accept');
answer($alpha, $one, 'offer', ['unit_price' => [line($one) => '1']]);
check('the asking side cannot answer out of turn', status($one) === 'open' && scalar('SELECT unit_price FROM hire_request_lines WHERE id = ' . line($one)) === null);
answer($gamma, $one, 'offer', ['unit_price' => [line($one) => 'lots']] + $stock($one));
answer($gamma, $one, 'offer', ['unit_price' => [line($one) => '-5']] + $stock($one));
answer($gamma, $one, 'offer', ['unit_price' => [line($one) => '250']]);
check('odd prices and a missing stock choice are refused', scalar('SELECT unit_price FROM hire_request_lines WHERE id = ' . line($one)) === null);
answer($gamma, $one, 'offer', ['unit_price' => [line($one) => '1,250.50']] + $stock($one));
$page = $view($alpha, $one);
check('the offer arrives', strpos($page, '1,250.50') !== false && strpos($page, '12,505') !== false && strpos($page, 'Agree to this price') !== false);
check('without the owner\'s item name, stock count or staff', strpos($page, 'Gamma Chairs') === false && strpos($page, ' free)') === false && strpos($page, 'Gamma Owner') === false);
answer($alpha, $one, 'accept', ['total' => '1.00']);
answer($alpha, $one, 'accept', ['unit_price' => [line($one) => '1']]);
check('a different price cannot be agreed', status($one) === 'open');
$beforeInvoices = (int) scalar('SELECT COUNT(*) FROM invoices');
answer($alpha, $one, 'accept');
answer($alpha, $one, 'accept');
$booking = $mysqli->query("SELECT b.*, c.full_name, c.phone, c.linked_tenant_id FROM hire_requests h INNER JOIN bookings b ON b.id = h.to_booking_id INNER JOIN customers c ON c.id = b.customer_id WHERE h.id = $one")->fetch_assoc();
check('agreeing makes one confirmed booking worth 12,505 for the owner', $booking && $booking['tenant_id'] == $ct && $booking['status'] === 'confirmed' && $booking['total_amount'] === '12505.00' && (int) scalar("SELECT COUNT(*) FROM bookings WHERE tenant_id = $ct") === 2);
check('with the asking business as customer and no foreign staff id', $booking['full_name'] === 'Alpha Events' && $booking['phone'] === 'ALPHA-PHONE' && $booking['created_by'] === null && scalar('SELECT changed_by FROM event_status_history WHERE booking_id = ' . $booking['id']) === null);
check('and one hired item on the asking booking', scalar("SELECT CONCAT_WS(' ', COUNT(*), MAX(booking_id), MAX(quantity), SUM(source_cost), MAX(provider_name)) FROM outsourced_items WHERE hire_request_id = $one") === '1 ' . $a['booking'] . ' 10 12505.00 Gamma Tents');
check('it shows as owed on the expenses page', strpos($alpha->request('modules/expenses/index.php'), 'Gamma Tents') !== false);
check('the owner still sees no customer of theirs', strpos($view($gamma, $one), 'Alpha Customer') === false && strpos($gamma->request('modules/bookings/index.php'), 'Alpha-BK') === false);
check('the asking side cannot see the owner\'s booking', strpos($view($alpha, $one), $booking['booking_ref']) === false);

echo PHP_EOL . 'The owner can agree at once, and stock still counts' . PHP_EOL;
$two = ask(['quantity' => [36], 'unit_price' => ['100']]);
$page = answer($gamma, $two, 'accept', $stock($two));
check('the owner cannot promise 36 when 35 are free', status($two) === 'open' && strpos($page, 'only 35 are free') !== false);
check('a refusal leaves nothing behind', (int) scalar("SELECT COUNT(*) FROM bookings WHERE tenant_id = $ct") === 2);
answer($gamma, $two, 'offer', ['unit_price' => [line($two) => '110']] + $stock($two));
$page = answer($alpha, $two, 'accept');
check('the asking side is refused too, without a count', status($two) === 'open' && preg_match('/<div class="alert error"[^>]*>([^<]*no longer has enough free[^<]*)</', $page, $said) === 1 && !preg_match('/\d/', $said[1]));
answer($alpha, $two, 'offer', ['unit_price' => [line($two) => '90']]);
check('the asking side can suggest another price', scalar("SELECT waiting_tenant_id FROM hire_requests WHERE id = $two") == $ct);
answer($gamma, $two, 'decline', ['note' => 'Too many']);
check('the owner can decline', status($two) === 'declined' && strpos($view($alpha, $two), 'Too many') !== false);
$three = ask(['unit_price' => ['100']]);
answer($gamma, $three, 'accept', ['stock' => [line($three) => 'service:' . $c['service']]]);
check('a service can cover a line, for the same customer', status($three) === 'accepted' && (int) scalar("SELECT COUNT(*) FROM customers WHERE tenant_id = $ct AND linked_tenant_id = $at") === 1 && scalar("SELECT bs.amount FROM hire_requests h INNER JOIN booking_services bs ON bs.booking_id = h.to_booking_id WHERE h.id = $three") === '1000.00');
$four = ask();
answer($alpha, $four, 'decline');
check('a request can be withdrawn', status($four) === 'withdrawn');

echo PHP_EOL . 'Bookings that others count on' . PHP_EOL;
$move = function (Client $who, array $ids, int $booking, string $date, string $status) {
    return $who->submit('actions/update_booking.php', ['booking_id' => $booking, 'customer_id' => $ids['customer'], 'event_date' => $date, 'status' => $status]);
};
$ownerBooking = (int) $booking['id'];
$move($gamma, ['customer' => $booking['customer_id']], $ownerBooking, $day, 'cancelled');
$move($gamma, ['customer' => $booking['customer_id']], $ownerBooking, date('Y-m-d', strtotime('+9 days')), 'confirmed');
$gamma->submit('actions/delete_booking.php', ['booking_id' => $ownerBooking]);
check('the owner cannot quietly cancel, move or delete it', scalar("SELECT CONCAT(status, event_date) FROM bookings WHERE id = $ownerBooking") === 'confirmed' . $day);
$move($alpha, $a, $a['booking'], $day, 'cancelled');
$move($alpha, $a, $a['booking'], date('Y-m-d', strtotime('+9 days')), 'draft');
check('nor can the asking side', scalar('SELECT CONCAT(status, event_date) FROM bookings WHERE id = ' . $a['booking']) === 'draft' . $day);
answer($alpha, $one, 'cancel');
check('cancelling needs a reason', status($one) === 'accepted');
answer($alpha, $one, 'cancel', ['note' => 'Rain']);
check('cancelling frees both sides', status($one) === 'cancelled' && scalar("SELECT status FROM bookings WHERE id = $ownerBooking") === 'cancelled' && (int) scalar("SELECT COUNT(*) FROM outsourced_items WHERE hire_request_id = $one") === 0);
$five = ask(['unit_price' => ['100']]);
answer($gamma, $five, 'accept', $stock($five));
$alpha->submit('actions/save_expense.php', ['amount' => 300, 'payment_method' => 'cash', 'outsourced_item_id' => (int) scalar("SELECT id FROM outsourced_items WHERE hire_request_id = $five")]);
answer($gamma, $five, 'cancel', ['note' => 'Truck broke']);
check('money already paid stays on record and nothing more is owed', scalar("SELECT source_cost FROM outsourced_items WHERE hire_request_id = $five") === '300.00');
$six = ask(['unit_price' => ['100']]);
answer($gamma, $six, 'accept', $stock($six));
$out = (int) scalar("SELECT to_booking_id FROM hire_requests WHERE id = $six");
$gamma->submit('actions/dispatch_booking.php', ['booking_id' => $out]);
answer($alpha, $six, 'cancel', ['note' => 'Too late']);
check('a hire that has gone out cannot be cancelled', status($six) === 'accepted' && scalar("SELECT status FROM bookings WHERE id = $out") === 'in_progress');

echo PHP_EOL . 'Ratings' . PHP_EOL;
$rate = function (Client $who, int $request, $stars) {
    $who->submit('actions/rate_hire.php', ['request_id' => $request, 'stars' => $stars, 'comment' => 'On time <img src=x>']);
};
$rate($alpha, $six, 5);
check('not before the hire is over', (int) scalar('SELECT COUNT(*) FROM hire_ratings') === 0);
$mysqli->query("UPDATE hire_requests SET event_date = '" . date('Y-m-d', strtotime('-1 day')) . "' WHERE id IN ($six, $two)");
$rate($alpha, $six, 6);
$rate($alpha, $two, 5);
$rate($beta, $six, 1);
check('no odd stars, declined requests or outsiders', (int) scalar('SELECT COUNT(*) FROM hire_ratings') === 0);
$rate($alpha, $six, 4);
$rate($alpha, $six, 1);
$rate($gamma, $six, 5);
check('each side rates once', scalar("SELECT GROUP_CONCAT(stars ORDER BY id) FROM hire_ratings") === '4,5');
$page = $alpha->request("modules/hires/ask.php?to=$ct");
check('others see the stars, but not the name of a private business', strpos($page, '4 out of 5, 1 rating') !== false && strpos($page, 'A business') !== false && strpos($page, '&lt;img src=x&gt;') !== false && strpos($page, '<img src=x>') === false);

echo PHP_EOL . 'Conversations' . PHP_EOL;
$alpha->submit('actions/send_message.php', ['to_tenant_id' => $ct, 'message' => 'Do you deliver?']);
check('the other side sees one new message', strpos($gamma->request('modules/messages/index.php'), '1 new') !== false);
$page = $gamma->request("modules/messages/index.php?with=$at");
check('opening it marks it read', strpos($page, 'Do you deliver?') !== false && scalar('SELECT is_read FROM tenant_messages') === '1');
$gamma->submit('actions/send_message.php', ['to_tenant_id' => $at, 'message' => 'Yes <b>we do']);
$page = $alpha->request("modules/messages/index.php?with=$ct");
check('a private business can be answered, and sees both sides', strpos($page, 'Do you deliver?') !== false && strpos($page, 'Yes &lt;b&gt;we do') !== false);

echo PHP_EOL . 'A third business' . PHP_EOL;
$seven = ask(['unit_price' => ['100'], 'description' => ['PRIVATE-DEAL']]);
$count = (int) scalar('SELECT COUNT(*) FROM hire_request_events');
$page = $view($beta, $seven);
check('cannot open the request', strpos($page, 'PRIVATE-DEAL') === false && strpos($page, 'could not be found') !== false);
check('does not see it listed', strpos($beta->request('modules/hires/index.php'), 'PRIVATE-DEAL') === false);
foreach (['accept', 'offer', 'decline', 'cancel'] as $kind) {
    answer($beta, $seven, $kind, ['note' => 'x', 'unit_price' => [line($seven) => '1'], 'stock' => [line($seven) => 'item:' . $b['item']]]);
}
answer($beta, $six, 'cancel', ['note' => 'x']);
check('cannot answer or cancel it', status($seven) === 'open' && status($six) === 'accepted' && (int) scalar('SELECT COUNT(*) FROM hire_request_events') === $count);
$page = $beta->request("modules/messages/index.php?with=$ct");
check('does not see their messages', strpos($page, 'deliver') === false);
check('cannot learn a private business\'s name', strpos($beta->request("modules/messages/index.php?with=$at"), 'Alpha Events') === false && strpos($beta->request("modules/hires/ask.php?to=$at"), 'Alpha Events') === false);

echo PHP_EOL . 'Crafted requests' . PHP_EOL;
$requests = (int) scalar('SELECT COUNT(*) FROM hire_requests');
ask(['to_tenant_id' => $b['tenant']]);
ask(['to_tenant_id' => $at]);
ask(['booking_id' => $b['booking']]);
ask(['event_date' => '2020-01-01']);
ask(['quantity' => [-3]]);
ask(['description' => ['']]);
check('private, own and odd targets are refused', (int) scalar('SELECT COUNT(*) FROM hire_requests') === $requests);
answer($gamma, $seven, 'accept', ['stock' => [line($seven) => 'item:' . $b['item']]]);
answer($gamma, $seven, 'accept', ['stock' => [line($seven) => 'item:' . $a['item']]]);
check('the owner can only use its own stock', status($seven) === 'open');
$alpha->submit('actions/update_marketplace_listing.php', ['listing_id' => $listing, 'title' => 'Stolen', 'is_active' => 1]);
$gamma->submit('actions/update_marketplace_listing.php', ['listing_id' => $listing, 'title' => 'Stolen', 'is_active' => 1, 'covers' => 'item:' . $b['item']]);
check('a listing is changed only by its owner, with its own stock', scalar("SELECT title FROM marketplace_catalogue WHERE id = $listing") === 'Tiffany chairs');
$gamma->submit('actions/update_marketplace_listing.php', ['listing_id' => $listing, 'title' => 'Hidden chairs', 'is_active' => 0, 'price' => '']);
check('the owner can hide a listing', strpos($alpha->request($market), 'Hidden chairs') === false && strpos($gamma->request($market), 'Hidden chairs') !== false);
foreach ([
    ['hire_requests', ['from_tenant_id' => $at, 'to_tenant_id' => $ct, 'event_date' => $day, 'currency_code' => 'UGX', 'from_booking_id' => $b['booking']]],
    ['hire_request_stock', ['tenant_id' => $ct, 'line_id' => line($two), 'item_id' => $b['item']]],
    ['marketplace_catalogue', ['tenant_id' => $ct, 'title' => 'x', 'listing_type' => 'item', 'item_id' => $b['item']]],
] as [$table, $row]) {
    try {
        $mysqli->query('DELETE FROM hire_request_stock WHERE line_id = ' . line($two));
        insert($table, $row);
        check("$table rejects another business's record", false);
    } catch (mysqli_sql_exception $e) {
        check("$table rejects another business's record", $e->getCode() === 1452);
    }
}
$staff = new Client($base);
$staff->signIn('staff@alpha.test');
answer($staff, $seven, 'decline');
$staff->request("modules/hires/view.php?id=$seven");
check('staff without booking permission are kept out', $staff->status === 403 && status($seven) === 'open');

finish();
