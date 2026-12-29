<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('bookings.create');
enforce_tenant_lock_for_write();

/** One side's answer to a hire request: accept, offer another price, turn it down, or call off an agreed hire. */

$tenantId = (int) current_tenant_id();
$requestId = (int) post_str('request_id', '0');
$answer = post_str('answer');
$note = post_str('note');
$fallback = 'modules/hires/index.php';

$request = hire_request_for($tenantId, $requestId);
if ($request && !$request['asked'] && in_array($answer, ['accept', 'offer'], true)) {
    $used = (int) db_value('SELECT COUNT(*) FROM bookings WHERE tenant_id = ? AND created_at >= ?', [$tenantId, date('Y-m-01')]);
    enforceLimitForCurrentTenant('max_events_per_month', $used, 'bookings');
}

// Two agreements at once must each see what the other just reserved.
db()->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
$said = action_transaction(function () use ($tenantId, $requestId, $answer, $note): string {
    $request = hire_request_for($tenantId, $requestId, true);
    if (!$request) {
        throw new RecordError('That request could not be found.');
    }
    $us = partner_name($tenantId);
    $lines = hire_lines($requestId);

    if ($answer === 'cancel') {
        if ($request['status'] !== 'accepted') {
            throw new RecordError('Only an agreed hire can be cancelled.');
        }
        if ($note === '') {
            throw new RecordError('Tell ' . $request['partner'] . ' why.');
        }
        cancel_hire($request);
        add_hire_event($requestId, $tenantId, 'cancelled', null, $note);
        notify_partner($request, $us . ' cancelled a hire', 'It was agreed for ' . hire_days($request) . '. Open Hire requests to see why.');
        return 'The hire is cancelled for both of you.';
    }

    if ($request['status'] !== 'open') {
        throw new RecordError('This request has already been closed.');
    }
    if ($answer === 'decline') {
        $status = $request['asked'] ? 'withdrawn' : 'declined';
        db_run('UPDATE hire_requests SET status = ?, waiting_tenant_id = NULL, updated_at = NOW() WHERE id = ?', [$status, $requestId]);
        add_hire_event($requestId, $tenantId, $status, null, $note);
        notify_partner($request, $us . ($request['asked'] ? ' withdrew a hire request' : ' cannot take your hire request'), 'It was for ' . hire_days($request) . '.');
        return $request['asked'] ? 'Request withdrawn.' : 'You turned the request down.';
    }

    if (!$request['my_turn']) {
        throw new RecordError('It is ' . $request['partner'] . "'s turn to answer.");
    }
    if ($request['event_date'] < date('Y-m-d')) {
        throw new RecordError('The date has passed, so this can no longer be agreed.');
    }
    if (!$request['asked'] && in_array($answer, ['accept', 'offer'], true)) {
        save_hire_stock($tenantId, $lines, (array) ($_POST['stock'] ?? []));
    }

    if ($answer === 'accept') {
        // The price on the page must be the price being agreed.
        $total = hire_total($lines);
        if ($total === null || post_str('total') !== number_format($total, 2, '.', '')) {
            throw new RecordError($total === null ? 'No price has been agreed yet. Send an offer.' : 'The price has changed. Check it and try again.');
        }
        foreach ($lines as $line) {
            $typed = trim((string) ($_POST['unit_price'][$line['id']] ?? $line['unit_price']));
            if (parse_money($typed) !== (float) $line['unit_price']) {
                throw new RecordError('You changed a price. Send it as an offer instead.');
            }
        }
        agree_hire($request);
        add_hire_event($requestId, $tenantId, 'accepted', $total, $note);
        notify_partner($request, $us . ' agreed to a hire', 'It is on for ' . hire_days($request) . '.');
        return $request['asked'] ? 'Agreed. It is now a hired item on your booking.' : 'Agreed. It is now a confirmed booking.';
    }
    if ($answer === 'offer') {
        $total = save_hire_prices($lines, (array) ($_POST['unit_price'] ?? []));
        db_run('UPDATE hire_requests SET waiting_tenant_id = ?, updated_at = NOW() WHERE id = ?', [$request['partner_id'], $requestId]);
        add_hire_event($requestId, $tenantId, 'offered', $total, $note);
        notify_partner($request, $us . ' sent you a price', 'It is for ' . hire_days($request) . '. Open Hire requests to answer it.');
        return 'Your offer was sent to ' . $request['partner'] . '.';
    }
    throw new RecordError('Choose an answer.');
}, $fallback);

audit_log('hires', $answer, 'hire_requests', $requestId);
flash('success', $said);
redirect('modules/hires/view.php?id=' . $requestId);
