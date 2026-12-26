<?php
declare(strict_types=1);

/**
 * End-to-end tenant isolation test.
 *
 *   DB_USER=root DB_PASS=secret php tests/tenant_isolation.php
 *
 * It copies the app to a temporary folder, creates its own throwaway database,
 * signs in over HTTP as one business and tries to reach another one's data.
 * Your real config, database and storage are never touched.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$root = dirname(__DIR__);
$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('DB_PORT') ?: 3306);
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';
$dbName = 'events_saas_test_' . getmypid();
$work = sys_get_temp_dir() . '/' . $dbName;
$webPort = (int) (getenv('TEST_PORT') ?: random_int(20000, 40000));
$base = 'http://127.0.0.1:' . $webPort;
$mailFile = $work . '-mail.txt';

const PASSWORD = 'correct-horse-9';
const SECRET = 'ZZBETA';

$passed = 0;
$failures = [];

function check(string $name, bool $ok): void
{
    global $passed, $failures;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $name . PHP_EOL;
    if ($ok) {
        $passed++;
    } else {
        $failures[] = $name;
    }
}

final class Client
{
    /** @var array<string,string> */
    public $cookies = [];
    public $status = 0;
    public $location = '';
    private $base;
    private $csrf = '';

    public function __construct(string $base)
    {
        $this->base = $base;
    }

    public function request(string $path, ?array $post = null): string
    {
        $headers = [];
        $ch = curl_init($this->base . '/' . ltrim($path, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => 20,
            CURLOPT_COOKIE => http_build_query($this->cookies, '', '; '),
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
                $headers[] = trim($line);
                return strlen($line);
            },
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $body = (string) curl_exec($ch);
        $this->status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $this->location = '';
        foreach ($headers as $line) {
            if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $m)) {
                $this->cookies[$m[1]] = urldecode($m[2]);
            } elseif (preg_match('/^Location: (.+)$/i', $line, $m)) {
                $this->location = $m[1];
            }
        }
        if (preg_match('/name="_csrf" value="([^"]+)"/', $body, $m)) {
            $this->csrf = $m[1];
        }
        return $body;
    }

    public function follow(): string
    {
        return $this->request((string) substr($this->location, strlen($this->base)));
    }

    /** Post a form with a valid CSRF token, then return the page it lands on. */
    public function submit(string $path, array $data): string
    {
        $body = $this->request($path, $data + ['_csrf' => $this->csrf]);
        return $this->location !== '' ? $this->follow() : $body;
    }

    public function signIn(string $email, string $password = PASSWORD): string
    {
        $this->request('login.php');
        $page = $this->submit('actions/login.php', ['email' => $email, 'password' => $password]);
        if (strpos($page, 'name="_csrf"') === false) {
            $this->request('modules/profile/index.php');
        }
        return $page;
    }
}

$server = null;
$mysqli = new mysqli($dbHost, $dbUser, $dbPass, '', $dbPort);
$mysqli->query("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

register_shutdown_function(function () use (&$server, $mysqli, $dbName, $work, $mailFile): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    $mysqli->query("DROP DATABASE IF EXISTS `$dbName`");
    if (getenv('KEEP_TEST_FILES') === false) {
        exec('rm -rf ' . escapeshellarg($work) . ' ' . escapeshellarg($mailFile));
    }
});

mkdir($work, 0700);
exec('cd ' . escapeshellarg($root) . ' && tar cf - --exclude=.git --exclude=storage --exclude=screens . | tar xf - -C ' . escapeshellarg($work));
mkdir($work . '/storage');

$config = "<?php\ndeclare(strict_types=1);\n";
foreach ([
    'APP_NAME' => 'Events Test', 'APP_URL' => $base, 'APP_TIMEZONE' => 'Africa/Nairobi', 'APP_CURRENCY' => 'UGX',
    'DB_HOST' => $dbHost, 'DB_PORT' => $dbPort, 'DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASS' => $dbPass,
] as $key => $value) {
    $config .= "define('$key', " . var_export($value, true) . ");\n";
}
file_put_contents($work . '/includes/config.php', $config . "date_default_timezone_set(APP_TIMEZONE);\n");

$mysqli->select_db($dbName);
$mysqli->set_charset('utf8mb4');
if (is_file($work . '/includes/migrator.php')) {
    require $work . '/includes/migrator.php';
    $messages = [];
    runMigrations($mysqli, $work . '/migrations', $messages);
} else {
    foreach (glob($work . '/migrations/*.sql') as $file) {
        $mysqli->multi_query((string) file_get_contents($file));
        while ($mysqli->more_results()) {
            $mysqli->next_result();
        }
    }
}

