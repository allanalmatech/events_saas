<?php
require_once __DIR__ . '/../../includes/functions.php';

$pageTitle = 'Calendar';
$moduleKey = 'calendar';
$modulePermission = 'calendar.view';
$moduleDescription = 'Events, items due back and payments due, day by day.';

$contentRenderer = function (): void {
    $tenantId = (int) current_tenant_id();
    $events = [];
    $isDirector = auth_role() === 'director';

    if ($isDirector) {
        foreach (db_rows('SELECT b.booking_ref, b.event_date, b.status, b.event_type, t.business_name FROM bookings b INNER JOIN tenants t ON t.id = b.tenant_id ORDER BY b.event_date DESC LIMIT 3000') as $row) {
            $events[] = ['date' => $row['event_date'], 'kind' => 'Event', 'who' => $row['business_name'], 'details' => implode(', ', array_filter([$row['event_type'], $row['booking_ref']])), 'status' => $row['status']];
        }
    } elseif ($tenantId > 0) {
        $bookings = db_rows(
            'SELECT b.id, b.booking_ref, b.event_date, b.return_date, b.status, b.event_location, b.event_type, c.full_name AS customer_name,
                    (SELECT GROUP_CONCAT(u.full_name ORDER BY u.full_name SEPARATOR ", ") FROM booking_workers bw INNER JOIN tenant_users u ON u.id = bw.worker_user_id AND u.tenant_id = bw.tenant_id WHERE bw.booking_id = b.id AND bw.tenant_id = b.tenant_id) AS team
             FROM bookings b INNER JOIN customers c ON c.id = b.customer_id AND c.tenant_id = b.tenant_id
             WHERE b.tenant_id = ? ORDER BY b.event_date DESC LIMIT 3000',
            [$tenantId]
        );
        foreach ($bookings as $row) {
            $events[] = [
                'date' => $row['event_date'], 'kind' => 'Event', 'who' => $row['customer_name'], 'status' => $row['status'],
                'details' => implode(', ', array_filter([$row['event_type'], $row['event_location'], $row['booking_ref'], $row['team'] ? 'team: ' . $row['team'] : ''])),
            ];
            $out = in_array($row['status'], booking_out_statuses(), true);
            if ($out || ($row['status'] === 'confirmed' && $row['return_date'])) {
                $events[] = ['date' => $row['return_date'] ?? $row['event_date'], 'kind' => 'Items due back', 'who' => $row['customer_name'], 'details' => $row['booking_ref'], 'status' => $out ? 'still out' : 'not sent yet'];
            }
        }
        if (can('invoices.view')) {
            foreach (unpaid_invoices($tenantId) as $row) {
                if ($row['due_date']) {
                    $events[] = ['date' => $row['due_date'], 'kind' => 'Payment due', 'who' => $row['full_name'], 'details' => $row['invoice_no'] . ', ' . tenant_currency() . ' ' . money($row['balance_amount']), 'status' => $row['days_late'] > 0 ? 'overdue' : 'unpaid'];
                }
            }
        }
    }
    foreach ($events as &$event) {
        $event['status'] = ucfirst(str_replace('_', ' ', $event['status']));
    }
    unset($event);

    $eventsJson = json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    ?>
    <section class="card">
        <style>
            .calendar-toolbar { display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:12px; }
            .calendar-nav { display:flex; gap:8px; align-items:center; }
            .calendar-mode { display:flex; gap:8px; }
            .calendar-mode .btn.active { border-color:var(--primary); background:color-mix(in srgb, var(--primary) 18%, transparent); }
            .calendar-title { font-weight:700; min-width:190px; text-align:center; }
            .calendar-scroll { overflow-x:auto; -webkit-overflow-scrolling:touch; padding-bottom:4px; }
            .calendar-weekdays { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); gap:8px; margin-bottom:8px; }
            .calendar-weekday { font-size:12px; color:var(--muted); text-align:center; }
            .calendar-grid { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); gap:8px; }
            .calendar-day { border:1px solid var(--outline); border-radius:10px; min-height:92px; padding:8px; background:var(--surface-soft); position:relative; cursor:default; }
            .calendar-day.outside { opacity:0.45; }
            .calendar-day.has-events { cursor:pointer; border-color: color-mix(in srgb, var(--primary) 45%, var(--outline)); }
            .calendar-day.selected { outline:2px solid color-mix(in srgb, var(--primary) 55%, transparent); }
            .day-num { font-weight:700; font-size:13px; }
            .event-dot { position:absolute; bottom:7px; right:8px; width:18px; height:18px; border-radius:999px; background:var(--primary); color:var(--on-primary); font-size:11px; display:inline-flex; align-items:center; justify-content:center; }
            .calendar-tooltip { position:fixed; background:var(--surface); border:1px solid var(--outline); border-radius:10px; padding:8px 10px; max-width:280px; z-index:10020; box-shadow:0 10px 24px rgba(0,0,0,0.28); pointer-events:none; font-size:12px; display:none; }
            .calendar-tooltip .muted { font-size:11px; }
            .week-grid { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); gap:8px; }
            .week-day { border:1px solid var(--outline); border-radius:10px; min-height:120px; padding:8px; background:var(--surface-soft); }
            .year-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:10px; }
            .year-month { border:1px solid var(--outline); border-radius:10px; background:var(--surface-soft); padding:8px; }
            .year-month-title { font-size:13px; font-weight:700; margin-bottom:6px; }
            .year-days { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); gap:4px; }
            .year-day { min-height:20px; border-radius:6px; font-size:11px; text-align:center; padding-top:2px; border:1px solid transparent; }
            .year-day.has-events { background:color-mix(in srgb, var(--primary) 28%, transparent); border-color:color-mix(in srgb, var(--primary) 55%, transparent); cursor:pointer; }
            .events-table-wrap { margin-top:14px; }
            .events-table-wrap .table { width:100%; }
            .events-empty-row td { text-align:left; }
            @media (max-width:980px) { .year-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
            @media (max-width:760px) {
                .calendar-toolbar { align-items:stretch; }
                .calendar-nav { justify-content:space-between; width:100%; }
                .calendar-title { min-width:0; flex:1; font-size:14px; }
                .calendar-mode { width:100%; display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); }
                .calendar-mode .btn { width:100%; }

                .calendar-weekdays,
                .calendar-grid,
                .week-grid { min-width:700px; }
                .calendar-day,
                .week-day { min-height:78px; padding:6px; }
                .day-num { font-size:12px; }
                .event-dot { width:16px; height:16px; font-size:10px; right:6px; bottom:6px; }

                .year-grid { grid-template-columns:1fr; }

                .events-table thead { display:none; }
                .events-table,
                .events-table tbody,
                .events-table tr,
                .events-table td { display:block; width:100%; }

                .events-table tr {
                    border:1px solid var(--outline);
                    border-radius:10px;
                    padding:8px;
                    margin-bottom:8px;
                    background:var(--surface-soft);
                }

                .events-table tr.events-empty-row {
                    border:none;
                    padding:0;
                    margin:0;
                    background:transparent;
                }

                .events-table td {
                    display:flex;
                    justify-content:space-between;
                    gap:8px;
                    border:none;
                    padding:6px 0;
                    text-align:right;
                }

                .events-table td::before {
                    content: attr(data-label);
                    color:var(--muted);
                    font-size:11px;
                    text-transform:uppercase;
                    letter-spacing:0.3px;
                    text-align:left;
                }

                .events-table tr.events-empty-row td { display:block; text-align:left; }
                .events-table tr.events-empty-row td::before { content:''; }
            }
        </style>

        <div class="calendar-toolbar">
            <div class="calendar-nav">
                <button class="btn btn-ghost" type="button" id="cal-prev" aria-label="Previous"><i class="fa-solid fa-chevron-left"></i></button>
                <div class="calendar-title" id="cal-title">Calendar</div>
                <button class="btn btn-ghost" type="button" id="cal-next" aria-label="Next"><i class="fa-solid fa-chevron-right"></i></button>
            </div>
            <div class="calendar-mode">
                <button class="btn btn-ghost active" type="button" data-cal-mode="month">Month</button>
                <button class="btn btn-ghost" type="button" data-cal-mode="week">Week</button>
                <button class="btn btn-ghost" type="button" data-cal-mode="year">Year</button>
            </div>
        </div>

        <div class="calendar-scroll">
            <div id="calendar-weekdays" class="calendar-weekdays"></div>
            <div id="calendar-view"></div>
        </div>
        <div id="calendar-tooltip" class="calendar-tooltip"></div>

        <div class="events-table-wrap">
            <h2 style="margin-top:0;" id="day-events-title">Events</h2>
            <table class="table events-table">
                <thead>
                    <tr>
                        <th>What</th><th><?php echo $isDirector ? 'Business' : 'Customer'; ?></th><th>Details</th><th>Status</th>
                    </tr>
                </thead>
                <tbody id="day-events-body">
                    <tr class="events-empty-row"><td colspan="4" class="muted">Select a marked day.</td></tr>
                </tbody>
            </table>
        </div>

        <script>
            (function () {
                var events = <?php echo $eventsJson ?: '[]'; ?> || [];
                var state = {
                    mode: 'month',
                    cursor: new Date(),
                    selectedDate: ''
                };

                var dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
                var monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

                var weekdaysEl = document.getElementById('calendar-weekdays');
                var viewEl = document.getElementById('calendar-view');
                var titleEl = document.getElementById('cal-title');
                var tooltipEl = document.getElementById('calendar-tooltip');
                var prevBtn = document.getElementById('cal-prev');
                var nextBtn = document.getElementById('cal-next');
                var modeBtns = document.querySelectorAll('[data-cal-mode]');
                var dayEventsTitle = document.getElementById('day-events-title');
                var dayEventsBody = document.getElementById('day-events-body');

                function pad(n) {
                    return String(n).padStart(2, '0');
                }

                function toDateKey(date) {
                    return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
                }

                function fromDateKey(key) {
                    var p = String(key || '').split('-');
                    if (p.length !== 3) {
                        return null;
                    }
                    return new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]));
                }

                function formatDateHuman(key) {
                    var d = fromDateKey(key);
                    if (!d) {
                        return key;
                    }
                    return dayNames[d.getDay()] + ', ' + d.getDate() + ' ' + monthNames[d.getMonth()] + ' ' + d.getFullYear();
                }

                var eventsByDate = {};
                for (var i = 0; i < events.length; i++) {
                    var item = events[i];
                    var key = String(item.date || '');
                    if (!key) {
                        continue;
                    }
                    if (!eventsByDate[key]) {
                        eventsByDate[key] = [];
                    }
                    eventsByDate[key].push(item);
                }

                function setWeekdays() {
                    weekdaysEl.innerHTML = '';
                    for (var i = 0; i < dayNames.length; i++) {
                        var el = document.createElement('div');
                        el.className = 'calendar-weekday';
                        el.textContent = dayNames[i];
                        weekdaysEl.appendChild(el);
                    }
                }

                function showTooltip(dateKey, x, y) {
                    var list = eventsByDate[dateKey] || [];
                    if (!list.length || !tooltipEl) {
                        return;
                    }
                    /* Names and notes are typed by people, so they only ever go in as text. */
                    tooltipEl.textContent = '';
                    var max = Math.min(list.length, 5);
                    var heading = document.createElement('strong');
                    heading.textContent = formatDateHuman(dateKey);
                    tooltipEl.appendChild(heading);
                    for (var i = 0; i < max; i++) {
                        var entry = document.createElement('div');
                        entry.style.marginTop = '4px';
                        entry.textContent = list[i].kind + ': ' + list[i].who;
                        tooltipEl.appendChild(entry);
                    }
                    if (list.length > max) {
                        var more = document.createElement('div');
                        more.className = 'muted';
                        more.textContent = '+' + (list.length - max) + ' more';
                        tooltipEl.appendChild(more);
                    }
                    tooltipEl.style.display = 'block';
                    tooltipEl.style.left = (x + 12) + 'px';
                    tooltipEl.style.top = (y + 12) + 'px';
                }

                function hideTooltip() {
                    if (tooltipEl) {
                        tooltipEl.style.display = 'none';
                    }
                }

                function selectDate(dateKey) {
                    state.selectedDate = dateKey;
                    renderDayEvents();
                    render();
                }

                function renderDayEvents() {
                    dayEventsBody.innerHTML = '';
                    var dateKey = state.selectedDate;
                    if (!dateKey || !eventsByDate[dateKey] || !eventsByDate[dateKey].length) {
                        dayEventsTitle.textContent = 'Events';
                        var emptyRow = document.createElement('tr');
                        emptyRow.className = 'events-empty-row';
                        emptyRow.innerHTML = '<td colspan="4" class="muted">Select a marked day.</td>';
                        dayEventsBody.appendChild(emptyRow);
                        return;
                    }

                    dayEventsTitle.textContent = formatDateHuman(dateKey);
                    var rows = eventsByDate[dateKey];
                    for (var i = 0; i < rows.length; i++) {
                        var row = document.createElement('tr');
                        [['What', 'kind'], ['<?php echo $isDirector ? 'Business' : 'Customer'; ?>', 'who'], ['Details', 'details'], ['Status', 'status']].forEach(function (column) {
                            var cell = document.createElement('td');
                            cell.setAttribute('data-label', column[0]);
                            cell.textContent = rows[i][column[1]] || '-';
                            row.appendChild(cell);
                        });
                        dayEventsBody.appendChild(row);
                    }
                }

                function bindDayCell(cell, dateKey) {
                    var hasEvents = !!(eventsByDate[dateKey] && eventsByDate[dateKey].length);
                    if (!hasEvents) {
                        return;
                    }
                    cell.classList.add('has-events');
                    cell.addEventListener('mouseenter', function (event) { showTooltip(dateKey, event.clientX, event.clientY); });
                    cell.addEventListener('mousemove', function (event) { showTooltip(dateKey, event.clientX, event.clientY); });
                    cell.addEventListener('mouseleave', hideTooltip);
                    cell.addEventListener('click', function () { selectDate(dateKey); });
                    cell.tabIndex = 0;
                    cell.setAttribute('role', 'button');
                    cell.setAttribute('aria-label', formatDateHuman(dateKey) + ', ' + eventsByDate[dateKey].length + ' entries');
                    cell.setAttribute('aria-pressed', state.selectedDate === dateKey ? 'true' : 'false');
                    cell.setAttribute('data-date', dateKey);
                    cell.addEventListener('keydown', function (event) {
                        if (event.key === 'Enter' || event.key === ' ') {
                            event.preventDefault();
                            selectDate(dateKey);
                            viewEl.querySelector('[data-date="' + dateKey + '"]').focus();
                        }
                    });
                }

                function renderMonth() {
                    setWeekdays();
                    viewEl.innerHTML = '';
                    var y = state.cursor.getFullYear();
                    var m = state.cursor.getMonth();
                    titleEl.textContent = monthNames[m] + ' ' + y;

                    var first = new Date(y, m, 1);
                    var start = new Date(y, m, 1 - first.getDay());
                    var grid = document.createElement('div');
                    grid.className = 'calendar-grid';

                    for (var i = 0; i < 42; i++) {
                        var day = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);
                        var key = toDateKey(day);
                        var count = (eventsByDate[key] || []).length;

                        var cell = document.createElement('div');
                        cell.className = 'calendar-day' + (day.getMonth() !== m ? ' outside' : '') + (state.selectedDate === key ? ' selected' : '');
                        cell.innerHTML = '<div class="day-num">' + day.getDate() + '</div>' + (count ? '<span class="event-dot">' + count + '</span>' : '');

                        bindDayCell(cell, key);
                        grid.appendChild(cell);
                    }

                    viewEl.appendChild(grid);
                }

                function renderWeek() {
                    setWeekdays();
                    viewEl.innerHTML = '';
                    var cursor = new Date(state.cursor.getFullYear(), state.cursor.getMonth(), state.cursor.getDate());
                    var weekStart = new Date(cursor.getFullYear(), cursor.getMonth(), cursor.getDate() - cursor.getDay());
                    var weekEnd = new Date(weekStart.getFullYear(), weekStart.getMonth(), weekStart.getDate() + 6);
                    titleEl.textContent = formatDateHuman(toDateKey(weekStart)) + ' - ' + formatDateHuman(toDateKey(weekEnd));

                    var grid = document.createElement('div');
                    grid.className = 'week-grid';

                    for (var i = 0; i < 7; i++) {
                        var day = new Date(weekStart.getFullYear(), weekStart.getMonth(), weekStart.getDate() + i);
                        var key = toDateKey(day);
                        var list = eventsByDate[key] || [];

                        var cell = document.createElement('div');
                        cell.className = 'week-day' + (state.selectedDate === key ? ' selected' : '');
                        var html = '<div class="day-num">' + day.getDate() + ' ' + monthNames[day.getMonth()].slice(0, 3) + '</div>';
                        if (list.length) {
                            html += '<div style="margin-top:6px; font-size:12px;">' + list.length + (list.length === 1 ? ' entry' : ' entries') + '</div>';
                        } else {
                            html += '<div class="muted" style="margin-top:6px; font-size:12px;">Nothing</div>';
                        }
                        cell.innerHTML = html;
                        bindDayCell(cell, key);
                        grid.appendChild(cell);
                    }

                    viewEl.appendChild(grid);
                }

                function renderYear() {
                    setWeekdays();
                    viewEl.innerHTML = '';
                    var y = state.cursor.getFullYear();
                    titleEl.textContent = String(y);

                    var yearGrid = document.createElement('div');
                    yearGrid.className = 'year-grid';

                    for (var m = 0; m < 12; m++) {
                        var box = document.createElement('div');
                        box.className = 'year-month';
                        box.innerHTML = '<div class="year-month-title">' + monthNames[m] + '</div>';

                        var days = document.createElement('div');
                        days.className = 'year-days';

                        var first = new Date(y, m, 1);
                        var lead = first.getDay();
                        for (var l = 0; l < lead; l++) {
                            var padCell = document.createElement('div');
                            padCell.className = 'year-day';
                            days.appendChild(padCell);
                        }

                        var daysInMonth = new Date(y, m + 1, 0).getDate();
                        for (var d = 1; d <= daysInMonth; d++) {
                            var date = new Date(y, m, d);
                            var key = toDateKey(date);
                            var has = !!(eventsByDate[key] && eventsByDate[key].length);
                            var dayCell = document.createElement('div');
                            dayCell.className = 'year-day' + (has ? ' has-events' : '') + (state.selectedDate === key ? ' selected' : '');
                            dayCell.textContent = String(d);
                            if (has) {
                                bindDayCell(dayCell, key);
                            }
                            days.appendChild(dayCell);
                        }

                        box.appendChild(days);
                        yearGrid.appendChild(box);
                    }

                    viewEl.appendChild(yearGrid);
                }

                function render() {
                    hideTooltip();
                    for (var i = 0; i < modeBtns.length; i++) {
                        modeBtns[i].classList.toggle('active', modeBtns[i].getAttribute('data-cal-mode') === state.mode);
                    }
                    if (state.mode === 'week') {
                        renderWeek();
                    } else if (state.mode === 'year') {
                        renderYear();
                    } else {
                        renderMonth();
                    }
                }

                function shift(direction) {
                    if (state.mode === 'week') {
                        state.cursor = new Date(state.cursor.getFullYear(), state.cursor.getMonth(), state.cursor.getDate() + (7 * direction));
                    } else if (state.mode === 'year') {
                        state.cursor = new Date(state.cursor.getFullYear() + direction, state.cursor.getMonth(), 1);
                    } else {
                        state.cursor = new Date(state.cursor.getFullYear(), state.cursor.getMonth() + direction, 1);
                    }
                    render();
                }

                if (prevBtn) {
                    prevBtn.addEventListener('click', function () { shift(-1); });
                }
                if (nextBtn) {
                    nextBtn.addEventListener('click', function () { shift(1); });
                }
                for (var i = 0; i < modeBtns.length; i++) {
                    modeBtns[i].addEventListener('click', function () {
                        state.mode = this.getAttribute('data-cal-mode') || 'month';
                        render();
                    });
                }

                var todayKey = toDateKey(new Date());
                if (eventsByDate[todayKey] && eventsByDate[todayKey].length) {
                    state.selectedDate = todayKey;
                } else {
                    var keys = Object.keys(eventsByDate).sort();
                    state.selectedDate = keys.length ? keys[0] : '';
                }

                render();
                renderDayEvents();
            })();
        </script>
    </section>
    <?php
};

include __DIR__ . '/../../templates/module_page.php';
