<?php $faviconPath = trim((string) platform_setting('system_logo_path', '')); ?>
<?php if ($faviconPath !== ''): ?>
    <link rel="icon" href="<?php echo e(media_url($faviconPath)); ?>">
<?php endif; ?>
    <link rel="stylesheet" href="<?php echo e(asset_url('assets/css/base.css')); ?>">
    <?php /* Loaded before the body so saved accessibility choices apply before anything is painted. */ ?>
    <script src="<?php echo e(asset_url('assets/js/accessibility.js')); ?>"></script>
