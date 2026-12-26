<?php
/** Shared frame for sign-in, sign-up and password pages. Closed by auth_close.php. */
$bodyClass = 'auth-page';
include __DIR__ . '/public_header.php';

$logoPath = trim((string) platform_setting('system_logo_path', ''));
$coverPath = trim((string) platform_setting('login_cover_image_path', ''));
$coverUrl = $coverPath !== '' ? media_url($coverPath) : asset_url('assets/img/evening-courtyard.webp');
$coverText = trim((string) platform_setting('login_cover_description', ''));
$error = flash('error');
$success = flash('success');
?>
<div class="auth-panel">
    <header class="auth-brand">
        <a href="<?php echo e(app_url('index.php')); ?>">
            <?php if ($logoPath !== ''): ?><img src="<?php echo e(media_url($logoPath)); ?>" alt="" width="40" height="40"><?php endif; ?>
            <span><?php echo e($saasName); ?></span>
        </a>
    </header>
    <main id="main" class="auth-main" tabindex="-1">
        <h1><?php echo e($authHeading); ?></h1>
        <?php if (!empty($authIntro)): ?><p class="soft"><?php echo e($authIntro); ?></p><?php endif; ?>
        <?php if ($error): ?><div class="notice notice-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
        <?php if ($success): ?><div class="notice notice-success" role="status"><?php echo e($success); ?></div><?php endif; ?>
