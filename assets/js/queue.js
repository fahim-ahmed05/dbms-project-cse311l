/* =====================================================================
   Counter kiosk queue — auto-refresh via counter/queue.php?format=json
   Owner: Ariful Anam Afridi
   ===================================================================== */
(function () {
    'use strict';

    var script = document.currentScript;
    if (!script) {
        return;
    }

    var endpoint = script.getAttribute('data-endpoint');
    var processBase = script.getAttribute('data-process-url') || '';
    var body = document.getElementById('queueBody');
    var countEl = document.getElementById('queueStatCount');
    var unitsEl = document.getElementById('queueStatUnits');
    var oldestEl = document.getElementById('queueStatOldest');
    var updatedEl = document.getElementById('queueUpdated');
    var refreshBtn = document.getElementById('queueRefreshBtn');

    if (!endpoint || !body) {
        return;
    }

    var POLL_MS = 8000;
    var inFlight = false;

    function money(value) {
        return '৳' + Number(value || 0).toFixed(2);
    }

    function makeCell(text, className, tag) {
        var cell = document.createElement(tag || 'td');
        if (className) {
            cell.className = className;
        }
        cell.textContent = text;
        return cell;
    }

    function buildRow(order) {
        var row = document.createElement('tr');

        var orderCell = document.createElement('td');
        var orderNo = document.createElement('span');
        orderNo.className = 'queue-order-no';
        orderNo.textContent = order.order_no;
        orderCell.appendChild(orderNo);
        row.appendChild(orderCell);

        var customerCell = document.createElement('td');
        var customerMain = document.createElement('span');
        customerMain.className = 'cell-main';
        customerMain.textContent = order.customer_name || 'Walk-in customer';
        customerCell.appendChild(customerMain);
        row.appendChild(customerCell);

        var kioskCell = document.createElement('td');
        var chip = document.createElement('span');
        chip.className = 'chip';
        chip.textContent = order.kiosk_code;
        kioskCell.appendChild(chip);
        row.appendChild(kioskCell);

        row.appendChild(makeCell(order.submitted_time, 'nowrap'));

        var waitCell = document.createElement('td');
        var waitBadge = document.createElement('span');
        waitBadge.className = 'badge ' + (order.wait_seconds >= 300 ? 'badge-danger' : 'badge-warning');
        waitBadge.textContent = order.wait_label;
        waitCell.appendChild(waitBadge);
        row.appendChild(waitCell);

        row.appendChild(makeCell(String(order.item_count), 'num'));
        row.appendChild(makeCell(String(order.total_units), 'num'));

        var totalCell = document.createElement('td');
        totalCell.className = 'num';
        var totalStrong = document.createElement('strong');
        totalStrong.textContent = money(order.total_amount);
        totalCell.appendChild(totalStrong);
        row.appendChild(totalCell);

        var actionCell = document.createElement('td');
        actionCell.className = 'text-right';
        var link = document.createElement('a');
        link.className = 'btn btn-primary btn-sm';
        link.href = processBase + '?order=' + encodeURIComponent(order.id);
        link.textContent = 'Process';
        actionCell.appendChild(link);
        row.appendChild(actionCell);

        return row;
    }

    function buildEmptyRow() {
        var row = document.createElement('tr');
        row.id = 'queueEmptyRow';
        var cell = document.createElement('td');
        cell.colSpan = 9;
        cell.className = 'queue-empty';
        cell.textContent = 'No kiosk orders are waiting right now. New submissions will appear here automatically.';
        row.appendChild(cell);
        return row;
    }

    function render(payload) {
        var orders = payload.orders || [];
        var stats = payload.stats || {};

        body.textContent = '';

        if (orders.length === 0) {
            body.appendChild(buildEmptyRow());
        } else {
            orders.forEach(function (order) {
                body.appendChild(buildRow(order));
            });
        }

        if (countEl) {
            countEl.textContent = String(stats.count || 0);
        }
        if (unitsEl) {
            unitsEl.textContent = String(stats.units || 0);
        }
        if (oldestEl) {
            oldestEl.textContent = stats.oldest_label || '—';
        }
        if (updatedEl) {
            updatedEl.textContent = 'Updated ' + (payload.server_time || '');
        }
    }

    function refresh() {
        if (inFlight) {
            return;
        }
        inFlight = true;

        fetch(endpoint, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json' }
        }).then(function (response) {
            return response.json().then(function (payload) {
                if (!response.ok || !payload.ok) {
                    throw new Error(payload.error || 'Queue unavailable.');
                }
                return payload;
            });
        }).then(function (payload) {
            render(payload);
        }).catch(function () {
            if (updatedEl) {
                updatedEl.textContent = 'Reconnecting…';
            }
        }).finally(function () {
            inFlight = false;
        });
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', refresh);
    }

    window.setInterval(refresh, POLL_MS);
})();
