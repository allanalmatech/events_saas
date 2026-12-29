<?php
declare(strict_types=1);

require_once __DIR__ . '/query.php';
require_once __DIR__ . '/tenant.php';

/**
 * The money rules, in one place.
 *
 * Money in is a recorded payment. Money out is a recorded expense. Neither is
 * ever edited or deleted: a mistake is cancelled with a reason and entered
 * again, so the books always show what happened. An invoice's paid amount and
 * balance are worked out from its payments, never typed in.
 */

/** A problem the person can fix. Its message is shown to them as it is. */
class RecordError extends RuntimeException
{
}

const MONEY_MAX = 999999999999.99;

function payment_methods(): array
{
    return [
        'cash' => 'Cash',
        'mobile_money' => 'Mobile money',
        'bank_transfer' => 'Bank transfer',
        'card' => 'Card',
        'cheque' => 'Cheque',
        'other' => 'Other',
    ];
}

/** Older payments hold whatever was typed, so unknown values are shown as they are. */
function payment_method_label(?string $method): string
{
    return payment_methods()[(string) $method] ?? (string) $method;
}

function expense_categories(): array
{
    return [
        'supplier_hire' => 'Hired from other businesses',
        'wages' => 'Wages and casual workers',
        'transport' => 'Transport and fuel',
        'supplies' => 'Supplies and ingredients',
        'repairs' => 'Repairs and cleaning',
        'equipment' => 'Equipment and stock',
        'rent' => 'Rent and storage',
        'utilities' => 'Power, water and internet',
        'marketing' => 'Marketing',
        'taxes' => 'Taxes and licences',
        'charges' => 'Bank and mobile money charges',
        'other' => 'Other',
    ];
}

/** Whole amounts without decimals: 1,250,000 and 1,250,000.50. */
function money($amount): string
{
    $amount = round((float) $amount, 2);
    if ($amount == 0) {
        $amount = 0.0;
    }
    return number_format($amount, abs($amount - round($amount)) < 0.005 ? 0 : 2);
}

function tenant_currency(): string
{
    static $cache = [];
    $tenantId = (int) current_tenant_id();
    if (!isset($cache[$tenantId])) {
        $cache[$tenantId] = (string) (db_value('SELECT currency_code FROM tenants WHERE id = ?', [$tenantId]) ?? APP_CURRENCY);
    }
    return $cache[$tenantId];
}

/** Reads a typed amount such as "1,250,000". Null when it is not an amount. */
function parse_money(string $value): ?float
{
    $value = str_replace([',', ' '], '', trim($value));
    if (!preg_match('/^\d+(\.\d+)?$/', $value)) {
        return null;
    }
    $amount = round((float) $value, 2);

    return $amount <= MONEY_MAX ? $amount : null;
}

function post_money(string $key, string $label, bool $allowZero = false): float
{
    $amount = parse_money(post_str($key, '0'));
    if ($amount === null || (!$allowZero && $amount <= 0)) {
        throw new RecordError($label . ' must be a number' . ($allowZero ? '.' : ' above zero.'));
    }
    return $amount;
}

function is_date(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
}

/** The day money moved. It may be in the past, but not in the future. */
function post_past_date(string $key, string $label): string
{
    $value = post_str($key, date('Y-m-d'));
    if (!is_date($value)) {
        throw new RecordError($label . ' is not a valid date.');
    }
    if ($value > date('Y-m-d')) {
        throw new RecordError($label . ' cannot be in the future.');
    }
    return $value;
}

/** The day a booking's items are due back, or null when it was left empty. */
function post_return_date(string $eventDate): ?string
{
    $value = post_str('return_date');
    if ($value === '') {
        return null;
    }
    if (!is_date($value) || $value < $eventDate) {
        throw new RecordError('Items cannot be due back before the event.');
    }
    return $value;
}

function post_payment_method(): string
{
    $method = post_str('payment_method');
    if (!isset(payment_methods()[$method])) {
        throw new RecordError('Choose how the money was paid.');
    }
    return $method;
}

function post_reason(): string
{
    $reason = post_str('reason');
    if ($reason === '') {
        throw new RecordError('Give a reason, so the books explain themselves later.');
    }
    return text_limit($reason, 255);
}

function text_limit(string $value, int $length): string
{
    return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
}

/** One per form, so pressing the button twice cannot record the money twice. */
function submission_input(): string
{
    return '<input type="hidden" name="submission_key" value="' . bin2hex(random_bytes(16)) . '">';
}

function post_submission_key(string $table): ?string
{
    if (!in_array($table, ['payments', 'expenses'], true)) {
        throw new InvalidArgumentException('No submission keys on ' . $table);
    }
    $key = post_str('submission_key');
    if (!preg_match('/^[0-9a-f]{32}$/', $key)) {
        return null;
    }
    if (db_value("SELECT id FROM $table WHERE tenant_id = ? AND submission_key = ?", [(int) current_tenant_id(), $key])) {
        throw new RecordError('That was already recorded. Refresh the page to enter another one.');
    }
    return $key;
}

