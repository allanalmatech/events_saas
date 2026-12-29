<?php
declare(strict_types=1);

/**
 * End-to-end tenant isolation test.
 *
 *   DB_USER=root DB_PASS=secret php tests/tenant_isolation.php
 *
 * Signs in over HTTP as one business and tries to reach another one's data.
 */

require __DIR__ . '/harness.php';

echo PHP_EOL . 'Reading another business\'s records' . PHP_EOL;
$alpha = new Client($base);
$home = $alpha->signIn('owner@alpha.test');
check('Alpha owner can sign in', $alpha->status === 200 && strpos($home, 'Alpha Events') !== false);

foreach (glob($work . '/modules/*/index.php') as $file) {
    $module = basename(dirname($file));
    $body = $alpha->request("modules/$module/index.php");
    check("$module page shows nothing from Beta", $alpha->status < 500 && strpos($body, SECRET) === false);
}
foreach (['invoices/print.php?id=' . $b['invoice'], 'receipts/print.php?id=' . $b['receipt']] as $path) {
    check("$path is refused", strpos($alpha->request("modules/$path"), SECRET) === false);
}
check('A business with a public profile can be messaged', strpos($alpha->request('modules/messages/index.php'), 'Gamma Tents') !== false);

foreach (['statement.php?customer=' . $b['customer'], 'export.php?type=cashbook', 'export.php?type=unpaid'] as $path) {
    check("books/$path shows nothing from Beta", strpos($alpha->request("modules/books/$path"), SECRET) === false && $alpha->status < 500);
}

