/* =====================================================================
   POS terminal cart (direct counter sales)
   Owner: Ariful Anam Afridi
   Cart is kept in localStorage per employee; only product_id + quantity
   are sent to pos.php. Prices and stock are re-read server-side.
   ===================================================================== */
(function () {
    'use strict';

    var cfg = window.POS_TERMINAL || {};
    if (!cfg.storageKey) {
        return;
    }

    var els = {
        grid: document.getElementById('posGrid'),
        search: document.getElementById('q'),
        cartItems: document.getElementById('posCartItems'),
        cartEmpty: document.getElementById('posCartEmpty'),
        cartCount: document.getElementById('posCartCount'),
        clearBtn: document.getElementById('posClearBtn'),
        total: document.getElementById('posTotal'),
        form: document.getElementById('posCheckoutForm'),
        itemsInput: document.getElementById('posItemsInput'),
        checkoutBtn: document.getElementById('posCheckoutBtn'),
        toast: document.getElementById('posToast')
    };

    var cart = [];
    var toastTimer = null;

    function money(value) {
        return '৳' + Number(value || 0).toFixed(2);
    }

    function toast(message, type) {
        if (!els.toast) {
            return;
        }
        els.toast.textContent = message;
        els.toast.className = 'pos-toast' + (type ? ' is-' + type : '');
        els.toast.hidden = false;

        window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(function () {
            els.toast.hidden = true;
        }, 3200);
    }

    function save() {
        try {
            if (cart.length === 0) {
                window.localStorage.removeItem(cfg.storageKey);
            } else {
                window.localStorage.setItem(cfg.storageKey, JSON.stringify(cart));
            }
        } catch (error) {
            /* Storage may be unavailable; the in-memory cart still works. */
        }
    }

    function load() {
        try {
            var raw = window.localStorage.getItem(cfg.storageKey);
            if (!raw) {
                return [];
            }
            var parsed = JSON.parse(raw);
            if (!Array.isArray(parsed)) {
                return [];
            }
            return parsed.filter(function (item) {
                return item && Number(item.product_id) > 0 && Number(item.quantity) > 0;
            }).map(function (item) {
                return {
                    product_id: Number(item.product_id),
                    sku: String(item.sku || ''),
                    name: String(item.name || 'Product'),
                    price: Number(item.price || 0),
                    stock: Number(item.stock || 0),
                    quantity: Math.max(1, Math.floor(Number(item.quantity) || 1))
                };
            });
        } catch (error) {
            return [];
        }
    }

    function totals() {
        var total = 0;
        var units = 0;
        cart.forEach(function (item) {
            total += item.price * item.quantity;
            units += item.quantity;
        });
        return { total: total, units: units };
    }

    function render() {
        if (!els.cartItems) {
            return;
        }

        els.cartItems.textContent = '';

        cart.forEach(function (item) {
            var row = document.createElement('div');
            row.className = 'pos-cart-item';

            var name = document.createElement('div');
            name.className = 'pos-cart-name';
            name.textContent = item.name;

            var meta = document.createElement('div');
            meta.className = 'pos-cart-meta';
            meta.textContent = item.sku + ' · ' + money(item.price) + ' each' +
                (item.stock > 0 ? ' · ' + item.stock + ' in stock' : '');

            var line = document.createElement('div');
            line.className = 'pos-cart-line';
            line.textContent = 'Line total ' + money(item.price * item.quantity);

            var qty = document.createElement('div');
            qty.className = 'pos-qty';

            var minus = document.createElement('button');
            minus.type = 'button';
            minus.textContent = '−';
            minus.setAttribute('aria-label', 'Decrease ' + item.name);
            minus.setAttribute('data-pos-action', 'dec');
            minus.setAttribute('data-product-id', String(item.product_id));
            minus.disabled = item.quantity <= 1;

            var value = document.createElement('span');
            value.className = 'pos-qty-value';
            value.textContent = String(item.quantity);

            var plus = document.createElement('button');
            plus.type = 'button';
            plus.textContent = '+';
            plus.setAttribute('aria-label', 'Increase ' + item.name);
            plus.setAttribute('data-pos-action', 'inc');
            plus.setAttribute('data-product-id', String(item.product_id));
            plus.disabled = item.stock > 0 && item.quantity >= item.stock;

            qty.appendChild(minus);
            qty.appendChild(value);
            qty.appendChild(plus);

            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'pos-cart-remove';
            remove.textContent = 'Remove';
            remove.setAttribute('data-pos-action', 'remove');
            remove.setAttribute('data-product-id', String(item.product_id));

            row.appendChild(name);
            row.appendChild(meta);
            row.appendChild(line);
            row.appendChild(qty);
            row.appendChild(remove);
            els.cartItems.appendChild(row);
        });

        var summary = totals();
        var hasItems = cart.length > 0;

        if (els.cartEmpty) {
            els.cartEmpty.hidden = hasItems;
        }
        if (els.cartCount) {
            els.cartCount.textContent = hasItems
                ? summary.units + ' unit' + (summary.units === 1 ? '' : 's') + ' · ' + cart.length + ' line' + (cart.length === 1 ? '' : 's')
                : '0 items';
        }
        if (els.total) {
            els.total.textContent = money(summary.total);
        }
        if (els.clearBtn) {
            els.clearBtn.hidden = !hasItems;
        }
        if (els.checkoutBtn) {
            els.checkoutBtn.disabled = !hasItems;
        }
        if (els.itemsInput) {
            els.itemsInput.value = JSON.stringify(cart.map(function (item) {
                return { product_id: item.product_id, quantity: item.quantity };
            }));
        }
    }

    function addFromButton(button) {
        var id = Number(button.getAttribute('data-product-id'));
        var stock = Number(button.getAttribute('data-product-stock') || 0);
        var name = button.getAttribute('data-product-name') || 'Product';

        if (id <= 0 || stock <= 0) {
            toast('That product is out of stock.', 'error');
            return;
        }

        var existing = null;
        for (var i = 0; i < cart.length; i++) {
            if (cart[i].product_id === id) {
                existing = cart[i];
                break;
            }
        }

        if (existing) {
            if (existing.quantity >= stock) {
                toast('Only ' + stock + ' unit(s) of ' + name + ' are in stock.', 'error');
                return;
            }
            existing.quantity += 1;
            existing.price = Number(button.getAttribute('data-product-price') || existing.price);
            existing.stock = stock;
        } else {
            cart.push({
                product_id: id,
                sku: button.getAttribute('data-product-sku') || '',
                name: name,
                price: Number(button.getAttribute('data-product-price') || 0),
                stock: stock,
                quantity: 1
            });
        }

        save();
        render();
        toast(name + ' added to the sale.', 'success');
    }

    function findProductForSearch(text) {
        if (!text || !els.grid) {
            return null;
        }
        var needle = text.trim().toLowerCase();
        if (needle === '') {
            return null;
        }

        var buttons = els.grid.querySelectorAll('[data-pos-add]');
        for (var i = 0; i < buttons.length; i++) {
            var sku = (buttons[i].getAttribute('data-product-sku') || '').toLowerCase();
            var barcode = (buttons[i].getAttribute('data-product-barcode') || '').toLowerCase();
            if (sku === needle || (barcode !== '' && barcode === needle)) {
                return buttons[i];
            }
        }
        return null;
    }

    if (cfg.clearCart === true) {
        cart = [];
        save();
    } else {
        cart = load();
    }

    render();

    if (els.grid) {
        els.grid.addEventListener('click', function (event) {
            var button = event.target.closest('[data-pos-add]');
            if (!button || button.disabled) {
                return;
            }
            addFromButton(button);
        });
    }

    if (els.cartItems) {
        els.cartItems.addEventListener('click', function (event) {
            var button = event.target.closest('[data-pos-action]');
            if (!button || button.disabled) {
                return;
            }

            var id = Number(button.getAttribute('data-product-id'));
            var action = button.getAttribute('data-pos-action');
            var index = -1;

            for (var i = 0; i < cart.length; i++) {
                if (cart[i].product_id === id) {
                    index = i;
                    break;
                }
            }
            if (index === -1) {
                return;
            }

            if (action === 'remove') {
                cart.splice(index, 1);
            } else if (action === 'inc') {
                if (cart[index].stock > 0 && cart[index].quantity >= cart[index].stock) {
                    toast('Only ' + cart[index].stock + ' unit(s) in stock.', 'error');
                    return;
                }
                cart[index].quantity += 1;
            } else if (action === 'dec') {
                if (cart[index].quantity <= 1) {
                    return;
                }
                cart[index].quantity -= 1;
            }

            save();
            render();
        });
    }

    if (els.clearBtn) {
        els.clearBtn.addEventListener('click', function () {
            if (cart.length > 0 && window.confirm('Remove every item from the current sale?')) {
                cart = [];
                save();
                render();
            }
        });
    }

    if (els.search) {
        els.search.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter') {
                return;
            }
            var button = findProductForSearch(els.search.value);
            if (button) {
                event.preventDefault();
                addFromButton(button);
                els.search.value = '';
                els.search.focus();
            }
        });
    }

    if (els.form) {
        els.form.addEventListener('submit', function (event) {
            if (cart.length === 0) {
                event.preventDefault();
                toast('Add at least one product before checking out.', 'error');
                return;
            }
            if (els.itemsInput) {
                els.itemsInput.value = JSON.stringify(cart.map(function (item) {
                    return { product_id: item.product_id, quantity: item.quantity };
                }));
            }
            if (els.checkoutBtn) {
                els.checkoutBtn.disabled = true;
                els.checkoutBtn.textContent = 'Processing…';
            }
        });
    }
})();
