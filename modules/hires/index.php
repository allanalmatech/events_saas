<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();

$pageTitle = 'Hire requests';
$moduleKey = 'hires';
$modulePermission = 'bookings.view';
$moduleDescription = 'What you ask other businesses for, and what they ask you for.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $groups = ['Waiting for you' => [], 'Waiting for them' => [], 'Agreed' => [], 'Closed' => []];
    foreach (hire_requests($tenantId) as $request) {
        if ($request['status'] === 'open' && !$request['past']) {
            $groups[$request['my_turn'] ? 'Waiting for you' : 'Waiting for them'][] = $request;
        } else {
            $groups[$request['status'] === 'accepted' ? 'Agreed' : 'Closed'][] = $request;
        }
    }
    $rated = array_column(db_rows('SELECT request_id FROM hire_ratings WHERE from_tenant_id = ?', [$tenantId]), 'request_id', 'request_id');
    $mine = hire_ratings([$tenantId])[$tenantId] ?? null;
    ?>
    <div class="page-actions">
        <p class="muted" style="margin:0;">How others rate you: <?php echo e(rating_words($mine)); ?></p>
        <?php if (can('bookings.create')): ?><a class="btn btn-primary" href="<?php echo e(app_url('modules/hires/ask.php')); ?>">Ask another business</a><?php endif; ?>
    </div>
    <?php if (!array_filter($groups)): ?><section class="card"><p class="muted" style="margin:0;">No requests yet. When you run short of chairs, tents or hands, ask a business on the marketplace for them. Requests from others appear here too.</p></section><?php endif; ?>
    <?php foreach ($groups as $title => $requests): if (!$requests) { continue; } ?>
    <section class="card" style="margin-bottom:14px;">
        <h2 style="margin-top:0;"><?php echo e($title); ?></h2>
        <table class="table table-cards">
            <thead><tr><th>Business</th><th>What</th><th>Days</th><th class="num">Price</th><th>Status</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($requests as $request): $lines = hire_lines((int) $request['id']); $total = hire_total($lines); ?>
                <tr>
                    <td data-label="Business"><div><?php echo e($request['partner']); ?><br><span class="muted"><?php echo $request['asked'] ? 'You asked them' : 'They asked you'; ?></span></div></td>
                    <td data-label="What"><?php echo e($lines[0]['quantity'] . ' × ' . $lines[0]['description']); ?><?php if (count($lines) > 1): ?> and <?php echo count($lines) - 1; ?> more<?php endif; ?></td>
                    <td data-label="Days"><?php echo e(hire_days($request)); ?></td>
                    <td data-label="Price" class="num"><?php echo $total === null ? 'Not set' : e(money($total)); ?></td>
                    <td data-label="Status"><span class="status"><?php echo e(hire_status_label($request)); ?></span></td>
                    <td data-label=""><a class="btn btn-ghost btn-small" href="<?php echo e(app_url('modules/hires/view.php?id=' . (int) $request['id'])); ?>"><?php echo $request['my_turn'] && !$request['past'] ? 'Answer' : ($request['status'] === 'accepted' && $request['past'] && !isset($rated[$request['id']]) ? 'Rate' : 'Open'); ?><span class="visually-hidden"> the request with <?php echo e($request['partner']); ?></span></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php endforeach;
};

include __DIR__ . '/../../templates/module_page.php';
