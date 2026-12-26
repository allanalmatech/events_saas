<?php
require_once __DIR__ . '/includes/functions.php';

if (auth_check()) {
    redirect('dashboard.php');
}

$old = $_SESSION['register_form'] ?? [];
unset($_SESSION['register_form']);
$timezone = $old['business_timezone'] ?? (string) platform_setting('default_timezone', APP_TIMEZONE);

$field = function (string $name, string $label, string $type, string $autocomplete, int $maxLength) use ($old): void {
    ?>
    <div class="field">
        <label for="<?php echo $name; ?>"><?php echo e($label); ?></label>
        <input id="<?php echo $name; ?>" name="<?php echo $name; ?>" type="<?php echo $type; ?>" autocomplete="<?php echo $autocomplete; ?>" maxlength="<?php echo $maxLength; ?>" value="<?php echo e($old[$name] ?? ''); ?>" required>
    </div>
    <?php
};

$pageTitle = 'Create a business account';
$authHeading = 'Create a business account';
$authIntro = 'We review each new business before its first sign-in. All fields are required.';
include __DIR__ . '/templates/auth_open.php';
?>
<form method="post" action="<?php echo e(app_url('actions/register.php')); ?>" class="stack">
    <?php echo csrf_input(); ?>
    <fieldset class="stack">
        <legend>Your business</legend>
        <?php $field('business_name', 'Business name', 'text', 'organization', 150); ?>
        <?php $field('business_email', 'Business email', 'email', 'off', 150); ?>
        <?php $field('business_phone', 'Business phone', 'tel', 'tel', 50); ?>
        <div class="field">
            <label for="business_timezone">Time zone</label>
            <select id="business_timezone" name="business_timezone">
                <?php foreach (supported_timezones() as $tz): ?><option value="<?php echo e($tz); ?>" <?php echo $tz === $timezone ? 'selected' : ''; ?>><?php echo e(str_replace('_', ' ', $tz)); ?></option><?php endforeach; ?>
            </select>
        </div>
    </fieldset>
    <fieldset class="stack">
        <legend>Your sign-in</legend>
        <?php $field('owner_name', 'Your full name', 'text', 'name', 150); ?>
        <?php $field('owner_email', 'Your email', 'email', 'username', 150); ?>
        <div class="field">
            <label for="owner_password">Password</label>
            <input id="owner_password" name="owner_password" type="password" minlength="8" autocomplete="new-password" aria-describedby="password-hint" required>
            <p class="hint" id="password-hint">At least 8 characters.</p>
        </div>
        <label class="check"><input type="checkbox" data-show-password="owner_password"> Show password</label>
    </fieldset>
    <button class="button" type="submit">Create account</button>
</form>
<p class="auth-links"><a href="<?php echo e(app_url('login.php')); ?>">I already have an account</a></p>
<?php include __DIR__ . '/templates/auth_close.php'; ?>
