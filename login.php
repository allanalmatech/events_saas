<?php
require_once __DIR__ . '/includes/functions.php';

if (auth_check()) {
    redirect('dashboard.php');
}

$platform = platform_settings();
$quickAccounts = [];
if (!empty($platform['login_accounts_enabled'])) {
    foreach (preg_split('/\R/', (string) $platform['login_accounts_payload']) ?: [] as $line) {
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) >= 3 && $parts[1] !== '' && $parts[2] !== '') {
            $quickAccounts[] = ['label' => $parts[0] !== '' ? $parts[0] : 'Account', 'email' => $parts[1], 'password' => $parts[2]];
        }
    }
}

$pageTitle = 'Sign in';
$authHeading = trim((string) $platform['login_heading']) ?: 'Sign in';
$authIntro = trim((string) $platform['login_subheading']);
$email = (string) flash('login_email');
include __DIR__ . '/templates/auth_open.php';
?>
<form method="post" action="<?php echo e(app_url('actions/login.php')); ?>" class="stack">
    <?php echo csrf_input(); ?>
    <div class="field">
        <label for="email">Email</label>
        <input id="email" name="email" type="email" autocomplete="username" value="<?php echo e($email); ?>" required>
    </div>
    <div class="field">
        <label for="password">Password</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
    </div>
    <label class="check"><input type="checkbox" data-show-password="password"> Show password</label>
    <button class="button" type="submit">Sign in</button>
</form>
<p class="auth-links">
    <a href="<?php echo e(app_url('forgot_password.php')); ?>">Forgot password?</a>
    <a href="<?php echo e(app_url('register.php')); ?>">Create a business account</a>
</p>
<?php if ($quickAccounts): ?>
    <section class="quick-accounts" aria-labelledby="quick-accounts-title">
        <h2 id="quick-accounts-title">Demo accounts</h2>
        <?php foreach ($quickAccounts as $account): ?>
            <button class="button button-secondary" type="button" data-fill-email="<?php echo e($account['email']); ?>" data-fill-password="<?php echo e($account['password']); ?>"><?php echo e($account['label']); ?></button>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
<?php include __DIR__ . '/templates/auth_close.php'; ?>
