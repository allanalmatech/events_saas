<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();

$account = auth_login_choices()[(int) post_str('choice', '-1')] ?? null;

if (!$account || !auth_start_session($account['type'], $account['id'])) {
    unset($_SESSION['login_choices']);
    flash('error', 'That took too long. Sign in again to continue.');
    redirect('login.php');
}

audit_log('auth', 'login', null, null, null, ['role_type' => $account['type']]);
redirect('dashboard.php');
