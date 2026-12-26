<?php
declare(strict_types=1);

/**
 * End-to-end test of the money and stock rules.
 *
 *   DB_USER=root DB_PASS=secret php tests/bookkeeping.php
 */

require __DIR__ . '/harness.php';

$t = $a['tenant'];
$today = date('Y-m-d');
$owner = new Client($base);
$owner->signIn('owner@alpha.test');

function row(string $sql): array
{
    global $mysqli;
    return $mysqli->query($sql)->fetch_assoc() ?: [];
}

function pay(int $invoice, $amount, array $more = []): string
{
    global $owner;
    return $owner->submit('actions/save_payment.php', $more + ['invoice_id' => $invoice, 'amount' => $amount, 'payment_method' => 'mobile_money']);
}

echo PHP_EOL . 'From booking to invoice to payment' . PHP_EOL;
$mysqli->query("UPDATE tenant_settings SET default_tax_percent = 18 WHERE tenant_id = $t");
$owner->submit('actions/save_booking.php', ['customer_id' => $a['customer'], 'event_date' => $today, 'event_type' => 'Wedding']);
$job = (int) scalar("SELECT MAX(id) FROM bookings WHERE tenant_id = $t");
$owner->submit('actions/add_booking_item.php', ['booking_id' => $job, 'item_id' => $a['item'], 'quantity' => 10, 'rate' => '1,500']);
$owner->submit('actions/add_booking_service.php', ['booking_id' => $job, 'service_id' => $a['service'], 'quantity' => 1, 'rate' => 5000]);
check('booking total adds up its lines', scalar("SELECT total_amount FROM bookings WHERE id = $job") === '20000.00');
$owner->submit('actions/invoice_booking.php', ['booking_id' => $job]);
$inv = row("SELECT * FROM invoices WHERE booking_id = $job");
$invoice = (int) $inv['id'];
check('invoice copies the lines and adds 18% tax', $inv['subtotal'] === '20000.00' && $inv['tax_amount'] === '3600.00' && $inv['total_amount'] === '23600.00' && (int) scalar("SELECT COUNT(*) FROM invoice_items WHERE invoice_id = $invoice") === 2);
check('invoice numbers run in order', $inv['invoice_no'] === 'INV-' . date('Y') . '-0001');
$owner->submit('actions/invoice_booking.php', ['booking_id' => $job]);
check('a booking is not invoiced twice', (int) scalar("SELECT COUNT(*) FROM invoices WHERE booking_id = $job") === 1);

$edit = ['invoice_id' => $invoice, 'customer_id' => $a['customer'], 'booking_id' => $job, 'line_type' => ['custom'], 'line_description' => ['All inclusive'], 'quantity' => [3], 'rate' => ['0.10'], 'tax_amount' => '9999.70'];
$owner->submit('actions/save_invoice.php', $edit);
check('a draft can be edited', scalar("SELECT total_amount FROM invoices WHERE id = $invoice") === '10000.00' && (int) scalar("SELECT COUNT(*) FROM invoice_items WHERE invoice_id = $invoice") === 1);

$page = pay($invoice, 10001);
check('paying more than the balance is refused', (int) scalar("SELECT COUNT(*) FROM payments WHERE invoice_id = $invoice") === 0 && strpos($page, 'Enter 10,000 or less') !== false);
foreach (['-5', '0', 'abc', '1e3', ''] as $bad) {
    pay($invoice, $bad);
}
pay($invoice, 5, ['payment_date' => date('Y-m-d', strtotime('+2 days'))]);
check('odd amounts and future dates are refused', (int) scalar("SELECT COUNT(*) FROM payments WHERE invoice_id = $invoice") === 0);

$key = str_repeat('ab', 16);
pay($invoice, '4,000.50', ['submission_key' => $key]);
pay($invoice, '4,000.50', ['submission_key' => $key]);
$paid = row("SELECT p.*, r.amount_paid, r.balance_after, r.receipt_no FROM payments p JOIN receipts r ON r.id = p.receipt_id WHERE p.invoice_id = $invoice");
$inv = row("SELECT * FROM invoices WHERE id = $invoice");
check('sending the same form twice records it once', (int) scalar("SELECT COUNT(*) FROM payments WHERE invoice_id = $invoice") === 1);
check('payment and receipt agree', $paid['amount'] === '4000.50' && $paid['amount_paid'] === '4000.50' && $paid['balance_after'] === '5999.50');
check('invoice is issued and its balance drops', $inv['invoice_status'] === 'finalized' && $inv['amount_paid'] === '4000.50' && $inv['balance_amount'] === '5999.50');
check('booking shows what was paid', scalar("SELECT amount_paid FROM bookings WHERE id = $job") === '4000.50');
$owner->submit('actions/save_invoice.php', ['rate' => ['9']] + $edit);
check('an issued invoice cannot be edited', scalar("SELECT total_amount FROM invoices WHERE id = $invoice") === '10000.00');