echo PHP_EOL . 'Writing with another business\'s record ids' . PHP_EOL;
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$b['draft'] = insert('invoices', ['tenant_id' => $b['tenant'], 'customer_id' => $b['customer'], 'invoice_no' => SECRET . '-DRAFT', 'issue_date' => date('Y-m-d'), 'total_amount' => 10, 'balance_amount' => 10]);
$b['assignment'] = insert('booking_workers', ['tenant_id' => $b['tenant'], 'booking_id' => $b['booking'], 'worker_user_id' => $b['staff'], 'dispatch_at' => date('Y-m-d H:i:s')]);
$b['issue'] = insert('worker_accountability', ['tenant_id' => $b['tenant'], 'booking_id' => $b['booking'], 'worker_user_id' => $b['staff'], 'issue_type' => 'missing', 'notes' => SECRET]);
$b['return'] = insert('returns', ['tenant_id' => $b['tenant'], 'booking_id' => $b['booking'], 'notes' => SECRET]);
$b['return_item'] = insert('return_items', ['tenant_id' => $b['tenant'], 'return_id' => $b['return'], 'booking_item_id' => $b['booking_item'], 'qty_sent' => 5, 'qty_damaged' => 1]);
$mysqli->query('UPDATE items SET quantity_damaged = 1, quantity_in_store = 49 WHERE id = ' . $b['item']);
$a['out_booking'] = insert('bookings', ['tenant_id' => $a['tenant'], 'booking_ref' => 'Alpha-OUT', 'customer_id' => $a['customer'], 'event_date' => date('Y-m-d'), 'status' => 'in_progress']);
insert('booking_items', ['tenant_id' => $a['tenant'], 'booking_id' => $a['out_booking'], 'item_id' => $a['item'], 'quantity' => 2]);
$b['listing'] = insert('marketplace_catalogue', ['tenant_id' => $b['tenant'], 'title' => SECRET . ' Ad', 'listing_type' => 'item', 'item_id' => $b['item']]);
$b['hire'] = insert('hire_requests', ['from_tenant_id' => $b['tenant'], 'to_tenant_id' => $c['tenant'], 'event_date' => $tomorrow, 'location_text' => SECRET, 'currency_code' => 'UGX', 'waiting_tenant_id' => $c['tenant'], 'from_booking_id' => $b['booking']]);
$b['hire_line'] = insert('hire_request_lines', ['request_id' => $b['hire'], 'description' => SECRET . ' Tents', 'quantity' => 1, 'unit_price' => 5]);
insert('hire_request_events', ['request_id' => $b['hire'], 'tenant_id' => $b['tenant'], 'action_key' => 'asked', 'note' => SECRET]);
insert('tenant_messages', ['from_tenant_id' => $b['tenant'], 'to_tenant_id' => $c['tenant'], 'message' => SECRET . ' hello']);
foreach (['hires/view.php?id=' . $b['hire'], 'hires/ask.php?to=' . $b['tenant'], 'hires/ask.php?listing=' . $b['listing'], 'messages/index.php?with=' . $b['tenant'], 'messages/index.php?with=' . $c['tenant'], 'marketplace/index.php?from=' . $tomorrow] as $path) {
    check("$path shows nothing from Beta", strpos($alpha->request("modules/$path"), SECRET) === false && $alpha->status === 200);
}
$attacks = [
    ['save_booking', ['customer_id' => $b['customer'], 'event_date' => $tomorrow], 'bookings', 'bookings'],
    ['update_booking', ['booking_id' => $a['booking'], 'customer_id' => $b['customer'], 'event_date' => $tomorrow], 'bookings', 'bookings'],
    ['add_booking_item', ['booking_id' => $a['booking'], 'item_id' => $b['item'], 'quantity' => 1], 'booking_items', 'returns'],
    ['add_booking_service', ['booking_id' => $a['booking'], 'service_id' => $b['service'], 'quantity' => 1], 'booking_services', 'bookings'],
    ['add_booking_service', ['booking_id' => $b['booking'], 'service_id' => $a['service'], 'quantity' => 1], 'booking_services', 'bookings'],
    ['add_outsourced_item', ['booking_id' => $b['booking'], 'item_name' => 'x', 'provider_name' => 'y'], 'outsourced_items', 'bookings'],
    ['add_worker_accountability', ['booking_id' => $b['booking'], 'worker_user_id' => $a['staff'], 'quantity' => 1], 'worker_accountability', 'workers'],
    ['add_worker_accountability', ['booking_id' => $a['booking'], 'worker_user_id' => $b['staff'], 'quantity' => 1], 'worker_accountability', 'workers'],
    ['save_invoice', ['customer_id' => $b['customer'], 'line_type' => ['custom'], 'line_description' => ['x'], 'quantity' => [1], 'rate' => [1], 'due_date' => $tomorrow], 'invoices', 'invoices'],
    ['save_invoice', ['customer_id' => $a['customer'], 'booking_id' => $b['booking'], 'line_type' => ['custom'], 'line_description' => ['x'], 'quantity' => [1], 'rate' => [1], 'due_date' => $tomorrow], 'invoices', 'invoices'],
    ['save_invoice', ['invoice_id' => $b['draft'], 'customer_id' => $a['customer'], 'line_type' => ['custom'], 'line_description' => ['x'], 'quantity' => [1], 'rate' => [1]], 'invoices', 'invoices'],
    ['set_invoice_status', ['invoice_id' => $b['draft'], 'status' => 'finalized'], 'invoices', 'invoices'],
    ['set_invoice_status', ['invoice_id' => $b['draft'], 'status' => 'void', 'reason' => 'x'], 'invoices', 'invoices'],
    ['invoice_booking', ['booking_id' => $b['booking']], 'invoices', 'bookings'],
    ['generate_receipt', ['payment_id' => $b['payment']], 'receipts', 'receipts'],
    ['count_receipt', ['receipt_id' => $b['receipt']], 'payments', 'receipts'],
    ['save_payment', ['invoice_id' => $b['invoice'], 'amount' => 5, 'payment_method' => 'cash'], 'payments', 'payments'],
    ['void_payment', ['payment_id' => $b['payment'], 'reason' => 'x'], 'payments', 'payments'],
    ['save_expense', ['amount' => 5, 'category_key' => 'other', 'description' => 'x', 'payment_method' => 'cash', 'booking_id' => $b['booking']], 'expenses', 'expenses'],
    ['save_expense', ['amount' => 5, 'payment_method' => 'cash', 'outsourced_item_id' => $b['hired_item']], 'expenses', 'expenses'],
    ['void_expense', ['expense_id' => $b['expense'], 'reason' => 'x'], 'expenses', 'expenses'],
    ['assign_worker', ['booking_id' => $a['booking'], 'worker_user_id' => $b['staff']], 'booking_workers', 'workers'],
    ['assign_worker', ['booking_id' => $b['booking'], 'worker_user_id' => $a['staff']], 'booking_workers', 'workers'],
    ['assign_worker', ['remove' => $b['assignment']], 'booking_workers', 'workers'],
    ['worker_back', ['assignment_id' => $b['assignment']], 'booking_workers', 'dispatch'],
    ['dispatch_booking', ['booking_id' => $b['booking']], 'bookings', 'dispatch'],
    ['return_to_owner', ['outsourced_item_id' => $b['hired_item']], 'outsourced_items', 'returns'],
    ['charge_return', ['return_id' => $b['return'], 'rate' => ['damaged' => [$b['return_item'] => 5]]], 'invoices', 'returns'],
    ['settle_stock', ['item_id' => $b['item'], 'outcome' => 'repaired', 'quantity' => 1], 'items', 'items'],
    ['resolve_accountability', ['issue_id' => $b['issue'], 'reason' => 'x'], 'worker_accountability', 'workers'],
    ['update_customer', ['customer_id' => $b['customer'], 'full_name' => 'Stolen', 'phone' => '1'], 'customers', 'customers'],
    ['process_return', ['booking_id' => $b['booking'], 'returned' => [$b['booking_item'] => 1]], 'returns', 'returns'],
    ['process_return', ['booking_id' => $a['out_booking'], 'returned' => [$b['booking_item'] => 1]], 'return_items', 'returns'],
    ['save_category', ['category_name' => 'Sneaky', 'parent_id' => $b['category']], 'item_categories', 'categories'],
    ['reply_ticket', ['ticket_id' => $b['ticket'], 'message' => 'hi'], 'ticket_replies', 'tickets'],
    ['assign_permissions', ['role_id' => $b['role'], 'permission_ids' => [1]], 'role_permissions', 'permissions'],
    ['save_user_override', ['user_id' => $b['staff'], 'permission_id' => 1, 'grant_type' => 'allow'], 'user_permissions', 'permissions'],
    ['assign_user_permissions', ['user_id' => $b['staff'], 'assigned_permission_ids' => [1]], 'user_permissions', 'users'],
    ['assign_user_roles', ['user_id' => $a['staff'], 'assigned_role_ids' => [$b['role']]], 'user_roles', 'users'],
    ['send_message', ['to_tenant_id' => $b['tenant'], 'message' => 'spam'], 'tenant_messages', 'messages'],
    ['send_hire_request', ['to_tenant_id' => $b['tenant'], 'booking_id' => $a['booking'], 'event_date' => $tomorrow, 'description' => ['x'], 'quantity' => [1]], 'hire_requests', 'hires'],
    ['send_hire_request', ['to_tenant_id' => $c['tenant'], 'booking_id' => $b['booking'], 'event_date' => $tomorrow, 'description' => ['x'], 'quantity' => [1]], 'hire_requests', 'hires'],
    ['answer_hire_request', ['request_id' => $b['hire'], 'answer' => 'accept', 'total' => '5.00', 'stock' => [$b['hire_line'] => 'item:' . $a['item']]], 'hire_requests', 'hires'],
    ['answer_hire_request', ['request_id' => $b['hire'], 'answer' => 'offer', 'unit_price' => [$b['hire_line'] => 1], 'stock' => [$b['hire_line'] => 'item:' . $a['item']]], 'hire_request_lines', 'hires'],
    ['answer_hire_request', ['request_id' => $b['hire'], 'answer' => 'decline'], 'hire_requests', 'hires'],
    ['rate_hire', ['request_id' => $b['hire'], 'stars' => 1], 'hire_ratings', 'hires'],
    ['update_marketplace_listing', ['listing_id' => $b['listing'], 'title' => 'Stolen', 'is_active' => 1], 'marketplace_catalogue', 'marketplace'],
    ['update_item', ['item_id' => $b['item'], 'item_name' => 'Stolen', 'quantity_total' => 1], 'items', 'items'],
    ['delete_item', ['item_id' => $b['item']], 'items', 'items'],
    ['delete_booking', ['booking_id' => $b['booking']], 'bookings', 'bookings'],
    ['delete_service', ['service_id' => $b['service']], 'services', 'services'],
    ['delete_user', ['user_id' => $b['staff']], 'tenant_users', 'users'],
    ['update_user', ['user_id' => $b['staff'], 'full_name' => 'Stolen', 'email' => 'x@x.test', 'role_id' => $a['role']], 'tenant_users', 'users'],
];
foreach ($attacks as $n => [$action, $data, $table, $module]) {
    $before = scalar("SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', " . implode(',', array_map(function ($col) {
        return "`$col`";
    }, array_column($mysqli->query("SHOW COLUMNS FROM $table")->fetch_all(MYSQLI_ASSOC), 'Field'))) . "))), 0)) FROM $table");
    $alpha->submit("actions/$action.php", $data);
    $after = scalar("SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', " . implode(',', array_map(function ($col) {
        return "`$col`";
    }, array_column($mysqli->query("SHOW COLUMNS FROM $table")->fetch_all(MYSQLI_ASSOC), 'Field'))) . "))), 0)) FROM $table");
    $leak = strpos($alpha->request("modules/$module/index.php"), SECRET) !== false;
    check($action . ' #' . ($n + 1) . ' changes nothing in ' . $table . ' and leaks nothing', $before === $after && !$leak);
}

