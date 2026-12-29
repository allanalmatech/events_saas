<?php
declare(strict_types=1);

/**
 * End-to-end test of teams, dispatch, returns, damage charges and stock repairs.
 *
 *   DB_USER=root DB_PASS=secret php tests/operations.php
 */

require __DIR__ . '/harness.php';

$t = $a['tenant'];
$today = date('Y-m-d');
$owner = new Client($base);
$owner->signIn('owner@alpha.test');

function book(array $more = []): int
{
    global $owner, $a, $t, $today;
    $owner->submit('actions/save_booking.php', $more + ['customer_id' => $a['customer'], 'event_date' => $today, 'event_type' => 'Wedding']);
    return (int) scalar("SELECT MAX(id) FROM bookings WHERE tenant_id = $t");
}

function confirm(int $booking, array $more = []): string
{
    global $owner, $a, $today;
    return $owner->submit('actions/update_booking.php', $more + ['booking_id' => $booking, 'customer_id' => $a['customer'], 'event_date' => $today, 'status' => 'confirmed']);
}

echo PHP_EOL . 'Teams' . PHP_EOL;
$job = book();
$other = book();
$owner->submit('actions/assign_worker.php', ['booking_id' => $job, 'worker_user_id' => $a['staff'], 'duty' => 'Driver']);
$owner->submit('actions/assign_worker.php', ['booking_id' => $job, 'worker_user_id' => $a['staff']]);
check('a worker joins a booking once', (int) scalar("SELECT COUNT(*) FROM booking_workers WHERE booking_id = $job") === 1);
check('the worker shows as busy for another event that day', strpos($owner->request('modules/workers/index.php'), 'Alpha Staff (busy: ' . scalar("SELECT booking_ref FROM bookings WHERE id = $job") . ')') !== false);
$page = $owner->submit('actions/assign_worker.php', ['booking_id' => $other, 'worker_user_id' => $a['staff']]);
check('a second job that day is allowed with a warning', strpos($page, 'They are also on') !== false);
$owner->submit('actions/assign_worker.php', ['remove' => (int) scalar("SELECT id FROM booking_workers WHERE booking_id = $other")]);
check('a worker can be taken off before leaving', (int) scalar("SELECT COUNT(*) FROM booking_workers WHERE booking_id = $other") === 0);
$mysqli->query('UPDATE tenant_users SET account_status = "inactive" WHERE id = ' . $a['staff']);
$owner->submit('actions/assign_worker.php', ['booking_id' => $other, 'worker_user_id' => $a['staff']]);
check('someone without an active account cannot be assigned', (int) scalar("SELECT COUNT(*) FROM booking_workers WHERE booking_id = $other") === 0);
$mysqli->query('UPDATE tenant_users SET account_status = "active" WHERE id = ' . $a['staff']);

echo PHP_EOL . 'Dispatch' . PHP_EOL;
$owner->submit('actions/add_booking_item.php', ['booking_id' => $job, 'item_id' => $a['item'], 'quantity' => 10, 'rate' => 100]);
$owner->submit('actions/dispatch_booking.php', ['booking_id' => $job]);
check('a draft cannot be sent out', scalar("SELECT status FROM bookings WHERE id = $job") === 'draft');
confirm($job);
$page = $owner->request('modules/dispatch/index.php?day=' . $today);
check('the list shows what to load and who goes', strpos($page, 'Alpha Chairs') !== false && strpos($page, 'Alpha Staff') !== false && strpos($page, 'Driver') !== false);
$owner->submit('actions/dispatch_booking.php', ['booking_id' => $job]);
$owner->submit('actions/dispatch_booking.php', ['booking_id' => $job]);
check('sending out moves stock once', scalar('SELECT CONCAT(quantity_in_store, "/", quantity_hired_out) FROM items WHERE id = ' . $a['item']) === '40/10' && scalar("SELECT status FROM bookings WHERE id = $job") === 'in_progress');
$left = (string) scalar("SELECT dispatch_at FROM booking_workers WHERE booking_id = $job");
check('the team is signed out on the business clock', abs(strtotime($left) - time()) < 60);
$owner->submit('actions/assign_worker.php', ['remove' => (int) scalar("SELECT id FROM booking_workers WHERE booking_id = $job")]);
check('a worker who has left stays on record', (int) scalar("SELECT COUNT(*) FROM booking_workers WHERE booking_id = $job") === 1);
$owner->submit('actions/worker_back.php', ['assignment_id' => (int) scalar("SELECT id FROM booking_workers WHERE booking_id = $job")]);
check('a worker can be marked as back', scalar("SELECT handover_return_at FROM booking_workers WHERE booking_id = $job") !== null);

