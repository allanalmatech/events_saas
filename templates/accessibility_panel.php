<dialog class="a11y-panel" id="accessibility-panel" aria-labelledby="a11y-title">
    <form method="dialog">
        <div class="a11y-head">
            <h2 id="a11y-title">Accessibility options</h2>
            <button class="a11y-close" type="submit" aria-label="Close accessibility options">&times;</button>
        </div>
        <fieldset class="a11y-sizes">
            <legend>Text size</legend>
            <?php foreach (['normal' => 'Normal', 'large' => 'Large', 'larger' => 'Largest'] as $value => $label): ?>
                <label><input type="radio" name="a11y-text" value="<?php echo $value; ?>" data-a11y="text"><span><?php echo $label; ?></span></label>
            <?php endforeach; ?>
        </fieldset>
        <?php foreach (['contrast' => 'High contrast', 'motion' => 'Reduce motion', 'font' => 'Easier-to-read font', 'links' => 'Underline links'] as $key => $label): ?>
            <label class="a11y-option"><span><?php echo $label; ?></span><input type="checkbox" role="switch" data-a11y="<?php echo $key; ?>"></label>
        <?php endforeach; ?>
        <p class="a11y-note">Your choices are saved on this device.</p>
        <button class="a11y-reset" type="button" data-a11y-reset>Reset to standard</button>
    </form>
</dialog>
