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
        const svgNs = 'http://www.w3.org/2000/svg';

        const createSvgIcon = (className, pathD) => {
            const svg = document.createElementNS(svgNs, 'svg');
            svg.setAttribute('class', className);
            svg.setAttribute('viewBox', '0 0 24 24');
            svg.setAttribute('fill', 'none');
            svg.setAttribute('stroke', 'currentColor');
            svg.setAttribute('stroke-width', '1.5');
            svg.setAttribute('aria-hidden', 'true');
            const path = document.createElementNS(svgNs, 'path');
            path.setAttribute('stroke-linecap', 'round');
            path.setAttribute('stroke-linejoin', 'round');
            path.setAttribute('d', pathD);
            svg.appendChild(path);

            return svg;
        };

        const createPlaceholder = (hidden) => {
            const placeholder = document.createElement('div');
            placeholder.className = 'offer-card-placeholder';
            placeholder.setAttribute('aria-hidden', 'true');
            placeholder.setAttribute('data-offer-placeholder', '');
            if (hidden) {
                placeholder.hidden = true;
            }
            placeholder.appendChild(createSvgIcon(
                'offer-card-placeholder-icon',
                'm2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z',
            ));

            return placeholder;
        };

        items.forEach((item) => {
            const li = document.createElement('li');
            li.className = 'card offer-card offer-card-compact';
            li.setAttribute('data-offer-card', '');
            li.setAttribute('data-offer-id', String(item.offer_id));

            const media = document.createElement('div');
            media.className = 'offer-card-media';
            if (item.thumbnail_url) {
                const img = document.createElement('img');
                img.src = item.thumbnail_url;
                img.alt = '';
                img.width = 400;
                img.height = 300;
                img.loading = 'lazy';
                img.decoding = 'async';
                img.className = 'offer-card-img';
                img.setAttribute('data-offer-img', '');
                media.appendChild(img);
                media.appendChild(createPlaceholder(true));
            } else {
                media.appendChild(createPlaceholder(false));
            }
            if (item.is_promo) {
                const badges = document.createElement('div');
                badges.className = 'offer-card-badges';
                const promoBadge = document.createElement('span');
                promoBadge.className = 'offer-card-badge offer-card-badge-promo';
                promoBadge.textContent = 'Promocja';
                badges.appendChild(promoBadge);
                media.appendChild(badges);
            }
            li.appendChild(media);

            if (item.thumbnail_url && item.thumbnail_is_fallback && item.photo_fallback_caption) {
                const caption = document.createElement('p');
                caption.className = 'offer-card-photo-caption';
                caption.setAttribute('data-offer-photo-caption', '');
                caption.textContent = item.photo_fallback_caption;
                li.appendChild(caption);
            }

            const content = document.createElement('div');
            content.className = 'offer-card-content';

            const title = document.createElement('h4');
            title.className = 'offer-card-title';
            const link = document.createElement('a');
            link.href = item.catalog_url || '#';
            link.className = 'offer-card-link';
            const titleText = document.createElement('span');
            titleText.className = 'offer-card-title-text';
            titleText.textContent = item.name || '';
            link.appendChild(titleText);
            const ariaParts = [item.name || ''];
            if (item.variant) {
                ariaParts[0] = `${ariaParts[0]} (${item.variant})`;
            }
            if (item.shop_name) {
                ariaParts.push(item.shop_name);
            }
            link.setAttribute('aria-label', ariaParts.join(', '));
            title.appendChild(link);
            content.appendChild(title);

            if (item.variant) {
                const variantEl = document.createElement('p');
                variantEl.className = 'offer-card-variant';
                variantEl.textContent = `Wariant: ${item.variant}`;
                content.appendChild(variantEl);
            }

            if (item.shop_name) {
                const seller = document.createElement('p');
                seller.className = 'offer-card-seller';
                if (item.shop_url) {
                    const shopLink = document.createElement('a');
                    shopLink.href = item.shop_url;
                    shopLink.className = 'offer-card-shop-link';
                    shopLink.setAttribute('aria-label', `${item.shop_name}, strona sklepu`);
                    shopLink.textContent = item.shop_name;
                    seller.appendChild(shopLink);
                } else {
                    const shopName = document.createElement('span');
                    shopName.textContent = item.shop_name;
                    seller.appendChild(shopName);
                }
                const sepSpan = document.createElement('span');
                sepSpan.className = 'offer-card-seller-sep';
                sepSpan.setAttribute('aria-hidden', 'true');
                sepSpan.textContent = ', ';
                seller.appendChild(sepSpan);
                const citySpan = document.createElement('span');
                citySpan.className = 'offer-card-city';
                citySpan.textContent = item.location_city || 'brak danych';
                seller.appendChild(citySpan);
                content.appendChild(seller);
            }

            if (item.delivery_label) {
                const deliveryEl = document.createElement('p');
                deliveryEl.className = 'offer-card-delivery';
                deliveryEl.title = item.delivery_title || item.delivery_label;
                deliveryEl.appendChild(createSvgIcon(
                    'offer-card-delivery-icon',
                    item.delivery_uses_truck
                        ? 'M8.25 18.75a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 0 1-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 0 0-3.213-9.193 2.056 2.056 0 0 0-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 0 0-10.026 0 1.106 1.106 0 0 0-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12'
                        : 'M13.5 21v-7.5a.75.75 0 0 1 .75-.75h3a.75.75 0 0 1 .75.75V21m-4.5 0H2.36m11.14 0H18m0 0h3.64m-1.39 0V9.349M3.75 21V9.349m0 0a3.001 3.001 0 0 0 3.75-.615A2.993 2.993 0 0 0 9.75 9.75c.896 0 1.7-.393 2.25-1.016a2.993 2.993 0 0 0 2.25 1.016c.896 0 1.7-.393 2.25-1.015a3.001 3.001 0 0 0 3.75.614m-16.5 0a3.004 3.004 0 0 1-.621-4.72l1.189-1.19A1.5 1.5 0 0 1 5.378 3h13.243a1.5 1.5 0 0 1 1.06.44l1.19 1.189a3 3 0 0 1-.621 4.72M6.75 18h3.75a.75.75 0 0 0 .75-.75V13.5a.75.75 0 0 0-.75-.75H6.75a.75.75 0 0 0-.75.75v3.75c0 .414.336.75.75.75Z',
                ));
                const deliverySpan = document.createElement('span');
                deliverySpan.className = 'offer-card-delivery-text tabular-nums';
                deliverySpan.textContent = item.delivery_label;
                deliveryEl.appendChild(deliverySpan);
                content.appendChild(deliveryEl);
            }

            if (item.delivery_from_label) {
                const deliveryCostEl = document.createElement('p');
                deliveryCostEl.className = 'offer-card-delivery-cost tabular-nums';
                deliveryCostEl.setAttribute('data-offer-delivery-cost', '');
                deliveryCostEl.textContent = item.delivery_from_label;
                content.appendChild(deliveryCostEl);
            }

            const footer = document.createElement('div');
            footer.className = 'offer-card-footer';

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
            footer.appendChild(priceWrap);

            const actions = document.createElement('div');
            actions.className = 'offer-card-actions offer-card-above';
            const addBtn = document.createElement('button');
            addBtn.type = 'button';
            addBtn.className = 'button offer-card-cta cart-modal-suggestion-btn';
            addBtn.setAttribute('data-cart-modal-add', '');
            addBtn.setAttribute('data-offer-id', String(item.offer_id));
            addBtn.setAttribute('aria-label', `Dodaj do koszyka: ${item.name || ''}`);
            addBtn.appendChild(createSvgIcon(
                'icon',
                'M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007ZM8.625 10.5a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm7.5 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z',
            ));
            const shortLabel = document.createElement('span');
            shortLabel.className = 'offer-card-cta-label-short';
            shortLabel.textContent = 'Do koszyka';
            addBtn.appendChild(shortLabel);
            const fullLabel = document.createElement('span');
            fullLabel.className = 'offer-card-cta-label-full';
            fullLabel.textContent = 'Dodaj do koszyka';
            addBtn.appendChild(fullLabel);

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
            footer.appendChild(actions);
            content.appendChild(footer);
            li.appendChild(content);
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
