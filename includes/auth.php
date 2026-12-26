<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

function auth_user(): ?array
{
    return isset($_SESSION['auth_user']) && is_array($_SESSION['auth_user']) ? $_SESSION['auth_user'] : null;
}

function auth_check(): bool
{
    return auth_user() !== null;
}

function auth_role(): string
{
    $user = auth_user();
    return $user['role_type'] ?? 'guest';
}

function require_auth(): void
{
    if (!auth_check()) {
        flash('error', 'Please sign in to continue.');
        redirect('login.php');
    }
}

function require_director(): void
{
    require_auth();
    if (auth_role() !== 'director') {
        stop_with_page(403, 'You cannot open this page', 'It is only for platform administrators.');
    }
}

function require_tenant_user(): void
{
    require_auth();
    if (auth_role() !== 'tenant_user') {
        stop_with_page(403, 'You cannot open this page', 'It is only for people signed in to a business.');
    }
}

function director_profile_image_path(int $directorId): string
{
    if ($directorId <= 0) {
        return '';
    }

    $file = __DIR__ . '/../storage/director_profile_settings.json';
    if (!file_exists($file)) {
        return '';
    }

    $raw = file_get_contents($file);
    if ($raw === false || $raw === '') {
        return '';
    }

    $json = json_decode($raw, true);
    if (!is_array($json)) {
        return '';
    }

    $row = $json[(string) $directorId] ?? null;
    if (!is_array($row)) {
        return '';
    }

    return trim((string) ($row['profile_image_path'] ?? ''));
}

/**
 * Every account that uses an email, across the platform and all tenants.
 * The same person may work for more than one business.
 */
function auth_accounts_by_email(string $email): array
{
    if ($email === '') {
        return [];
    }

    $accounts = [];
    $queries = [
        'director' => 'SELECT id, password_hash, status AS account_status FROM director_users WHERE email = ? ORDER BY id',
        'tenant_user' => 'SELECT u.id, u.password_hash, u.account_status, t.account_status AS tenant_status, t.business_name FROM tenant_users u INNER JOIN tenants t ON t.id = u.tenant_id WHERE u.email = ? ORDER BY t.business_name, u.id',
    ];
    foreach ($queries as $type => $sql) {
        $stmt = db()->prepare($sql);
        $stmt->bind_param('s', $email);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $accounts[] = [
                'type' => $type,
                'id' => (int) $row['id'],
                'email' => $email,
                'password_hash' => (string) $row['password_hash'],
                'account_status' => (string) $row['account_status'],
                'tenant_status' => (string) ($row['tenant_status'] ?? 'active'),
                'workspace' => $type === 'director' ? platform_saas_name() . ' administration' : (string) $row['business_name'],
            ];
        }
        $stmt->close();
    }

    return $accounts;
}

/** Why an account may not sign in, or null when it may. Locked tenants may sign in to reach billing. */
function auth_block_reason(string $accountStatus, string $tenantStatus): ?string
{
    if ($tenantStatus === 'pending') {
        return 'Your business account is waiting for approval. You can sign in once it is approved.';
    }
    if ($tenantStatus === 'rejected') {
        return 'This business account was not approved. Contact support for help.';
    }
    if ($tenantStatus === 'suspended') {
        return 'This business account is suspended. Contact support for help.';
    }
    if ($accountStatus !== 'active') {
        return 'Your user account is not active. Ask your business owner to turn it on.';
    }

    return null;
}

/** The current database record behind a session, in the shape the app keeps in $_SESSION. */
function auth_load_user(string $type, int $id): ?array
{
    if ($type === 'director') {
        $stmt = db()->prepare('SELECT id, full_name, email, password_hash, status AS account_status FROM director_users WHERE id = ? LIMIT 1');
    } else {
        $stmt = db()->prepare('SELECT u.id, u.tenant_id, u.role_id, u.full_name, u.email, u.password_hash, u.account_status, u.is_super_admin, u.profile_image_path, r.role_name, t.account_status AS tenant_status, t.timezone FROM tenant_users u INNER JOIN tenants t ON t.id = u.tenant_id LEFT JOIN roles r ON r.id = u.role_id AND r.tenant_id = u.tenant_id WHERE u.id = ? LIMIT 1');
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || auth_block_reason((string) $row['account_status'], (string) ($row['tenant_status'] ?? 'active')) !== null) {
        return null;
    }

    $user = [
        'id' => (int) $row['id'],
        'name' => $row['full_name'],
        'email' => $row['email'],
        'role_type' => $type,
        'tenant_id' => null,
        'is_super_admin' => false,
        // Changes whenever the password does, which ends every other session.
        'credential' => hash('sha256', (string) $row['password_hash']),
    ];
    if ($type === 'director') {
        $user['profile_image_path'] = director_profile_image_path($id);
        return $user;
    }

    return array_merge($user, [
        'tenant_id' => (int) $row['tenant_id'],
        'timezone' => (string) ($row['timezone'] ?? APP_TIMEZONE),
        'role_id' => $row['role_id'] !== null ? (int) $row['role_id'] : null,
        'role_name' => $row['role_name'] ?? '',
        'is_super_admin' => (bool) $row['is_super_admin'],
        'profile_image_path' => $row['profile_image_path'] ?? '',
    ]);
}

