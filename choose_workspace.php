<?php
require_once __DIR__ . '/includes/functions.php';

if (auth_check()) {
    redirect('dashboard.php');
}

$choices = auth_login_choices();
if (!$choices) {
    redirect('login.php');
}

$pageTitle = 'Choose a business';
$authHeading = 'Which business are you working in?';
$authIntro = 'Your email is used in more than one. You can sign out and switch at any time.';
include __DIR__ . '/templates/auth_open.php';
?>
<form method="post" action="<?php echo e(app_url('actions/choose_workspace.php')); ?>" class="stack">
    <?php echo csrf_input(); ?>
    <?php foreach ($choices as $index => $choice): ?>
        <button class="button button-secondary" type="submit" name="choice" value="<?php echo (int) $index; ?>"><?php echo e($choice['workspace']); ?></button>
    <?php endforeach; ?>
</form>
<p class="auth-links"><a href="<?php echo e(app_url('login.php')); ?>">Use a different account</a></p>
<?php include __DIR__ . '/templates/auth_close.php'; ?>
