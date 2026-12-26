<?php
/** Opens every page a visitor can see before signing in. */
require_once __DIR__ . '/../includes/functions.php';

$saasName = platform_saas_name();
$metaDescription = $metaDescription ?? '';
$bodyClass = $bodyClass ?? '';
$accents = ['ocean' => '#a9d2f3', 'mono' => '#d9dde2'];
$accent = $accents[(string) platform_setting('login_theme', 'earth')] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo e($pageTitle === $saasName ? $saasName : $pageTitle . ' - ' . $saasName); ?></title>
    <?php if ($metaDescription !== ''): ?><meta name="description" content="<?php echo e($metaDescription); ?>"><?php endif; ?>
    <?php include __DIR__ . '/head_assets.php'; ?>
    <link rel="stylesheet" href="<?php echo e(asset_url('assets/css/public.css')); ?>">
    <?php if ($accent !== ''): ?><style>:root { --accent: <?php echo $accent; ?>; --on-accent: #14181c; }</style><?php endif; ?>
</head>
<body class="<?php echo e($bodyClass); ?>">
<a class="skip-link" href="#main">Skip to main content</a>
