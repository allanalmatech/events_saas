<div class="doc-business">
    <?php if ((string) $business['logo_path'] !== ''): ?><img src="<?php echo e(media_url(ltrim((string) $business['logo_path'], '/'))); ?>" alt=""><?php endif; ?>
    <div>
        <strong><?php echo e($business['business_name']); ?></strong>
        <?php foreach (['address', 'phone', 'email'] as $field): if ((string) $business[$field] !== ''): ?><span><?php echo e($business[$field]); ?></span><?php endif; endforeach; ?>
    </div>
</div>
