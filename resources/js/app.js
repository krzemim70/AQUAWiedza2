import './cart-modal';

//
document.documentElement.classList.add('js');
document.querySelectorAll('[data-nav-toggle]').forEach((button) => {
    const nav = document.getElementById(button.getAttribute('aria-controls'));
    const set = (open) => {
        button.setAttribute('aria-expanded', open);
        nav.toggleAttribute('data-open', open);
    };
    button.addEventListener('click', () => set(button.getAttribute('aria-expanded') !== 'true'));
    nav.addEventListener('keydown', (e) => e.key === 'Escape' && (set(false), button.focus()));
});

document.querySelectorAll('[data-copy-link]').forEach((button) => {
    const target = document.getElementById(button.getAttribute('data-copy-link'));
    const status = document.getElementById(button.getAttribute('data-copy-status'));
    if (!target || !navigator.clipboard) {
        return;
    }
    button.hidden = false;
    button.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(target.value);
            if (status) {
                status.textContent = 'Skopiowano link do schowka.';
            }
        } catch {
            target.select();
            if (status) {
                status.textContent = 'Zaznaczono link. Skopiuj go ręcznie.';
            }
        }
    });
});

document.querySelectorAll('[data-copy-text]').forEach((button) => {
    button.addEventListener('click', async () => {
        const text = button.dataset.copyText || '';
        const statusId = button.dataset.copyStatus || '';
        const status = statusId ? document.getElementById(statusId) : null;
        const message = button.dataset.copyMessage || 'Skopiowano do schowka.';
        if (!text || !navigator.clipboard) {
            return;
        }
        try {
            await navigator.clipboard.writeText(text);
            if (status) {
                status.textContent = message;
            }
        } catch {
            if (status) {
                status.textContent = 'Nie udało się skopiować. Zaznacz i skopiuj ręcznie.';
            }
        }
    });
});

document.querySelectorAll('[data-password-toggle]').forEach((button) => {
    const input = document.getElementById(button.dataset.passwordToggle || '');
    if (!input) {
        return;
    }
    button.addEventListener('click', () => {
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        button.setAttribute('aria-pressed', show ? 'true' : 'false');
        button.textContent = show ? 'Ukryj hasło' : 'Pokaż hasło';
    });
});

document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        const message = form.dataset.confirm || '';
        if (message !== '' && !window.confirm(message)) {
            event.preventDefault();
        }
    });
});

document.getElementById('advisor-step')?.focus({ preventScroll: true });

if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
}

const urlBase64ToUint8Array = (base64String) => {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const raw = window.atob(base64);
    const output = new Uint8Array(raw.length);
    for (let i = 0; i < raw.length; i += 1) {
        output[i] = raw.charCodeAt(i);
    }

    return output;
};