echo PHP_EOL . 'The database refuses cross-business links by itself' . PHP_EOL;
foreach ([
    ['bookings', ['tenant_id' => $a['tenant'], 'booking_ref' => 'X', 'customer_id' => $b['customer'], 'event_date' => $tomorrow]],
    ['payments', ['tenant_id' => $a['tenant'], 'invoice_id' => $b['invoice'], 'amount' => 1, 'payment_date' => $tomorrow]],
    ['expenses', ['tenant_id' => $a['tenant'], 'expense_no' => 'X', 'expense_date' => $tomorrow, 'category_key' => 'other', 'description' => 'x', 'amount' => 1, 'payment_method' => 'cash', 'booking_id' => $b['booking']]],
    ['booking_workers', ['tenant_id' => $a['tenant'], 'booking_id' => $a['booking'], 'worker_user_id' => $b['staff']]],
    ['invoices', ['tenant_id' => $a['tenant'], 'return_id' => $b['return'], 'customer_id' => $a['customer'], 'invoice_no' => 'Y', 'issue_date' => $tomorrow]],
    ['ticket_replies', ['tenant_id' => $a['tenant'], 'ticket_id' => $b['ticket'], 'reply_by_type' => 'tenant_user', 'reply_message' => 'x']],
    ['invoices', ['tenant_id' => $a['tenant'], 'booking_id' => $b['booking'], 'customer_id' => $a['customer'], 'invoice_no' => 'X', 'issue_date' => $tomorrow]],
] as [$table, $row]) {
    try {
        $id = insert($table, $row);
        $mysqli->query("DELETE FROM $table WHERE id = $id");
        check("$table insert is rejected", false);
    } catch (mysqli_sql_exception $e) {
        check("$table insert is rejected", $e->getCode() === 1452);
    }
}

