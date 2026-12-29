<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();
enforceFeatureForCurrentTenant('has_marketplace', 'subscriptions');

$pageTitle = 'Ask another business';
$moduleKey = 'hires';
$modulePermission = 'bookings.create';
$moduleDescription = 'Hire items or services for one of your events. They can accept, decline or offer a price.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $partners = hire_partners($tenantId);
    $byId = array_column($partners, null, 'id');
    $listing = db_row(
        'SELECT c.id, c.tenant_id, c.title, c.price, c.min_quantity FROM marketplace_catalogue c INNER JOIN marketplace_profiles mp ON mp.tenant_id = c.tenant_id AND mp.is_public = 1
         WHERE c.id = ? AND c.is_active = 1 AND c.tenant_id <> ?',
        [(int) get_str('listing', '0'), $tenantId]
    );
    if ($listing && !isset($byId[$listing['tenant_id']])) {
        $listing = null;
    }
    $partnerId = $listing ? (int) $listing['tenant_id'] : (int) get_str('to', '0');
    $partner = $byId[$partnerId] ?? null;
    $bookings = db_rows(
        'SELECT b.id, b.booking_ref, b.event_date, b.return_date, c.full_name FROM bookings b INNER JOIN customers c ON c.id = b.customer_id AND c.tenant_id = b.tenant_id
         WHERE b.tenant_id = ? AND b.status NOT IN ("completed", "cancelled") AND COALESCE(b.return_date, b.event_date) >= ? ORDER BY b.event_date, b.id LIMIT 200',
        [$tenantId, date('Y-m-d')]
    );
    $from = is_date(get_str('from')) ? get_str('from') : '';
    $until = is_date(get_str('until')) ? get_str('until') : '';
    ?>
    <p class="back-link"><a href="<?php echo e(app_url($listing ? 'modules/marketplace/index.php' : 'modules/hires/index.php')); ?>">Back to <?php echo $listing ? 'the marketplace' : 'hire requests'; ?></a></p>
    <?php if (!$partners): ?>
        <section class="card"><p class="muted" style="margin:0;">No other business is open to requests yet. They appear here once they make their marketplace profile public.</p></section>
    <?php elseif (!$bookings): ?>
        <section class="card"><p>A hire belongs to one of your events, and you have none coming up. <a href="<?php echo e(app_url('modules/bookings/index.php')); ?>">Add the booking first</a>, then come back.</p></section>
    <?php else: ?>
    <div class="hire-page">
    <form class="card" method="post" action="<?php echo e(app_url('actions/send_hire_request.php')); ?>">
        <?php echo csrf_input(); ?>
        <?php if ($listing): ?><input type="hidden" name="listing_id" value="<?php echo (int) $listing['id']; ?>"><?php endif; ?>
        <?php if ($partner): ?>
            <input type="hidden" name="to_tenant_id" value="<?php echo $partnerId; ?>">
            <h2 style="margin-top:0;">Ask <?php echo e($partner['name']); ?></h2>
        <?php else: ?>
            <div class="field"><label>Business</label><select name="to_tenant_id" required><option value="">Choose a business</option><?php foreach ($partners as $row): ?><option value="<?php echo (int) $row['id']; ?>"><?php echo e($row['name'] . ((string) $row['location_text'] !== '' ? ', ' . $row['location_text'] : '')); ?></option><?php endforeach; ?></select></div>
        <?php endif; ?>
        <div class="field"><label>For which of your bookings</label>
            <select name="booking_id" id="hire-booking" required><?php foreach ($bookings as $booking): ?><option value="<?php echo (int) $booking['id']; ?>" data-from="<?php echo e(max($booking['event_date'], date('Y-m-d'))); ?>" data-until="<?php echo e($booking['return_date']); ?>"><?php echo e(date('j M', strtotime($booking['event_date'])) . ', ' . $booking['full_name'] . ', ' . $booking['booking_ref']); ?></option><?php endforeach; ?></select>
            <p class="hint">Only you see this. The other business is not told who your customer is.</p>
        </div>
        <div class="form-pair">
            <div class="field"><label>Needed on</label><input type="date" name="event_date" id="hire-from" min="<?php echo e(date('Y-m-d')); ?>" value="<?php echo e($from); ?>" required></div>
            <div class="field"><label>Given back on (optional)</label><input type="date" name="return_date" id="hire-until" min="<?php echo e(date('Y-m-d')); ?>" value="<?php echo e($until); ?>"></div>
        </div>
        <div class="field"><label>Where (optional)</label><input name="location_text" maxlength="255" placeholder="For example: Munyonyo, by the lake"></div>

        <fieldset class="hire-lines"><legend>What you need</legend>
            <div id="hire-lines">
                <div class="hire-line">
                    <div class="field"><label>Item or service</label><input name="description[]" maxlength="150" value="<?php echo e($listing['title'] ?? ''); ?>" required></div>
                    <div class="field"><label>How many</label><input name="quantity[]" type="number" inputmode="numeric" min="1" value="<?php echo max((int) ($listing['min_quantity'] ?? 1), 1); ?>" required></div>
                    <div class="field"><label>Price for one (optional)</label><input name="unit_price[]" inputmode="decimal" autocomplete="off" value="<?php echo isset($listing['price']) ? e(money($listing['price'])) : ''; ?>"></div>
                </div>
            </div>
            <button class="btn btn-ghost btn-small" type="button" id="hire-add">Add another line</button>
        </fieldset>
        <p class="hint muted">With every price filled in, they can agree at once. Leave a price empty to ask for theirs. Prices are in <?php echo e(tenant_currency()); ?>.</p>
        <div class="field"><label>Message (optional)</label><textarea name="note" maxlength="500"></textarea></div>
        <button class="btn btn-primary" type="submit">Send request</button>
        <p class="muted" style="margin-bottom:0;">They will see your business name, the days, the place, what you need and your message. If they agree, they also get your business phone number.</p>
    </form>
    <?php if ($partner): $reviews = hire_reviews($partnerId); ?>
    <aside class="card">
        <h2 style="margin-top:0;">About <?php echo e($partner['name']); ?></h2>
        <?php if ((string) $partner['location_text'] !== ''): ?><p><?php echo e($partner['location_text']); ?></p><?php endif; ?>
        <?php if ((string) $partner['about_text'] !== ''): ?><p><?php echo nl2br(e($partner['about_text'])); ?></p><?php endif; ?>
        <p><strong><?php echo e(rating_words(hire_ratings([$partnerId])[$partnerId] ?? null)); ?></strong></p>
        <?php foreach ($reviews as $review): ?><p><?php echo (int) $review['stars']; ?> out of 5<?php if ((string) $review['comment'] !== ''): ?>: <?php echo e($review['comment']); ?><?php endif; ?> <span class="muted"><?php echo e($review['author']); ?></span></p><?php endforeach; ?>
        <?php if (can('messages.view')): ?><p style="margin-bottom:0;"><a href="<?php echo e(app_url('modules/messages/index.php?with=' . $partnerId)); ?>">Send them a message instead</a></p><?php endif; ?>
    </aside>
    <?php endif; ?>
    </div>
    <script>
        (function () {
            var booking = document.getElementById('hire-booking');
            var from = document.getElementById('hire-from');
            var until = document.getElementById('hire-until');
            function useDates() {
                var option = booking.options[booking.selectedIndex];
                from.value = option.getAttribute('data-from');
                until.value = option.getAttribute('data-until');
            }
            booking.addEventListener('change', useDates);
            if (!from.value) { useDates(); }

            var lines = document.getElementById('hire-lines');
            var count = 0;
            document.getElementById('hire-add').addEventListener('click', function () {
                var line = lines.firstElementChild.cloneNode(true);
                count++;
                line.querySelectorAll('input').forEach(function (input) {
                    input.value = input.type === 'number' ? '1' : '';
                    input.id = 'hire-line-' + count + '-' + input.name.replace('[]', '');
                    input.closest('.field').querySelector('label').htmlFor = input.id;
                });
                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'btn btn-ghost btn-small';
                remove.textContent = 'Remove line';
                remove.addEventListener('click', function () { line.remove(); document.getElementById('hire-add').focus(); });
                line.appendChild(remove);
                lines.appendChild(line);
                line.querySelector('input').focus();
            });
        })();
    </script>
    <?php endif;
};

include __DIR__ . '/../../templates/module_page.php';
