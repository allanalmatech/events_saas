<?php
declare(strict_types=1);

/**
 * Shared by the end-to-end tests. Copies the app to a temporary folder, creates
 * a throwaway database with three businesses in it, and starts a web server.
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

// The same clock as the app, or "today" differs around midnight.
date_default_timezone_set('Africa/Nairobi');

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
    $ids['invoice'] = insert('invoices', ['tenant_id' => $t, 'booking_id' => $ids['booking'], 'customer_id' => $ids['customer'], 'invoice_no' => "$tag-INV", 'issue_date' => date('Y-m-d'), 'total_amount' => 1000, 'amount_paid' => 1, 'balance_amount' => 999, 'invoice_status' => 'finalized']);
    $ids['receipt'] = insert('receipts', ['tenant_id' => $t, 'invoice_id' => $ids['invoice'], 'receipt_no' => "$tag-RCT", 'receipt_date' => date('Y-m-d'), 'amount_paid' => 1]);
    $ids['ticket'] = insert('support_tickets', ['tenant_id' => $t, 'opened_by_user_id' => $ids['user'], 'category' => 'general', 'subject' => "$tag Ticket", 'message' => 'Help']);
    insert('broadcasts', ['tenant_id' => $t, 'sender_type' => 'super_admin', 'sender_id' => $ids['user'], 'subject' => "$tag Broadcast", 'message' => 'Hello', 'audience_type' => 'tenant_staff']);
    insert('notifications', ['tenant_id' => $t, 'title' => "$tag Notice", 'message' => "$tag Notice"]);
    $ids['hired_item'] = insert('outsourced_items', ['tenant_id' => $t, 'booking_id' => $ids['booking'], 'item_name' => "$tag Tent", 'provider_name' => "$tag Tents Ltd", 'source_cost' => 300]);
    $ids['payment'] = insert('payments', ['tenant_id' => $t, 'invoice_id' => $ids['invoice'], 'amount' => 1, 'payment_date' => date('Y-m-d'), 'payment_reference' => "$tag-PAY"]);
    $ids['expense'] = insert('expenses', ['tenant_id' => $t, 'expense_no' => "$tag-EXP", 'expense_date' => date('Y-m-d'), 'category_key' => 'other', 'description' => "$tag Fuel", 'amount' => 1, 'payment_method' => 'cash']);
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

/** Prints the result and ends with a code that scripts can check. */
function finish(): void
{
    global $work, $passed, $failures;
    $errors = preg_grep('/PHP (Fatal|Warning|Deprecated)|Uncaught|(Error|Exception): /', file($work . '/server.log') ?: []) ?: [];
    check('no PHP errors were logged', !$errors);
    echo implode('', array_slice($errors, 0, 5));
    echo PHP_EOL . $passed . ' passed, ' . count($failures) . ' failed' . PHP_EOL;
    exit($failures ? 1 : 0);
}
