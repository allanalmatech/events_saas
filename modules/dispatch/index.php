<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();

$pageTitle = 'Dispatch list';
$moduleKey = 'dispatch';
$modulePermission = 'bookings.view';
$moduleDescription = 'What leaves the store, who takes it, and where it goes.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $day = is_date(get_str('day')) ? get_str('day') : date('Y-m-d');
    $jobs = db_rows(
        'SELECT b.*, c.full_name AS customer_name, c.phone AS customer_phone
         FROM bookings b INNER JOIN customers c ON c.id = b.customer_id AND c.tenant_id = b.tenant_id
         WHERE b.tenant_id = ? AND b.event_date = ? AND b.status <> "cancelled" ORDER BY b.id',
        [$tenantId, $day]
    );
    $step = function (int $days) use ($day): string {
        return app_url('modules/dispatch/index.php?day=' . date('Y-m-d', strtotime($day . ' ' . sprintf('%+d', $days) . ' days')));
    };
    ?>
    <div class="page-actions no-print">
        <form class="filters" method="get" action="<?php echo e(app_url('modules/dispatch/index.php')); ?>">
            <div class="field"><label>Event date</label><input type="date" name="day" value="<?php echo e($day); ?>"></div>
            <button class="btn btn-ghost" type="submit">Show</button>
            <a class="btn btn-ghost" href="<?php echo e($step(-1)); ?>">Day before</a>
            <a class="btn btn-ghost" href="<?php echo e($step(1)); ?>">Day after</a>
        </form>
        <?php if ($jobs): ?><button class="btn btn-ghost" type="button" onclick="window.print()">Print this list</button><?php endif; ?>
    </div>
    <h2><?php echo e(date('l j F Y', strtotime($day))); ?></h2>
    <?php if (!$jobs): ?><section class="card"><p class="muted" style="margin:0;">No events on this day.</p></section><?php endif; ?>

    <?php foreach ($jobs as $job):
        $id = (int) $job['id'];
        $lines = booking_stock_lines($tenantId, $id);
        $hired = db_rows('SELECT item_name, quantity, provider_name, provider_phone FROM outsourced_items WHERE booking_id = ? AND tenant_id = ? ORDER BY id', [$id, $tenantId]);
        $services = db_rows('SELECT s.service_name, bs.quantity FROM booking_services bs INNER JOIN services s ON s.id = bs.service_id AND s.tenant_id = bs.tenant_id WHERE bs.booking_id = ? AND bs.tenant_id = ? ORDER BY bs.id', [$id, $tenantId]);
        $team = db_rows('SELECT bw.id, bw.duty, bw.dispatch_at, bw.handover_return_at, u.full_name, u.phone FROM booking_workers bw INNER JOIN tenant_users u ON u.id = bw.worker_user_id AND u.tenant_id = bw.tenant_id WHERE bw.booking_id = ? AND bw.tenant_id = ? ORDER BY bw.id', [$id, $tenantId]);
        $out = in_array($job['status'], booking_out_statuses(), true); ?>
    <article class="card dispatch-job">
        <div class="page-actions">
            <div>
                <h3><?php echo e($job['customer_name']); ?><?php if ((string) $job['event_location'] !== ''): ?>, <?php echo e($job['event_location']); ?><?php endif; ?></h3>
                <p class="muted"><?php echo e(implode(', ', array_filter([$job['booking_ref'], $job['event_type'], $job['customer_phone'], $job['return_date'] ? 'back by ' . date('j M', strtotime($job['return_date'])) : '']))); ?></p>
            </div>
            <?php if ($job['status'] === 'confirmed' && can('bookings.edit')): ?>
            <form class="no-print" method="post" action="<?php echo e(app_url('actions/dispatch_booking.php')); ?>"><?php echo csrf_input(); ?><input type="hidden" name="booking_id" value="<?php echo $id; ?>"><button class="btn btn-primary" type="submit">Send out</button></form>
            <?php else: ?><span class="status"><?php echo $job['status'] === 'draft' ? 'Draft, not confirmed yet' : e(ucfirst(str_replace('_', ' ', $job['status']))); ?></span><?php endif; ?>
        </div>
        <div class="money-columns">
            <section>
                <h4>To load</h4>
                <ul class="ledger">
                    <?php foreach ($lines as $line): ?><li><div><?php echo e($line['item_name']); ?></div><b><?php echo (int) $line['quantity']; ?></b></li><?php endforeach; ?>
                    <?php foreach ($hired as $item): ?><li><div><?php echo e($item['item_name']); ?><span>, collect from <?php echo e(implode(', ', array_filter([$item['provider_name'], $item['provider_phone']]))); ?></span></div><b><?php echo (int) $item['quantity']; ?></b></li><?php endforeach; ?>
                    <?php foreach ($services as $service): ?><li><div><?php echo e($service['service_name']); ?><span>, service</span></div><b><?php echo (int) $service['quantity']; ?></b></li><?php endforeach; ?>
                    <?php if (!$lines && !$hired && !$services): ?><li><span>Nothing added to this booking.</span></li><?php endif; ?>
                </ul>
            </section>
            <section>
                <h4>Team</h4>
                <ul class="ledger">
                    <?php foreach ($team as $member): ?>
                    <li>
                        <div><?php echo e($member['full_name']); ?><span><?php echo e(implode('', array_map(function ($part) { return ', ' . $part; }, array_filter([$member['duty'], $member['phone']])))); ?></span></div>
                        <?php if ($member['handover_return_at']): ?><span>Back <?php echo e(date('j M, H:i', strtotime($member['handover_return_at']))); ?></span>
                        <?php elseif ($member['dispatch_at'] && can('bookings.assign')): ?>
                        <form method="post" action="<?php echo e(app_url('actions/worker_back.php')); ?>"><?php echo csrf_input(); ?><input type="hidden" name="assignment_id" value="<?php echo (int) $member['id']; ?>"><span>Left <?php echo e(date('j M, H:i', strtotime($member['dispatch_at']))); ?></span> <button class="btn btn-ghost btn-small no-print" type="submit" aria-label="Mark <?php echo e($member['full_name']); ?> as back">Back</button></form>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                    <?php if (!$team): ?><li><span>Nobody assigned yet.</span></li><?php endif; ?>
                </ul>
                <?php if (can('bookings.assign') && $job['status'] !== 'completed'): ?><p class="no-print"><a href="<?php echo e(app_url('modules/workers/index.php')); ?>">Change the team</a></p><?php endif; ?>
            </section>
        </div>
        <?php if (trim((string) $job['notes']) !== ''): ?><p style="white-space:pre-line;"><?php echo e(trim((string) $job['notes'])); ?></p><?php endif; ?>
        <?php if ($out): ?><p class="no-print" style="margin-bottom:0;"><a href="<?php echo e(app_url('modules/returns/index.php?booking=' . $id)); ?>">Record what came back</a></p><?php endif; ?>
    </article>
    <?php endforeach; ?>
    <?php
};

include __DIR__ . '/../../templates/module_page.php';
