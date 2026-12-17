/* =====================================================================
   Public self-service kiosk cart
   Owner: Ariful Anam Afridi
   Talks to kiosk_api.php. Sends only product_id / item_id / quantity.
   ===================================================================== */
(function () {
    'use strict';

    var cfg = window.POS_KIOSK || {};
    if (!cfg.api) {
        return;
    }

    var TOKEN_KEY = 'pos_kiosk_token';
    var POLL_MS = 5000;

    var state = {
        order: null,
        items: [],
        totals: { item_count: 0, total_units: 0, total: 0 },
        csrf: cfg.csrf || '',
        token: cfg.kioskToken || '',
        busy: false,
        pollTimer: null,
        filterCategory: '',
        filterText: ''
    };

    var els = {
        grid: document.getElementById('kioskGrid'),
        noResults: document.getElementById('kioskNoResults'),
        search: document.getElementById('kioskSearch'),
        chips: document.getElementById('kioskChips'),
        cartItems: document.getElementById('cartItems'),
        cartEmpty: document.getElementById('cartEmpty'),
        cartCount: document.getElementById('cartCount'),
        cartUnits: document.getElementById('cartUnits'),
        cartTotal: document.getElementById('cartTotal'),
        submitBtn: document.getElementById('submitBtn'),
        newOrderBtn: document.getElementById('newOrderBtn'),
        clearBtn: document.getElementById('clearCartBtn'),
        orderState: document.getElementById('orderState'),
        orderStatePill: document.getElementById('orderStatePill'),
        orderNumber: document.getElementById('orderNumber'),
        orderCustomer: document.getElementById('orderCustomer'),
        customerName: document.getElementById('customerName'),
        orderStateText: document.getElementById('orderStateText'),
        toast: document.getElementById('kioskToast')
    };

    var toastTimer = null;

    function money(value) {
        return '৳' + Number(value || 0).toFixed(2);
    }

    function readStoredToken() {
        try {
            return window.localStorage.getItem(TOKEN_KEY) || '';
        } catch (error) {
            return '';
        }
    }

    function storeToken(token) {
        if (!token) {
            return;
        }
        state.token = token;
        try {
            window.localStorage.setItem(TOKEN_KEY, token);
        } catch (error) {
            /* localStorage may be disabled; the cookie still identifies us. */
        }
    }

    function toast(message, type) {
        if (!els.toast) {
            return;
        }
        els.toast.textContent = message;
        els.toast.className = 'kiosk-toast' + (type ? ' is-' + type : '');
        els.toast.hidden = false;

        window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(function () {
            els.toast.hidden = true;
        }, 4200);
    }

    function api(action, data, method) {
        method = method || 'POST';
        var url = cfg.api;
        var options = {
            method: method,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Kiosk-Token': state.token || readStoredToken() || cfg.kioskToken || ''
            }
        };

        if (method === 'GET') {
            var query = 'action=' + encodeURIComponent(action);
            Object.keys(data || {}).forEach(function (key) {
                query += '&' + encodeURIComponent(key) + '=' + encodeURIComponent(data[key]);
            });
            url += (url.indexOf('?') === -1 ? '?' : '&') + query;
        } else {
            var body = new URLSearchParams();
            body.set('action', action);
            body.set('csrf_token', state.csrf || cfg.csrf || '');
            Object.keys(data || {}).forEach(function (key) {
                body.set(key, data[key]);
            });
            options.headers['Content-Type'] = 'application/x-www-form-urlencoded;charset=UTF-8';
            options.body = body.toString();
        }

        return fetch(url, options).then(function (response) {
            return response.json().catch(function () {
                return { ok: false, error: 'The kiosk returned an unexpected response.' };
            }).then(function (payload) {
                if (!response.ok || !payload.ok) {
                    var error = new Error(payload.error || 'The request could not be completed.');
                    error.payload = payload;
                    error.status = response.status;
                    throw error;
                }
                return payload;
            });
        });
    }

    function applyPayload(payload) {
        if (payload.session && payload.session.token) {
            storeToken(payload.session.token);
        }
        if (payload.csrf) {
            state.csrf = payload.csrf;
        }

        var previousOrderId = state.order ? state.order.id : null;
        state.order = payload.order || null;
        state.items = payload.items || [];
        state.totals = payload.totals || { item_count: 0, total_units: 0, total: 0 };

        if (els.customerName) {
            var nextOrderId = state.order ? state.order.id : null;
            if (nextOrderId !== previousOrderId) {
                els.customerName.value = (state.order && state.order.customer_name) || '';
            }
            els.customerName.disabled = isLocked();
        }

        render();
    }

    function orderStatus() {
        return state.order ? state.order.status : null;
    }

    function isLocked() {
        return orderStatus() !== null && orderStatus() !== 'building';
    }

    function render() {
        renderOrderState();
        renderItems();
        renderSummary();
        updateButtons();
        syncPolling();
    }

    function renderOrderState() {
        if (!els.orderState) {
            return;
        }

        if (!state.order) {
            els.orderState.hidden = true;
            return;
        }

        var status = state.order.status;
        var labels = {
            building: 'Building',
            submitted: 'At the counter',
            confirmed: 'Confirmed',
            cancelled: 'Cancelled'
        };
        var messages = {
            building: 'Review your cart, then send it to the counter when you are ready.',
            submitted: 'Please pay at the counter. This screen will update when your order is confirmed.',
            confirmed: 'Payment received — please collect your items from the counter.',
            cancelled: 'This order was cancelled. Start a new order whenever you are ready.'
        };

        els.orderState.hidden = false;
        els.orderStatePill.textContent = labels[status] || status;
        els.orderStatePill.className = 'kiosk-state-pill is-' + status;
        els.orderNumber.textContent = status === 'building' ? '' : (state.order.order_no || '');
        if (els.orderCustomer) {
            var customerName = state.order.customer_name || '';
            els.orderCustomer.hidden = status === 'building' || customerName === '';
            els.orderCustomer.textContent = customerName ? 'Name: ' + customerName : '';
        }
        els.orderStateText.textContent = messages[status] || '';
    }

    function renderItems() {
        if (!els.cartItems) {
            return;
        }

        els.cartItems.textContent = '';
        var locked = isLocked();

        state.items.forEach(function (item) {
            var row = document.createElement('div');
            row.className = 'kiosk-cart-item';

            var name = document.createElement('div');
            name.className = 'kiosk-cart-item-name';
            name.textContent = item.name;

            var meta = document.createElement('div');
            meta.className = 'kiosk-cart-item-meta';
            meta.textContent = item.sku + ' · ' + money(item.unit_price) + ' each';

            var line = document.createElement('div');
            line.className = 'kiosk-cart-item-line';
            line.textContent = 'Line total ' + money(item.line_total);

            var qty = document.createElement('div');
            qty.className = 'kiosk-qty';

            var minus = document.createElement('button');
            minus.type = 'button';
            minus.textContent = '−';
            minus.setAttribute('aria-label', 'Decrease ' + item.name);
            minus.setAttribute('data-qty-action', 'dec');
            minus.setAttribute('data-item-id', String(item.id));
            minus.disabled = locked || state.busy || item.quantity <= 1;

            var value = document.createElement('span');
            value.className = 'kiosk-qty-value';
            value.textContent = String(item.quantity);

            var plus = document.createElement('button');
            plus.type = 'button';
            plus.textContent = '+';
            plus.setAttribute('aria-label', 'Increase ' + item.name);
            plus.setAttribute('data-qty-action', 'inc');
            plus.setAttribute('data-item-id', String(item.id));
            plus.disabled = locked || state.busy || item.quantity >= item.available;

            qty.appendChild(minus);
            qty.appendChild(value);
            qty.appendChild(plus);

            row.appendChild(name);
            row.appendChild(meta);
            row.appendChild(line);
            row.appendChild(qty);

            if (!locked) {
                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'kiosk-cart-item-remove';
                remove.textContent = 'Remove';
                remove.setAttribute('data-qty-action', 'remove');
                remove.setAttribute('data-item-id', String(item.id));
                remove.disabled = state.busy;
                row.appendChild(remove);
            }

            els.cartItems.appendChild(row);
        });

        if (els.cartEmpty) {
            els.cartEmpty.hidden = state.items.length !== 0;
        }
    }

    function renderSummary() {
        var units = Number(state.totals.total_units || 0);
        var count = Number(state.totals.item_count || 0);

        if (els.cartCount) {
            els.cartCount.textContent = count === 0
                ? '0 items'
                : count + ' item' + (count === 1 ? '' : 's');
        }
        if (els.cartUnits) {
            els.cartUnits.textContent = String(units);
        }
        if (els.cartTotal) {
            els.cartTotal.textContent = money(state.totals.total);
        }
    }

    function updateButtons() {
        var locked = isLocked();
        var hasItems = state.items.length > 0;
        var status = orderStatus();

        var hasCustomerName = !!(els.customerName && els.customerName.value.trim());

        if (els.submitBtn) {
            els.submitBtn.hidden = status !== null && status !== 'building';
            els.submitBtn.disabled = state.busy || locked || !hasItems || !hasCustomerName;
        }
        if (els.newOrderBtn) {
            els.newOrderBtn.hidden = !(status === 'confirmed' || status === 'cancelled');
            els.newOrderBtn.disabled = state.busy;
        }
        if (els.clearBtn) {
            els.clearBtn.hidden = state.busy || locked || !hasItems;
            els.clearBtn.disabled = state.busy;
        }

        if (els.grid) {
            els.grid.querySelectorAll('[data-add-product]').forEach(function (button) {
                button.disabled = state.busy || locked;
            });
        }
    }

    function syncPolling() {
        if (orderStatus() === 'submitted') {
            if (!state.pollTimer) {
                state.pollTimer = window.setInterval(refreshStatus, POLL_MS);
            }
        } else if (state.pollTimer) {
            window.clearInterval(state.pollTimer);
            state.pollTimer = null;
        }
    }

    function refreshStatus() {
        if (!state.order || state.busy || state.order.status !== 'submitted') {
            return;
        }

        api('status', { order_id: state.order.id }, 'GET').then(function (payload) {
            var wasSubmitted = orderStatus() === 'submitted';
            applyPayload(payload);
            if (wasSubmitted && orderStatus() === 'confirmed') {
                toast('Payment confirmed — please collect your items.', 'success');
            }
        }).catch(function () {
            /* A dropped poll is harmless; the next tick tries again. */
        });
    }

    function refreshCart() {
        return api('cart', null, 'GET').then(applyPayload);
    }

    function perform(action, data, successMessage) {
        if (state.busy) {
            return;
        }

        state.busy = true;
        updateButtons();

        api(action, data).then(function (payload) {
            applyPayload(payload);
            if (successMessage) {
                toast(successMessage, 'success');
            }
        }).catch(function (error) {
            toast(error.message || 'The request could not be completed.', 'error');
            if (error.status === 409) {
                refreshCart().catch(function () {});
            }
        }).finally(function () {
            state.busy = false;
            render();
        });
    }

    function handleGridClick(event) {
        var button = event.target.closest('[data-add-product]');
        if (!button || button.disabled) {
            return;
        }

        var productId = button.getAttribute('data-add-product');
        var name = button.getAttribute('data-product-name') || 'Item';
        perform('add', { product_id: productId, quantity: 1 }, name + ' added to your cart.');
    }

    function handleCartClick(event) {
        var button = event.target.closest('[data-qty-action]');
        if (!button || button.disabled) {
            return;
        }

        var itemId = Number(button.getAttribute('data-item-id'));
        var action = button.getAttribute('data-qty-action');
        var item = state.items.find(function (line) {
            return Number(line.id) === itemId;
        });

        if (!item) {
            return;
        }

        if (action === 'remove') {
            perform('remove', { item_id: itemId }, 'Item removed.');
            return;
        }

        var quantity = action === 'inc' ? item.quantity + 1 : item.quantity - 1;
        if (quantity < 1) {
            quantity = 1;
        }

        perform('update', { item_id: itemId, quantity: quantity });
    }

    function filterProducts() {
        if (!els.grid) {
            return;
        }

        var text = state.filterText.trim().toLowerCase();
        var visible = 0;

        els.grid.querySelectorAll('.kiosk-product').forEach(function (card) {
            var name = (card.getAttribute('data-name') || '').toLowerCase();
            var sku = (card.getAttribute('data-sku') || '').toLowerCase();
            var category = card.getAttribute('data-category') || '';

            var matchesText = text === '' || name.indexOf(text) !== -1 || sku.indexOf(text) !== -1;
            var matchesCategory = state.filterCategory === '' || category === state.filterCategory;

            var show = matchesText && matchesCategory;
            card.hidden = !show;
            if (show) {
                visible++;
            }
        });

        if (els.noResults) {
            els.noResults.hidden = visible !== 0;
        }
    }

    function bind() {
        if (els.grid) {
            els.grid.addEventListener('click', handleGridClick);
        }
        if (els.cartItems) {
            els.cartItems.addEventListener('click', handleCartClick);
        }
        if (els.search) {
            els.search.addEventListener('input', function () {
                state.filterText = els.search.value;
                filterProducts();
            });
        }
        if (els.chips) {
            els.chips.addEventListener('click', function (event) {
                var chip = event.target.closest('[data-category]');
                if (!chip) {
                    return;
                }
                state.filterCategory = chip.getAttribute('data-category') || '';
                els.chips.querySelectorAll('.kiosk-chip').forEach(function (other) {
                    other.classList.toggle('is-active', other === chip);
                });
                filterProducts();
            });
        }
        if (els.customerName) {
            els.customerName.addEventListener('input', updateButtons);
        }
        if (els.submitBtn) {
            els.submitBtn.addEventListener('click', function () {
                var customerName = els.customerName ? els.customerName.value.trim() : '';
                if (customerName === '') {
                    toast('Enter your name or a short reference for the cashier.', 'error');
                    if (els.customerName) {
                        els.customerName.focus();
                    }
                    return;
                }
                perform('submit', { customer_name: customerName }, 'Order sent to the counter. Please pay at the counter.');
            });
        }
        if (els.newOrderBtn) {
            els.newOrderBtn.addEventListener('click', function () {
                perform('new_cart', {}, 'New order started.');
            });
        }
        if (els.clearBtn) {
            els.clearBtn.addEventListener('click', function () {
                if (window.confirm('Remove every item from your cart?')) {
                    perform('clear', {}, 'Cart cleared.');
                }
            });
        }
    }

    bind();

    storeToken(cfg.kioskToken || '');

    if (cfg.initial) {
        applyPayload(cfg.initial);
    }

    refreshCart().catch(function (error) {
        toast(error.message || 'Could not load your cart.', 'error');
    });
})();
