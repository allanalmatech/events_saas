    </main>
    <footer class="auth-foot">
        <button class="link-button" type="button" data-a11y-open>Accessibility options</button>
        <?php $footerText = trim((string) platform_setting('footer_text', '')); ?>
        <?php if ($footerText !== ''): ?><span><?php echo nl2br(e($footerText)); ?></span><?php endif; ?>
    </footer>
</div>
<aside class="auth-cover" aria-label="About <?php echo e($saasName); ?>">
    <img src="<?php echo e($coverUrl); ?>" alt="">
    <?php if ($coverText !== ''): ?><p><?php echo nl2br(e($coverText)); ?></p><?php endif; ?>
</aside>
<?php include __DIR__ . '/public_footer.php'; ?>