function insert(string $table, array $row): int
{
    global $mysqli;
    $stmt = $mysqli->prepare('INSERT INTO ' . $table . ' (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')');
    $values = array_values($row);
    $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    $stmt->execute();
    return (int) $stmt->insert_id;
}

function scalar(string $sql)
{
    global $mysqli;
    return $mysqli->query($sql)->fetch_row()[0] ?? null;
}

$hash = password_hash(PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
$proPlan = (int) scalar('SELECT id FROM subscription_plans WHERE plan_key = "pro"');

function seedTenant(string $tag, string $slug): array
{
    global $hash, $proPlan;
    $t = insert('tenants', ['business_name' => "$tag Events", 'email' => "office@$slug.test", 'account_status' => 'active']);
    $ids = ['tenant' => $t];
    $ids['role'] = insert('roles', ['tenant_id' => $t, 'role_name' => "$tag Cashier"]);
    $ids['user'] = insert('tenant_users', ['tenant_id' => $t, 'role_id' => $ids['role'], 'full_name' => "$tag Owner", 'email' => "owner@$slug.test", 'password_hash' => $hash, 'is_super_admin' => 1]);
    $ids['staff'] = insert('tenant_users', ['tenant_id' => $t, 'role_id' => $ids['role'], 'full_name' => "$tag Staff", 'email' => "staff@$slug.test", 'password_hash' => $hash]);
    insert('tenant_settings', ['tenant_id' => $t]);
    insert('tenant_subscriptions', ['tenant_id' => $t, 'plan_id' => $proPlan, 'billing_cycle' => 'monthly', 'started_at' => date('Y-m-d'), 'expires_at' => date('Y-m-d', strtotime('+30 days')), 'subscription_status' => 'active']);
    $ids['customer'] = insert('customers', ['tenant_id' => $t, 'full_name' => "$tag Customer", 'phone' => "$tag-0700"]);
    $ids['category'] = insert('item_categories', ['tenant_id' => $t, 'category_name' => "$tag Category"]);
    $ids['item'] = insert('items', ['tenant_id' => $t, 'item_name' => "$tag Chairs", 'sku' => "$tag-1", 'quantity_total' => 50, 'quantity_in_store' => 50]);
    $ids['service'] = insert('services', ['tenant_id' => $t, 'service_name' => "$tag Decor", 'price' => 900]);
    $ids['booking'] = insert('bookings', ['tenant_id' => $t, 'booking_ref' => "$tag-BK", 'customer_id' => $ids['customer'], 'event_date' => date('Y-m-d', strtotime('+5 days')), 'event_location' => "$tag Gardens"]);
    $ids['booking_item'] = insert('booking_items', ['tenant_id' => $t, 'booking_id' => $ids['booking'], 'item_id' => $ids['item'], 'quantity' => 5]);
    $ids['invoice'] = insert('invoices', ['tenant_id' => $t, 'booking_id' => $ids['booking'], 'customer_id' => $ids['customer'], 'invoice_no' => "$tag-INV", 'issue_date' => date('Y-m-d'), 'total_amount' => 1000, 'balance_amount' => 1000]);
    $ids['receipt'] = insert('receipts', ['tenant_id' => $t, 'invoice_id' => $ids['invoice'], 'receipt_no' => "$tag-RCT", 'receipt_date' => date('Y-m-d'), 'amount_paid' => 1]);
    $ids['ticket'] = insert('support_tickets', ['tenant_id' => $t, 'opened_by_user_id' => $ids['user'], 'category' => 'general', 'subject' => "$tag Ticket", 'message' => 'Help']);
    insert('broadcasts', ['tenant_id' => $t, 'sender_type' => 'super_admin', 'sender_id' => $ids['user'], 'subject' => "$tag Broadcast", 'message' => 'Hello', 'audience_type' => 'tenant_staff']);
    insert('notifications', ['tenant_id' => $t, 'title' => "$tag Notice", 'message' => "$tag Notice"]);
    insert('external_providers', ['tenant_id' => $t, 'provider_name' => "$tag Supplier"]);
    insert('audit_logs', ['tenant_id' => $t, 'module_key' => "$tag-module", 'action_key' => 'x']);
    return $ids;
}

$a = seedTenant('Alpha', 'alpha');
$b = seedTenant(SECRET, 'beta');
$c = seedTenant('Gamma', 'gamma');
insert('marketplace_profiles', ['tenant_id' => $c['tenant'], 'public_name' => 'Gamma Tents', 'is_public' => 1]);
$directorId = insert('director_users', ['full_name' => 'Director', 'email' => 'director@platform.test', 'password_hash' => $hash]);

$server = proc_open(
    [PHP_BINARY, '-d', 'sendmail_path=cat >> ' . $mailFile, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $webPort, '-t', $work],
    [['file', '/dev/null', 'r'], ['file', $work . '/server.log', 'a'], ['file', $work . '/server.log', 'a']],
    $pipes,
    $work,
    ['PHP_CLI_SERVER_WORKERS' => '3', 'PATH' => (string) getenv('PATH')]
);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $webPort); $i++) {
    usleep(100000);
}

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