/** INV-2026-0001, INV-2026-0002 and so on, with no gaps. Call inside a transaction. */
function next_document_number(string $prefix): string
{
    $year = (int) date('Y');
    db_run(
        'INSERT INTO document_counters (tenant_id, prefix, counter_year, last_number) VALUES (?, ?, ?, LAST_INSERT_ID(1))
         ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)',
        [(int) current_tenant_id(), $prefix, $year]
    );

    return sprintf('%s-%d-%04d', $prefix, $year, (int) db_value('SELECT LAST_INSERT_ID()'));
}

/** Reads an invoice and holds it until the transaction ends. */
function lock_invoice(int $invoiceId): array
{
    $invoice = db_row('SELECT * FROM invoices WHERE id = ? AND tenant_id = ? FOR UPDATE', [$invoiceId, (int) current_tenant_id()]);
    if (!$invoice) {
        throw new RecordError('That invoice could not be found. Refresh the page and choose again.');
    }
    return $invoice;
}

/** Works out paid and balance from the payments that count. */
function refresh_invoice_balance(int $invoiceId): void
{
    $tenantId = (int) current_tenant_id();
    $paid = (string) db_value(
        'SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ? AND tenant_id = ? AND payment_status = "recorded"',
        [$invoiceId, $tenantId]
    );
    db_run(
        'UPDATE invoices SET amount_paid = ?, balance_amount = IF(invoice_status = "void", 0, GREATEST(total_amount - ?, 0)), updated_at = NOW() WHERE id = ? AND tenant_id = ?',
        [$paid, $paid, $invoiceId, $tenantId]
    );
    $bookingId = (int) db_value('SELECT booking_id FROM invoices WHERE id = ? AND tenant_id = ?', [$invoiceId, $tenantId]);
    if ($bookingId > 0) {
        refresh_booking_totals($bookingId);
    }
}

/** What a booking is worth comes from its lines, and what is paid from its invoices. Charges for damage are separate. */
function refresh_booking_totals(int $bookingId, ?int $tenantId = null): void
{
    $tenantId = $tenantId ?? (int) current_tenant_id();
    $total = (string) db_value(
        'SELECT (SELECT COALESCE(SUM(amount), 0) FROM booking_items WHERE booking_id = ? AND tenant_id = ?)
              + (SELECT COALESCE(SUM(amount), 0) FROM booking_services WHERE booking_id = ? AND tenant_id = ?)',
        [$bookingId, $tenantId, $bookingId, $tenantId]
    );
    $paid = (string) db_value('SELECT COALESCE(SUM(amount_paid), 0) FROM invoices WHERE booking_id = ? AND tenant_id = ? AND invoice_status <> "void" AND return_id IS NULL', [$bookingId, $tenantId]);
    db_run(
        'UPDATE bookings SET total_amount = ?, amount_paid = ?, balance_amount = GREATEST(? - ?, 0) WHERE id = ? AND tenant_id = ?',
        [$total, $paid, $total, $paid, $bookingId, $tenantId]
    );
}

function issue_invoice(int $invoiceId): void
{
    db_run(
        'UPDATE invoices SET invoice_status = "finalized", finalized_at = NOW(), finalized_by = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ? AND invoice_status = "draft"',
        [(int) auth_user()['id'], $invoiceId, (int) current_tenant_id()]
    );
}

function invoice_status_label(array $invoice): string
{
    if ($invoice['invoice_status'] === 'void') {
        return 'Cancelled';
    }
    if ($invoice['invoice_status'] === 'draft') {
        return 'Draft';
    }
    if ((float) $invoice['balance_amount'] <= 0) {
        return 'Paid';
    }
    if ($invoice['due_date'] && $invoice['due_date'] < date('Y-m-d')) {
        return 'Overdue';
    }
    return (float) $invoice['amount_paid'] > 0 ? 'Part paid' : 'Unpaid';
}

/** From and to dates from the address, or this month. */
function report_period(): array
{
    $from = get_str('from');
    $to = get_str('to');
    if (!is_date($from) || !is_date($to)) {
        return [date('Y-m-01'), date('Y-m-t')];
    }
    return $from <= $to ? [$from, $to] : [$to, $from];
}

/** Money in, money out, and what is left, for a period. */
function money_totals(int $tenantId, string $from, string $to): array
{
    $in = db_row('SELECT COUNT(*) n, COALESCE(SUM(amount), 0) total FROM payments WHERE tenant_id = ? AND payment_status = "recorded" AND payment_date BETWEEN ? AND ?', [$tenantId, $from, $to]);
    $out = db_row('SELECT COUNT(*) n, COALESCE(SUM(amount), 0) total FROM expenses WHERE tenant_id = ? AND expense_status = "recorded" AND expense_date BETWEEN ? AND ?', [$tenantId, $from, $to]);

    return [
        'in' => (float) $in['total'],
        'in_count' => (int) $in['n'],
        'out' => (float) $out['total'],
        'out_count' => (int) $out['n'],
        'left' => round((float) $in['total'] - (float) $out['total'], 2),
    ];
}

