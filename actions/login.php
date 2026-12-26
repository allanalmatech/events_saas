<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();

$email = post_str('email');
$password = (string) ($_POST['password'] ?? '');

if ($email === '' || $password === '') {
    flash('error', 'Enter your email and password.');
    redirect('login.php');
}

flash('login_email', $email);

if (auth_too_many_attempts('login', $email)) {
    flash('error', 'Too many sign-in attempts. Wait 15 minutes, or reset your password.');
    redirect('login.php');
}

$accounts = auth_accounts_by_email($email);
if (!$accounts) {
    // Spend the same time as a real check, so response time does not reveal who has an account.
    password_verify($password, '$2y$10$yizyYRcN1igIPiOnH6Ui3.ctz7xvqRoA9jf.S76jx2wGm/Dcpk7BG');
}
$matches = array_values(array_filter($accounts, function (array $account) use ($password): bool {
    return password_verify($password, $account['password_hash']);
}));

if (!$matches) {
    auth_record_attempt('login', $email);
    flash('error', 'That email and password do not match. Check both and try again.');
    redirect('login.php');
}

auth_clear_attempts('login', $email);

$open = array_values(array_filter($matches, function (array $account): bool {
    return auth_block_reason($account['account_status'], $account['tenant_status']) === null;
}));

if (!$open) {
    flash('error', (string) auth_block_reason($matches[0]['account_status'], $matches[0]['tenant_status']));
    redirect('login.php');
}

flash('login_email');

if (count($open) > 1) {
    session_regenerate_id(true);
    $_SESSION['login_choices'] = [
        'expires' => time() + 600,
        'accounts' => array_map(function (array $account): array {
            return ['type' => $account['type'], 'id' => $account['id'], 'workspace' => $account['workspace']];
        }, $open),
    ];
    redirect('choose_workspace.php');
}

if (!auth_start_session($open[0]['type'], $open[0]['id'])) {
    flash('error', 'You could not be signed in. Try again.');
    redirect('login.php');
}

audit_log('auth', 'login', null, null, null, ['role_type' => $open[0]['type']]);
redirect('dashboard.php');