function auth_start_session(string $type, int $id): bool
{
    $user = auth_load_user($type, $id);
    if (!$user) {
        return false;
    }

    session_regenerate_id(true);
    unset($_SESSION['login_choices'], $_SESSION['_csrf_token']);
    $_SESSION['auth_user'] = $user;

    return true;
}

/** Businesses waiting to be picked from, after a correct password. */
function auth_login_choices(): array
{
    $pending = $_SESSION['login_choices'] ?? null;
    return is_array($pending) && $pending['expires'] > time() ? $pending['accounts'] : [];
}

/**
 * Re-reads the signed-in account on every request, so deactivating a person,
 * suspending a business, or changing a role or password takes effect at once.
 */
function auth_refresh(): void
{
    $user = auth_user();
    if (!$user) {
        return;
    }

    $fresh = auth_load_user((string) ($user['role_type'] ?? ''), (int) ($user['id'] ?? 0));
    if ($fresh && hash_equals($fresh['credential'], (string) ($user['credential'] ?? ''))) {
        $_SESSION['auth_user'] = $fresh;
        return;
    }

    session_regenerate_id(true);
    $_SESSION = [];
    flash('error', 'You have been signed out because your account changed. Sign in again to continue.');
}

function auth_logout(): void
{
    session_regenerate_id(true);
    $_SESSION = [];
}

function auth_attempt_keys(string $purpose, string $email): array
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return [
        hash('sha256', $purpose . '|' . strtolower($email) . '|' . $ip) => 5,
        // Many phones can share one address on mobile networks, so this limit is generous.
        hash('sha256', $purpose . '|' . $ip) => 60,
    ];
}

function ensure_auth_attempts_table(): void
{
    db()->query('CREATE TABLE IF NOT EXISTS auth_attempts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        attempt_key CHAR(64) NOT NULL,
        attempted_at DATETIME NOT NULL,
        KEY idx_auth_attempts_key (attempt_key, attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

/** True after 5 tries for one email, or 60 from one address, within 15 minutes. */
function auth_too_many_attempts(string $purpose, string $email): bool
{
    ensure_auth_attempts_table();
    foreach (auth_attempt_keys($purpose, $email) as $key => $limit) {
        $stmt = db()->prepare('SELECT COUNT(*) c FROM auth_attempts WHERE attempt_key = ? AND attempted_at > NOW() - INTERVAL 15 MINUTE');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $count = (int) $stmt->get_result()->fetch_assoc()['c'];
        $stmt->close();
        if ($count >= $limit) {
            return true;
        }
    }

    return false;
}

function auth_record_attempt(string $purpose, string $email): void
{
    db()->query('DELETE FROM auth_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
    foreach (array_keys(auth_attempt_keys($purpose, $email)) as $key) {
        $stmt = db()->prepare('INSERT INTO auth_attempts (attempt_key, attempted_at) VALUES (?, NOW())');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $stmt->close();
    }
}

function auth_clear_attempts(string $purpose, string $email): void
{
    $key = (string) array_keys(auth_attempt_keys($purpose, $email))[0];
    $stmt = db()->prepare('DELETE FROM auth_attempts WHERE attempt_key = ?');
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $stmt->close();
}

/** Replaces any earlier link for the account. Only a hash of the code is stored. */
function auth_create_reset_link(array $account): string
{
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);

    $stmt = db()->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_type = ? AND user_id = ? AND used_at IS NULL');
    $stmt->bind_param('si', $account['type'], $account['id']);
    $stmt->execute();
    $stmt->close();

    $stmt = db()->prepare('INSERT INTO password_resets (user_type, user_id, email, reset_token, expires_at, created_at) VALUES (?, ?, ?, ?, NOW() + INTERVAL 30 MINUTE, NOW())');
    $stmt->bind_param('siss', $account['type'], $account['id'], $account['email'], $tokenHash);
    $stmt->execute();
    $stmt->close();

    return app_url('reset_password.php?token=' . $token);
}
