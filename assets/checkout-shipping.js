(() => {
    'use strict';

    const timers = new WeakMap();
    const settledFields = new Set([
        'billing_address_1', 'billing_city', 'billing_postcode', 'billing_phone',
        'shipping_address_1', 'shipping_city', 'shipping_postcode', 'shipping_phone'
    ]);

    const differentAddressEnabled = () => {
        const el = document.querySelector('[data-fluent-cart-ship-to-different-address]');
        return !!(el && el.checked);
    };

    // FluentCart's current checkout can restore the shipping country correctly
    // while rebuilding shipping_state from the billing-country state selector.
    // A real shipping-country change makes FluentCart correct the control itself.
    // Re-run that same native lifecycle after browser/page restoration instead of
    // manipulating FluentCart's state/county/province control from Printfluently.
    let restorationToken = 0;
    const restoreShippingCountryLifecycle = (delay = 0) => {
        const token = ++restorationToken;
        window.setTimeout(() => {
            if (token !== restorationToken || !differentAddressEnabled()) return;
            const country = document.getElementById('shipping_country');
            if (!country || !country.value || !country.isConnected) return;
            country.dispatchEvent(new Event('change', { bubbles: true }));
        }, delay);
    };

    const initialRestore = () => {
        // FluentCart initializes checkout/address services asynchronously. The
        // last pass wins, and each pass uses FluentCart's own selected country.
        [700, 1500, 2600].forEach((delay) => restoreShippingCountryLifecycle(delay));
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialRestore, { once: true });
    } else {
        initialRestore();
    }

    window.addEventListener('pageshow', () => {
        [250, 1000, 2200].forEach((delay) => restoreShippingCountryLifecycle(delay));
    });

    document.addEventListener('change', (event) => {
        const el = event.target;
        if (!el || !el.matches) return;
        if (el.matches('[data-fluent-cart-ship-to-different-address]')) {
            if (el.checked) {
                [150, 700].forEach((delay) => restoreShippingCountryLifecycle(delay));
            } else {
                ++restorationToken;
            }
        }
    }, true);

    // FluentCart reacts immediately to country/state/select changes. Text fields
    // get one settled change event so billing-as-shipping and alternate shipping
    // both request Printful rates with the completed recipient data.
    document.addEventListener('input', (event) => {
        const el = event.target;
        if (!el || !settledFields.has(el.id)) return;
        const previous = timers.get(el);
        if (previous) window.clearTimeout(previous);
        const value = String(el.value || '').trim();
        if (!value) return;
        timers.set(el, window.setTimeout(() => {
            timers.delete(el);
            if (!el.isConnected || String(el.value || '').trim() !== value) return;
            el.dispatchEvent(new Event('change', { bubbles: true }));
        }, 650));
    }, true);
})();