document.querySelectorAll('[data-push-widget]').forEach((widget) => {
    const controls = widget.querySelector('[data-push-controls]');
    const toggle = widget.querySelector('[data-push-toggle]');
    const label = widget.querySelector('[data-push-label]');
    const status = widget.querySelector('[data-push-status]');
    if (!controls || !toggle || !label || !status) {
        return;
    }

    controls.hidden = false;

    const setChecked = (checked) => {
        toggle.setAttribute('aria-checked', checked ? 'true' : 'false');
        label.textContent = checked ? 'Powiadomienia push: włączone' : 'Powiadomienia push: wyłączone';
    };

    const setStatus = (message) => {
        status.textContent = message;
    };

    const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    if (!supported) {
        toggle.disabled = true;
        setChecked(false);
        setStatus('Ta przeglądarka nie obsługuje powiadomień push. Na iPhonie i iPadzie najpierw dodaj Aikwarium do ekranu początkowego.');

        return;
    }

    const vapidKey = widget.dataset.vapidKey || '';
    const subscribeUrl = widget.dataset.subscribeUrl || '';
    const unsubscribeUrl = widget.dataset.unsubscribeUrl || '';
    const csrf = widget.dataset.csrf || '';
    const serverEnabled = widget.dataset.enabled === '1';

    navigator.serviceWorker.ready
        .then((reg) => reg.pushManager.getSubscription())
        .then((sub) => setChecked(serverEnabled && sub !== null))
        .catch(() => {});

    toggle.addEventListener('click', async () => {
        const currentlyOn = toggle.getAttribute('aria-checked') === 'true';
        toggle.disabled = true;
        toggle.setAttribute('aria-busy', 'true');

        try {
            if (!currentlyOn) {
                setStatus('Sprawdzanie uprawnień przeglądarki…');
                const permission = await Notification.requestPermission();
                if (permission !== 'granted') {
                    setChecked(false);
                    setStatus('Brak zgody przeglądarki na powiadomienia. Zmień uprawnienie w ustawieniach przeglądarki.');

                    return;
                }

                const reg = await navigator.serviceWorker.ready;
                let sub = await reg.pushManager.getSubscription();
                if (!sub) {
                    sub = await reg.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: urlBase64ToUint8Array(vapidKey),
                    });
                }

                const json = sub.toJSON();
                const encodings = Array.isArray(PushManager.supportedContentEncodings) ? PushManager.supportedContentEncodings : [];
                const contentEncoding = encodings.includes('aes128gcm') ? 'aes128gcm' : (encodings[0] || 'aes128gcm');

                const res = await fetch(subscribeUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrf,
                    },
                    body: JSON.stringify({
                        endpoint: json.endpoint,
                        keys: json.keys || {},
                        content_encoding: contentEncoding,
                    }),
                });

                if (!res.ok) {
                    throw new Error('save_failed');
                }

                setChecked(true);
                setStatus('Powiadomienia push są włączone na tym urządzeniu.');
            } else {
                setStatus('Wyłączanie powiadomień push…');
                let endpoint = null;
                try {
                    const reg = await navigator.serviceWorker.ready;
                    const sub = await reg.pushManager.getSubscription();
                    if (sub) {
                        endpoint = sub.endpoint;
                        await sub.unsubscribe();
                    }
                } catch {
                    // Kontynuujemy usunięcie subskrypcji po stronie serwera.
                }

                const res = await fetch(unsubscribeUrl, {
                    method: 'DELETE',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrf,
                    },
                    body: JSON.stringify(endpoint ? { endpoint } : {}),
                });

                if (!res.ok) {
                    throw new Error('delete_failed');
                }

                setChecked(false);
                setStatus('Powiadomienia push zostały wyłączone.');
            }
        } catch {
            setStatus('Nie udało się zapisać ustawienia powiadomień push. Spróbuj ponownie.');
        } finally {
            toggle.disabled = false;
            toggle.removeAttribute('aria-busy');
        }
    });
});