echo PHP_EOL . 'Normal work still goes through' . PHP_EOL;
$alpha->submit('actions/save_booking.php', ['customer_id' => $a['customer'], 'event_date' => $tomorrow]);
check('own booking is saved', (int) scalar('SELECT COUNT(*) FROM bookings WHERE tenant_id = ' . $a['tenant']) === 3);
$alpha->submit('actions/save_invoice.php', ['customer_id' => $a['customer'], 'booking_id' => $a['booking'], 'line_type' => ['custom'], 'line_description' => ['Decor'], 'quantity' => [2], 'rate' => ['100.50'], 'due_date' => '']);
$invoice = $mysqli->query('SELECT * FROM invoices WHERE tenant_id = ' . $a['tenant'] . ' ORDER BY id DESC LIMIT 1')->fetch_assoc();
check('own invoice keeps cents', $invoice['total_amount'] === '201.00' && scalar('SELECT rate FROM invoice_items WHERE invoice_id = ' . $invoice['id']) === '100.50');
$alpha->submit('actions/save_payment.php', ['invoice_id' => $a['invoice'], 'amount' => 99, 'payment_method' => 'cash']);
$paid = $mysqli->query('SELECT amount_paid, balance_amount FROM invoices WHERE id = ' . $a['invoice'])->fetch_assoc();
check('paying 100 of 1,000 in two parts leaves 900', $paid['amount_paid'] === '100.00' && $paid['balance_amount'] === '900.00');
$alpha->submit('actions/reply_ticket.php', ['ticket_id' => $a['ticket'], 'message' => 'Any news?']);
check('own ticket reply is saved', (int) scalar('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id = ' . $a['ticket']) === 1);
$alpha->submit('actions/send_message.php', ['to_tenant_id' => $c['tenant'], 'message' => 'Do you have 100 chairs?']);
check('message to a public business is delivered', (int) scalar('SELECT COUNT(*) FROM tenant_messages WHERE from_tenant_id = ' . $a['tenant']) === 1);

