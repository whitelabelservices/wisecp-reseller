(() => {
    'use strict';
    const root = document.querySelector('#wls-admin');
    const panel = root?.querySelector('[data-catalog]');
    root?.querySelectorAll('[data-managed-product]').forEach(select => {
        const link = select.closest('form').querySelector('[data-edit-product]');
        const update = () => {
            const option = select.selectedOptions[0];
            link.hidden = !option?.dataset.editHref;
            if (link.hidden) return;
            link.href = option.dataset.editHref;
            link.setAttribute('aria-label', link.textContent.trim() + ' · ' + option.textContent);
        };
        select.addEventListener('change', () => {
            update();
        });
        update();
    });
    if (!panel) return;
    const labels = JSON.parse(root.dataset.labels);
    const get = sel => panel.querySelector(sel);
    const all = sel => Array.from(panel.querySelectorAll(sel));
    const field = key => get('[name="' + key + '"]');
    const search = get('[data-product-search]');
    const locationPicker = get('[data-location-picker]');
    const clearImported = get('[data-clear-imported]');
    const query = new URLSearchParams(location.search);
    const imports = new Set(query.getAll('focus_product').filter(id => /^[1-9]\d*$/.test(id)));
    let recent = imports.size > 1 && location.hash !== '#wa-import';
    for (const el of all('[data-loc]')) {
        const title = el.querySelector('.loc-title').textContent.trim();
        const option = new Option(title,el.dataset.loc);
        option.dataset.total = [...el.querySelectorAll('.loc-counts > span')].map(node=>node.textContent.trim()).join(', ');
        locationPicker.add(option);
    }
    const group = field('group_mode');
    const markup = field('markup');
    const brand = field('brand_prefix');
    const strip = field('strip_location');
    const hidden = field('hidden');
    const bulk = get('[data-bulk]');
    const checkAll = get('[data-all]');
    const undo = get('[data-undo-selection]');
    const mobileOrder = get('[data-mobile-order]');
    let previousView, restoreView;
    const quick = get('[data-quick]');
    const scope = get('[data-selection-scope]');
    const scopeHelp = scope.textContent;
    const pagers = all('[data-catalog-pager]');
    const pageSize = 15;
    const configure = get('[data-configure]');
    const empty = get('[data-empty]');
    const reset = get('[data-reset-catalog]');
    const switchMode = get('[data-switch-catalog]');
    const rows = all('[data-product]').map(tr => ({
        tr, ...tr.dataset, box: tr.querySelector('input'), nameCell: tr.querySelector('.product-name'),
        alt: tr.querySelector('.product-sub'), price: tr.querySelector('[data-sale]'),
        action: tr.querySelector('[data-row-action]')
    }));
    const installed = rows.filter(row => row.installed === '1');
    let existing = installed.length > 0 && location.hash !== '#wa-import';
    let place = 'all';
    let series = 'all';
    const publication = get('[data-catalog-state]');
    publication.addEventListener('change', () => filter());
    // A page only changes which rows are rendered. Selection belongs to the full filtered set.
    let filtered = [];
    let page = 1;
    const selectable = () => filtered.filter(row => !row.box.disabled);
    const selected = () => selectable().filter(row => row.box.checked);
    const lower = text => text.trim().toLocaleLowerCase(root.lang);
    const prefix = /^(?:DE|US|USA|TR|NYC|Germany|Frankfurt|New\s*York|Türkiye|Turkey|İstanbul|Istanbul)\s*[-–—:|]\s*/iu;
    function displayName(raw) {
        const text = raw.replace(/\s+/gu, ' ').trim();
        const city = text.match(prefix)?.[0] || '';
        const name = text.slice(city.length).replace(/^(?:(?:DC|DCHost|WLS|WhiteLabelServices)\s*[-–—:|]?\s+)+/iu, '');
        const value = brand.value.trim();
        const kept = strip.checked ? '' : city;
        return kept + (value ? value + ' ' : '') + name;
    }

    // WISECP uses eight decimal places for exchange rates. Keep the browser
    // estimate in integer units and round once, just like the server preview.
    const scale = 100000000n;
    function units(value) {
        if (!/^[0-9]{1,12}(?:\.[0-9]{1,8})?$/.test(value)) return null;
        const [whole, fraction = ''] = value.split('.');
        return BigInt(whole + fraction.padEnd(8, '0'));
    }
    // Localize only display strings. Comparisons, sorting and submitted values use decimal strings.
    const cycleOrder=panel.dataset.cycleOrder.split(',');
    const numberTR=new Intl.NumberFormat('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:2});
    const displayAmount = value => root.lang==='tr' && /^-?\d+(?:\.\d+)?$/.test(value) ? numberTR.format(value) : value;
    const displayPercent = value => root.lang==='tr' ? '%'+displayAmount(value) : value+'%';
    const rate = units(panel.dataset.rate);
    function sale(cost, margin) {
        if (!rate || !cost || margin === null || margin > 500n * scale) return '—';
        const divisor = scale ** 3n;
        const cents = (cost * rate * (100n * scale + margin) + divisor / 2n) / divisor;
        if (!cents) return '—';
        const fraction = panel.dataset.round99 === '1' ? '99' : String(cents % 100n).padStart(2, '0');
        return String(cents / 100n) + '.' + fraction;
    }
    function priceIndicator(el, value, cost) {
        const amount = units(value);
        el.textContent = '';
        el.removeAttribute('data-risk');
        if (amount === null || !cost || !rate) return;
        const converted = (cost * rate * 100n + scale * scale / 2n) / (scale * scale);
        const cents = amount * 100n / scale;
        const profit = cents - converted;
        const tone = profit < 0n ? 'margin_loss' : profit * 10n < cents ? 'margin_low' : '';
        if (tone) el.dataset.risk = tone;
        const basis = cents ? ((profit < 0n ? -profit : profit) * 10000n + cents / 2n) / cents : 0n;
        const hint = cents ? (profit < 0n ? '−' : '') + displayPercent(String(basis / 100n) + '.' + String(basis % 100n).padStart(2,'0')) : '—';
        el.textContent = (tone ? labels[tone] : labels.margin.replace(/\s*%$/, '')) + ' · ' + hint;
    }
    const collator = new Intl.Collator(root.lang, {numeric:true, sensitivity:'base'});
    const sortButtons = all('[data-sort]');
    let sortKey = '';
    let direction = 1;
    function sortRows() {
        if (!sortKey) return;
        const values = new Map(rows.map(row => [row, sortKey === 'name'
            ? row.nameCell.textContent
            : units(row[sortKey])]));
        rows.sort((a,b) => {
            const left = values.get(a), right = values.get(b);
            if (left === right) return Number(a.product) - Number(b.product);
            if (left === null || right === null) return left === null ? 1 : -1;
            return direction * (sortKey === 'name' ? collator.compare(left,right) : left < right ? -1 : 1);
        });
        const body = get('tbody');
        for (const row of rows) body.append(row.tr);
    }
    function sortBy(button) {
        direction = sortKey === button.dataset.sort ? -direction : 1;
        sortKey = button.dataset.sort;
        mobileOrder.value = sortKey + (direction === 1 ? ':asc' : ':desc');
        for (const el of sortButtons) el.parentElement.removeAttribute('aria-sort');
        button.parentElement.setAttribute('aria-sort', direction === 1 ? 'ascending' : 'descending');
        sortRows();
    }
    for (const button of sortButtons) button.addEventListener('click', () => {
        sortBy(button);
        filter();
    });
    mobileOrder.addEventListener('change', () => {
        const [key, order] = mobileOrder.value.split(':');
        sortKey = key;
        direction = order === 'asc' ? -1 : 1;
        sortBy(get('[data-sort="' + key + '"]'));
        filter();
    });
    function recalculate() {
        const margin = units(markup.value);
        const invalid = margin === null || margin > 500n * scale;
        get('[data-markup-error]').hidden = !invalid;
        markup.setAttribute('aria-invalid',String(invalid));
        for (const row of rows) {
            if (row.installed === '0') {
                row.nameCell.textContent = displayName(row.name);
                row.alt.hidden = row.nameCell.textContent === row.name;
            }
            const cost = units(row.cost);
            row.sale = sale(cost, margin);
            row.price.textContent = displayAmount(row.sale);
            priceIndicator(row.tr.querySelector('[data-sale-margin]'),row.sale,cost);
            priceIndicator(row.tr.querySelector('[data-current-margin]'),row.current,cost);
            // An unfinished percentage is temporary. Keep the selection across all pages.
            row.action.disabled = row.sale === '—';
            row.box.disabled = invalid ? !cost || !rate : row.action.disabled;
        }
        sortRows();
        filter(page);
    }
    function selection(removed = 0) {
        const available = selectable();
        if (quick) {
            const eligible = available.filter(row => row.family === 'vds');
            quick.hidden = existing || !eligible.length;
            const locations = [...new Set(eligible.map(row => row.place === 'other' ? labels.loc_other : row.place.toUpperCase()))];
            quick.querySelector('span').textContent = labels.select_vds.replace('{count}',eligible.length).replace('{locations}',locations.join(', '));
        }
        if (removed) {
            get('.filter-toolbar').after(scope);
            scope.textContent = labels.selection_cleared.replace('{count}',removed);
            scope.classList.add('wa-warning');
            if (restoreView) {
                scope.append(undo);
                undo.hidden = false;
            }
        }
        const checked = selected();
        const chosen = checked.length;
        const outside = checked.filter(row => row.tr.hidden).length;
        for (const pager of pagers) {
            pager.querySelector('[data-page-selection]').hidden = !chosen;
            pager.querySelector('[data-selected-total]').textContent = String(chosen);
            pager.querySelector('[data-outside-page]').textContent = String(outside);
        }
        get('[data-select-total]').textContent = String(available.length);
        checkAll.disabled = !available.length;
        checkAll.checked = chosen > 0 && chosen === available.length;
        checkAll.indeterminate = chosen > 0 && chosen !== available.length;
        bulk.disabled = !chosen || checked.some(row => row.action.disabled);
        bulk.classList.toggle('wc-idle',!chosen);
        get('[data-count]').textContent = String(chosen);
        get('[data-mobile-selection]').hidden = !chosen;
        get('[data-chosen-total]').textContent = String(chosen);
        get('[data-review-selected]').disabled = bulk.disabled;
        for (const row of rows) row.tr.classList.toggle('wa-selected', row.box.checked && !row.box.disabled);
    }
    function showPage(requested, removed = 0) {
        const pages = Math.max(1, Math.ceil(filtered.length / pageSize));
        page = Math.max(1, Math.min(requested, pages));
        const start = (page - 1) * pageSize;
        const end = Math.min(start + pageSize, filtered.length);
        filtered.forEach((row,index) => { row.tr.hidden = index < start || index >= end; });
        for (const pager of pagers) {
            pager.hidden = pages === 1;
            if (pager.hidden) continue;
            pager.querySelector('[data-range]').textContent = (start + 1) + '–' + end + ' / ' + filtered.length;
            pager.querySelector('[data-page-prev]').disabled = page === 1;
            pager.querySelector('[data-page-next]').disabled = page === pages;
            const select = pager.querySelector('[data-page-select]');
            if (select.options.length !== pages) {
                select.replaceChildren(...Array.from({length:pages}, (_,i) =>
                    new Option((i + 1) + ' / ' + pages, String(i + 1))));
            }
            select.value = String(page);
        }
        selection(removed);
    }
    for (const pager of pagers) {
        const select = pager.querySelector('[data-page-select]');
        function navigate(requested, control) {
            showPage(requested);
            // The bottom controls can move by several screens on the shorter last page.
            if (pager !== pagers[0] || control.disabled) {
                pagers[0].querySelector('[data-page-select]').focus({preventScroll:true});
            }
            if (pager !== pagers[0]) pagers[0].scrollIntoView({block:'start'});
        }
        pager.querySelector('[data-page-prev]').addEventListener('click', event => navigate(page - 1,event.currentTarget));
        pager.querySelector('[data-page-next]').addEventListener('click', event => navigate(page + 1,event.currentTarget));
        select.addEventListener('change', () => navigate(Number(select.value),select));
        pager.querySelector('[data-clear-selection]').addEventListener('click', () => {
            for (const row of selected()) row.box.checked = false;
            selectedByUser();
            select.focus({preventScroll:true});
        });
    }
    function filter(requested = 1) {
        clearImported.hidden = !recent;
        locationPicker.value = place;
        const term = lower(search.value);
        const exact = /^#[1-9][0-9]*$/.test(term);
        filtered = [];
        const before = rows.filter(row => row.box.checked);
        let removed = 0;
        const totals = {installed: 0, available: 0};
        const counts = {all:0,draft:0,published:0,review:0};
        for (const row of rows) {
            let matches = (!recent || imports.has(row.product)) && (place === 'all' || row.place === place) && (series === 'all' || row.family === series)
                && (exact ? '#' + row.product === term : lower('#' + row.product + ' ' + row.name + ' ' + row.nameCell.textContent).includes(term));
            if (matches && row.installed === '1') {
                counts.all++;
                counts[row.publication]++;
                if (publication.value !== 'all' && publication.value !== row.publication) matches = false;
            }
            if (matches) totals[row.installed === '1' ? 'installed' : 'available']++;
            const included = matches && (row.installed === '1') === existing;
            if (included) filtered.push(row);
            else row.tr.hidden = true;
            if ((!included || row.box.disabled) && row.box.checked) {
                row.box.checked = false;
                removed++;
            }
        }
        get('[data-location-total]').textContent = locationPicker.selectedOptions[0]?.dataset.total || '';
        get('[data-location-result]').textContent = String(filtered.length);
        for (const option of publication.options) {
            option.textContent = option.dataset.caption + ' (' + counts[option.value] + ')';
        }
        for (const el of all('[data-mode]')) el.querySelector('.badge').textContent = totals[el.dataset.mode];
        empty.hidden = filtered.length > 0;
        if (!filtered.length) {
            empty.querySelector('p').textContent = existing && installed.length === 0 ? labels.no_installed : labels.no_results;
            reset.hidden = !term && place === 'all' && series === 'all' && publication.value === 'all';
            switchMode.hidden = !(existing ? totals.available : totals.installed);
            switchMode.textContent = existing ? labels.available_tab : labels.installed_tab;
        }
        if (removed && !restoreView && previousView) restoreView = {...previousView, before, page};
        previousView = {existing, recent, place, series, publication:publication.value, search:search.value};
        showPage(requested,restoreView ? restoreView.before.filter(row => !row.box.checked).length : removed);
    }
    function active(key, value) {
        for (const el of all('[data-' + key + ']')) {
            const on = el.dataset[key] === value;
            el.classList.toggle('active', on);
            el.setAttribute('aria-pressed', String(on));
        }
    }
    function changeTab(isInstalled) {
        existing = isInstalled;
        if (!existing) {
            recent = false;
            publication.value = 'all';
        }
        active('mode', existing ? 'installed' : 'available');
        if (!existing && sortKey === 'current') sortBy(get('[data-sort="sale"]'));
        for (const el of all('[data-new]')) el.hidden = existing;
        for (const el of all('[data-existing]')) el.hidden = !existing;
        get('[data-name-heading]').textContent = existing ? labels.product : labels.product_preview;
        const saleHeading = get('[data-sort="sale"]');
        saleHeading.textContent = existing ? saleHeading.dataset.proposed : labels.price_sale;
        bulk.querySelector('span').textContent = existing ? labels.save_prices : labels.import;
        filter();
    }
    for (const el of all('[data-mode]')) el.addEventListener('click', () => changeTab(el.dataset.mode === 'installed'));
    clearImported.addEventListener('click', () => {
        recent = false;
        reset.click();
        const url = new URL(location.href);
        url.searchParams.delete('focus_product');
        history.replaceState(history.state,'',url);
    });
    locationPicker.addEventListener('change', () => {
        place = locationPicker.value;
        active('loc',place);
        filter();
    });
    for (const el of all('[data-loc]')) el.addEventListener('click', () => {
        place = el.dataset.loc;
        active('loc', place);
        filter();
    });
    for (const el of all('[data-series]')) el.addEventListener('click', () => {
        series = el.dataset.series;
        active('series', series);
        filter();
    });
    undo.addEventListener('click', () => {
        if (!restoreView) return;
        const saved = restoreView;
        for (const row of rows) row.box.checked = false;
        recent = saved.recent;
        place = saved.place;
        series = saved.series;
        publication.value = saved.publication;
        search.value = saved.search;
        active('loc',place);
        active('series',series);
        changeTab(saved.existing);
        for (const row of selectable()) row.box.checked = saved.before.includes(row);
        selectedByUser();
        showPage(saved.page);
        const target = selected().find(row => !row.tr.hidden)?.box || checkAll;
        target.focus({preventScroll:true});
        target.scrollIntoView({block:'center'});
    });
    function selectedByUser() {
        restoreView = null;
        undo.hidden = true;
        get('.wa-catalog-foot').prepend(scope);
        scope.textContent = scopeHelp;
        scope.classList.remove('wa-warning');
        selection();
    }
    quick?.addEventListener('click', () => {
        if (existing) return;
        for (const row of selectable()) if (row.family === 'vds') row.box.checked = true;
        selectedByUser();
    });
    checkAll.addEventListener('change', () => {
        for (const row of selectable()) row.box.checked = checkAll.checked;
        selectedByUser();
    });
    configure.addEventListener('click', () => {
        configure.setAttribute('aria-expanded', String(configure.getAttribute('aria-expanded') !== 'true'));
    });
    reset.addEventListener('click', () => {
        search.value = '';
        place = series = 'all';
        publication.value = 'all';
        active('loc',place);
        active('series',series);
        filter();
        search.focus();
    });
    switchMode.addEventListener('click', () => {
        changeTab(!existing);
        get('[data-mode].active').focus();
    });
    search.addEventListener('input', () => filter());
    for (const el of [markup, brand, strip]) el.addEventListener('input', recalculate);
    for (const row of rows) {
        row.box.addEventListener('change', selectedByUser);
        row.action.addEventListener('click', () => preview([row]));
    }
    bulk.addEventListener('click', () => preview(selected()));
    get('[data-review-selected]').addEventListener('click', () => preview(selected()));
    get('[data-clear-selected]').addEventListener('click', () => {
        for (const row of rows) row.box.checked = false;
        selectedByUser();
        checkAll.focus();
    });
    const target = imports.size === 1 && location.hash !== '#wa-import' ? query.get('focus_product') : null;
    const focused = rows.find(row => row.product === target);
    if (focused) {
        search.value = '#' + focused.product;
        existing = focused.installed === '1';
    }
    changeTab(existing);
    if (focused) requestAnimationFrame(() => {
        focused.tr.scrollIntoView({block:'center'});
        (focused.box.disabled ? search : focused.box).focus({preventScroll:true});
    });
    recalculate();

    const dialog = get('.wa-confirm');
    const title = get('#wa-confirm-title');
    const status = get('[data-message]');
    const offers = get('[data-offers]');
    const confirm = get('[data-confirm]');
    const progress = get('progress');
    let pending = null;
    let writing = false;
    let finished = false;
    let destination;
    function returnToList() {
        if (destination) location.assign(destination);
        else location.reload();
    }
    dialog.addEventListener('cancel', event => { if (writing) event.preventDefault(); });
    dialog.addEventListener('close', () => {
        pending = null;
        if (finished) returnToList();
    });
    function element(tag, text, className = '') {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text;
        return node;
    }
    async function request(action, params) {
        const body = new FormData();
        for (const key of ['scope', 'token', 'server']) body.set(key, root.dataset[key]);
        body.set('operation', 'manage');
        body.set('action', action);
        for (const [key, value] of Object.entries(params.values)) body.set(key, value);
        for (const row of params.rows) body.append('product_ids[]', row.product);
        if (action === 'import') body.set('confirm', '1');
        const response = await fetch(root.dataset.url, {
            method: 'POST', body, credentials: 'same-origin', redirect: 'error',
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        });
        const data = await response.json();
        if (action === 'product-publish') {
            const items = data.result?.items;
            if (!response.ok || data.status !== 'successful' || !Array.isArray(items) || items.length !== 1
                || String(items[0]?.product_id) !== params.values.product_id || String(items[0]?.local_id) !== params.values.local_id
                || items[0]?.status !== 'published') throw new Error('Unconfirmed publication');
            return;
        }
        if (!response.ok || data.status !== 'successful' || !Array.isArray(data.result?.items)
            || data.result.items.length !== params.rows.length
            || data.result.items.some((item,i) => String(item.id) !== params.rows[i].product)) {
            throw new Error('Unable to confirm the selection');
        }
        return data.result;
    }
    // Publication uses the native prices reviewed on this row, independent of
    // the import selection, proposed markup and new-product options.
    const publish = get('[data-publish-dialog]');
    const submit = publish.querySelector('[value=product-publish]');
    const dismiss = all('[data-publish-close]');
    const dismissText = get('[data-publish-dismiss]');
    const outcome = get('[data-publish-result]');
    const refresh = get('[data-publish-refresh]');
    let targetDraft = null;
    let publishing = false;
    publish.addEventListener('cancel', event => { if (publishing) event.preventDefault(); });
    publish.addEventListener('close', () => {
        targetDraft = null;
    });
    for (const button of dismiss) button.addEventListener('click', () => { if (!publishing) publish.close(); });
    refresh.addEventListener('click', () => location.reload());
    for (const row of installed) {
        const trigger = row.tr.querySelector('[data-publish-product]');
        if (!trigger) continue;
        trigger.addEventListener('click', () => {
            if (publishing || publish.open || dialog.open) return;
            targetDraft = {trigger,row};
            const template = row.tr.querySelector('[data-publish-details]');
            get('[data-publish-review]').replaceChildren(template.content.cloneNode(true));
            const margin = row.tr.querySelector('[data-current-margin]');
            const risk = get('[data-publish-risk]');
            risk.hidden = !margin.dataset.risk;
            risk.textContent = risk.hidden ? '' : labels.current_price+' · '+margin.textContent;
            submit.disabled = false;
            submit.hidden = false;
            refresh.hidden = true;
            outcome.textContent = '';
            outcome.classList.remove('wa-error');
            dismissText.textContent = labels.catalog_cancel;
            publish.showModal();
            publish.querySelector('.wa-dialog-body').scrollTop = 0;
        });
    }
    submit.addEventListener('click', async () => {
        if (!targetDraft || publishing || !publish.open || submit.disabled) return;
        const {trigger,row} = targetDraft;
        const product = row.nameCell.textContent.replace(/\s+/g,' ').trim();
        if (!window.confirm(product+' · WISECP #'+trigger.dataset.localId+'\n\n'+submit.dataset.question)) return;
        const values = {
            product_id:row.product, local_id:trigger.dataset.localId, category_id:panel.dataset.categoryId,
            publish_snapshot:trigger.dataset.snapshot, confirm:'1'
        };
        publishing = true;
        publish.setAttribute('aria-busy','true');
        outcome.textContent = labels.load;
        submit.disabled = true;
        for (const button of dismiss) button.disabled = true;
        try {
            await request('product-publish',{values,rows:[]});
            outcome.textContent = outcome.dataset.success;
            root.wlsToast?.show('product-publish');
            const badge = row.tr.querySelector('[data-publication-badge]') || row.tr.querySelector('.wa-item-title .wa-badge:not([data-exclusive-badge])');
            if (badge) {
                badge.textContent = labels.published;
                badge.dataset.tone = 'good';
            }
            for (const option of root.querySelectorAll('[data-managed-product] option')) {
                if (option.value !== values.product_id+'-'+values.local_id) continue;
                const parts = option.textContent.split(' · ');
                parts[parts.length-1] = labels.published;
                option.textContent = parts.join(' · ');
            }
            row.action.classList.replace('wls-btn-secondary','wls-btn-primary');
            trigger.remove();
            publish.addEventListener('close', () => row.action.focus({preventScroll:true}), {once:true});
        } catch {
            // A missing response can mean the write succeeded. Require a fresh read before retrying.
            outcome.textContent = labels.publish_error;
            root.wlsToast?.show('product-publish', 'error', 'publish_error');
            outcome.classList.add('wa-error');
            const retry = refresh.cloneNode(true);
            retry.removeAttribute('data-publish-refresh');
            retry.hidden = false;
            retry.addEventListener('click', () => location.reload());
            trigger.replaceWith(retry);
            refresh.hidden = false;
            publish.addEventListener('close', () => retry.focus({preventScroll:true}), {once:true});
        } finally {
            targetDraft = null;
            publishing = false;
            publish.removeAttribute('aria-busy');
            submit.hidden = true;
            for (const button of dismiss) button.disabled = false;
            dismissText.textContent = labels.close;
            outcome.focus();
        }
    });
    function render(result, written) {
        offers.replaceChildren();
        for (const item of result.items) {
            const box = element('div', '', 'wa-offer');
            box.append(element('strong', item.name + ' · #' + item.id));
            const review = item.status === 'review' || item.warnings?.length;
            const planned = !written && item.planned;
            const caption = review ? labels.catalog_review : (planned ? labels['catalog_plan_' + planned] : labels[item.status] || labels.unknown);
            const badge = element('span',caption + (item.local_id ? ' · WISECP #' + item.local_id : ''),'wa-badge');
            badge.dataset.tone = review || planned === 'skip' ? 'warn' : item.status === 'draft' || planned === 'draft' ? '' : 'good';
            box.append(badge);
            if (item.reseller_exclusive) {
                const exBadge = element('span', labels.reseller_exclusive_short || 'Reseller-exclusive', 'wa-badge');
                exBadge.dataset.tone = 'warn';
                box.append(exBadge);
                box.append(element('p', labels.reseller_cat77_short || '', 'wa-warning'));
            } else if (item.reseller_discount_rate > 0) {
                const pct = root.lang === 'tr' ? '%' + item.reseller_discount_rate : item.reseller_discount_rate + '%';
                const dBadge = element('span', (labels.reseller_discount_applied || 'Reseller discount') + ' -' + pct, 'wa-badge');
                dBadge.dataset.tone = 'good';
                box.append(dBadge);
            }
            if (planned === 'skip') {
                box.dataset.skip = '1';
                box.append(element('p',labels.catalog_before_skip,'wa-warning'));
            }
            if (planned === 'draft' && review) box.append(element('p',labels.catalog_before_draft,'wa-warning'));
            if (!written) {
                const details = [];
                if (!existing) details.push(item.group);
                details.push(labels.options_count + ' ' + item.options_count);
                box.append(element('small', details.join(' · ')));
                const lines = element('div', '', 'wa-terms');
                for (const cycle of cycleOrder) {
                    if (!Object.hasOwn(item.prices,cycle)) continue;
                    const value = item.prices[cycle];
                    const setup = item.setup?.[cycle];
                    const current = existing && item.current_prices?.[cycle];
                    const price = planned === 'skip'
                        ? (current ? labels.price_retained.replace('{price}',displayAmount(current)+' '+result.pricing.currency) : labels.catalog_plan_skip)
                        : (current ? displayAmount(current) + ' → ' : '') + displayAmount(value) + ' ' + result.pricing.currency;
                    const line = element('div', '');
                    line.append(element('small', labels['plan_' + cycle] || cycle), element('b', price));
                    const detail = item.margins?.[cycle];
                    if (detail) {
                        const code = result.pricing.currency;
                        const costLine = detail.list_cost && detail.list_cost !== detail.cost
                            ? (labels.reseller_list_cost || 'List') + ' ' + displayAmount(detail.list_cost) + ' → ' + labels.margin_cost + ' ' + displayAmount(detail.cost) + ' ' + code
                            : labels.margin_cost + ' · ' + displayAmount(detail.cost) + ' ' + code;
                        line.append(element('small',costLine));
                        for (const key of (planned === 'skip' ? ['current_'] : ['current_', ''])) {
                            const figure = detail[key + 'margin'];
                            const tone = detail[key + 'tone'];
                            if (figure == null && !tone) continue;
                            const amount = detail[key + 'profit'];
                            const title = key ? labels.margin_before : labels.margin_after;
                            const margin = element('small',title + ' · ' + (figure == null ? '—' : displayPercent(figure))
                                + ' (' + displayAmount(amount) + ' ' + code + ')' + (tone ? ' · ' + labels[tone] : ''));
                            if (tone) margin.dataset.risk = tone;
                            line.append(margin);
                        }
                    } else line.append(element('small',labels.margin_unavailable,'wa-warning'));
                    if (planned !== 'skip' && Number(setup)>0) line.append(element('small', labels.setup_amount + ' ' + displayAmount(setup) + ' ' + result.pricing.currency));
                    lines.append(line);
                }
                box.append(lines);
            }
            if (review) {
                if (written) box.append(element('p', existing ? labels.catalog_skip : labels.catalog_quarantine, 'wa-warning'));
                for (const warning of item.warnings || []) {
                    const message = labels[warning.code] || labels.catalog_review;
                    box.append(element('p', message + (warning.id ? ' · #' + warning.id : ''), 'wa-warning'));
                }
            }
            offers.append(box);
        }
    }
    async function preview(chosen) {
        if (dialog.open || !chosen.length || !markup.reportValidity() || !brand.reportValidity()) return;
        const params = {rows: chosen, values: {
            category_id: panel.dataset.categoryId, markup: markup.value,
            group_mode: existing ? 'by_location' : group.value,
            brand_prefix: existing ? '' : brand.value.trim(), strip_location: !existing && strip.checked ? '1' : '0',
            hidden: existing || hidden.checked ? '1' : '0', update_prices: existing ? '1' : '0'
        }};
        pending = params;
        confirm.disabled = true;
        confirm.textContent = existing ? labels.save_prices : labels.import;
        title.textContent = (existing ? labels.review_prices : labels.catalog_preview) + ' (' + chosen.length + ')';
        status.textContent = labels.catalog_wait;
        status.classList.remove('wa-error','wa-warning');
        offers.replaceChildren();
        progress.hidden = false;
        dialog.showModal();
        try {
            const result = await request('preview', params);
            if (params !== pending) return;
            const counts = {update:0,skip:0,draft:0,publish:0};
            for (const item of result.items) {
                const allowed = existing ? ['update','skip'] : ['publish','draft','skip'];
                if (!allowed.includes(item.planned) || (['update','publish'].includes(item.planned)
                    && (item.status === 'review' || item.warnings?.length))) throw new Error('Unverified write plan');
                counts[item.planned]++;
            }
            const summary = existing ? labels.catalog_update_summary : labels.catalog_add_summary;
            params.summary = summary.replace(/\{(update|skip|draft|publish)\}/g, (_,key)=>String(counts[key]));
            status.textContent = params.summary;
            status.classList.toggle('wa-warning', counts.skip > 0);
            render(result, false);
            const changed = result.items.some((item, i) => item.prices[chosen[i].cycle] !== chosen[i].sale);
            if (changed || result.pricing.currency !== panel.dataset.storeCode) {
                status.append(element('span', labels.price_changed, 'wa-warning'));
            }
            params.singleDraft = counts.draft === 1 && chosen.length === 1 && params.values.hidden === '1';
            if (params.singleDraft) confirm.textContent = root.lang==='tr' ? 'Taslak oluştur' : 'Create draft';
            params.writable = counts.update + counts.draft + counts.publish > 0;
            confirm.disabled = !params.writable;
            if (!params.writable) status.focus({preventScroll:true});
        } catch {
            if (params !== pending) return;
            status.textContent = labels.catalog_error;
            status.classList.add('wa-error');
            status.focus();
        } finally {
            if (params === pending) progress.hidden = true;
        }
    }
    confirm.addEventListener('click', async () => {
        if (finished) return returnToList();
        if (!pending?.writable || writing || confirm.disabled || !dialog.open) return;
        const question = pending.values.update_prices === '1' ? confirm.dataset.priceQuestion : confirm.dataset.importQuestion;
        if (!pending.singleDraft && !window.confirm(pending.summary+'\n\n'+question)) return;
        writing = true;
        confirm.disabled = true;
        for (const el of all('.wa-confirm [data-close-dialog]')) el.disabled = true;
        progress.hidden = false;
        status.textContent = labels.catalog_writing;
        try {
            const result = await request('import', pending);
            render(result, true);
            const imported = result.items.filter(item => item.local_id > 0 && item.status !== 'skipped');
            if (pending.values.update_prices === '0' && imported.length) {
                const url = new URL(location.href);
                url.hash = '';
                url.searchParams.delete('focus_product');
                for (const item of imported) url.searchParams.append('focus_product',item.id);
                destination = url.href;
                const single = imported.length === 1 && pending.values.hidden === '1';
                const label = single ? (root.lang==='tr'?'Taslağı göster':'View draft')
                    : (root.lang==='tr'?'Aktarılanları göster':'View imported products')+' ('+imported.length+')';
                const link = element('a',label,'wls-btn wls-btn-primary');
                link.href = destination;
                link.dataset.openImported = '';
                confirm.replaceWith(link);
                link.focus();
            }
            const needsReview = result.items.filter(item => ['review','skipped'].includes(item.status) || item.warnings?.length).length;
            status.textContent = needsReview ? labels.catalog_blocked + ' (' + needsReview + '/' + result.items.length + ')'
                : (root.lang === 'tr' ? 'İşlenen ürün sayısı' : 'Products processed') + ' · ' + result.items.length;
            root.wlsToast?.show(pending.values.update_prices === '1' ? 'catalog-prices' : 'import', needsReview ? 'warning' : 'success');
            status.classList.toggle('wa-warning', Boolean(needsReview));
        } catch {
            status.textContent = labels.write_error;
            root.wlsToast?.show('import', 'error', 'write_error');
            status.classList.add('wa-error');
            status.focus();
            offers.replaceChildren();
        } finally {
            title.textContent = labels.catalog_done;
            progress.hidden = true;
            pending = null;
            writing = false;
            finished = true;
            confirm.textContent = labels.reload_list;
            confirm.disabled = false;
            for (const el of all('.wa-confirm [data-close-dialog]')) el.disabled = false;
            get('.wa-dialog-actions [data-close-dialog]').hidden = true;
        }
    });
    all('[data-sync-specs]').forEach(button => {
        button.addEventListener('click', async () => {
            if (button.disabled) return;
            button.disabled = true;
            const productId = button.dataset.syncSpecs;
            const localId = button.dataset.localId;
            try {
                await request('product-specs-sync', {
                    rows: [],
                    values: {
                        product_id: productId,
                        local_id: localId,
                        category_id: panel.dataset.categoryId,
                        update_features: '1',
                    }
                });
                const diffBox = panel.querySelector('[data-spec-diff="' + productId + '"]');
                if (diffBox) diffBox.remove();
                button.textContent = labels.spec_synced || 'OK';
                root.wlsToast?.show('product-specs-sync', 'success');
            } catch {
                button.disabled = false;
                root.wlsToast?.show('product-specs-sync', 'error');
            }
        });
    });
})();