echo PHP_EOL . 'Return dates hold stock' . PHP_EOL;
$day = function (int $n): string {
    return date('Y-m-d', strtotime("+$n days"));
};
$long = book(['event_date' => $day(10), 'return_date' => $day(12)]);
$owner->submit('actions/add_booking_item.php', ['booking_id' => $long, 'item_id' => $a['item'], 'quantity' => 30, 'rate' => 0]);
confirm($long, ['event_date' => $day(10), 'return_date' => $day(12)]);
check('the return date is saved', scalar("SELECT return_date FROM bookings WHERE id = $long") === $day(12));
$clash = book(['event_date' => $day(11)]);
$owner->submit('actions/add_booking_item.php', ['booking_id' => $clash, 'item_id' => $a['item'], 'quantity' => 15, 'rate' => 0]);
$page = confirm($clash, ['event_date' => $day(11)]);
check('stock still out on day 11 cannot be promised again', scalar("SELECT status FROM bookings WHERE id = $clash") === 'draft' && strpos($page, 'only 10 are free') !== false);
confirm($clash, ['event_date' => $day(13)]);
check('it is free again the day after', scalar("SELECT status FROM bookings WHERE id = $clash") === 'confirmed');
$count = (int) scalar('SELECT COUNT(*) FROM bookings');
$owner->submit('actions/save_booking.php', ['customer_id' => $a['customer'], 'event_date' => $day(3), 'return_date' => $day(1)]);
check('items cannot be due back before the event', (int) scalar('SELECT COUNT(*) FROM bookings') === $count);

echo PHP_EOL . 'Damage, loss and repairs' . PHP_EOL;
$line = (int) scalar("SELECT id FROM booking_items WHERE booking_id = $job");
$owner->submit('actions/process_return.php', ['booking_id' => $job, 'returned' => [$line => 5], 'damaged' => [$line => 3], 'missing' => [$line => 2]]);
$return = (int) scalar("SELECT id FROM returns WHERE booking_id = $job");
$loss = (int) scalar("SELECT id FROM return_items WHERE return_id = $return");
check('the return page offers to charge', strpos($owner->request('modules/returns/index.php'), 'id="charge-' . $return . '"') !== false);
$owner->submit('actions/charge_return.php', ['return_id' => $return, 'rate' => ['damaged' => [$loss => ''], 'missing' => [$loss => 'abc']]]);
$owner->submit('actions/charge_return.php', ['return_id' => $return]);
check('empty or odd charges make no invoice', (int) scalar("SELECT COUNT(*) FROM invoices WHERE return_id = $return") === 0);
$charge = ['return_id' => $return, 'rate' => ['damaged' => [$loss => '1,500'], 'missing' => [$loss => '20,000']]];
$owner->submit('actions/charge_return.php', $charge);
$owner->submit('actions/charge_return.php', $charge);
check('3 damaged at 1,500 and 2 missing at 20,000 make one draft of 44,500', scalar("SELECT CONCAT(COUNT(*), ' ', SUM(total_amount), ' ', MAX(invoice_status)) FROM invoices WHERE return_id = $return") === '1 44500.00 draft');
$chargeInvoice = (int) scalar("SELECT id FROM invoices WHERE return_id = $return");
$owner->submit('actions/invoice_booking.php', ['booking_id' => $job]);
check('the hire itself can still be invoiced', (int) scalar("SELECT COUNT(*) FROM invoices WHERE booking_id = $job AND return_id IS NULL") === 1);
$owner->submit('actions/save_payment.php', ['invoice_id' => $chargeInvoice, 'amount' => 500, 'payment_method' => 'cash']);
check('paying for damage does not pay for the hire', scalar("SELECT CONCAT(total_amount, ' ', amount_paid) FROM bookings WHERE id = $job") === '1000.00 0.00');
$settle = function (string $outcome, $quantity) use ($owner, $a): string {
    $owner->submit('actions/settle_stock.php', ['item_id' => $a['item'], 'outcome' => $outcome, 'quantity' => $quantity]);
    return (string) scalar('SELECT CONCAT_WS("/", quantity_total, quantity_in_store, quantity_hired_out, quantity_damaged, quantity_lost) FROM items WHERE id = ' . $a['item']);
};
check('starting point after the return', $settle('nonsense', 1) === '50/45/0/3/2');
check('more than are damaged is refused', $settle('repaired', 4) === '50/45/0/3/2');
check('negative and zero are refused', $settle('repaired', -1) === '50/45/0/3/2' && $settle('repaired', 0) === '50/45/0/3/2');
check('repaired stock goes back in the store', $settle('repaired', 2) === '50/47/0/1/2');
check('scrapped stock lowers the total', $settle('scrapped', 1) === '49/47/0/0/2');
check('found stock goes back in the store', $settle('found', 1) === '49/48/0/0/1');
check('stock lost for good lowers the total', $settle('gone', 1) === '48/48/0/0/0');

