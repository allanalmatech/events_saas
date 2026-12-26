<?php
require_once __DIR__ . '/../includes/functions.php';

$saasName = platform_saas_name();
$pageTitle = isset($pageTitle) ? $pageTitle : $saasName;
$auth = auth_user();
$themeTokens = current_theme_tokens();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo e($pageTitle); ?> - <?php echo e($saasName); ?></title>
    <?php include __DIR__ . '/head_assets.php'; ?>
    <link rel="stylesheet" href="<?php echo e(asset_url('assets/fontawesome/css/all.min.css')); ?>">
    <link rel="stylesheet" href="<?php echo e(asset_url('assets/css/app.css')); ?>">
    <style>
        :root {
            color-scheme: <?php echo $themeTokens['surface'] === '#ffffff' ? 'light' : 'dark'; ?>;
            --bg: <?php echo e($themeTokens['bg']); ?>;
            --surface: <?php echo e($themeTokens['surface']); ?>;
            --surface-soft: <?php echo e($themeTokens['surface_soft']); ?>;
            --surface-strong: <?php echo e($themeTokens['surface_strong']); ?>;
            --text: <?php echo e($themeTokens['text']); ?>;
            --muted: <?php echo e($themeTokens['muted']); ?>;
            --primary: <?php echo e($themeTokens['primary']); ?>;
            --primary-strong: <?php echo e($themeTokens['primary_strong']); ?>;
            --on-primary: <?php echo e($themeTokens['on_primary']); ?>;
            --danger: <?php echo e($themeTokens['danger']); ?>;
            --success: <?php echo e($themeTokens['success']); ?>;
            --outline: <?php echo e($themeTokens['outline']); ?>;
            --sidebar-bg: <?php echo e($themeTokens['sidebar_bg']); ?>;
            --sidebar-flyout-bg: <?php echo e($themeTokens['sidebar_flyout_bg']); ?>;
            --input-bg: <?php echo e($themeTokens['input_bg']); ?>;
        }
    </style>
</head>
<body>
<a class="skip-link" href="#main">Skip to main content</a>
