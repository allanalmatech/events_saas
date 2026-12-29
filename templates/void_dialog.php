<?php
/**
 * One shared "cancel with a reason" pop-up. Buttons open it with
 * data-void-id and data-void-name.
 * Needs: $voidAction, $voidField, $voidTitle, $voidText. Optional: $voidExtra (hidden fields),
 * $voidLabel and $voidExample (the wording of the reason field).
 */
?>
<div class="modal-backdrop" id="void-dialog">
    <div class="card modal-card">
        <div class="modal-header"><h2><?php echo e($voidTitle); ?></h2><button class="btn btn-ghost" type="button" data-modal-close>Close</button></div>
        <p><strong id="void-name"></strong></p>
        <p class="muted"><?php echo e($voidText); ?></p>
        <form method="post" action="<?php echo e(app_url($voidAction)); ?>">
            <?php echo csrf_input(); ?>
            <input type="hidden" name="<?php echo e($voidField); ?>" id="void-id" value="">
            <?php foreach ($voidExtra ?? [] as $name => $value): ?><input type="hidden" name="<?php echo e($name); ?>" value="<?php echo e($value); ?>"><?php endforeach; ?>
            <div class="field"><label><?php echo e($voidLabel ?? 'Reason'); ?></label><input name="reason" maxlength="255" required placeholder="For example: <?php echo e($voidExample ?? 'wrong amount entered'); ?>"></div>
            <button class="btn btn-primary" type="submit"><?php echo e($voidTitle); ?></button>
        </form>
    </div>
</div>
<script>
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-void-id]');
        if (button) {
            document.getElementById('void-id').value = button.getAttribute('data-void-id');
            document.getElementById('void-name').textContent = button.getAttribute('data-void-name');
        }
    });
</script>