// Dowóz lokalny i wysyłka kurierska w koszyku: pola adresu, wyliczenie odległości, wymuszenie płatności online i podgląd sumy.
(() => {
    const shopBlocks = Array.from(document.querySelectorAll('[data-cart-shop][data-offers-delivery="1"], [data-cart-shop][data-offers-shipping="1"]'));
    if (shopBlocks.length === 0) {
        return;
    }

    const totalEl = document.querySelector('[data-checkout-total]');
    const baseTotal = totalEl ? parseInt(totalEl.dataset.baseTotal || '0', 10) : 0;

    const haversineKm = (lat1, lon1, lat2, lon2) => {
        const toRad = (deg) => (deg * Math.PI) / 180;
        const dLat = toRad(lat2 - lat1);
        const dLon = toRad(lon2 - lon1);
        const a = Math.sin(dLat / 2) ** 2
            + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLon / 2) ** 2;
        const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(Math.max(0, 1 - a)));

        return Math.round(6371.0088 * c * 10) / 10;
    };

    const formatKm = (km) => km.toFixed(1).replace('.', ',').replace(/,0$/, '');
    const moneyFormatter = new Intl.NumberFormat('pl-PL', { style: 'currency', currency: 'PLN' });
    const formatMoney = (grosze) => moneyFormatter.format(grosze / 100);

    const refreshTotal = () => {
        if (!totalEl) {
            return;
        }
        let extraFeeSum = 0;
        shopBlocks.forEach((block) => {
            const checked = block.querySelector('[data-fulfilment-radio]:checked');
            if (!checked) {
                return;
            }
            if (checked.value === 'delivery') {
                extraFeeSum += parseInt(block.dataset.deliveryFee || '0', 10);
            } else if (checked.value.startsWith('shipping:')) {
                extraFeeSum += parseInt(checked.dataset.shippingFee || '0', 10);
            }
        });
        totalEl.textContent = `Łącznie z wybraną dostawą: ${formatMoney(baseTotal + extraFeeSum)}`;
    };

    shopBlocks.forEach((block) => {
        const radios = block.querySelectorAll('[data-fulfilment-radio]');
        const deliveryFields = block.querySelector('[data-delivery-fields]');
        const shippingFields = block.querySelector('[data-shipping-fields]');
        const searchInput = block.querySelector('[data-locality-search]');
        const select = block.querySelector('[data-locality-select]');
        const statusEl = block.querySelector('[data-delivery-status]');
        const deliveryRequiredInputs = block.querySelectorAll('[data-delivery-required]');
        const shippingRequiredInputs = block.querySelectorAll('[data-shipping-required]');
        const onlineRadio = block.querySelector('[data-payment-online]');
        const pickupRadio = block.querySelector('[data-payment-pickup]');
        const pickupLabel = block.querySelector('[data-pickup-only-payment]');
        const deliveryOnlyLabel = block.querySelector('[data-delivery-only-payment]');

        const locLat = parseFloat(block.dataset.locationLat || '');
        const locLon = parseFloat(block.dataset.locationLon || '');
        const radiusKm = parseFloat(block.dataset.deliveryRadius || '');
        const deliveryFee = parseInt(block.dataset.deliveryFee || '0', 10);

        const allOptions = select ? Array.from(select.options).map((opt) => ({
            value: opt.value,
            text: opt.textContent || '',
            lat: opt.dataset.lat || '',
            lon: opt.dataset.lon || '',
            name: (opt.dataset.name || '').toLowerCase(),
        })) : [];

        const updateDistanceStatus = () => {
            if (!select || !statusEl) {
                return;
            }
            const opt = select.options[select.selectedIndex];
            if (!opt || !opt.value) {
                statusEl.textContent = '';
                statusEl.removeAttribute('data-error');
                return;
            }
            const lat = parseFloat(opt.dataset.lat || '');
            const lon = parseFloat(opt.dataset.lon || '');
            if (Number.isNaN(locLat) || Number.isNaN(locLon) || Number.isNaN(lat) || Number.isNaN(lon) || Number.isNaN(radiusKm)) {
                statusEl.textContent = '';
                return;
            }
            const dist = haversineKm(locLat, locLon, lat, lon);
            if (dist > radiusKm) {
                statusEl.textContent = `Ta placówka dowozi do ${formatKm(radiusKm)}\u00A0km. Twoja miejscowość jest w odległości ${formatKm(dist)}\u00A0km.`;
                statusEl.className = 'mt-1 mb-0 text-sm font-semibold text-danger';
            } else {
                const feeNote = deliveryFee === 0 ? 'darmowy dowóz' : `opłata za dowóz: ${formatMoney(deliveryFee)}`;
                statusEl.textContent = `Odległość: ${formatKm(dist)}\u00A0km (w zasięgu dowozu do ${formatKm(radiusKm)}\u00A0km, ${feeNote}).`;
                statusEl.className = 'mt-1 mb-0 text-sm text-text-2';
            }
        };

        const syncVisibility = () => {
            const checked = block.querySelector('[data-fulfilment-radio]:checked');
            const selectedValue = checked ? checked.value : 'pickup';
            const isDelivery = selectedValue === 'delivery';
            const isShipping = selectedValue.startsWith('shipping:') || selectedValue === 'shipping';
            const requiresOnline = isDelivery || isShipping;

            if (deliveryFields) {
                deliveryFields.hidden = !isDelivery;
            }
            if (select) {
                select.required = isDelivery;
            }
            deliveryRequiredInputs.forEach((input) => {
                input.required = isDelivery;
            });

            if (shippingFields) {
                shippingFields.hidden = !isShipping;
            }
            shippingRequiredInputs.forEach((input) => {
                input.required = isShipping;
            });

            if (pickupLabel && pickupRadio) {
                pickupLabel.hidden = requiresOnline;
                pickupRadio.disabled = requiresOnline;
            }
            if (deliveryOnlyLabel && onlineRadio) {
                deliveryOnlyLabel.hidden = !requiresOnline;
                onlineRadio.disabled = !requiresOnline;
            }
            if (requiresOnline && onlineRadio) {
                onlineRadio.disabled = false;
                onlineRadio.checked = true;
            } else if (!requiresOnline && pickupRadio && (!onlineRadio || onlineRadio.disabled)) {
                pickupRadio.disabled = false;
                pickupRadio.checked = true;
            }

            if (isDelivery) {
                updateDistanceStatus();
            }
            refreshTotal();
        };

        radios.forEach((radio) => radio.addEventListener('change', syncVisibility));

        if (select) {
            select.addEventListener('change', updateDistanceStatus);
        }

        if (searchInput && select) {
            searchInput.addEventListener('input', () => {
                const needle = searchInput.value.trim().toLowerCase();
                const currentValue = select.value;
                select.innerHTML = '';
                allOptions.forEach((item) => {
                    if (item.value === '' || needle === '' || item.text.toLowerCase().includes(needle) || item.name.includes(needle)) {
                        const opt = document.createElement('option');
                        opt.value = item.value;
                        opt.textContent = item.text;
                        if (item.lat) opt.dataset.lat = item.lat;
                        if (item.lon) opt.dataset.lon = item.lon;
                        if (item.name) opt.dataset.name = item.name;
                        if (item.value === currentValue) opt.selected = true;
                        select.appendChild(opt);
                    }
                });
                updateDistanceStatus();
            });
        }

        syncVisibility();
    });
})();

