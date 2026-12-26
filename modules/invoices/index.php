<?php
require_once __DIR__ . '/../../includes/functions.php';

$pageTitle = 'Invoices';
$moduleKey = 'invoices';
$modulePermission = 'invoices.view';
$moduleDescription = 'Draft an invoice, issue it when it is ready, and record payments as they arrive.';

require_tenant_user();

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $customers = [];
    $bookings = [];
    $items = [];
    $services = [];
    $rows = [];
    $drafts = [];
    $taxPercent = 0.0;
    $q = get_str('q');
    $status = get_str('status');

    if ($tenantId > 0 && ($mysqli = db_try())) {
        $c = $mysqli->prepare('SELECT id, full_name FROM customers WHERE tenant_id = ? ORDER BY full_name');
        $c->bind_param('i', $tenantId);
        $c->execute();
        $customers = $c->get_result()->fetch_all(MYSQLI_ASSOC);
        $c->close();

        $b = $mysqli->prepare('SELECT id, booking_ref FROM bookings WHERE tenant_id = ? AND status <> "cancelled" ORDER BY id DESC LIMIT 200');
        $b->bind_param('i', $tenantId);
        $b->execute();
        $bookings = $b->get_result()->fetch_all(MYSQLI_ASSOC);
        $b->close();

        $it = $mysqli->prepare('SELECT id, item_name FROM items WHERE tenant_id = ? ORDER BY item_name');
        $it->bind_param('i', $tenantId);
        $it->execute();
        $items = $it->get_result()->fetch_all(MYSQLI_ASSOC);
        $it->close();

        $sv = $mysqli->prepare('SELECT id, service_name, price FROM services WHERE tenant_id = ? ORDER BY service_name');
        $sv->bind_param('i', $tenantId);
        $sv->execute();
        $services = $sv->get_result()->fetch_all(MYSQLI_ASSOC);
        $sv->close();

        $like = '%' . $q . '%';
        $filters = [
            'draft' => ' AND i.invoice_status = "draft"',
            'unpaid' => ' AND i.invoice_status = "finalized" AND i.balance_amount > 0',
            'overdue' => ' AND i.invoice_status = "finalized" AND i.balance_amount > 0 AND i.due_date < "' . date('Y-m-d') . '"',
            'paid' => ' AND i.invoice_status = "finalized" AND i.balance_amount <= 0',
            'cancelled' => ' AND i.invoice_status = "void"',
        ];
        $rows = db_rows(
            'SELECT i.*, c.full_name, b.booking_ref FROM invoices i
             INNER JOIN customers c ON c.id = i.customer_id AND c.tenant_id = i.tenant_id
             LEFT JOIN bookings b ON b.id = i.booking_id AND b.tenant_id = i.tenant_id
             WHERE i.tenant_id = ? AND (i.invoice_no LIKE ? OR c.full_name LIKE ? OR b.booking_ref LIKE ? OR ? = "")' . ($filters[$status] ?? '') . '
             ORDER BY i.id DESC LIMIT 100',
            [$tenantId, $like, $like, $like, $q]
        );
        $drafts = [];
        foreach ($rows as $row) {
            if ($row['invoice_status'] === 'draft') {
                $drafts[(int) $row['id']] = [
                    'invoice_no' => $row['invoice_no'], 'customer_id' => $row['customer_id'], 'booking_id' => (int) $row['booking_id'], 'issue_date' => $row['issue_date'],
                    'due_date' => (string) $row['due_date'], 'tax_amount' => (float) $row['tax_amount'], 'terms' => (string) $row['terms'],
                    'lines' => db_rows('SELECT line_type, reference_id, line_description, quantity, rate FROM invoice_items WHERE invoice_id = ? AND tenant_id = ? ORDER BY id', [(int) $row['id'], $tenantId]),
                ];
            }
        }
        $taxPercent = (float) db_value('SELECT default_tax_percent FROM tenant_settings WHERE tenant_id = ?', [$tenantId]);
    }
    ?>
    <style>
        .line-item { border:1px solid var(--outline); border-radius:10px; padding:10px; margin-bottom:10px; background:var(--surface-soft); }
        .line-item-grid { display:grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap:10px; }
        .line-item-remove { margin-top:8px; }
        .customer-picker-row { display:grid; grid-template-columns: 1fr auto; gap:8px; align-items:end; }
        .customer-picker-row .btn { padding-left:12px; padding-right:12px; }
        @media (max-width: 760px) { .line-item-grid { grid-template-columns: 1fr; } }
    </style>

    <section class="card">
        <div class="page-actions">
            <form method="get" class="filters">
                <div class="field"><label>Find an invoice</label><input name="q" value="<?php echo e($q); ?>" placeholder="Number, customer or booking"></div>
                <div class="field"><label>Show</label><select name="status"><option value="">All invoices</option><?php foreach (['draft' => 'Drafts', 'unpaid' => 'Unpaid', 'overdue' => 'Overdue', 'paid' => 'Paid', 'cancelled' => 'Cancelled'] as $key => $label): ?><option value="<?php echo $key; ?>"<?php echo $status === $key ? ' selected' : ''; ?>><?php echo $label; ?></option><?php endforeach; ?></select></div>
                <button class="btn btn-ghost" type="submit">Show</button>
            </form>
            <?php if (can('invoices.create')): ?><button class="btn btn-primary" type="button" data-modal-open="add-invoice-modal" data-new-invoice>New invoice</button><?php endif; ?>
        </div>

        <table class="table table-cards">
            <thead><tr><th>Number</th><th>Customer</th><th>Due</th><th class="num">Total</th><th class="num">Paid</th><th class="num">Balance</th><th>Status</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): $id = (int) $row['id']; $label = invoice_status_label($row); ?>
                <tr<?php echo $row['invoice_status'] === 'void' ? ' class="is-void"' : ''; ?>>
                    <td data-label="Number"><span><?php echo e($row['invoice_no']); ?><?php if ($row['booking_ref']): ?><br><span class="muted"><?php echo e($row['booking_ref']); ?></span><?php endif; ?></span></td>
                    <td data-label="Customer"><?php echo e($row['full_name']); ?></td>
                    <td data-label="Due"><?php echo e($row['due_date'] ?? 'No date'); ?></td>
                    <td data-label="Total" class="num"><?php echo money($row['total_amount']); ?></td>
                    <td data-label="Paid" class="num"><?php echo money($row['amount_paid']); ?></td>
                    <td data-label="Balance" class="num"><?php echo money($row['balance_amount']); ?></td>
                    <td data-label="Status"><span class="status status-<?php echo e(strtolower(str_replace(' ', '-', $label))); ?>"<?php echo $row['void_reason'] ? ' title="' . e($row['void_reason']) . '"' : ''; ?>><?php echo e($label); ?></span></td>
                    <td data-label=""><div class="actions-cell">
                        <?php if (can('invoices.print')): ?><a class="btn btn-ghost btn-small" href="<?php echo e(app_url('modules/invoices/print.php?id=' . $id)); ?>" target="_blank" rel="noopener">View</a><?php endif; ?>
                        <?php if ($row['invoice_status'] === 'draft' && can('invoices.edit')): ?>
                            <button class="btn btn-ghost btn-small" type="button" data-modal-open="add-invoice-modal" data-edit-invoice="<?php echo $id; ?>">Edit</button>
                            <form method="post" action="<?php echo e(app_url('actions/set_invoice_status.php')); ?>"><?php echo csrf_input(); ?><input type="hidden" name="invoice_id" value="<?php echo $id; ?>"><input type="hidden" name="status" value="finalized"><button class="btn btn-ghost btn-small" type="submit" data-confirm="Issue <?php echo e($row['invoice_no']); ?>? It can no longer be edited after this.">Issue</button></form>
                        <?php endif; ?>
                        <?php if ($row['invoice_status'] === 'finalized' && (float) $row['balance_amount'] > 0 && can('payments.create')): ?><button class="btn btn-ghost btn-small" type="button" data-modal-open="payment-dialog" data-pay-invoice="<?php echo $id; ?>">Record payment</button><?php endif; ?>
                        <?php if ($row['invoice_status'] !== 'void' && (float) $row['amount_paid'] <= 0 && can('invoices.delete')): ?><button class="btn btn-ghost btn-small" type="button" data-modal-open="void-dialog" data-void-id="<?php echo $id; ?>" data-void-name="<?php echo e($row['invoice_no'] . ' for ' . $row['full_name'] . ', ' . money($row['total_amount'])); ?>">Cancel</button><?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="8" class="muted empty"><?php echo $q !== '' || $status !== '' ? 'No invoice matches.' : 'No invoices yet.'; ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>

    <div class="modal-backdrop" id="add-invoice-modal">
        <div class="card modal-card">
            <div class="modal-header"><h2 id="invoice-dialog-title">New invoice</h2><button class="btn btn-ghost" type="button" data-modal-close>Close</button></div>
            <form method="post" action="<?php echo e(app_url('actions/save_invoice.php')); ?>" id="invoice-form">
                <?php echo csrf_input(); ?>
                <input type="hidden" name="invoice_id" value="0">
                <div class="field">
                    <label>Customer</label>
                    <div class="customer-picker-row">
                        <div>
                            <input id="invoice-customer-search" aria-label="Find a customer by name" list="invoice-customer-suggestions" placeholder="Type customer name (e.g. Buffer)">
                            <datalist id="invoice-customer-suggestions">
                                <?php foreach ($customers as $customer): ?><option value="<?php echo e($customer['full_name']); ?>"></option><?php endforeach; ?>
                            </datalist>
                            <select name="customer_id" id="invoice-customer-select" aria-label="Customer" style="margin-top:8px;"><?php foreach ($customers as $customer): ?><option value="<?php echo (int) $customer['id']; ?>"><?php echo e($customer['full_name']); ?></option><?php endforeach; ?></select>
                        </div>
                        <button class="btn btn-ghost" type="button" data-modal-open="add-customer-inline-modal" title="Add customer now">+</button>
                    </div>
                </div>
                <div class="field"><label>Booking (optional)</label><select name="booking_id"><option value="0">- None -</option><?php foreach ($bookings as $booking): ?><option value="<?php echo (int) $booking['id']; ?>"><?php echo e($booking['booking_ref']); ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>Issue Date</label><input type="date" name="issue_date" value="<?php echo e(date('Y-m-d')); ?>"></div>
                <div class="field"><label>Due Date</label><input type="date" name="due_date"></div>

                <h3 style="margin:6px 0 10px;">What are you charging for?</h3>
                <div id="invoice-lines"></div>
                <button class="btn btn-ghost" type="button" id="add-invoice-line">+ Add Line</button>

                <div class="field" style="margin-top:10px;"><label>Subtotal</label><input type="number" step="0.01" id="invoice-subtotal" value="0" readonly></div>
                <div class="field"><label>Tax amount<?php echo $taxPercent > 0 ? ' (' . (float) $taxPercent . '% unless you change it)' : ''; ?></label><input type="number" min="0" step="0.01" name="tax_amount" id="invoice-tax" value="0"></div>
                <div class="field"><label>Total (<?php echo e(tenant_currency()); ?>)</label><input id="invoice-total" value="0" readonly></div>
                <div class="field"><label>Terms (optional)</label><textarea name="terms" placeholder="For example: 50% deposit to confirm the date"></textarea></div>
                <button class="btn btn-primary" type="submit">Save draft</button>
            </form>
        </div>
    </div>

    <div class="modal-backdrop" id="add-customer-inline-modal">
        <div class="card modal-card" style="max-width:520px;">
            <div class="modal-header"><h2 style="margin:0;">Add Customer</h2><button class="btn btn-ghost" type="button" data-modal-close>Close</button></div>
            <form id="add-customer-inline-form">
                <?php echo csrf_input(); ?>
                <div class="field"><label>Full Name</label><input name="full_name" required></div>
                <div class="field"><label>Phone</label><input name="phone" required></div>
                <div class="field"><label>Email</label><input type="email" name="email"></div>
                <div class="field"><label>Address</label><textarea name="address"></textarea></div>
                <div class="field"><label>Notes</label><textarea name="notes"></textarea></div>
                <button class="btn btn-primary" type="submit">Create & Use Customer</button>
            </form>
        </div>
    </div>

    <script>
        (function () {
            var customerData = <?php echo json_encode($customers, JSON_HEX_TAG); ?> || [];
            var items = <?php echo json_encode($items, JSON_HEX_TAG); ?> || [];
            var services = <?php echo json_encode($services, JSON_HEX_TAG); ?> || [];
            var drafts = <?php echo json_encode($drafts, JSON_HEX_TAG | JSON_FORCE_OBJECT); ?>;
            var taxPercent = <?php echo json_encode($taxPercent); ?>;
            var taxInput = document.getElementById('invoice-tax');
            var totalInput = document.getElementById('invoice-total');
            var taxTyped = false;
            var lineFields = 0;
            var customerSelect = document.getElementById('invoice-customer-select');
            var customerSearch = document.getElementById('invoice-customer-search');
            var customerDatalist = document.getElementById('invoice-customer-suggestions');
            var addCustomerInlineForm = document.getElementById('add-customer-inline-form');
            var linesWrap = document.getElementById('invoice-lines');
            var addLineBtn = document.getElementById('add-invoice-line');
            var subtotalInput = document.getElementById('invoice-subtotal');

            function escapeHtml(value) {
                var holder = document.createElement('div');
                holder.textContent = String(value);
                return holder.innerHTML.replace(/"/g, '&quot;');
            }

            function optionsFrom(arr, valueKey, textKey) {
                var html = '';
                for (var i = 0; i < arr.length; i++) {
                    html += '<option value="' + escapeHtml(arr[i][valueKey]) + '">' + escapeHtml(arr[i][textKey]) + '</option>';
                }
                return html;
            }

            function recalcSubtotal() {
                if (!linesWrap || !subtotalInput) {
                    return;
                }
                var rows = linesWrap.querySelectorAll('.line-item');
                var subtotal = 0;
                for (var i = 0; i < rows.length; i++) {
                    var qtyEl = rows[i].querySelector('input[name="quantity[]"]');
                    var rateEl = rows[i].querySelector('input[name="rate[]"]');
                    var qty = qtyEl ? parseFloat(qtyEl.value || '0') : 0;
                    var rate = rateEl ? parseFloat(rateEl.value || '0') : 0;
                    if (qty > 0 && rate >= 0) {
                        subtotal += qty * rate;
                    }
                }
                subtotalInput.value = subtotal.toFixed(2);
                if (!taxTyped) {
                    taxInput.value = (subtotal * taxPercent / 100).toFixed(2);
                }
                totalInput.value = (subtotal + parseFloat(taxInput.value || '0')).toLocaleString('en', { maximumFractionDigits: 2 });
            }

            function syncLineVisibility(line) {
                var typeSelect = line.querySelector('select[name="line_type[]"]');
                var itemWrap = line.querySelector('[data-line-item-wrap]');
                var serviceWrap = line.querySelector('[data-line-service-wrap]');
                var customWrap = line.querySelector('[data-line-custom-wrap]');
                var chargeWrap = line.querySelector('[data-line-charge-wrap]');
                var type = typeSelect ? typeSelect.value : 'item';
                if (itemWrap) { itemWrap.style.display = type === 'item' ? '' : 'none'; }
                if (serviceWrap) { serviceWrap.style.display = type === 'service' ? '' : 'none'; }
                if (customWrap) { customWrap.style.display = type === 'custom' ? '' : 'none'; }
                if (chargeWrap) { chargeWrap.style.display = type === 'item' ? '' : 'none'; }
            }

            function addLine(line) {
                if (!linesWrap) {
                    return;
                }
                var row = document.createElement('div');
                row.className = 'line-item';
                row.innerHTML = '' +
                    '<div class="line-item-grid">' +
                    '<div class="field"><label>Line Type</label><select name="line_type[]"><option value="item">Item</option><option value="service">Service</option><option value="custom">Custom</option></select></div>' +
                    '<div class="field" data-line-charge-wrap><label>Item Charge</label><select name="item_charge_type[]"><option value="hire">Hire</option><option value="buy">Buy</option></select></div>' +
                    '<div class="field" data-line-item-wrap><label>Item</label><select name="item_id[]">' + optionsFrom(items, 'id', 'item_name') + '</select></div>' +
                    '<div class="field" data-line-service-wrap style="display:none;"><label>Service</label><select name="service_id[]">' + optionsFrom(services, 'id', 'service_name') + '</select></div>' +
                    '<div class="field" data-line-custom-wrap style="display:none;"><label>Description</label><input name="line_description[]" placeholder="Custom line description"></div>' +
                    '<div class="field"><label>Quantity</label><input type="number" min="1" step="1" name="quantity[]" value="1"></div>' +
                    '<div class="field"><label>Rate</label><input type="number" min="0" step="0.01" name="rate[]" value="0"></div>' +
                    '</div>' +
                    '<button class="btn btn-ghost line-item-remove" type="button">Remove</button>';
                linesWrap.appendChild(row);

                var typeSelect = row.querySelector('select[name="line_type[]"]');
                if (typeSelect) {
                    typeSelect.addEventListener('change', function () {
                        syncLineVisibility(row);
                    });
                }
                var qtyEl = row.querySelector('input[name="quantity[]"]');
                var rateEl = row.querySelector('input[name="rate[]"]');
                if (qtyEl) { qtyEl.addEventListener('input', recalcSubtotal); }
                if (rateEl) { rateEl.addEventListener('input', recalcSubtotal); }

                var removeBtn = row.querySelector('.line-item-remove');
                if (removeBtn) {
                    removeBtn.addEventListener('click', function () {
                        row.remove();
                        recalcSubtotal();
                    });
                }

                /* Labels the script at the bottom of the page never sees. */
                row.querySelectorAll('.field').forEach(function (field) {
                    lineFields += 1;
                    var control = field.querySelector('input, select');
                    control.id = 'invoice-line-' + lineFields;
                    field.querySelector('label').htmlFor = control.id;
                });

                var serviceSelect = row.querySelector('select[name="service_id[]"]');
                serviceSelect.addEventListener('change', function () { useServicePrice(row); });
                typeSelect.addEventListener('change', function () { useServicePrice(row); });

                if (line) {
                    typeSelect.value = line.line_type === 'item' || line.line_type === 'service' ? line.line_type : 'custom';
                    var picker = row.querySelector('select[name="' + typeSelect.value + '_id[]"]');
                    if (picker) {
                        picker.value = String(line.reference_id);
                    }
                    row.querySelector('select[name="item_charge_type[]"]').value = /\(Buy\)$/.test(line.line_description) ? 'buy' : 'hire';
                    row.querySelector('input[name="line_description[]"]').value = line.line_description;
                    qtyEl.value = line.quantity;
                    rateEl.value = parseFloat(line.rate);
                }

                syncLineVisibility(row);
                recalcSubtotal();
            }

            function useServicePrice(row) {
                if (row.querySelector('select[name="line_type[]"]').value !== 'service') {
                    return;
                }
                var id = row.querySelector('select[name="service_id[]"]').value;
                var service = services.find(function (s) { return String(s.id) === id; });
                if (service) {
                    row.querySelector('input[name="rate[]"]').value = parseFloat(service.price);
                    row.querySelector('input[name="line_description[]"]').value = service.service_name;
                    recalcSubtotal();
                }
            }

            /* The same form creates an invoice and edits a draft. */
            function fillForm(id) {
                var form = document.getElementById('invoice-form');
                var draft = id ? drafts[id] : null;
                form.reset();
                form.elements.invoice_id.value = id || '0';
                document.getElementById('invoice-dialog-title').textContent = draft ? 'Edit draft ' + draft.invoice_no : 'New invoice';
                linesWrap.innerHTML = '';
                taxTyped = Boolean(draft);
                if (draft) {
                    if (!form.elements.booking_id.querySelector('option[value="' + draft.booking_id + '"]')) {
                        form.elements.booking_id.add(new Option('Current booking', draft.booking_id));
                    }
                    form.elements.booking_id.value = String(draft.booking_id);
                    form.elements.issue_date.value = draft.issue_date;
                    form.elements.due_date.value = draft.due_date;
                    form.elements.tax_amount.value = draft.tax_amount;
                    form.elements.terms.value = draft.terms;
                    customerSelect.value = String(draft.customer_id);
                    Object.values(draft.lines).forEach(function (line) { addLine(line); });
                } else {
                    addLine();
                }
                customerSelect.dispatchEvent(new Event('change'));
            }

            document.addEventListener('click', function (event) {
                var button = event.target.closest('[data-edit-invoice], [data-new-invoice]');
                if (button) {
                    fillForm(button.getAttribute('data-edit-invoice'));
                }
            });
            taxInput.addEventListener('input', function () { taxTyped = true; recalcSubtotal(); });

            if (addLineBtn) {
                addLineBtn.addEventListener('click', function () { addLine(); });
            }

            if (linesWrap && linesWrap.children.length === 0) {
                addLine();
            }

            function refreshCustomerOptions() {
                if (!customerSelect || !customerDatalist) {
                    return;
                }

                customerSelect.innerHTML = '';
                customerDatalist.innerHTML = '';
                for (var i = 0; i < customerData.length; i++) {
                    var row = customerData[i];
                    var option = document.createElement('option');
                    option.value = String(row.id);
                    option.textContent = String(row.full_name || '');
                    customerSelect.appendChild(option);

                    var suggest = document.createElement('option');
                    suggest.value = String(row.full_name || '');
                    customerDatalist.appendChild(suggest);
                }
            }

            function pickCustomerByName(name) {
                if (!customerSelect || !customerData.length) {
                    return;
                }
                var q = String(name || '').trim().toLowerCase();
                if (q === '') {
                    return;
                }

                var picked = null;
                for (var i = 0; i < customerData.length; i++) {
                    var c = customerData[i];
                    var n = String(c.full_name || '').toLowerCase();
                    if (n === q) {
                        picked = c;
                        break;
                    }
                    if (!picked && n.indexOf(q) !== -1) {
                        picked = c;
                    }
                }

                if (picked) {
                    customerSelect.value = String(picked.id);
                }
            }

            if (customerSelect && customerData.length) {
                customerSelect.value = String(customerData[0].id);
                if (customerSearch) {
                    customerSearch.value = String(customerData[0].full_name || '');
                }
            }

            if (customerSearch) {
                customerSearch.addEventListener('input', function () {
                    pickCustomerByName(customerSearch.value);
                });
                customerSearch.addEventListener('change', function () {
                    pickCustomerByName(customerSearch.value);
                });
            }

            if (customerSelect && customerSearch) {
                customerSelect.addEventListener('change', function () {
                    var selected = customerData.find(function (c) { return String(c.id) === String(customerSelect.value); });
                    if (selected) {
                        customerSearch.value = String(selected.full_name || '');
                    }
                });
            }

            if (addCustomerInlineForm) {
                addCustomerInlineForm.addEventListener('submit', function (event) {
                    event.preventDefault();
                    var formData = new FormData(addCustomerInlineForm);

                    fetch('<?php echo e(app_url('actions/save_customer_inline.php')); ?>', {
                        method: 'POST',
                        body: formData,
                        credentials: 'same-origin'
                    })
                    .then(function (res) { return res.json(); })
                    .then(function (payload) {
                        if (!payload || !payload.success) {
                            alert(payload && payload.message ? payload.message : 'Could not create customer.');
                            return;
                        }

                        var customer = payload.customer || {};
                        customerData.unshift({ id: customer.id, full_name: customer.full_name });
                        refreshCustomerOptions();
                        if (customerSelect) {
                            customerSelect.value = String(customer.id);
                        }
                        if (customerSearch) {
                            customerSearch.value = String(customer.full_name || '');
                        }

                        var modal = document.getElementById('add-customer-inline-modal');
                        if (modal) {
                            modal.classList.remove('open');
                        }
                        addCustomerInlineForm.reset();
                    })
                    .catch(function () {
                        alert('Could not create customer right now.');
                    });
                });
            }
        })();
    </script>
    <?php
    include __DIR__ . '/../../templates/payment_dialog.php';
    $voidAction = 'actions/set_invoice_status.php';
    $voidField = 'invoice_id';
    $voidExtra = ['status' => 'void'];
    $voidTitle = 'Cancel invoice';
    $voidText = 'The customer no longer owes this amount. The invoice and its number stay in your records, marked as cancelled.';
    include __DIR__ . '/../../templates/void_dialog.php';
};

include __DIR__ . '/../../templates/module_page.php';
