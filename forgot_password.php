<?php
require_once __DIR__ . '/includes/functions.php';

$pageTitle = 'Forgot password';
$authHeading = 'Reset your password';
$authIntro = 'Enter the email you sign in with and we will send you a link.';
include __DIR__ . '/templates/auth_open.php';
?>
<form method="post" action="<?php echo e(app_url('actions/request_password_reset.php')); ?>" class="stack">
    <?php echo csrf_input(); ?>
    <div class="field">
        <label for="email">Email</label>
        <input id="email" name="email" type="email" autocomplete="username" required>
    </div>
    <button class="button" type="submit">Send reset link</button>
</form>
<p class="auth-links"><a href="<?php echo e(app_url('login.php')); ?>">Back to sign in</a></p>
<?php include __DIR__ . '/templates/auth_close.php'; ?>
