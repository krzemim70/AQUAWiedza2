// Globalne okno po dodaniu do koszyka (<dialog>) z progiem darmowej dostawy i propozycjami z tej samej placówki.
(() => {
    const dialog = document.querySelector('[data-cart-modal]');
    if (!dialog || typeof dialog.showModal !== 'function' || typeof window.fetch !== 'function') {
        return;
    }

    const titleEl = dialog.querySelector('[data-cart-modal-title]');
    const liveEl = dialog.querySelector('[data-cart-modal-live]');
    const errorEl = dialog.querySelector('[data-cart-modal-error]');
    const thumbWrapEl = dialog.querySelector('[data-cart-modal-thumb-wrap]');
    const thumbEl = dialog.querySelector('[data-cart-modal-thumb]');
    const nameEl = dialog.querySelector('[data-cart-modal-name]');
    const metaEl = dialog.querySelector('[data-cart-modal-meta]');
    const priceEl = dialog.querySelector('[data-cart-modal-price]');
    const deliveryBox = dialog.querySelector('[data-cart-modal-delivery]');
    const deliveryTextEl = dialog.querySelector('[data-cart-modal-delivery-text]');
    const progressEl = dialog.querySelector('[data-cart-modal-progress]');
    const progressBarEl = dialog.querySelector('[data-cart-modal-progress-bar]');
    const deliverySubEl = dialog.querySelector('[data-cart-modal-delivery-sub]');
    const suggestionsSection = dialog.querySelector('[data-cart-modal-suggestions-section]');
    const suggestionsHeadingEl = dialog.querySelector('[data-cart-modal-suggestions-heading]');
    const suggestionsListEl = dialog.querySelector('[data-cart-modal-suggestions-list]');
    const goCartEl = dialog.querySelector('[data-cart-modal-go]');

    let lastTrigger = null;

    const formatCartCountLabel = (count) => {
        if (count === 1) {
            return '1 sztuka w koszyku';
        }
        const mod10 = count % 10;
        const mod100 = count % 100;
        if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) {
            return `${count} sztuki w koszyku`;
        }

        return `${count} sztuk w koszyku`;
    };

    const updateHeaderCartBadge = (count) => {
        if (typeof count !== 'number' || Number.isNaN(count)) {
            return;
        }
        document.querySelectorAll('[data-cart-nav-link]').forEach((link) => {
            let badge = link.querySelector('[data-cart-badge]');
            if (count <= 0) {
                if (badge) {
                    badge.remove();
                }

                return;
            }
            if (!badge) {
                badge = document.createElement('span');
                badge.className = 'nav-badge tabular-nums';
                badge.setAttribute('data-cart-badge', '');
                link.appendChild(document.createTextNode(' '));
                link.appendChild(badge);
            }
            badge.textContent = String(count);
            badge.setAttribute('aria-label', formatCartCountLabel(count));
        });
    };

    const showModalError = (message) => {
        if (!errorEl) {
            return;
        }
        if (message) {
            errorEl.textContent = message;
            errorEl.hidden = false;
        } else {
            errorEl.textContent = '';
            errorEl.hidden = true;
        }
    };

    const showFormError = (form, message) => {
        let box = form.querySelector('[data-cart-form-error]');
        if (!message) {
            if (box) {
                box.remove();
            }

            return;
        }
        if (!box) {
            box = document.createElement('p');
            box.className = 'field-error basis-full';
            box.setAttribute('role', 'alert');
            box.setAttribute('data-cart-form-error', '');
            form.appendChild(box);
        }
        box.textContent = message;
    };

    const firstValidationMessage = (payload) => {
        if (payload && typeof payload === 'object') {
            if (payload.errors && typeof payload.errors === 'object') {
                const keys = Object.keys(payload.errors);
                for (let i = 0; i < keys.length; i += 1) {
                    const list = payload.errors[keys[i]];
                    if (Array.isArray(list) && typeof list[0] === 'string' && list[0] !== '') {
                        return list[0];
                    }
                }
            }
            if (typeof payload.message === 'string' && payload.message !== '') {
                return payload.message;
            }
        }

        return 'Nie udało się dodać pozycji do koszyka.';
    };

    const closeModal = () => {
        if (dialog.open) {
            dialog.close();
        }
    };

    dialog.querySelectorAll('[data-cart-modal-close]').forEach((button) => {
        button.addEventListener('click', closeModal);
    });

    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            closeModal();
        }
    });

    dialog.addEventListener('close', () => {
        document.body.classList.remove('drawer-open');
        if (lastTrigger && typeof lastTrigger.focus === 'function' && document.contains(lastTrigger)) {
            lastTrigger.focus();
        }
        lastTrigger = null;
    });

    const sendCartAdd = async (url, csrf, offerId, qty) => fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrf,
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({
            offer_id: offerId,
            qty,
        }),
    });

    const renderSuggestions = (data) => {
        if (!suggestionsSection || !suggestionsListEl) {
            return;
        }
        const items = Array.isArray(data.suggestions) ? data.suggestions : [];
        suggestionsListEl.textContent = '';

        if (!data.upsell_enabled || items.length === 0) {
            suggestionsSection.hidden = true;

            return;
        }

        if (suggestionsHeadingEl) {
            const missingFree = Boolean(
                data.delivery
                && data.delivery.offers_delivery
                && data.delivery.free_from_grosze !== null
                && !data.delivery.free_reached,
            );
            suggestionsHeadingEl.textContent = missingFree
                ? 'Dobierz do darmowej dostawy z tej samej placówki'
                : 'Inne oferty z tej samej placówki';
        }

        const addUrl = dialog.dataset.cartAddUrl || '/koszyk';
        const csrf = dialog.dataset.csrf || '';

        items.forEach((item) => {
            const li = document.createElement('li');
            li.className = 'card offer-card offer-card-compact';
            li.setAttribute('data-offer-card', '');
            li.setAttribute('data-offer-id', String(item.offer_id));

            const body = document.createElement('div');
            body.className = 'offer-card-body';

            const media = document.createElement('div');
            media.className = 'offer-card-media';
            if (item.thumbnail_url) {
                const img = document.createElement('img');
                img.src = item.thumbnail_url;
                img.alt = item.name || '';
                img.width = 400;
                img.height = 300;
                img.loading = 'lazy';
                img.decoding = 'async';
                img.className = 'offer-card-img';
                media.appendChild(img);
            } else {
                const placeholder = document.createElement('div');
                placeholder.className = 'offer-card-placeholder';
                placeholder.setAttribute('aria-hidden', 'true');
                const span = document.createElement('span');
                span.textContent = 'Zdjęcie w przygotowaniu';
                placeholder.appendChild(span);
                media.appendChild(placeholder);
            }
            body.appendChild(media);

            const badges = document.createElement('div');
            badges.className = 'offer-card-badges';
            if (item.in_stock) {
                const badge = document.createElement('span');
                badge.className = 'offer-card-badge offer-card-badge-instock';
                badge.textContent = 'Na stanie';
                badges.appendChild(badge);
            }
            if (item.is_promo) {
                const promoBadge = document.createElement('span');
                promoBadge.className = 'offer-card-badge offer-card-badge-promo';
                promoBadge.textContent = 'Promocja';
                badges.appendChild(promoBadge);
            }
            body.appendChild(badges);

            const title = document.createElement('h4');
            title.className = 'offer-card-title';
            const link = document.createElement('a');
            link.href = item.catalog_url || '#';
            link.className = 'offer-card-link';
            link.textContent = item.name || '';
            const ariaParts = [item.name || ''];
            if (item.variant) {
                ariaParts[0] = `${ariaParts[0]} (${item.variant})`;
            }
            if (item.shop_name) {
                ariaParts.push(item.shop_name);
            }
            link.setAttribute('aria-label', ariaParts.join(', '));
            title.appendChild(link);
            body.appendChild(title);

            if (item.variant) {
                const variantEl = document.createElement('p');
                variantEl.className = 'offer-card-variant';
                variantEl.textContent = `Wariant: ${item.variant}`;
                body.appendChild(variantEl);
            }

            if (item.shop_name) {
                const seller = document.createElement('p');
                seller.className = 'offer-card-seller';
                if (item.shop_url) {
                    const shopLink = document.createElement('a');
                    shopLink.href = item.shop_url;
                    shopLink.className = 'offer-card-shop-link';
                    shopLink.setAttribute('aria-label', `${item.shop_name}, opinie i profil sklepu`);
                    shopLink.textContent = item.shop_name;
                    seller.appendChild(shopLink);
                } else {
                    const shopName = document.createElement('span');
                    shopName.textContent = item.shop_name;
                    seller.appendChild(shopName);
                }
                const dot = document.createElement('span');
                dot.setAttribute('aria-hidden', 'true');
                dot.textContent = '·';
                seller.appendChild(dot);
                const citySpan = document.createElement('span');
                citySpan.textContent = item.location_city || 'brak danych';
                seller.appendChild(citySpan);
                body.appendChild(seller);
            }

            const priceWrap = document.createElement('div');
            priceWrap.className = 'offer-card-price';
            const priceStrong = document.createElement('strong');
            priceStrong.className = 'font-semibold tabular-nums';
            priceStrong.textContent = item.price_formatted || '';
            priceWrap.appendChild(priceStrong);
            if (item.is_promo && item.promo_ends_label) {
                const promoInfo = document.createElement('span');
                promoInfo.className = 'ml-1 inline-flex items-center rounded-md border border-aqua bg-aqua-50 px-2 py-1 text-xs font-medium text-aqua-700';
                promoInfo.textContent = item.campaign_badge
                    ? `${item.campaign_badge} · ${item.promo_ends_label}`
                    : item.promo_ends_label;
                priceWrap.appendChild(promoInfo);
            }
            if (item.is_promo && item.lowest_prior_formatted) {
                const omni = document.createElement('p');
                omni.className = 'cart-modal-suggestion-omnibus tabular-nums';
                omni.textContent = item.lowest_prior_since_start
                    ? `Najniższa cena od rozpoczęcia sprzedaży: ${item.lowest_prior_formatted}`
                    : `Najniższa cena z ${item.lookback_days || 30} dni przed obniżką: ${item.lowest_prior_formatted}`;
                priceWrap.appendChild(omni);
            }
            body.appendChild(priceWrap);
            li.appendChild(body);

            const actions = document.createElement('div');
            actions.className = 'offer-card-actions offer-card-above';
            const addBtn = document.createElement('button');
            addBtn.type = 'button';
            addBtn.className = 'button button-secondary cart-modal-suggestion-btn';
            addBtn.setAttribute('data-cart-modal-add', '');
            addBtn.setAttribute('data-offer-id', String(item.offer_id));
            addBtn.setAttribute('aria-label', `Dodaj do koszyka: ${item.name || ''}`);
            addBtn.textContent = 'Dodaj do koszyka';

            addBtn.addEventListener('click', async () => {
                showModalError('');
                addBtn.disabled = true;
                addBtn.setAttribute('aria-busy', 'true');
                try {
                    const response = await sendCartAdd(addUrl, csrf, Number(item.offer_id), 1);
                    const payload = await response.json().catch(() => null);
                    if (response.ok && payload) {
                        updateHeaderCartBadge(payload.cart_count);
                        renderModal(payload, { fromSuggestion: true });
                        if (titleEl) {
                            titleEl.focus();
                        }

                        return;
                    }
                    if (response.status === 422) {
                        showModalError(firstValidationMessage(payload));
                    } else {
                        showModalError('Nie udało się dodać propozycji do koszyka. Spróbuj ponownie.');
                    }
                } catch {
                    showModalError('Brak połączenia z serwerem. Spróbuj ponownie.');
                } finally {
                    if (document.contains(addBtn)) {
                        addBtn.disabled = false;
                        addBtn.removeAttribute('aria-busy');
                    }
                }
            });

            actions.appendChild(addBtn);
            li.appendChild(actions);
            suggestionsListEl.appendChild(li);
        });

        suggestionsSection.hidden = false;
    };

    const renderModal = (data, options = {}) => {
        showModalError('');

        if (goCartEl && data.cart_url) {
            goCartEl.setAttribute('href', data.cart_url);
        }

        const added = data.added;
        if (added) {
            if (nameEl) {
                nameEl.textContent = added.name || '';
                nameEl.setAttribute('href', added.catalog_url || '#');
            }
            if (metaEl) {
                const parts = [];
                if (added.variant) {
                    parts.push(added.variant);
                }
                if (added.shop_name) {
                    const loc = added.location_name ? `, ${added.location_name}` : '';
                    parts.push(`${added.shop_name}${loc}`);
                }
                metaEl.textContent = parts.join(' · ');
            }
            if (priceEl) {
                const qtyAdded = Number(added.qty_added || 1);
                const qtyInCart = Number(added.qty_in_cart || qtyAdded);
                priceEl.textContent = qtyInCart > qtyAdded
                    ? `Dodano ${qtyAdded}\u00A0szt. (w koszyku: ${qtyInCart}\u00A0szt.) · ${added.price_formatted}`
                    : `${qtyAdded}\u00A0szt. · ${added.price_formatted}`;
            }
            if (thumbWrapEl && thumbEl) {
                if (added.thumbnail_url) {
                    thumbEl.setAttribute('src', added.thumbnail_url);
                    thumbEl.setAttribute('alt', added.name || '');
                    thumbWrapEl.hidden = false;
                } else {
                    thumbEl.setAttribute('src', '');
                    thumbEl.setAttribute('alt', '');
                    thumbWrapEl.hidden = true;
                }
            }
        }

        const delivery = data.delivery;
        if (deliveryBox && delivery && delivery.offers_delivery && delivery.free_from_grosze !== null) {
            const pct = typeof delivery.progress_percent === 'number' ? delivery.progress_percent : 0;
            if (deliveryTextEl) {
                const labelSuffix = delivery.threshold_label ? ` (${delivery.threshold_label})` : '';
                deliveryTextEl.textContent = delivery.free_reached
                    ? `Masz darmową dostawę${labelSuffix}`
                    : `Do darmowej dostawy brakuje Ci ${delivery.missing_formatted}${labelSuffix}`;
            }
            deliveryBox.classList.toggle('is-reached', Boolean(delivery.free_reached));
            if (progressEl) {
                progressEl.setAttribute('aria-valuenow', String(pct));
            }
            if (progressBarEl) {
                progressBarEl.style.width = `${pct}%`;
            }
            if (deliverySubEl) {
                const shopLabel = added && added.shop_name ? `W sklepie ${added.shop_name}` : 'W tej placówce';
                deliverySubEl.textContent = `${shopLabel}: ${delivery.subtotal_formatted} z ${delivery.free_from_formatted}`;
            }
            deliveryBox.hidden = false;
        } else if (deliveryBox) {
            deliveryBox.hidden = true;
        }

        renderSuggestions(data);

        if (liveEl) {
            const itemName = added && added.name ? added.name : 'pozycję';
            liveEl.textContent = options.fromSuggestion
                ? `Dodano ${itemName} do koszyka. Zaktualizowano próg dostawy i listę propozycji.`
                : `Dodano ${itemName} do koszyka.`;
        }
    };

    document.addEventListener('submit', async (event) => {
        const form = event.target instanceof HTMLFormElement ? event.target : null;
        if (!form || !form.hasAttribute('data-cart-add-form')) {
            return;
        }

        const actionUrl = form.getAttribute('action') || '';
        const offerInput = form.querySelector('input[name="offer_id"]');
        const qtyInput = form.querySelector('input[name="qty"], select[name="qty"]');
        const csrfInput = form.querySelector('input[name="_token"]');
        const offerId = offerInput ? Number(offerInput.value) : 0;
        const qty = qtyInput ? Number(qtyInput.value) : 1;
        const csrf = (csrfInput ? csrfInput.value : '') || dialog.dataset.csrf || '';

        if (!actionUrl || !Number.isInteger(offerId) || offerId <= 0 || !Number.isInteger(qty) || qty <= 0) {
            return;
        }

        event.preventDefault();
        showFormError(form, '');

        const submitButton = event.submitter instanceof HTMLElement
            ? event.submitter
            : form.querySelector('button[type="submit"], input[type="submit"]');

        if (submitButton) {
            submitButton.disabled = true;
            submitButton.setAttribute('aria-busy', 'true');
        }

        try {
            const response = await sendCartAdd(actionUrl, csrf, offerId, qty);
            const contentType = response.headers.get('content-type') || '';

            if (response.ok && contentType.includes('application/json')) {
                const data = await response.json();
                updateHeaderCartBadge(data.cart_count);
                renderModal(data);
                lastTrigger = submitButton || form;
                if (!dialog.open) {
                    document.body.classList.add('drawer-open');
                    dialog.showModal();
                }
                if (titleEl) {
                    titleEl.focus();
                }

                return;
            }

            if (response.status === 422 && contentType.includes('application/json')) {
                const payload = await response.json().catch(() => null);
                showFormError(form, firstValidationMessage(payload));

                return;
            }

            form.removeAttribute('data-cart-add-form');
            form.submit();
        } catch {
            form.removeAttribute('data-cart-add-form');
            form.submit();
        } finally {
            if (submitButton && document.contains(submitButton)) {
                submitButton.disabled = false;
                submitButton.removeAttribute('aria-busy');
            }
        }
    });
})();