echo PHP_EOL . 'Correcting mistakes' . PHP_EOL;
$owner->submit('actions/set_invoice_status.php', ['invoice_id' => $invoice, 'status' => 'void', 'reason' => 'x']);
check('an invoice with payments cannot be cancelled', scalar("SELECT invoice_status FROM invoices WHERE id = $invoice") === 'finalized');
$owner->submit('actions/void_payment.php', ['payment_id' => $paid['id'], 'reason' => '']);
check('cancelling needs a reason', scalar('SELECT payment_status FROM payments WHERE id = ' . $paid['id']) === 'recorded');
$owner->submit('actions/void_payment.php', ['payment_id' => $paid['id'], 'reason' => 'Wrong customer']);
check('cancelling a payment puts the balance back', scalar("SELECT balance_amount FROM invoices WHERE id = $invoice") === '10000.00');
check('its receipt prints as cancelled', strpos($owner->request('modules/receipts/print.php?id=' . $paid['receipt_id']), 'CANCELLED') !== false);
$owner->request('modules/payments/index.php');
pay($invoice, 10000);
check('the invoice can then be paid in full', scalar("SELECT balance_amount FROM invoices WHERE id = $invoice") === '0.00');
$owner->submit('actions/save_invoice.php', ['invoice_id' => 0, 'booking_id' => 0] + $edit);
$draft = (int) scalar("SELECT MAX(id) FROM invoices WHERE tenant_id = $t");
$owner->submit('actions/set_invoice_status.php', ['invoice_id' => $draft, 'status' => 'void', 'reason' => 'Not needed']);
check('an unpaid invoice can be cancelled and is no longer owed', row("SELECT invoice_status s, balance_amount b FROM invoices WHERE id = $draft") === ['s' => 'void', 'b' => '0.00']);
pay($draft, 5);
check('a cancelled invoice takes no payments', (int) scalar("SELECT COUNT(*) FROM payments WHERE invoice_id = $draft") === 0);

echo PHP_EOL . 'Expenses and totals' . PHP_EOL;
$expense = ['amount' => '2,500', 'category_key' => 'transport', 'description' => '=Fuel', 'payment_method' => 'cash', 'booking_id' => $job];
$owner->submit('actions/save_expense.php', $expense);
$owner->submit('actions/save_expense.php', ['category_key' => 'nonsense'] + $expense);
check('an expense is saved against its booking', (int) scalar("SELECT COUNT(*) FROM expenses WHERE booking_id = $job AND amount = 2500") === 1);
$owner->submit('actions/save_expense.php', ['outsourced_item_id' => $a['hired_item'], 'amount' => 301, 'payment_method' => 'cash']);
$owner->submit('actions/save_expense.php', ['outsourced_item_id' => $a['hired_item'], 'amount' => 200, 'payment_method' => 'cash']);
check('a provider is not paid more than agreed', scalar('SELECT SUM(amount) FROM expenses WHERE outsourced_item_id = ' . $a['hired_item']) === '200.00');
check('the rest is shown as owed', strpos($owner->request('modules/expenses/index.php'), 'You owe other businesses 100') !== false);
$page = $owner->request('modules/books/index.php');
// In: 10,000 plus 1 from the starting data. Out: 2,500, 200 and 1 from the starting data.
check('overview: 10,001 in, 2,701 out, 7,300 left', strpos($page, 'UGX 7,300<') !== false && strpos($page, '<b>10,001</b>') !== false && strpos($page, '<b>2,701</b>') !== false);
check('overview: customers owe 999', strpos($page, 'Customers owe you 999<') !== false);
$csv = $owner->request('modules/books/export.php?type=cashbook');
$lines = array_map(function (string $line): array {
    return str_getcsv($line, ',', '"', '\\');
}, array_filter(explode("\n", $csv)));
check('cash book ends on the same figure', count($lines) === 6 && end($lines)[8] === '7300.00');
check('text that looks like a formula is made safe', strpos($csv, "'=Fuel") !== false);
$owner->submit('actions/void_expense.php', ['expense_id' => (int) scalar("SELECT id FROM expenses WHERE booking_id = $job"), 'reason' => 'Entered twice']);
check('a cancelled expense stops counting', strpos($owner->request('modules/books/index.php'), 'UGX 9,800<') !== false);
$statement = $owner->request('modules/books/statement.php?customer=' . $a['customer']);
check('statement balance matches what is owed', strpos($statement, 'UGX 999<') !== false);

