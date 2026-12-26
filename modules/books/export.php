<?php
require_once __DIR__ . '/../../includes/functions.php';
require_tenant_user();
require_permission('books.view');
enforce_tenant_hard_lock_for_module('books');

$tenantId = (int) current_tenant_id();
$type = get_str('type') === 'unpaid' ? 'unpaid' : 'cashbook';
[$from, $to] = report_period();

if ($type === 'unpaid') {
    $name = 'unpaid-invoices-' . date('Y-m-d');
    $table = [['Invoice', 'Customer', 'Phone', 'Issued', 'Due', 'Days late', 'Total', 'Paid', 'Balance']];
    foreach (unpaid_invoices($tenantId) as $row) {
        $table[] = [$row['invoice_no'], $row['full_name'], $row['phone'], $row['issue_date'], $row['due_date'], $row['days_late'], $row['total_amount'], $row['amount_paid'], $row['balance_amount']];
    }
} else {
    $name = 'cash-book-' . $from . '-to-' . $to;
    $table = [['Date', 'Document', 'Details', 'Category', 'Paid by', 'Reference', 'Money in', 'Money out', 'Running total']];
    $running = 0.0;
    foreach (cash_book($tenantId, $from, $to) as $row) {
        $isIn = $row['direction'] === 'in';
        $running = round($running + ($isIn ? 1 : -1) * (float) $row['amount'], 2);
        $table[] = [
            $row['day'], $row['document_no'], $row['details'], expense_categories()[$row['category']] ?? $row['category'], payment_method_label($row['payment_method']), $row['payment_reference'],
            $isIn ? $row['amount'] : '', $isIn ? '' : $row['amount'], number_format($running, 2, '.', ''),
        ];
    }
}

audit_log('books', 'export', null, null, null, ['type' => $type, 'from' => $from, 'to' => $to]);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $name . '.csv"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
foreach ($table as $row) {
    fputcsv($out, array_map(function ($cell): string {
        $cell = (string) $cell;
        // A name that starts like a formula must stay text when a spreadsheet opens it.
        return !is_numeric($cell) && preg_match('/^[=+\-@\t\r]/', $cell) ? "'" . $cell : $cell;
    }, $row), ',', '"', '\\');
}
