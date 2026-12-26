<?php
/** Stands alone on purpose: it must render even when the database or session is down. */
$errorTitle = $errorTitle ?? 'Something went wrong on our side';
$errorMessage = $errorMessage ?? 'Nothing you typed was the cause. Go back and try again. If it keeps happening, contact support.';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo e($errorTitle); ?></title>
    <?php include __DIR__ . '/head_assets.php'; ?>
    <link rel="stylesheet" href="<?php echo e(asset_url('assets/css/public.css')); ?>">
</head>
<body>
    <main class="message-page">
        <h1><?php echo e($errorTitle); ?></h1>
        <p><?php echo e($errorMessage); ?></p>
        <p><a class="button" href="<?php echo e(app_url('index.php')); ?>">Go to the start page</a></p>
        <?php if (auth_check()): ?>
            <form method="post" action="<?php echo e(app_url('actions/logout.php')); ?>">
                <?php echo csrf_input(); ?>
                <button class="link-button" type="submit">Sign out</button>
            </form>
        <?php endif; ?>
    </main>
</body>
</html>