// Baner zgody na ciasteczka: zapis bez przeładowania, ponowne otwarcie ze stopki i obsługa klawiatury.
(() => {
    const banner = document.querySelector('[data-cookie-banner]');
    if (!banner) {
        return;
    }

    const form = banner.querySelector('[data-cookie-form]');
    const toggle = banner.querySelector('[data-cookie-toggle]');
    const panel = banner.querySelector('[data-cookie-panel]');
    const closeBtn = banner.querySelector('[data-cookie-close]');
    const title = banner.querySelector('#cookie-banner-title');
    const personalizationInput = banner.querySelector('[data-cookie-personalization]');
    const marketingInput = banner.querySelector('[data-cookie-marketing]');
    const statisticsInput = banner.querySelector('[data-cookie-statistics]');
    const errorEl = banner.querySelector('[data-cookie-error]');
    const statusEl = banner.querySelector('[data-cookie-status]');
    const openers = document.querySelectorAll('[data-cookie-open]');

    if (!form || !toggle || !panel) {
        return;
    }

    let lastOpener = null;

    toggle.setAttribute('role', 'button');

    const setPanelOpen = (open, moveFocus = false) => {
        panel.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open && moveFocus && personalizationInput) {
            personalizationInput.focus();
        }
    };

    const showBanner = (openPanel, opener = null) => {
        lastOpener = opener;
        banner.hidden = false;
        if (closeBtn) {
            closeBtn.hidden = banner.dataset.needsBanner === '1';
        }
        setPanelOpen(openPanel, false);
        if (errorEl) {
            errorEl.hidden = true;
            errorEl.textContent = '';
        }
        if (title) {
            title.focus();
        }
    };

    const hideBanner = (restoreFocus = false) => {
        banner.hidden = true;
        setPanelOpen(false, false);
        if (restoreFocus && lastOpener && typeof lastOpener.focus === 'function') {
            lastOpener.focus();
            lastOpener = null;
        }
    };

    const handleToggle = (event) => {
        event.preventDefault();
        const willOpen = panel.hidden;
        setPanelOpen(willOpen, willOpen);
    };

    toggle.addEventListener('click', handleToggle);
    toggle.addEventListener('keydown', (event) => {
        if (event.key === ' ') {
            handleToggle(event);
        }
    });

    openers.forEach((opener) => {
        opener.addEventListener('click', (event) => {
            event.preventDefault();
            showBanner(true, opener);
        });
    });

    if (closeBtn) {
        closeBtn.addEventListener('click', (event) => {
            if (banner.dataset.needsBanner === '0') {
                event.preventDefault();
                hideBanner(true);
            }
        });
    }

    banner.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }

        if (banner.dataset.needsBanner === '0') {
            event.preventDefault();
            hideBanner(true);
        } else if (!panel.hidden) {
            event.preventDefault();
            setPanelOpen(false, false);
            toggle.focus();
        }
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        const submitter = event.submitter;
        const action = submitter && submitter.getAttribute('name') === 'action'
            ? submitter.value
            : 'custom';
        const csrfInput = form.querySelector('input[name="_token"]');
        const csrf = csrfInput ? csrfInput.value : '';
        const submitButtons = Array.from(form.querySelectorAll('button[type="submit"]'));

        if (errorEl) {
            errorEl.hidden = true;
            errorEl.textContent = '';
        }

        submitButtons.forEach((btn) => {
            btn.disabled = true;
            btn.setAttribute('aria-busy', 'true');
        });

        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({
                    action,
                    personalization: Boolean(personalizationInput && personalizationInput.checked),
                    marketing: Boolean(marketingInput && marketingInput.checked),
                    statistics: Boolean(statisticsInput && statisticsInput.checked),
                }),
            });

            if (!response.ok) {
                throw new Error('consent_save_failed');
            }

            const data = await response.json();
            if (personalizationInput) {
                personalizationInput.checked = Boolean(data.personalization);
            }
            if (marketingInput) {
                marketingInput.checked = Boolean(data.marketing);
            }

            if (statisticsInput) {
                statisticsInput.checked = Boolean(data.statistics);
            }

            banner.dataset.needsBanner = '0';
            if (closeBtn) {
                closeBtn.hidden = false;
            }
            if (statusEl) {
                statusEl.textContent = 'Zapisano ustawienia ciasteczek.';
            }

            hideBanner(true);
            window.dispatchEvent(new CustomEvent('aikwarium:consent-changed', { detail: data }));
        } catch {
            if (errorEl) {
                errorEl.textContent = 'Nie udało się zapisać ustawień ciasteczek. Spróbuj ponownie.';
                errorEl.hidden = false;
            }
        } finally {
            submitButtons.forEach((btn) => {
                btn.disabled = false;
                btn.removeAttribute('aria-busy');
            });
        }
    });
})();

