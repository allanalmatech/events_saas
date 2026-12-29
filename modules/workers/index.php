<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();

$pageTitle = 'Workers';
$moduleKey = 'workers';
$modulePermission = 'bookings.assign';
$moduleDescription = 'Choose who works each event, and settle anything that went wrong.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $today = date('Y-m-d');
    $until = date('Y-m-d', strtotime('+30 days'));
    $jobs = db_rows(
        'SELECT b.id, b.booking_ref, b.event_date, b.event_type, b.event_location, b.status, c.full_name AS customer_name
         FROM bookings b INNER JOIN customers c ON c.id = b.customer_id AND c.tenant_id = b.tenant_id
         WHERE b.tenant_id = ? AND (b.status IN ("in_progress", "awaiting_return", "partially_returned") OR (b.status IN ("draft", "confirmed") AND b.event_date BETWEEN ? AND ?))
         ORDER BY b.event_date, b.id LIMIT 60',
        [$tenantId, $today, $until]
    );
    $workers = db_rows('SELECT id, full_name, job_title FROM tenant_users WHERE tenant_id = ? AND account_status = "active" ORDER BY full_name', [$tenantId]);
    $teams = [];
    foreach (db_rows('SELECT bw.id, bw.booking_id, bw.worker_user_id, bw.duty, bw.dispatch_at, bw.handover_return_at, u.full_name FROM booking_workers bw INNER JOIN tenant_users u ON u.id = bw.worker_user_id AND u.tenant_id = bw.tenant_id WHERE bw.tenant_id = ? ORDER BY bw.id DESC LIMIT 1000', [$tenantId]) as $row) {
        $teams[(int) $row['booking_id']][] = $row;
    }
    $issues = db_rows(
        'SELECT a.*, b.booking_ref, u.full_name FROM worker_accountability a
         INNER JOIN bookings b ON b.id = a.booking_id AND b.tenant_id = a.tenant_id
         INNER JOIN tenant_users u ON u.id = a.worker_user_id AND u.tenant_id = a.tenant_id
         WHERE a.tenant_id = ? ORDER BY a.resolved, a.id DESC LIMIT 60',
        [$tenantId]
    );
    $bookings = db_rows('SELECT b.id, b.booking_ref, b.event_date, c.full_name AS customer_name FROM bookings b INNER JOIN customers c ON c.id = b.customer_id AND c.tenant_id = b.tenant_id WHERE b.tenant_id = ? ORDER BY b.id DESC LIMIT 100', [$tenantId]);
    $kinds = ['missing' => 'Missing items', 'damaged' => 'Damaged items', 'shortage' => 'Money short'];
    ?>
    <section class="card" style="margin-bottom:14px;">
        <div class="page-actions"><h2>Teams for the next 30 days</h2><a class="btn btn-ghost" href="<?php echo e(app_url('modules/dispatch/index.php')); ?>">Open the dispatch list</a></div>
        <?php if (!$jobs): ?><p class="muted" style="margin-bottom:0;">No events in the next 30 days.</p><?php endif; ?>
        <?php foreach ($jobs as $job):
            $team = array_reverse($teams[(int) $job['id']] ?? []);
            $busy = workers_busy($tenantId, (string) $job['event_date'], (string) $job['event_date'], (int) $job['id']);
            $onTeam = array_map('intval', array_column($team, 'worker_user_id')); ?>
            <article class="team-job">
                <h3><?php echo e(date('D j M', strtotime($job['event_date']))); ?>, <?php echo e($job['customer_name']); ?></h3>
                <p class="muted"><?php echo e(implode(', ', array_filter([$job['booking_ref'], $job['event_type'], $job['event_location'], ucfirst(str_replace('_', ' ', $job['status']))]))); ?></p>
                <?php if ($team): ?>
                <ul class="ledger">
                    <?php foreach ($team as $member): ?>
                    <li>
                        <div><?php echo e($member['full_name']); ?><?php if ((string) $member['duty'] !== ''): ?><span>, <?php echo e($member['duty']); ?></span><?php endif; ?>
                            <?php if (isset($busy[(int) $member['worker_user_id']])): ?><br><span class="late">Also on <?php echo e(implode(', ', $busy[(int) $member['worker_user_id']])); ?> that day</span><?php endif; ?></div>
                        <?php if ($member['dispatch_at'] === null): ?>
                        <form method="post" action="<?php echo e(app_url('actions/assign_worker.php')); ?>"><?php echo csrf_input(); ?><input type="hidden" name="remove" value="<?php echo (int) $member['id']; ?>"><button class="btn btn-ghost btn-small" type="submit" aria-label="Remove <?php echo e($member['full_name']); ?>">Remove</button></form>
                        <?php else: ?>
                        <span><?php echo $member['handover_return_at'] ? 'Back ' . e(date('j M, H:i', strtotime($member['handover_return_at']))) : 'Left ' . e(date('j M, H:i', strtotime($member['dispatch_at']))); ?></span>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php else: ?><p>Nobody assigned yet.</p><?php endif; ?>
                <?php if (count($onTeam) < count($workers)): ?>
                <form class="filters" method="post" action="<?php echo e(app_url('actions/assign_worker.php')); ?>">
                    <?php echo csrf_input(); ?>
                    <input type="hidden" name="booking_id" value="<?php echo (int) $job['id']; ?>">
                    <div class="field"><label>Add a worker</label><select name="worker_user_id" required><option value="">Choose</option>
                        <?php foreach ($workers as $worker): if (in_array((int) $worker['id'], $onTeam, true)) { continue; } $on = $busy[(int) $worker['id']] ?? []; ?>
                        <option value="<?php echo (int) $worker['id']; ?>"><?php echo e($worker['full_name'] . ((string) $worker['job_title'] !== '' ? ', ' . $worker['job_title'] : '') . ($on ? ' (busy: ' . implode(', ', $on) . ')' : '')); ?></option>
                        <?php endforeach; ?>
                    </select></div>
                    <div class="field"><label>Duty (optional)</label><input name="duty" maxlength="80" placeholder="Driver, setup, serving"></div>
                    <button class="btn btn-ghost" type="submit">Add</button>
                </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        <p class="muted" style="margin-bottom:0;">Workers come from your <a href="<?php echo e(app_url('modules/users/index.php')); ?>">Users</a> list.</p>
    </section>

    <section class="card">
        <div class="page-actions"><h2>Worker issues</h2><button class="btn btn-primary" type="button" data-modal-open="issue-dialog">Record an issue</button></div>
        <table class="table table-cards">
            <thead><tr><th>Date</th><th>Worker</th><th>Booking</th><th>Issue</th><th class="num">Quantity</th><th class="num">Charge</th><th>Status</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($issues as $issue): ?>
                <tr>
                    <td data-label="Date"><?php echo e(substr((string) $issue['created_at'], 0, 10)); ?></td>
                    <td data-label="Worker"><?php echo e($issue['full_name']); ?></td>
                    <td data-label="Booking"><?php echo e($issue['booking_ref']); ?></td>
                    <td data-label="Issue"><span><?php echo e($kinds[$issue['issue_type']] ?? $issue['issue_type']); ?><?php if ((string) $issue['notes'] !== ''): ?><br><span class="muted"><?php echo e($issue['notes']); ?></span><?php endif; ?></span></td>
                    <td data-label="Quantity" class="num"><?php echo (int) $issue['quantity']; ?></td>
                    <td data-label="Charge" class="num"><?php echo money($issue['charge_amount']); ?></td>
                    <td data-label="Status"><?php if ((int) $issue['resolved']): ?><span><?php echo 'Closed'; ?><?php if ((string) $issue['resolution'] !== ''): ?><br><span class="muted"><?php echo e($issue['resolution']); ?></span><?php endif; ?></span><?php else: ?><span class="status">Open</span><?php endif; ?></td>
                    <td data-label=""><?php if (!(int) $issue['resolved']): ?><button class="btn btn-ghost btn-small" type="button" data-modal-open="void-dialog" data-void-id="<?php echo (int) $issue['id']; ?>" data-void-name="<?php echo e($issue['full_name'] . ', ' . $issue['booking_ref'] . ': ' . ($kinds[$issue['issue_type']] ?? $issue['issue_type'])); ?>">Close</button><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$issues): ?><tr><td colspan="8" class="muted empty">No issues recorded.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>

    <div class="modal-backdrop" id="issue-dialog">
        <div class="card modal-card">
            <div class="modal-header"><h2>Record an issue</h2><button class="btn btn-ghost" type="button" data-modal-close>Close</button></div>
            <form method="post" action="<?php echo e(app_url('actions/add_worker_accountability.php')); ?>">
                <?php echo csrf_input(); ?>
                <div class="field"><label>Booking</label><select name="booking_id" required><?php foreach ($bookings as $booking): ?><option value="<?php echo (int) $booking['id']; ?>"><?php echo e($booking['customer_name'] . ', ' . $booking['event_date'] . ', ' . $booking['booking_ref']); ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>Worker</label><select name="worker_user_id" required><?php foreach ($workers as $worker): ?><option value="<?php echo (int) $worker['id']; ?>"><?php echo e($worker['full_name']); ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>What happened</label><select name="issue_type"><?php foreach ($kinds as $key => $label): ?><option value="<?php echo e($key); ?>"><?php echo e($label); ?></option><?php endforeach; ?></select></div>
                <div class="form-pair">
                    <div class="field"><label>Quantity</label><input type="number" min="1" name="quantity" value="1"></div>
                    <div class="field"><label>Charge to the worker</label><input type="number" step="0.01" min="0" name="charge_amount" value="0"></div>
                </div>
                <div class="field"><label>Notes (optional)</label><textarea name="notes"></textarea></div>
                <button class="btn btn-primary" type="submit">Save issue</button>
            </form>
        </div>
    </div>
    <?php
    $voidAction = 'actions/resolve_accountability.php';
    $voidField = 'issue_id';
    $voidTitle = 'Close issue';
    $voidText = 'It stays on record with your note.';
    $voidLabel = 'How was it settled?';
    $voidExample = 'paid back from wages';
    include __DIR__ . '/../../templates/void_dialog.php';
};

include __DIR__ . '/../../templates/module_page.php';