echo PHP_EOL . 'Stock follows the event' . PHP_EOL;
$stock = function () use ($a): string {
    return implode('/', row('SELECT quantity_total, quantity_in_store, quantity_hired_out, quantity_damaged, quantity_lost FROM items WHERE id = ' . $a['item']));
};
$move = function (string $status, array $more = []) use ($owner, $job, $a, $today): string {
    return $owner->submit('actions/update_booking.php', $more + ['booking_id' => $job, 'customer_id' => $a['customer'], 'event_date' => $today, 'status' => $status]);
};
$move('confirmed');
check('confirming only reserves', $stock() === '50/50/0/0/0');
$owner->submit('actions/save_booking.php', ['customer_id' => $a['customer'], 'event_date' => $today]);
$second = (int) scalar("SELECT MAX(id) FROM bookings WHERE tenant_id = $t");
$owner->submit('actions/add_booking_item.php', ['booking_id' => $second, 'item_id' => $a['item'], 'quantity' => 41, 'rate' => 0]);
$owner->submit('actions/update_booking.php', ['booking_id' => $second, 'customer_id' => $a['customer'], 'event_date' => $today, 'status' => 'confirmed']);
check('a second booking cannot take reserved stock', scalar("SELECT status FROM bookings WHERE id = $second") === 'draft');
$move('in_progress');
$move('awaiting_return');
check('starting the event takes 10 out, once', $stock() === '50/40/10/0/0');
$mysqli->query("UPDATE bookings SET event_date = CURDATE() - INTERVAL 3 DAY WHERE id = $job");
$past = ['event_date' => date('Y-m-d', strtotime(scalar("SELECT event_date FROM bookings WHERE id = $job")))];
$move('completed', $past);
check('a booking with items out cannot be closed', scalar("SELECT status FROM bookings WHERE id = $job") === 'awaiting_return');
$line = (int) scalar("SELECT id FROM booking_items WHERE booking_id = $job");
$return = function (int $back, int $damaged, int $missing) use ($owner, $job, $line): string {
    return $owner->submit('actions/process_return.php', ['booking_id' => $job, 'returned' => [$line => $back], 'damaged' => [$line => $damaged], 'missing' => [$line => $missing]]);
};
$return(11, 0, 0);
check('more cannot come back than went out', $stock() === '50/40/10/0/0');
$return(6, 0, 0);
check('a part return leaves the rest out', $stock() === '50/46/4/0/0' && scalar("SELECT status FROM bookings WHERE id = $job") === 'partially_returned');
$return(1, 2, 1);
check('damaged and missing items leave usable stock', $stock() === '50/47/0/2/1' && scalar("SELECT status FROM bookings WHERE id = $job") === 'completed');
check('status changes are kept as history', (int) scalar("SELECT COUNT(*) FROM event_status_history WHERE booking_id = $job") === 5);
$owner->submit('actions/update_item.php', ['item_id' => $a['item'], 'item_name' => 'Alpha Chairs', 'quantity_total' => 60]);
check('buying 10 more adds 10 usable', $stock() === '60/57/0/2/1');

echo PHP_EOL . 'Who may do what' . PHP_EOL;
$staff = new Client($base);
$staff->signIn('staff@alpha.test');
foreach (['books/index.php', 'books/export.php', 'books/statement.php?customer=' . $a['customer'], 'expenses/index.php'] as $path) {
    $staff->request('modules/' . $path);
    check("staff without permission cannot open $path", $staff->status === 403);
}
$count = scalar('SELECT COUNT(*) FROM expenses');
$staff->submit('actions/save_expense.php', $expense);
check('staff without permission cannot record expenses', scalar('SELECT COUNT(*) FROM expenses') === $count);

echo PHP_EOL . 'Records from before this update' . PHP_EOL;
$owner->submit('actions/generate_receipt.php', ['payment_id' => $a['payment']]);
check('an old payment can get its receipt', scalar('SELECT r.amount_paid FROM payments p JOIN receipts r ON r.id = p.receipt_id WHERE p.id = ' . $a['payment']) === '1.00');
check('an old receipt with no payment is pointed out', strpos($owner->request('modules/receipts/index.php'), '1 receipt has no matching payment') !== false);
$owner->submit('actions/count_receipt.php', ['receipt_id' => $a['receipt']]);
$owner->submit('actions/count_receipt.php', ['receipt_id' => $a['receipt']]);
check('it can be counted once', scalar('SELECT amount_paid FROM invoices WHERE id = ' . $a['invoice']) === '2.00');
$legacy = insert('invoices', ['tenant_id' => $t, 'customer_id' => $a['customer'], 'invoice_no' => 'OLD-1', 'issue_date' => $today, 'total_amount' => 100, 'amount_paid' => 40, 'balance_amount' => 60]);
$oldPayment = insert('payments', ['tenant_id' => $t, 'invoice_id' => $legacy, 'amount' => 40, 'payment_date' => $today]);
$oldReceipt = insert('receipts', ['tenant_id' => $t, 'invoice_id' => $legacy, 'receipt_no' => 'OLD-R', 'receipt_date' => $today, 'amount_paid' => 40]);
$update = require $work . '/migrations/010_bookkeeping.php';
$update($mysqli);
$update($mysqli);
check('the update can run twice, issues part-paid drafts and pairs old receipts', scalar("SELECT invoice_status FROM invoices WHERE id = $legacy") === 'finalized' && (int) scalar("SELECT receipt_id FROM payments WHERE id = $oldPayment") === $oldReceipt);

finish();