echo PHP_EOL . 'Writing with another business\'s record ids' . PHP_EOL;
$tomorrow = date('Y-m-d', strtotime('+1 day'));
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
    ['generate_receipt', ['invoice_id' => $b['invoice'], 'amount_paid' => 5], 'receipts', 'receipts'],
    ['save_payment', ['invoice_id' => $b['invoice'], 'amount' => 5], 'payments', 'payments'],
    ['process_return', ['booking_id' => $b['booking'], 'return_status' => 'full'], 'returns', 'returns'],
    ['process_return', ['booking_id' => $a['booking'], 'booking_item_id' => $b['booking_item'], 'qty_sent' => 1], 'return_items', 'returns'],
    ['save_category', ['category_name' => 'Sneaky', 'parent_id' => $b['category']], 'item_categories', 'categories'],
    ['reply_ticket', ['ticket_id' => $b['ticket'], 'message' => 'hi'], 'ticket_replies', 'tickets'],
    ['assign_permissions', ['role_id' => $b['role'], 'permission_ids' => [1]], 'role_permissions', 'permissions'],
    ['save_user_override', ['user_id' => $b['staff'], 'permission_id' => 1, 'grant_type' => 'allow'], 'user_permissions', 'permissions'],
    ['assign_user_permissions', ['user_id' => $b['staff'], 'assigned_permission_ids' => [1]], 'user_permissions', 'users'],
    ['assign_user_roles', ['user_id' => $a['staff'], 'assigned_role_ids' => [$b['role']]], 'user_roles', 'users'],
    ['send_message', ['to_tenant_id' => $b['tenant'], 'message' => 'spam'], 'tenant_messages', 'messages'],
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
check('own booking is saved', (int) scalar('SELECT COUNT(*) FROM bookings WHERE tenant_id = ' . $a['tenant']) === 2);
$alpha->submit('actions/save_invoice.php', ['customer_id' => $a['customer'], 'booking_id' => $a['booking'], 'line_type' => ['custom'], 'line_description' => ['Decor'], 'quantity' => [2], 'rate' => ['100.50'], 'due_date' => '']);
$invoice = $mysqli->query('SELECT * FROM invoices WHERE tenant_id = ' . $a['tenant'] . ' ORDER BY id DESC LIMIT 1')->fetch_assoc();
check('own invoice keeps cents', $invoice['total_amount'] === '201.00' && scalar('SELECT rate FROM invoice_items WHERE invoice_id = ' . $invoice['id']) === '100.50');
$alpha->submit('actions/save_payment.php', ['invoice_id' => $a['invoice'], 'amount' => 100]);
$paid = $mysqli->query('SELECT amount_paid, balance_amount FROM invoices WHERE id = ' . $a['invoice'])->fetch_assoc();
check('paying 100 of 1,000 leaves 900', $paid['amount_paid'] === '100.00' && $paid['balance_amount'] === '900.00');
$alpha->submit('actions/reply_ticket.php', ['ticket_id' => $a['ticket'], 'message' => 'Any news?']);
check('own ticket reply is saved', (int) scalar('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id = ' . $a['ticket']) === 1);
$alpha->submit('actions/send_message.php', ['to_tenant_id' => $c['tenant'], 'message' => 'Do you have 100 chairs?']);
check('message to a public business is delivered', (int) scalar('SELECT COUNT(*) FROM tenant_messages') === 1);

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

$errors = preg_grep('/PHP (Fatal|Warning|Deprecated)|Uncaught/', file($work . '/server.log') ?: []) ?: [];
check('no PHP errors were logged', !$errors);
echo implode('', array_slice($errors, 0, 5));

echo PHP_EOL . $passed . ' passed, ' . count($failures) . ' failed' . PHP_EOL;
exit($failures ? 1 : 0);
