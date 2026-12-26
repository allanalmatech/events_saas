<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();

$email = post_str('email');

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    flash('error', 'Enter the email address you sign in with.');
    redirect('forgot_password.php');
}

if (auth_too_many_attempts('reset', $email)) {
    flash('error', 'Too many reset requests. Wait 15 minutes and try again.');
    redirect('forgot_password.php');
}
auth_record_attempt('reset', $email);

$links = [];
foreach (auth_accounts_by_email($email) as $account) {
    $links[] = $account['workspace'] . PHP_EOL . auth_create_reset_link($account);
    audit_log('auth', 'password_reset_request', 'password_resets', $account['id'], null, ['user_type' => $account['type']]);
}

if ($links) {
    send_platform_mail(
        $email,
        'Reset your ' . platform_saas_name() . ' password',
        'Open this link within 30 minutes to choose a new password:' . PHP_EOL . PHP_EOL
            . implode(PHP_EOL . PHP_EOL, $links) . PHP_EOL . PHP_EOL
            . 'If you did not ask for this, ignore this email. Your password has not changed.' . PHP_EOL
    );
}

// The answer is the same whether or not the account exists.
flash('success', 'If that email has an account, a reset link is on its way. It works for 30 minutes.');
redirect('forgot_password.php');
