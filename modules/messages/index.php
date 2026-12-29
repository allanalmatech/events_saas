<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();

$pageTitle = 'Messages';
$moduleKey = 'messages';
$modulePermission = 'messages.view';
$moduleDescription = 'Conversations with other businesses.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $open = (int) get_str('with', '0');
    $contacts = array_column(contactable_tenants($tenantId), 'business_name', 'id');
    $messages = db_rows(
        'SELECT from_tenant_id, subject, message, created_at, read_at FROM
            (SELECT * FROM tenant_messages WHERE (from_tenant_id = ? AND to_tenant_id = ?) OR (from_tenant_id = ? AND to_tenant_id = ?) ORDER BY id DESC LIMIT 200) recent ORDER BY id',
        [$tenantId, $open, $open, $tenantId]
    );
    // Only someone already in touch, or open to messages, can be named here.
    if ($open === $tenantId || (!$messages && !isset($contacts[$open]))) {
        $open = 0;
        $messages = [];
    }
    if ($open) {
        db_run('UPDATE tenant_messages SET is_read = 1, read_at = NOW() WHERE to_tenant_id = ? AND from_tenant_id = ? AND is_read = 0', [$tenantId, $open]);
    }
    $talks = db_rows(
        'SELECT x.partner_id, ' . PARTNER_NAME_SQL . ' AS name, x.unread, m.message, m.created_at, m.from_tenant_id
         FROM (SELECT IF(from_tenant_id = ?, to_tenant_id, from_tenant_id) AS partner_id, MAX(id) AS last_id, SUM(to_tenant_id = ? AND is_read = 0) AS unread
               FROM tenant_messages WHERE from_tenant_id = ? OR to_tenant_id = ? GROUP BY partner_id) x
         INNER JOIN tenant_messages m ON m.id = x.last_id
         INNER JOIN tenants t ON t.id = x.partner_id LEFT JOIN marketplace_profiles mp ON mp.tenant_id = t.id
         ORDER BY x.last_id DESC LIMIT 200',
        [$tenantId, $tenantId, $tenantId, $tenantId]
    );
    $new = array_diff_key($contacts, array_column($talks, null, 'partner_id'));
    $page = app_url('modules/messages/index.php');
    ?>
    <div class="chat<?php echo $open ? ' has-open' : ''; ?>">
    <section class="card chat-people">
        <h2 style="margin-top:0;">Conversations</h2>
        <ul class="chat-list">
        <?php foreach ($talks as $talk): ?>
            <li><a href="<?php echo e($page . '?with=' . (int) $talk['partner_id']); ?>"<?php echo (int) $talk['partner_id'] === $open ? ' aria-current="true"' : ''; ?>>
                <strong><?php echo e($talk['name']); ?></strong><?php if ((int) $talk['unread'] > 0): ?> <span class="status" style="display:inline-block;"><?php echo (int) $talk['unread']; ?> new</span><?php endif; ?>
                <span class="muted"><?php echo e(((int) $talk['from_tenant_id'] === $tenantId ? 'You: ' : '') . text_limit($talk['message'], 60)); ?></span>
            </a></li>
        <?php endforeach; ?>
        </ul>
        <?php if (!$talks): ?><p class="muted">No conversations yet.</p><?php endif; ?>
        <?php if ($new && can('messages.message')): ?>
        <form method="get" action="<?php echo e($page); ?>">
            <div class="field"><label>Start a new one</label><select name="with"><?php foreach ($new as $id => $name): ?><option value="<?php echo (int) $id; ?>"><?php echo e($name); ?></option><?php endforeach; ?></select></div>
            <button class="btn btn-ghost" type="submit">Write to them</button>
        </form>
        <?php elseif (!$contacts): ?><p class="muted" style="margin-bottom:0;">Businesses appear here once they make their marketplace profile public.</p><?php endif; ?>
    </section>
    <section class="card">
        <?php if (!$open): ?><p class="muted" style="margin:0;">Choose a conversation to read it.</p>
        <?php else: ?>
        <h2 style="margin-top:0;"><?php echo e(partner_name($open)); ?></h2>
        <ol class="chat-messages">
        <?php foreach ($messages as $message): $ours = (int) $message['from_tenant_id'] === $tenantId; ?>
            <li<?php echo $ours ? ' class="ours"' : ''; ?>>
                <span class="visually-hidden"><?php echo $ours ? 'You wrote' : 'They wrote'; ?></span>
                <?php if ((string) $message['subject'] !== ''): ?><strong><?php echo e($message['subject']); ?></strong><?php endif; ?>
                <p><?php echo nl2br(e($message['message'])); ?></p>
                <span class="muted"><?php echo e(date('j M Y, H:i', strtotime($message['created_at']))); ?><?php echo $ours && $message['read_at'] ? ', read' : ''; ?></span>
            </li>
        <?php endforeach; ?>
        </ol>
        <?php if (!isset($contacts[$open])): ?><p class="muted">This business is no longer open to messages.</p>
        <?php elseif (can('messages.message')): ?>
        <form method="post" action="<?php echo e(app_url('actions/send_message.php')); ?>">
            <?php echo csrf_input(); ?>
            <input type="hidden" name="to_tenant_id" value="<?php echo $open; ?>">
            <div class="field"><label>Your message</label><textarea name="message" maxlength="4000" required></textarea></div>
            <button class="btn btn-primary" type="submit">Send</button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
    </section>
    </div>
    <?php
};

include __DIR__ . '/../../templates/module_page.php';