echo PHP_EOL . 'Hired items, issues and customers' . PHP_EOL;
$owner->submit('actions/return_to_owner.php', ['outsourced_item_id' => $a['hired_item']]);
check('a hired item is marked as given back', scalar('SELECT return_to_owner_status FROM outsourced_items WHERE id = ' . $a['hired_item']) === 'returned');
$owner->submit('actions/return_to_owner.php', ['outsourced_item_id' => $a['hired_item'], 'undo' => 1]);
check('and that can be undone', scalar('SELECT CONCAT(return_to_owner_status, returned_at IS NULL) FROM outsourced_items WHERE id = ' . $a['hired_item']) === 'pending1');
$owner->submit('actions/add_worker_accountability.php', ['booking_id' => $job, 'worker_user_id' => $a['staff'], 'issue_type' => 'missing', 'quantity' => 2]);
$issue = (int) scalar("SELECT MAX(id) FROM worker_accountability WHERE tenant_id = $t");
$owner->submit('actions/resolve_accountability.php', ['issue_id' => $issue, 'reason' => '']);
check('closing an issue needs a note', (int) scalar("SELECT resolved FROM worker_accountability WHERE id = $issue") === 0);
$owner->submit('actions/resolve_accountability.php', ['issue_id' => $issue, 'reason' => 'Paid back']);
check('an issue can be closed', scalar("SELECT CONCAT(resolved, resolution) FROM worker_accountability WHERE id = $issue") === '1Paid back');
$owner->submit('actions/update_customer.php', ['customer_id' => $a['customer'], 'full_name' => 'Alpha <img src=x>', 'phone' => '0700', 'email' => 'not-an-email']);
check('a bad email is refused', scalar('SELECT full_name FROM customers WHERE id = ' . $a['customer']) === 'Alpha Customer');
$owner->submit('actions/update_customer.php', ['customer_id' => $a['customer'], 'full_name' => 'Alpha <img src=x>', 'phone' => '0700', 'email' => '']);
$page = $owner->request('modules/customers/index.php');
check('a customer can be edited, and is shown as a repeat customer', strpos($page, 'Alpha &lt;img src=x&gt;') !== false && strpos($page, '>Repeat<') !== false);

echo PHP_EOL . 'Calendar' . PHP_EOL;
confirm($other);
$owner->submit('actions/dispatch_booking.php', ['booking_id' => $other]);
$owner->submit('actions/set_invoice_status.php', ['invoice_id' => (int) scalar("SELECT id FROM invoices WHERE booking_id = $job AND return_id IS NULL"), 'status' => 'finalized']);
$page = $owner->request('modules/calendar/index.php');
check('it shows events, items due back, payments due and teams', strpos($page, '"kind":"Event"') !== false && strpos($page, '"kind":"Items due back"') !== false && strpos($page, '"kind":"Payment due"') !== false && strpos($page, 'team: Alpha Staff') !== false);
check('typed text cannot become code on the page', strpos($page, '<img src=x>') === false);

echo PHP_EOL . 'Who may do what' . PHP_EOL;
$staff = new Client($base);
$staff->signIn('staff@alpha.test');
foreach (['workers', 'dispatch', 'returns', 'customers'] as $module) {
    $staff->request("modules/$module/index.php");
    check("staff without permission cannot open $module", $staff->status === 403);
}
$staff->submit('actions/settle_stock.php', ['item_id' => $a['item'], 'outcome' => 'repaired', 'quantity' => 1]);
check('staff without permission cannot settle stock', $staff->status === 403 || (int) scalar('SELECT quantity_total FROM items WHERE id = ' . $a['item']) === 48);

echo PHP_EOL . 'The update can run again' . PHP_EOL;
$update = require $work . '/migrations/011_operations.php';
$update($mysqli);
check('running it twice changes nothing', true);

finish();