echo PHP_EOL . 'Sign-in, sessions and staff limits' . PHP_EOL;
$director = new Client($base);
$director->signIn('director@platform.test');
$director->submit('actions/reply_ticket.php', ['ticket_id' => $b['ticket'], 'message' => 'On it']);
check('platform admin can answer a ticket', (int) scalar('SELECT COUNT(*) FROM ticket_replies WHERE tenant_id = ' . $b['tenant']) === 1);
check('platform admin does not see customer names', strpos($director->request('modules/calendar/index.php'), SECRET . ' Customer') === false);

$staff = new Client($base);
$staff->signIn('staff@alpha.test');
$staff->submit('actions/send_broadcast.php', ['subject' => 'x', 'message' => 'x']);
check('staff without permission cannot broadcast', (int) scalar('SELECT COUNT(*) FROM broadcasts WHERE sender_id = ' . $a['staff']) === 0);

$fixed = new Client($base);
$fixed->request('login.php');
$before = $fixed->cookies;
$fixed->signIn('staff@alpha.test');
check('session id changes at sign-in', $before !== $fixed->cookies);

$mysqli->query('UPDATE tenant_users SET account_status = "inactive" WHERE id = ' . $a['staff']);
$staff->request('dashboard.php');
check('deactivated staff are signed out at once', strpos($staff->location, 'login.php') !== false);

$beta = new Client($base);
$beta->signIn('owner@beta.test');
$mysqli->query('UPDATE tenants SET account_status = "suspended" WHERE id = ' . $b['tenant']);
$beta->request('dashboard.php');
check('a suspended business is signed out at once', strpos($beta->location, 'login.php') !== false);
$mysqli->query('UPDATE tenants SET account_status = "active" WHERE id = ' . $b['tenant']);

echo PHP_EOL . 'Password reset' . PHP_EOL;
$guest = new Client($base);
$guest->request('forgot_password.php');
$page = $guest->submit('actions/request_password_reset.php', ['email' => 'owner@beta.test', 'role_type' => 'tenant_user']);
$stored = (string) scalar('SELECT reset_token FROM password_resets ORDER BY id DESC LIMIT 1');
check('reset code is never shown on screen', $stored !== '' && strpos($page, $stored) === false && !preg_match('/[0-9a-f]{40,}/', strip_tags($page)));
$guest->request('forgot_password.php');
$unknown = $guest->submit('actions/request_password_reset.php', ['email' => 'nobody@nowhere.test', 'role_type' => 'tenant_user']);
check('unknown emails get the same answer', strip_tags($page) === strip_tags($unknown));
$mail = (string) @file_get_contents($mailFile);
preg_match('/token=([0-9a-f]+)/', $mail, $m);
$token = $m[1] ?? '';
check('the link is emailed and only its hash is stored', $token !== '' && $stored === hash('sha256', $token));
$guest->request('reset_password.php?token=' . $token);
$guest->submit('actions/reset_password.php', ['token' => $token, 'password' => 'brand-new-pass-1']);
$beta = new Client($base);
$beta->signIn('owner@beta.test', 'brand-new-pass-1');
$beta->request('dashboard.php');
check('the link sets a new password', $beta->status === 200);
$guest->request('reset_password.php?token=' . $token);
$guest->submit('actions/reset_password.php', ['token' => $token, 'password' => 'second-try-pass-1']);
check('the link works only once', !password_verify('second-try-pass-1', (string) scalar('SELECT password_hash FROM tenant_users WHERE id = ' . $b['user'])));

echo PHP_EOL . 'One entry point' . PHP_EOL;
$guest = new Client($base);
$landing = $guest->request('index.php');
check('visitors see the landing page', $guest->status === 200 && strpos($landing, '<h1') !== false);
insert('tenant_users', ['tenant_id' => $c['tenant'], 'full_name' => 'Two Hats', 'email' => 'owner@alpha.test', 'password_hash' => $hash, 'is_super_admin' => 1]);
$two = new Client($base);
$page = $two->signIn('owner@alpha.test');
check('one email in two businesses gets a choice', strpos($page, 'Alpha Events') !== false && strpos($page, 'Gamma Events') !== false);
$page = $two->submit('actions/choose_workspace.php', ['choice' => 1]);
check('the chosen business opens', strpos($page, 'Gamma Events') !== false && strpos($page, 'Alpha Events') === false);

$brute = new Client($base);
for ($i = 0; $i < 6; $i++) {
    $brute->signIn('owner@gamma.test', 'wrong-' . $i);
}
$brute->signIn('owner@gamma.test');
$brute->request('dashboard.php');
check('repeated wrong passwords are slowed down', $brute->status !== 200);

finish();
