<?php
require_once __DIR__ . '/../../includes/functions.php';

$pageTitle = 'Customers';
$moduleKey = 'customers';
$modulePermission = 'customers.view';
$moduleDescription = 'Track customer profiles, booking history, balances, and payment behavior.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $rows = [];
    $q = get_str('q');
    $status = get_str('status');
    $seesBooks = auth_role() === 'tenant_user' && can('books.view');

    if ($tenantId > 0 && ($mysqli = db_try())) {
        $sql = 'SELECT customers.id, full_name, phone, email, address, notes, status, customers.created_at,
            (SELECT COUNT(*) FROM bookings b WHERE b.customer_id = customers.id AND b.tenant_id = customers.tenant_id AND b.status <> "cancelled") AS bookings,
            (SELECT COALESCE(SUM(i.balance_amount), 0) FROM invoices i WHERE i.customer_id = customers.id AND i.tenant_id = customers.tenant_id AND i.invoice_status = "finalized") AS owes
            FROM customers WHERE tenant_id = ?';
        $types = 'i';
        $params = [$tenantId];

        if ($q !== '') {
            $sql .= ' AND (full_name LIKE ? OR phone LIKE ? OR email LIKE ?)';
            $like = '%' . $q . '%';
            $types .= 'sss';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if (in_array($status, ['active', 'inactive'], true)) {
            $sql .= ' AND status = ?';
            $types .= 's';
            $params[] = $status;
        }
        $sql .= ' ORDER BY id DESC LIMIT 60';

        $stmt = $mysqli->prepare($sql);
        if ($stmt) {
            $bind = [$types];
            foreach ($params as $k => $val) {
                $bind[] = &$params[$k];
            }
            call_user_func_array([$stmt, 'bind_param'], $bind);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        }
    }
    ?>
    <style>
        .toolbar { display:flex; flex-wrap:wrap; gap:10px; margin-bottom:12px; align-items:end; }
        .toolbar .field { margin:0; min-width:200px; }
    </style>

    <section class="card">
        <div class="toolbar">
            <form method="get" action="<?php echo e(app_url('modules/customers/index.php')); ?>" class="toolbar" style="flex:1;">
                <div class="field"><label>Search</label><input name="q" value="<?php echo e($q); ?>" placeholder="name, phone, email"></div>
                <div class="field"><label>Status</label><select name="status"><option value="">All</option><option value="active" <?php echo $status === 'active' ? 'selected' : ''; ?>>Active</option><option value="inactive" <?php echo $status === 'inactive' ? 'selected' : ''; ?>>Inactive</option></select></div>
                <button class="btn btn-ghost" type="submit">Filter</button>
            </form>
            <button class="btn btn-primary" type="button" data-modal-open="add-customer-modal">+ Customer</button>
        </div>

        <table class="table table-cards">
            <thead><tr><th>Name</th><th>Phone</th><th>Email</th><th>Status</th><th>Bookings</th><?php if ($seesBooks): ?><th class="num">Owes you</th><?php endif; ?><th>Added</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td data-label="Name"><?php echo e($row['full_name']); ?></td>
                    <td data-label="Phone"><?php echo e($row['phone']); ?></td>
                    <td data-label="Email"><?php echo e($row['email']); ?></td>
                    <td data-label="Status"><?php echo e(ucfirst($row['status'])); ?></td>
                    <td data-label="Bookings"><span><?php echo (int) $row['bookings']; ?><?php if ((int) $row['bookings'] > 1): ?> <span class="status">Repeat</span><?php endif; ?></span></td>
                    <?php if ($seesBooks): ?><td data-label="Owes you" class="num"><?php echo money($row['owes']); ?></td><?php endif; ?>
                    <td data-label="Added"><?php echo e(substr((string) $row['created_at'], 0, 10)); ?></td>
                    <td data-label=""><div class="actions-cell">
                        <?php if (can('customers.edit')): ?><button class="btn btn-ghost btn-small" type="button" data-modal-open="edit-customer-<?php echo (int) $row['id']; ?>">Edit</button><?php endif; ?>
                        <?php if ($seesBooks): ?><a class="btn btn-ghost btn-small" href="<?php echo e(app_url('modules/books/statement.php?customer=' . (int) $row['id'])); ?>" target="_blank" rel="noopener">Statement</a><?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="8" class="muted empty">No customers found.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>

    <div class="modal-backdrop" id="add-customer-modal">
        <div class="card modal-card">
            <div class="modal-header"><h2 style="margin:0;">Add Customer</h2><button class="btn btn-ghost" type="button" data-modal-close>Close</button></div>
            <form method="post" action="<?php echo e(app_url('actions/save_customer.php')); ?>">
                <?php echo csrf_input(); ?>
                <div class="field"><label>Full Name</label><input name="full_name" required></div>
                <div class="field"><label>Phone</label><input name="phone" required></div>
                <div class="field"><label>Email</label><input type="email" name="email"></div>
                <div class="field"><label>Address</label><textarea name="address"></textarea></div>
                <div class="field"><label>Notes</label><textarea name="notes"></textarea></div>
                <button class="btn btn-primary" type="submit">Save Customer</button>
            </form>
        </div>
    </div>

    <?php if (can('customers.edit')): foreach ($rows as $row): ?>
    <div class="modal-backdrop" id="edit-customer-<?php echo (int) $row['id']; ?>">
        <div class="card modal-card">
            <div class="modal-header"><h2>Edit <?php echo e($row['full_name']); ?></h2><button class="btn btn-ghost" type="button" data-modal-close>Close</button></div>
            <form method="post" action="<?php echo e(app_url('actions/update_customer.php')); ?>">
                <?php echo csrf_input(); ?>
                <input type="hidden" name="customer_id" value="<?php echo (int) $row['id']; ?>">
                <div class="field"><label>Full Name</label><input name="full_name" maxlength="150" value="<?php echo e($row['full_name']); ?>" required></div>
                <div class="field"><label>Phone</label><input name="phone" maxlength="50" value="<?php echo e($row['phone']); ?>" required></div>
                <div class="field"><label>Email</label><input type="email" name="email" maxlength="150" value="<?php echo e($row['email']); ?>"></div>
                <div class="field"><label>Address</label><textarea name="address"><?php echo e($row['address']); ?></textarea></div>
                <div class="field"><label>Notes</label><textarea name="notes"><?php echo e($row['notes']); ?></textarea></div>
                <div class="field"><label>Status</label><select name="status"><option value="active">Active</option><option value="inactive"<?php echo $row['status'] === 'inactive' ? ' selected' : ''; ?>>Inactive</option></select></div>
                <button class="btn btn-primary" type="submit">Save changes</button>
            </form>
        </div>
    </div>
    <?php endforeach; endif; ?>
    <?php
};

include __DIR__ . '/../../templates/module_page.php';