// Szuflada mobilna filtrów (<dialog>) oraz automatyczne wysłanie sortowania.
document.querySelectorAll('[data-filter-drawer-open]').forEach((trigger) => {
    const dialogId = trigger.getAttribute('data-filter-drawer-open') || '';
    const dialog = dialogId !== '' ? document.getElementById(dialogId) : null;
    if (!dialog || typeof dialog.showModal !== 'function') {
        return;
    }

    const closeDrawer = () => {
        if (dialog.open) {
            dialog.close();
        }
    };

    trigger.addEventListener('click', () => {
        if (dialog.open) {
            return;
        }
        document.body.classList.add('drawer-open');
        trigger.setAttribute('aria-expanded', 'true');
        dialog.showModal();
    });

    dialog.querySelectorAll('[data-filter-drawer-close]').forEach((closeButton) => {
        closeButton.addEventListener('click', closeDrawer);
    });

    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            closeDrawer();
        }
    });

    dialog.addEventListener('close', () => {
        document.body.classList.remove('drawer-open');
        trigger.setAttribute('aria-expanded', 'false');
        trigger.focus();
    });
});

document.querySelectorAll('select[data-auto-submit]').forEach((select) => {
    select.addEventListener('change', () => {
        select.form?.requestSubmit();
    });
});

