<?php
require_once __DIR__ . '/includes/functions.php';

$token = get_str('token');
if ($token === '') {
    redirect('forgot_password.php');
}
header('Referrer-Policy: no-referrer');

$pageTitle = 'Choose a new password';
$authHeading = 'Choose a new password';
$authIntro = 'Changing it signs you out everywhere else.';
include __DIR__ . '/templates/auth_open.php';
?>
<form method="post" action="<?php echo e(app_url('actions/reset_password.php')); ?>" class="stack">
    <?php echo csrf_input(); ?>
    <input type="hidden" name="token" value="<?php echo e($token); ?>">
    <div class="field">
        <label for="password">New password</label>
        <input id="password" name="password" type="password" minlength="8" autocomplete="new-password" aria-describedby="password-hint" required>
        <p class="hint" id="password-hint">At least 8 characters.</p>
    </div>
    <button class="button" type="submit">Save new password</button>
</form>
<p class="auth-links"><a href="<?php echo e(app_url('login.php')); ?>">Back to sign in</a></p>
<?php include __DIR__ . '/templates/auth_close.php'; ?>
