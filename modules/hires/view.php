<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();

$pageTitle = 'Hire request';
$moduleKey = 'hires';
$modulePermission = 'bookings.view';
$moduleDescription = 'Both businesses see this page. Your bookings, stock and customers stay with you.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $request = hire_request_for($tenantId, (int) get_str('id', '0'));
    echo '<p class="back-link"><a href="' . e(app_url('modules/hires/index.php')) . '">Back to hire requests</a></p>';
    if (!$request) {
        echo '<section class="card"><p class="muted" style="margin:0;">That request could not be found.</p></section>';
        return;
    }
    $id = (int) $request['id'];
    $partner = $request['partner'];
    $lines = hire_lines($id);
    $total = hire_total($lines);
    $events = db_rows('SELECT tenant_id, action_key, total, note, created_at FROM hire_request_events WHERE request_id = ? ORDER BY id', [$id]);
    $words = ['asked' => 'asked', 'offered' => 'offered a price', 'accepted' => 'agreed', 'declined' => 'declined', 'withdrawn' => 'withdrew the request', 'cancelled' => 'cancelled the hire'];
    $canAnswer = can('bookings.create');
    $answering = $canAnswer && $request['my_turn'] && $request['event_date'] >= date('Y-m-d');
    $owner = !$request['asked'];
    $booking = $request['booking_id'] ? db_row('SELECT booking_ref, status FROM bookings WHERE id = ? AND tenant_id = ?', [$request['booking_id'], $tenantId]) : null;

    $items = $services = $chosen = [];
    if ($owner && $answering) {
        $items = db_rows('SELECT id, item_name FROM items WHERE tenant_id = ? AND status = "active" ORDER BY item_name LIMIT 500', [$tenantId]);
        foreach ($items as $i => $item) {
            $items[$i]['free'] = stock_available($tenantId, (int) $item['id'], $request['event_date'], $request['last_day']);
        }
        $services = db_rows('SELECT id, service_name FROM services WHERE tenant_id = ? AND status = "active" ORDER BY service_name LIMIT 500', [$tenantId]);
        $chosen = hire_stock($tenantId, $id);
        $link = $request['listing_id'] ? db_row('SELECT item_id, service_id FROM marketplace_catalogue WHERE id = ? AND tenant_id = ?', [(int) $request['listing_id'], $tenantId]) : null;
        if ($link && !$chosen && ($link['item_id'] || $link['service_id'])) {
            $chosen[(int) $lines[0]['id']] = $link['item_id'] ? 'item:' . $link['item_id'] : 'service:' . $link['service_id'];
        }
    }
    ?>
    <div class="hire-page">
    <section class="card">
        <div class="page-actions">
            <h2><?php echo $owner ? e($partner) . ' asked you' : 'You asked ' . e($partner); ?></h2>
            <span class="status"><?php echo e(hire_status_label($request)); ?></span>
        </div>
        <p><strong><?php echo e(hire_days($request)); ?></strong><?php if ((string) $request['location_text'] !== ''): ?>, <?php echo e($request['location_text']); ?><?php endif; ?></p>
        <?php if ($booking): ?><p class="muted"><?php echo $owner ? 'Your booking' : 'For your booking'; ?>: <a href="<?php echo e(app_url('modules/bookings/index.php?q=' . urlencode($booking['booking_ref']))); ?>"><?php echo e($booking['booking_ref']); ?></a>. Only you see this.</p><?php endif; ?>

        <form method="post" action="<?php echo e(app_url('actions/answer_hire_request.php')); ?>">
            <?php echo csrf_input(); ?>
            <input type="hidden" name="request_id" value="<?php echo $id; ?>">
            <input type="hidden" name="total" value="<?php echo $total === null ? '' : e(number_format($total, 2, '.', '')); ?>">
            <table class="table table-cards">
                <thead><tr><th>What</th><th class="num">How many</th><th class="num">Price for one</th><?php if ($owner && $answering): ?><th>From your stock</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($lines as $line): $lineId = (int) $line['id']; ?>
                    <tr>
                        <td data-label="What"><?php echo e($line['description']); ?></td>
                        <td data-label="How many" class="num"><?php echo (int) $line['quantity']; ?></td>
                        <td data-label="Price for one" class="num"><?php if ($answering): ?><span class="field"><input class="hire-price" name="unit_price[<?php echo $lineId; ?>]" inputmode="decimal" autocomplete="off" data-quantity="<?php echo (int) $line['quantity']; ?>" value="<?php echo $line['unit_price'] === null ? '' : e(money($line['unit_price'])); ?>" aria-label="Price for one, <?php echo e($line['description']); ?>"></span><?php else: ?><?php echo $line['unit_price'] === null ? 'Not set' : e(money($line['unit_price'])); ?><?php endif; ?></td>
                        <?php if ($owner && $answering): ?><td data-label="From your stock"><span class="field"><select name="stock[<?php echo $lineId; ?>]" required aria-label="Your item or service for <?php echo e($line['description']); ?>">
                            <option value="">Choose</option>
                            <?php if ($items): ?><optgroup label="Items"><?php foreach ($items as $item): $key = 'item:' . $item['id']; ?><option value="<?php echo e($key); ?>"<?php echo ($chosen[$lineId] ?? '') === $key ? ' selected' : ''; ?>><?php echo e($item['item_name'] . ' (' . $item['free'] . ' free)'); ?></option><?php endforeach; ?></optgroup><?php endif; ?>
                            <?php if ($services): ?><optgroup label="Services"><?php foreach ($services as $service): $key = 'service:' . $service['id']; ?><option value="<?php echo e($key); ?>"<?php echo ($chosen[$lineId] ?? '') === $key ? ' selected' : ''; ?>><?php echo e($service['service_name']); ?></option><?php endforeach; ?></optgroup><?php endif; ?>
                        </select></span></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="hire-total">Total <strong id="hire-total"><?php echo $total === null ? 'not set' : e(money($total)); ?></strong> <?php echo e($request['currency_code']); ?></p>
            <?php if ($owner && $answering): ?><p class="muted">Your stock choices and free counts are not shown to <?php echo e($partner); ?>.</p><?php endif; ?>

            <?php if ($answering): ?>
                <div class="field"><label>Message (optional)</label><textarea name="note" maxlength="500"></textarea></div>
                <div class="actions-cell">
                    <button class="btn btn-primary" type="submit" name="answer" value="accept" id="hire-accept"<?php echo $total === null ? ' hidden' : ''; ?>>Agree to this price</button>
                    <button class="btn <?php echo $total === null ? 'btn-primary' : 'btn-ghost'; ?>" type="submit" name="answer" value="offer" id="hire-offer">Send this price</button>
                    <button class="btn btn-ghost" type="submit" name="answer" value="decline" formnovalidate data-confirm="<?php echo $owner ? 'Decline this request?' : 'Withdraw this request?'; ?>"><?php echo $owner ? 'Decline' : 'Withdraw request'; ?></button>
                </div>
                <?php if ($total !== null): ?><p class="muted">To suggest another price, change it above and send it.</p><?php endif; ?>
            <?php elseif ($request['status'] === 'open' && $canAnswer): ?>
                <button class="btn btn-ghost" type="submit" name="answer" value="decline" data-confirm="<?php echo $owner ? 'Decline this request?' : 'Withdraw this request?'; ?>"><?php echo $owner ? 'Decline' : 'Withdraw request'; ?></button>
            <?php elseif ($request['status'] === 'accepted' && !$request['past'] && $canAnswer): ?>
                <details class="return-booking"><summary>Cancel this hire</summary>
                    <div class="field" style="margin-top:10px;"><label>Why (<?php echo e($partner); ?> will see this)</label><input name="note" maxlength="500" required></div>
                    <button class="btn btn-ghost" type="submit" name="answer" value="cancel">Cancel for both businesses</button>
                </details>
            <?php endif; ?>
        </form>

        <?php if ($request['status'] === 'accepted' && $request['past']):
            $given = db_row('SELECT stars, comment FROM hire_ratings WHERE request_id = ? AND from_tenant_id = ?', [$id, $tenantId]); ?>
            <h3>How was it?</h3>
            <?php if ($given): ?><p>You gave <?php echo e($partner); ?> <?php echo (int) $given['stars']; ?> out of 5<?php echo (string) $given['comment'] !== '' ? ': ' . e($given['comment']) : '.'; ?></p>
            <?php elseif ($canAnswer): ?>
            <form method="post" action="<?php echo e(app_url('actions/rate_hire.php')); ?>">
                <?php echo csrf_input(); ?><input type="hidden" name="request_id" value="<?php echo $id; ?>">
                <fieldset class="star-choice"><legend>Stars for <?php echo e($partner); ?></legend><?php foreach ([1 => 'Poor', 2 => 'Weak', 3 => 'Fair', 4 => 'Good', 5 => 'Excellent'] as $n => $word): ?><label><input type="radio" name="stars" value="<?php echo $n; ?>" required> <?php echo $n . ' ' . $word; ?></label><?php endforeach; ?></fieldset>
                <div class="field"><label>Comment (optional)</label><textarea name="comment" maxlength="500"></textarea><p class="hint">Other businesses can read this. Your name shows only if your marketplace profile is public.</p></div>
                <button class="btn btn-primary" type="submit">Save rating</button>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <aside class="card">
        <h2 style="margin-top:0;">What has happened</h2>
        <ol class="hire-history">
        <?php foreach ($events as $event): ?>
            <li><strong><?php echo (int) $event['tenant_id'] === $tenantId ? 'You' : e($partner); ?></strong> <?php echo e($words[$event['action_key']] ?? $event['action_key']); ?><?php if ($event['total'] !== null): ?>, <?php echo e(money($event['total'])); ?><?php endif; ?>
                <span class="muted"><?php echo e(date('j M, H:i', strtotime($event['created_at']))); ?></span>
                <?php if ((string) $event['note'] !== ''): ?><p><?php echo nl2br(e($event['note'])); ?></p><?php endif; ?></li>
        <?php endforeach; ?>
        </ol>
        <p class="muted"><?php echo e($partner . ': ' . rating_words(hire_ratings([$request['partner_id']])[$request['partner_id']] ?? null)); ?></p>
        <?php if (can('messages.view')): ?><p style="margin-bottom:0;"><a href="<?php echo e(app_url('modules/messages/index.php?with=' . $request['partner_id'])); ?>">Message <?php echo e($partner); ?></a></p><?php endif; ?>
    </aside>
    </div>
    <script>
        (function () {
            var prices = document.querySelectorAll('.hire-price');
            var accept = document.getElementById('hire-accept');
            var offer = document.getElementById('hire-offer');
            var total = document.getElementById('hire-total');
            var agreed = document.querySelector('input[name="total"]').value;
            if (!prices.length) { return; }
            function update() {
                var sum = 0, complete = true;
                prices.forEach(function (input) {
                    var price = input.value.replace(/[,\s]/g, '');
                    if (price === '' || isNaN(price)) { complete = false; return; }
                    sum += Math.round(parseFloat(price) * input.getAttribute('data-quantity') * 100) / 100;
                });
                total.textContent = complete ? sum.toLocaleString('en-US', { maximumFractionDigits: 2 }) : 'not set';
                var same = agreed !== '' && complete && Array.prototype.every.call(prices, function (input) { return input.value === input.defaultValue; });
                accept.hidden = accept.disabled = !same;
                offer.hidden = offer.disabled = same;
                offer.className = 'btn btn-primary';
            }
            prices.forEach(function (input) { input.addEventListener('input', update); });
            update();
        })();
    </script>
    <?php
};

include __DIR__ . '/../../templates/module_page.php';