// Formularz rejestracji firmy: ukrywanie oświadczenia o gatunkach zakazanych dla czystego usługodawcy.
(() => {
    const field = document.querySelector('[data-prohibited-species-field]');
    if (!field) {
        return;
    }

    const radios = Array.from(document.querySelectorAll('input[name="profile_type"]'));
    const checkbox = field.querySelector('input[name="prohibited_species"]');
    if (radios.length === 0) {
        return;
    }

    const sync = () => {
        const checked = radios.find((radio) => radio.checked);
        const isServiceOnly = checked && checked.value === 'service_provider';
        field.hidden = Boolean(isServiceOnly);
        if (checkbox) {
            checkbox.disabled = Boolean(isServiceOnly);
        }
    };

    radios.forEach((radio) => radio.addEventListener('change', sync));
    sync();
})();

// Neutralny zastępnik po błędzie ładowania zdjęcia w kafelku oferty (bez tekstu alternatywnego).
(() => {
    const showOfferImagePlaceholder = (img) => {
        img.hidden = true;
        const media = img.closest('.offer-card-media');
        const placeholder = media ? media.querySelector('[data-offer-placeholder]') : null;
        if (placeholder) {
            placeholder.hidden = false;
        }
        const card = img.closest('[data-offer-card]');
        const caption = card ? card.querySelector('[data-offer-photo-caption]') : null;
        if (caption) {
            caption.hidden = true;
        }
    };

    document.addEventListener('error', (event) => {
        const target = event.target;
        if (target instanceof HTMLImageElement && target.hasAttribute('data-offer-img')) {
            showOfferImagePlaceholder(target);
        }
    }, true);

    document.querySelectorAll('img[data-offer-img]').forEach((img) => {
        if (img instanceof HTMLImageElement && img.complete && img.naturalWidth === 0) {
            showOfferImagePlaceholder(img);
        }
    });
})();

document.querySelectorAll('[data-history-back]').forEach((button) => {
    if (window.history.length <= 1) {
        return;
    }
    button.hidden = false;
    button.addEventListener('click', () => {
        window.history.back();
    });
});