/** Every amount that moved in a period, oldest first. */
function cash_book(int $tenantId, string $from, string $to): array
{
    return db_rows(
        'SELECT p.payment_date AS day, "in" AS direction, COALESCE(r.receipt_no, "") AS document_no, CONCAT(c.full_name, ", ", i.invoice_no) AS details,
                "Customer payment" AS category, p.payment_method, COALESCE(p.payment_reference, "") AS payment_reference, p.amount, p.created_at AS entered_at
         FROM payments p
         INNER JOIN invoices i ON i.id = p.invoice_id AND i.tenant_id = p.tenant_id
         INNER JOIN customers c ON c.id = i.customer_id AND c.tenant_id = i.tenant_id
         LEFT JOIN receipts r ON r.id = p.receipt_id AND r.tenant_id = p.tenant_id
         WHERE p.tenant_id = ? AND p.payment_status = "recorded" AND p.payment_date BETWEEN ? AND ?
         UNION ALL
         SELECT x.expense_date, "out", x.expense_no, CONCAT_WS(", ", x.description, NULLIF(x.payee_name, "")), x.category_key, x.payment_method, COALESCE(x.payment_reference, ""), x.amount, x.created_at
         FROM expenses x
         WHERE x.tenant_id = ? AND x.expense_status = "recorded" AND x.expense_date BETWEEN ? AND ?
         ORDER BY day, entered_at',
        [$tenantId, $from, $to, $tenantId, $from, $to]
    );
}

/** Issued invoices with something left to pay, the most overdue first. */
function unpaid_invoices(int $tenantId): array
{
    $rows = db_rows(
        'SELECT i.id, i.invoice_no, i.customer_id, i.issue_date, i.due_date, i.total_amount, i.amount_paid, i.balance_amount, c.full_name, c.phone
         FROM invoices i INNER JOIN customers c ON c.id = i.customer_id AND c.tenant_id = i.tenant_id
         WHERE i.tenant_id = ? AND i.invoice_status = "finalized" AND i.balance_amount > 0
         ORDER BY i.due_date IS NULL, i.due_date, i.id',
        [$tenantId]
    );
    $today = new DateTime(date('Y-m-d'));
    foreach ($rows as &$row) {
        $row['days_late'] = $row['due_date'] && $row['due_date'] < date('Y-m-d') ? (int) (new DateTime($row['due_date']))->diff($today)->days : 0;
    }
    return $rows;
}

/** Items hired from providers whose agreed cost has not been fully paid. */
function unpaid_provider_items(int $tenantId): array
{
    return db_rows(
        'SELECT o.id, o.item_name, o.quantity, o.provider_name, o.source_cost, o.booking_id, b.booking_ref, b.event_date,
                o.source_cost - COALESCE(SUM(x.amount), 0) AS unpaid
         FROM outsourced_items o
         LEFT JOIN bookings b ON b.id = o.booking_id AND b.tenant_id = o.tenant_id
         LEFT JOIN expenses x ON x.outsourced_item_id = o.id AND x.tenant_id = o.tenant_id AND x.expense_status = "recorded"
         WHERE o.tenant_id = ? AND (b.status IS NULL OR b.status <> "cancelled")
         GROUP BY o.id, o.item_name, o.quantity, o.provider_name, o.source_cost, o.booking_id, b.booking_ref, b.event_date
         HAVING unpaid > 0
         ORDER BY b.event_date, o.id',
        [$tenantId]
    );
}

/** What a customer was billed and has paid, in date order with a running balance. */
function customer_statement(int $tenantId, int $customerId): array
{
    $rows = db_rows(
        'SELECT issue_date AS day, 0 AS sort_order, id, invoice_no AS document_no, "Invoice" AS kind, total_amount AS billed, 0 AS paid
         FROM invoices WHERE tenant_id = ? AND customer_id = ? AND invoice_status = "finalized"
         UNION ALL
         SELECT p.payment_date, 1, p.id, COALESCE(r.receipt_no, ""), CONCAT("Payment for ", i.invoice_no), 0, p.amount
         FROM payments p
         INNER JOIN invoices i ON i.id = p.invoice_id AND i.tenant_id = p.tenant_id
         LEFT JOIN receipts r ON r.id = p.receipt_id AND r.tenant_id = p.tenant_id
         WHERE p.tenant_id = ? AND i.customer_id = ? AND p.payment_status = "recorded"
         ORDER BY day, sort_order, id',
        [$tenantId, $customerId, $tenantId, $customerId]
    );
    $balance = 0.0;
    foreach ($rows as &$row) {
        $balance = round($balance + (float) $row['billed'] - (float) $row['paid'], 2);
        $row['balance'] = $balance;
    }
    return $rows;
}