// Okno wyboru okolicy (<dialog>): miasto z podpowiedziami, promień i lokalizacja przeglądarki (zaokrąglona do 2 miejsc po przecinku).
(() => {
    const stripLocationParams = (rawUrl) => {
        try {
            const url = new URL(rawUrl, window.location.origin);
            url.searchParams.delete('miasto');
            url.searchParams.delete('promien');
            url.searchParams.delete('page');

            return url.pathname + (url.search ? url.search : '');
        } catch {
            return window.location.pathname;
        }
    };

    document.querySelectorAll('[data-location-picker-open]').forEach((trigger) => {
        const dialogId = trigger.getAttribute('data-location-picker-open') || '';
        const dialog = dialogId !== '' ? document.getElementById(dialogId) : null;
        if (!dialog || typeof dialog.showModal !== 'function') {
            return;
        }

        const errorEl = dialog.querySelector('[data-location-error]');
        const form = dialog.querySelector('[data-location-form]');
        const geoBtn = dialog.querySelector('[data-location-geolocate]');
        const radiusSelect = dialog.querySelector('[data-location-radius]');

        const showError = (message) => {
            if (!errorEl) {
                return;
            }
            errorEl.textContent = message;
            errorEl.hidden = message === '';
        };

        const closeDialog = () => {
            if (dialog.open) {
                dialog.close();
            }
        };

        trigger.addEventListener('click', () => {
            if (dialog.open) {
                return;
            }
            showError('');
            document.body.classList.add('drawer-open');
            dialog.showModal();
        });

        dialog.querySelectorAll('[data-location-dialog-close]').forEach((btn) => {
            btn.addEventListener('click', closeDialog);
        });

        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) {
                closeDialog();
            }
        });

        dialog.addEventListener('close', () => {
            document.body.classList.remove('drawer-open');
            trigger.focus();
        });

        if (form) {
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                showError('');

                const csrfInput = form.querySelector('input[name="_token"]');
                const cityInput = form.querySelector('input[name="city"]');
                const returnToInput = form.querySelector('input[name="return_to"]');
                const submitBtn = form.querySelector('button[type="submit"]');
                const returnTo = returnToInput ? returnToInput.value : window.location.href;

                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.setAttribute('aria-busy', 'true');
                }

                try {
                    const response = await fetch(form.getAttribute('action') || '/okolica', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': csrfInput ? csrfInput.value : '',
                        },
                        body: JSON.stringify({
                            city: cityInput ? cityInput.value.trim() : '',
                            radius: radiusSelect ? Number(radiusSelect.value) : null,
                            return_to: returnTo,
                        }),
                    });

                    const payload = await response.json().catch(() => ({}));
                    if (!response.ok) {
                        const msg = payload.message
                            || (payload.errors && payload.errors.city && payload.errors.city[0])
                            || 'Nie udało się zapisać okolicy.';
                        showError(msg);

                        return;
                    }

                    window.location.assign(stripLocationParams(returnTo));
                } catch {
                    showError('Nie udało się zapisać okolicy. Spróbuj ponownie.');
                } finally {
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.removeAttribute('aria-busy');
                    }
                }
            });
        }

        if (geoBtn) {
            geoBtn.addEventListener('click', () => {
                showError('');
                if (!navigator.geolocation) {
                    showError('Twoja przeglądarka nie obsługuje lokalizacji.');

                    return;
                }

                const endpoint = geoBtn.dataset.endpoint || '/okolica';
                const csrf = geoBtn.dataset.csrf || '';
                const returnTo = geoBtn.dataset.returnTo || window.location.href;

                geoBtn.disabled = true;
                geoBtn.setAttribute('aria-busy', 'true');

                navigator.geolocation.getCurrentPosition(
                    async (position) => {
                        try {
                            const response = await fetch(endpoint, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    Accept: 'application/json',
                                    'X-CSRF-TOKEN': csrf,
                                },
                                body: JSON.stringify({
                                    lat: Number(position.coords.latitude.toFixed(2)),
                                    lng: Number(position.coords.longitude.toFixed(2)),
                                    radius: radiusSelect ? Number(radiusSelect.value) : null,
                                    return_to: returnTo,
                                }),
                            });

                            if (!response.ok) {
                                throw new Error('location_save_failed');
                            }

                            window.location.assign(stripLocationParams(returnTo));
                        } catch {
                            showError('Nie udało się zapisać lokalizacji.');
                            geoBtn.disabled = false;
                            geoBtn.removeAttribute('aria-busy');
                        }
                    },
                    () => {
                        showError('Nie udało się ustalić lokalizacji. Wybierz miasto z listy.');
                        geoBtn.disabled = false;
                        geoBtn.removeAttribute('aria-busy');
                    },
                );
            });
        }
    });
})();
