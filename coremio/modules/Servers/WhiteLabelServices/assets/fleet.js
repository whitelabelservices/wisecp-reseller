(() => {
    'use strict';
    const root = document.querySelector('#wls-admin');
    if (!root) return;
    const labels = JSON.parse(root.dataset.labels);
    const t = key => Object.hasOwn(labels, key) ? labels[key] : '—';
    const node = (tag, text, className) => {
        const el = document.createElement(tag);
        if (text !== null) el.textContent = text;
        if (className) el.className = className;
        return el;
    };
    const saleAmount = value => root.lang==='tr' ? String(value).replace('.',',') : value;
    function facts(fields) {
        const list = node('dl', null, 'wf-facts');
        for (const [title, value, tone] of fields) {
            if (value === null || value === undefined || value === '') continue;
            const group = node('div', null);
            const dd = node('dd', value);
            if (tone) dd.dataset.tone = tone;
            group.append(node('dt', title), dd);
            list.append(group);
        }
        return list;
    }
    function importDetails(item) {
        const fields = [
            [t('local_id'), item.local_id ? '#' + item.local_id : ''],
            [t('service_id'), '#' + item.service_id],
            [t('fleet_customer'), '#' + item.customer + ' · ' + (item.customer_name || '—')],
            [t('fleet_product'), '#' + item.product_id + ' · ' + item.product],
            [t('status'), t('status_active')], [t('fleet_period'), t('plan_' + item.cycle)],
            [t('due'), item.due], [t('fleet_base'), item.base_price + ' ' + item.currency],
            [t('fleet_amount'), saleAmount(item.amount) + ' ' + item.currency, 'good'], [t('fleet_hostname'), item.hostname]
        ];
        if (item.pool) {
            const r = item.resources;
            fields.push([t('fleet_pool'), t('fleet_vms') + ' · ' + item.vm_count, 'warn'],
                [t('fleet_resources'), r.cpu + ' vCPU · ' + r.mem + ' MB · ' + r.disk + ' GB · ' + r.ips + ' IP']);
        } else {
            fields.push([t('vm_id'), item.vm_id], [t('power'), t(item.power)],
                [t('fleet_ips'), [item.ipv4, item.ipv6].filter(Boolean).join(' · ')]);
        }
        return facts(fields);
    }
    function powerDetails(item) {
        const fields = [
            [t('local_id'), '#' + item.local_id], [t('service_id'), item.service_id ? '#' + item.service_id : ''],
            [t('vm_id'), item.vm_id], [t('local_status'), item.local_status && (labels['status_' + item.local_status] || t(item.local_status))],
            [t('power'), item.power && t(item.power)], [t('fleet_proposed'), t('fleet_cmd_' + item.command),
                ['stop', 'review'].includes(item.command) ? 'warn' : ''],
            [t('fleet_result'), item.status && t('fleet_result_' + item.status), item.status === 'verified' ? 'good' : 'warn']
        ];
        return facts(fields);
    }
    function serviceDetails(item, kind) {
        return facts([
            [t('local_id'), item.local_id && '#' + item.local_id],
            [t('customer'), item.customer && '#' + item.customer],
            [t('fleet_product'), item.product_id && '#' + item.product_id],
            [t('service_id'), '#' + item.service_id],
            [t('fleet_target'), item.product],
            [t('vm_id'), item.vm_id],
            [t('fleet_vms'), item.vm_count],
            [t('due'), item.due, kind === 'cancel' ? 'warn' : ''],
            [t('local_status'), item.local_status && (labels['status_' + item.local_status] || t(item.local_status))],
            [t('fleet_result'), {requested: t('fleet_request_sent'), review: t('fleet_request_review'),
                detached: t('fleet_held')}[item.status], item.status === 'review' ? 'warn' : 'good']
        ]);
    }
    // Page, import and optional inventory searches share two request slots.
    function identities(inventory, entries, normalize, refreshFilter) {
        const copy = inventory.querySelector('[data-wf-identity-labels]')?.dataset;
        if (!copy) return () => {};
        const services = new Map();
        const pending = new Map();
        let active = 0;
        const queue = [];
        let timer;
        const tools = inventory.querySelector('[data-wf-scan-tools]');
        const toggle = tools.querySelector('[data-wf-scan]');
        const coverage = tools.querySelector('[data-wf-coverage]');
        const failed = tools.querySelector('[data-wf-failed]');
        const state = tools.querySelector('[data-wf-state]');
        const progress = tools.querySelector('progress');
        const help = tools.querySelector('#wf-scan-help');
        let scan = null, stopped = false, loaded = 0, errors = 0;
        function updateCoverage() {
            const complete = loaded === services.size;
            coverage.textContent = loaded + ' / ' + services.size;
            progress.max = services.size;
            progress.value = loaded;
            const notice = scan ? copy.scanning : complete ? copy.complete : stopped ? copy.stopped : '';
            if (state.textContent !== notice) state.textContent = notice;
            const errorText = errors ? errors + ' ' + copy.failed : '';
            if (failed.textContent !== errorText) failed.textContent = errorText;
            const action = scan ? copy.stop : loaded + errors === services.size ? copy.retry : stopped ? copy.resume : copy.start;
            if (toggle.textContent !== action) toggle.textContent = action;
            toggle.hidden = complete && !scan;
            tools.hidden = false;
            help.hidden = !search.value.trim() || complete || !!scan || stopped || errors > 0;
            search.setAttribute('aria-describedby',help.hidden ? 'wf-coverage' : 'wf-coverage wf-scan-help');
        }
        function stopScan(interrupted) {
            clearTimeout(scan.timer);
            scan = null;
            stopped = interrupted;
            updateCoverage();
        }
        // Pull one missing service at a time so stopping never leaves a backlog.
        function advanceScan() {
            if (!scan || scan.timer || document.hidden || active >= 2 || queue.length) return;
            for (const entry of scan.entries) {
                if (entry.status === 'loaded' || pending.has(entry.row.dataset.wlsService)) continue;
                scan.timer = setTimeout(() => {
                    scan.timer = null;
                    advanceScan();
                },scan.failures ? 600 : 50);
                request(entry,false,scan).catch(() => {});
                return;
            }
            if (!active) stopScan(false);
        }
        toggle.addEventListener('click',() => {
            if (scan) return stopScan(true);
            // Resume untouched services first. Repeatedly failing rows should not block later pages.
            const targets = [...services.values()].filter(entry => entry.status !== 'loaded');
            targets.sort((a,b) => Number(a.status === 'error') - Number(b.status === 'error'));
            scan = {entries:targets.values(), failures:0};
            updateCoverage();
            advanceScan();
        });
        function badge(key, value, text = value) {
            const el = node('span', text, 'wf-identity-' + key);
            el.setAttribute('data-wls-' + key, value);
            return el;
        }
        function render(entry, identity, status) {
            const {row} = entry;
            const name = row.querySelector('[data-wf-name]');
            const network = row.querySelector('[data-wf-network]');
            const power = row.querySelector('[data-wf-power]');
            name.replaceChildren();
            network.replaceChildren();
            power.replaceChildren();
            if (identity.label) {
                const label = badge('label', identity.label);
                label.title = copy.label;
                name.append(label);
            }
            if (identity.location) {
                const location = badge('location', identity.location);
                if (['tr','de','us'].includes(identity.country)) {
                    location.prepend(inventory.querySelector('[data-wf-country=' + identity.country + ']').content.cloneNode(true));
                }
                name.append(location);
            }
            if (['running','stopped'].includes(identity.power)) power.append(badge('power', identity.power, t(identity.power)));
            const delivery = power.parentElement.querySelector('.wa-badge');
            if (delivery && row.dataset.delivery === 'delivery_unknown') delivery.hidden = !!power.childElementCount;
            if (identity.ipv4) network.append(badge('ipv4', identity.ipv4));
            if (identity.ipv6) network.append(badge('ipv6', identity.ipv6));
            if (identity.members?.length) {
                const details = node('details',null,'wf-identity-members');
                details.append(node('summary',identity.members.length + ' VM'));
                for (const member of identity.members) {
                    const values = [member.label,member.ipv4,member.ipv6,member.power && t(member.power)].filter(Boolean);
                    details.append(node('small',values.join(' · ') || '—'));
                }
                network.append(details);
            }
            if (status === 'error') {
                const retry = node('button',copy.retry,'wa-row-link');
                retry.type = 'button';
                retry.addEventListener('click', () => request(entry,true).catch(() => {}));
                network.append(node('small',copy.unavailable),retry);
            } else if (!network.childElementCount) network.append(node('small',status === 'loaded' ? copy.empty : copy.loading));
            if (entry.status === 'loaded') loaded--;
            if (entry.status === 'error') errors--;
            if (status === 'loaded') loaded++;
            if (status === 'error') errors++;
            entry.identity = identity;
            entry.status = status;
            entry.text = entry.base + ' ' + normalize([identity.label, identity.location, identity.country, identity.ipv4,
                identity.ipv6, identity.power && t(identity.power), ...(identity.members || []).flatMap(vm =>
                    [vm.label,vm.ipv4,vm.ipv6,vm.power && t(vm.power)])].filter(Boolean).join(' '));
        }
        for (const entry of entries) {
            const sid = entry.row.dataset.wlsService;
            if (!sid) continue;
            const identity = JSON.parse(entry.row.dataset.wlsIdentity);
            services.set(sid,entry);
            entry.base = entry.text;
            entry.region = {country:identity.country,location:identity.location};
            entry.until = Date.now() + Number(entry.row.dataset.wlsTtl) * 1000;
            render(entry,identity,entry.row.dataset.wlsTtl === '0' ? 'idle' : 'loaded');
        }
        updateCoverage();
        async function load(job) {
            const {entry,sid} = job;
            const previous = entry.text;
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(),40000);
            try {
                const body = new FormData();
                for (const key of ['scope','token','server']) body.set(key,root.dataset[key]);
                body.set('operation','manage');
                body.set('action','service-identity');
                body.set('service_id',sid);
                const response = await fetch(root.dataset.url,{method:'POST',body,credentials:'same-origin',redirect:'error',
                    signal:controller.signal,headers:{'X-Requested-With':'XMLHttpRequest'}});
                const data = await response.json();
                const item = data.result;
                if (!response.ok || data.status !== 'successful' || String(item?.service_id) !== sid || !item.identity
                    || typeof item.identity !== 'object') throw new Error(data.code === 'service_busy' ? 'service_busy' : 'service_identity');
                entry.until = Date.now() + Math.max(0,Math.min(90,Number(item.ttl ?? 90))) * 1000;
                render(entry,item.identity,'loaded');
                if (scan && job.scan === scan) scan.failures = 0;
                job.resolve(item.identity);
            } catch (error) {
                render(entry,entry.region,'error');
                if (scan && job.scan === scan && ++scan.failures >= 3) stopScan(true);
                job.reject(new Error(error.message === 'service_busy' ? 'service_busy' : 'service_identity'));
            } finally {
                clearTimeout(timeout);
                pending.delete(sid);
                active--;
                updateCoverage();
                refreshFilter(entry,previous);
                drain();
            }
        }
        function drain() {
            while (active < 2 && queue.length) {
                const job = queue.shift();
                if (!job.explicit && !job.scan && (job.entry.row.hidden || document.hidden)) {
                    pending.delete(job.sid);
                    job.resolve(null);
                    continue;
                }
                active++;
                load(job);
            }
            advanceScan();
        }
        function request(entry,explicit,scan = null) {
            const sid = entry.row.dataset.wlsService;
            if (entry.until > Date.now() && entry.status === 'loaded') return Promise.resolve(entry.identity);
            const existing = pending.get(sid);
            if (existing) {
                if (explicit) existing.explicit = true;
                return existing.promise;
            }
            const job = {entry,sid,explicit,scan};
            job.promise = new Promise((resolve,reject) => Object.assign(job,{resolve,reject}));
            pending.set(sid,job);
            if (entry.status === 'error') {
                render(entry,entry.region,'idle');
                updateCoverage();
            }
            if (explicit) queue.unshift(job);
            else queue.push(job);
            drain();
            return job.promise;
        }
        root.wlsServiceIdentity = id => {
            const entry = services.get(String(id));
            return entry ? request(entry,true) : Promise.reject(new Error('service_identity'));
        };
        function schedule() {
            clearTimeout(timer);
            timer = setTimeout(() => {
                for (const entry of services.values()) {
                    if (!entry.row.hidden && entry.status !== 'error') request(entry,false).catch(() => {});
                }
            },180);
        }
        search.addEventListener('input',updateCoverage);
        document.addEventListener('visibilitychange',() => {
            schedule();
            advanceScan();
        });
        return schedule;
    }

    const narrow = matchMedia('(max-width:370px)');
    const pageSize = 12;
    const selectionLimit = 25;
    // Change only the visible slice. Keep the original rows, handlers and form controls.
    function pager(section, rows, onPage = () => {}) {
        const region = section.querySelector('.wa-scroll');
        const bars = [...section.querySelectorAll('[data-fleet-pages]')];
        const pageTitle = (value,total) => (narrow.matches ? '' : t('change_page') + ' ') + value + ' / ' + total;
        narrow.addEventListener('change',() => {
            for (const bar of bars) {
                const options = bar.querySelector('[data-page-pick]').options;
                for (const option of options) option.textContent = pageTitle(option.value,options.length);
            }
        });
        let page = 1;
        let matches = rows;
        let visible = rows;
        function show(number, source, refresh = false) {
            const pages = Math.max(1, Math.ceil(matches.length / pageSize));
            page = Math.max(1, Math.min(number, pages));
            const offset = (page - 1) * pageSize;
            for (const row of visible) row.hidden = true;
            visible = matches.slice(offset, offset + pageSize);
            for (const row of visible) row.hidden = false;
            for (const bar of bars) {
                bar.hidden = pages === 1;
                if (bar.hidden) continue;
                const pick = bar.querySelector('[data-page-pick]');
                if (pick.options.length !== pages) {
                    pick.replaceChildren(...Array.from({length:pages}, (_,i) =>
                        new Option(pageTitle(i + 1,pages),String(i + 1))));
                }
                pick.value = String(page);
                bar.querySelector('[data-page-range]').textContent = (offset + 1) + '–' + (offset + visible.length) + ' / ' + matches.length;
                bar.querySelector('[data-page-prev]').disabled = page === 1;
                bar.querySelector('[data-page-next]').disabled = page === pages;
            }
            onPage(visible,refresh,page);
            if (source && bars[1]?.contains(source)) {
                region.focus({preventScroll:true});
                region.scrollIntoView({block:'start'});
            } else if (source?.disabled) {
                bars[0].querySelector('[data-page-pick]').focus();
            }
        }
        for (const bar of bars) {
            bar.querySelector('[data-page-prev]').addEventListener('click', e => show(page - 1, e.currentTarget));
            bar.querySelector('[data-page-next]').addEventListener('click', e => show(page + 1, e.currentTarget));
            bar.querySelector('[data-page-pick]').addEventListener('change', e => show(Number(e.currentTarget.value), e.currentTarget));
        }
        return (filtered,refresh = false,requested = 1) => {
            matches = filtered;
            show(refresh ? page : requested,null,refresh);
        };
    }
    const requests = root.querySelector('[data-fleet-requests]');
    if (requests) {
        const rows = [...requests.querySelectorAll('tbody tr')];
        const showRequests = pager(requests, rows);
        showRequests(rows);
    }
    const inventory = root.querySelector('[data-inventory]');
    const search = inventory?.querySelector('[data-filter]');
    const summaryToggle = inventory?.querySelector('[data-wf-summary]');
    const summary = root.querySelector('.wa-cards');
    if (summaryToggle && summary) {
        const mobile = matchMedia('(max-width:650px)');
        summary.id = summaryToggle.getAttribute('aria-controls');
        function placeSummary() {
            summaryToggle.hidden = !mobile.matches;
            summary.hidden = mobile.matches && summaryToggle.getAttribute('aria-expanded') !== 'true';
            if (mobile.matches) inventory.querySelector('.wa-heading').after(summary);
            else inventory.before(summary);
        }
        summaryToggle.addEventListener('click',() => {
            summaryToggle.setAttribute('aria-expanded',String(summary.hidden));
            summary.hidden = !summary.hidden;
        });
        mobile.addEventListener('change',placeSummary);
        placeSummary();
    }
    const boxes = [...root.querySelectorAll('.wa-fleet input[name="ids[]"]')];
    const selected = () => boxes.filter(box => box.checked).map(box => box.value);
    if (search) {
        const form = inventory.querySelector('.wa-fleet');
        const clear = inventory.querySelector('[data-fleet-clear]');
        const counter = inventory.querySelector('[data-fleet-count]');
        const category = inventory.querySelector('[data-filter-category]');
        const all = category.options[0];
        const categoryTitle = all.textContent;
        const sizeCategory = () => { all.textContent = narrow.matches ? all.dataset.short : categoryTitle; };
        narrow.addEventListener('change',sizeCategory);
        sizeCategory();
        const more = inventory.querySelector('[data-wf-more]');
        const activeFilters = inventory.querySelector('[data-filter-count]');
        const state = inventory.querySelector('[data-filter-state]');
        more.hidden = false;
        more.addEventListener('click',()=>{
            const open = more.getAttribute('aria-expanded')!=='true';
            more.setAttribute('aria-expanded',String(open));
            inventory.classList.toggle('wf-filter-open',open);
        });
        inventory.classList.add('wf-filter-ready');
        const delivery = inventory.querySelector('[data-filter-delivery]');
        const risk = inventory.querySelector('[data-filter-risk]');
        const hideEnded = inventory.querySelector('[data-filter-ended]');
        const endedHint = inventory.querySelector('[data-ended-hint]');
        const totals = root.querySelectorAll('[data-open-count][data-all-count]');
        function updateTotals() {
            for (const node of totals) {
                const n = hideEnded.checked ? node.dataset.openCount : node.dataset.allCount;
                node.textContent = node.dataset.title ? node.dataset.title + ' (' + n + ')' : n;
            }
        }
        const selectPage = inventory.querySelector('[data-select-visible]');
        const selectedList = form.querySelector('[data-selected-list]');
        const selection = inventory.querySelector('[data-fleet-selection]');
        const reset = selection.querySelector('[data-clear-selection]');
        const empty = form.querySelector('[data-no-rows]');
        const rows = [...form.querySelectorAll('tbody tr')];
        const normalize = text => text.trim().normalize('NFD').replace(/\p{M}/gu,'').toLowerCase().replace(/ı/g,'i');
        const entries = rows.map(row => ({row, text:normalize(row.textContent), box:row.querySelector('[name="ids[]"]')}));
        let refreshPending = false;
        const scheduleDetails = identities(inventory, entries, normalize, (entry,previous) => {
            const term = normalize(search.value);
            if (!term || entry.text.includes(term) === previous.includes(term)) return;
            if (form.getAttribute('aria-busy') === 'true') refreshPending = true;
            else filterRows(true);
        });
        let current = [];
        const undo = inventory.querySelector('[data-wf-selection-undo]');
        const filters = [search,category,state,delivery,risk,hideEnded];
        const readFilters = () => filters.map(el => el.type === 'checkbox' ? el.checked : el.value);
        let previousFilters = readFilters(), restore = null, page = 1;
        const showMatches = pager(inventory, rows, (visible, refresh, number) => {
            page = number;
            if (!refresh) scheduleDetails();
            current = visible.map(row => row.querySelector('[name="ids[]"]')).filter(Boolean);
            updateSelection();
        });

        function updateSelection() {
            const ids = selected();
            const count = current.filter(box => box.checked).length;
            const full = ids.length >= selectionLimit;
            selectPage.disabled = !current.length || (full && !count);
            selectPage.checked = count > 0 && (count === current.length || full);
            selectPage.indeterminate = count > 0 && count < current.length;
            for (const box of current) box.disabled = full && !box.checked;
            const summary = t('selected') + ' ' + ids.length + ' / ' + selectionLimit;
            form.querySelector('[data-selected-count]').textContent = summary;
            selection.querySelector('[data-page-selected]').textContent = summary;
            selection.hidden = selectedList.hidden = !ids.length;
            selectedList.querySelector('span').textContent = ids.map(id => '#' + id).join(', ');
            for (const other of root.querySelectorAll('[data-fleet-other]')) {
                other.hidden = ids.length === count;
                other.querySelector('b').textContent = String(ids.length - count);
            }
            form.querySelector('[value=sync]').disabled = !ids.length;
        }
        function changed() {
            restore = null;
            undo.hidden = true;
            updateSelection();
            inventory.dispatchEvent(new Event('fleet-selection'));
        }
        function filterRows(refresh = false,requested = 1) {
            // An asynchronous detail match can add only an unbound row, never a selectable order.
            refresh = refresh === true;
            const before = !refresh && !restore ? boxes.filter(box => box.checked) : [];
            const term = normalize(search.value);
            const matches = [];
            let hiddenMatches = false;
            for (const {row, text, box} of entries) {
                const meets = text.includes(term) && (!category.value || category.value === row.dataset.category)
                    && (!state.value || state.value === row.dataset.state || state.value === 'wls:'+row.dataset.lifecycle)
                    && (!delivery.value || delivery.value === row.dataset.delivery)
                    && (!risk.checked || row.dataset.risk === '1');
                const ended = hideEnded.checked && row.dataset.ended === '1';
                if (meets && ended) hiddenMatches = true;
                if (meets && !ended) matches.push(row);
                // Filtering out a service drops its selection. Paging alone never does.
                else if (box) box.checked = false;
            }
            endedHint.hidden = !hiddenMatches;
            const count = [state.value,delivery.value,risk.checked].filter(Boolean).length;
            activeFilters.textContent = count ? '('+count+')' : '';
            const narrowed = Boolean(search.value || category.value || count);
            inventory.querySelector('[data-result-label]').hidden = !narrowed;
            inventory.querySelector('[data-scope-note]').hidden = !narrowed;
            clear.hidden = !(narrowed || !hideEnded.checked);
            counter.textContent = matches.length === rows.length ? String(rows.length) : matches.length + ' / ' + rows.length;
            empty.hidden = matches.length !== 0;
            if (before.some(box => !box.checked)) restore = {before,filters:previousFilters,page};
            if (restore) {
                undo.hidden = false;
                undo.querySelector('[data-dropped]').textContent = String(restore.before.filter(box => !box.checked).length);
            }
            previousFilters = readFilters();
            showMatches(matches,refresh,requested);
            if (!refresh) inventory.dispatchEvent(new Event('fleet-selection'));
        }
        undo.querySelector('[data-wf-undo]').addEventListener('click', () => {
            if (!restore || form.getAttribute('aria-busy') === 'true') return;
            const saved = restore;
            filters.forEach((el,i) => { el[el.type === 'checkbox' ? 'checked' : 'value'] = saved.filters[i]; });
            updateTotals();
            for (const box of boxes) box.checked = saved.before.includes(box);
            filterRows(false,saved.page);
            changed();
            const target = current.find(box => box.checked) || search;
            target.focus({preventScroll:true});
            target.scrollIntoView({block:'center'});
        });
        // The shared submit handler locks the form. Keep its external filters and
        // top pager in sync so the displayed selection always matches the request.
        const external = inventory.querySelectorAll(':scope > .wa-heading, :scope > .wa-tools, :scope > .wf-selection');
        new MutationObserver(() => {
            const busy = form.getAttribute('aria-busy') === 'true';
            for (const control of external) control.inert = busy;
            if (!busy && refreshPending) {
                refreshPending = false;
                filterRows(true);
            }
        }).observe(form, {attributes:true, attributeFilter:['aria-busy']});
        selectPage.addEventListener('change', () => {
            let remaining = selectionLimit - selected().length;
            for (const box of current) {
                if (!selectPage.checked) box.checked = false;
                else if (!box.checked && remaining > 0) {
                    box.checked = true;
                    remaining--;
                }
            }
            changed();
        });
        form.addEventListener('change', e => {
            if (e.target.name === 'ids[]') changed();
        });
        reset.addEventListener('click', () => {
            for (const box of boxes) box.checked = false;
            changed();
            (selectPage.disabled ? search : selectPage).focus();
        });
        const endedStatus = () => ['wls:cancelled','wls:terminated'].includes(state.value);
        hideEnded.addEventListener('change', () => {
            if (hideEnded.checked && endedStatus()) state.value = '';
            updateTotals();
            filterRows();
        });
        search.addEventListener('input', filterRows);
        state.addEventListener('change', () => {
            if (endedStatus()) hideEnded.checked = false;
            updateTotals();
            filterRows();
        });
        for (const control of [category, delivery, risk]) control.addEventListener('change', filterRows);
        clear.addEventListener('click', () => {
            search.value = category.value = state.value = delivery.value = '';
            risk.checked = false;
            hideEnded.checked = true;
            updateTotals();
            search.dispatchEvent(new Event('input'));
            search.focus();
        });
        updateTotals();
        filterRows();
    }
    const binding = root.querySelector('.wa-bind');
    if (binding?.elements.customer.readOnly) {
        const local = binding.elements.local_id;
        binding.elements.service_id.required = true;
        const setOwner = () => {
            binding.elements.customer.value = local.selectedOptions[0]?.dataset.wfOwner || '';
        };
        local.addEventListener('change',setOwner);
        // The shared matching handler sets the order silently and clears the customer.
        for (const button of root.querySelectorAll('[data-match]')) button.addEventListener('click',setOwner);
        setOwner();
    }
    function fleetPrompt(kind, items) {
        const tr = root.lang === 'tr';
        const row = items[0];
        if (kind === 'power') {
            const changes = items.filter(item => ['start', 'stop', 'verify'].includes(item.command));
            const lines = [tr ? changes.length+' hizmet için aşağıdaki işlemler uygulansın mı?'
                : 'Apply these actions to '+changes.length+(changes.length===1 ? ' service?' : ' services?')];
            for (const command of ['stop', 'start', 'verify']) {
                const ids = changes.filter(item => item.command === command).map(item => '#'+item.local_id);
                if (ids.length) lines.push(t('fleet_cmd_'+command)+' · '+ids.length+' (WISECP '+ids.slice(0,5).join(', ')+(ids.length > 5 ? '…' : '')+')');
            }
            if (changes.some(item => item.command === 'stop')) lines.push(tr
                ? 'Zorla kapatılan makinelerde kaydedilmemiş veriler kaybolabilir.'
                : 'A forced stop can cause unsaved data to be lost.');
            return lines.join('\n');
        }
        if (kind === 'import') return tr
            ? 'WLS #'+row.service_id+' için müşteri #'+row.customer+' adına 1 etkin hizmet oluşturulsun mu?\nMüşteri hemen erişebilir. Dönemlik fiyat · '+saleAmount(row.amount)+' '+row.currency
            : 'Create 1 active service for customer #'+row.customer+' using WLS #'+row.service_id+'?\nThe customer gets immediate access. Recurring price · '+row.amount+' '+row.currency;
        if (kind === 'unbind') return tr
            ? 'WISECP #'+row.local_id+' ile WLS #'+row.service_id+' bağlantısı kaldırılsın mı?\n1 hizmet beklemeye alınır. Yeniden eşleştirilene kadar müşteri erişemez.'
            : 'Unlink WISECP #'+row.local_id+' from WLS #'+row.service_id+'?\n1 service will be put on hold. Customer access stops until it is linked again.';
        return tr
            ? 'WLS #'+row.service_id+' için dönem sonu iptal talebi gönderilsin mi?\n1 hizmet etkilenir. Dönem sonu · '+row.due+'\nBu hizmeti kullanan müşteri kalmadığından emin olun.'
            : 'Request cancellation of WLS #'+row.service_id+' at the end of the term?\n1 service is affected. End date · '+row.due+'\nCheck that no customer still relies on this service.';
    }
    // ID re-entry is checked separately on guarded operations. Keep the original preview context intact.
    const snapshot = body => JSON.stringify([...body].filter(([key]) => key !== 'verify_id'));
    for (const form of root.querySelectorAll('form[data-fleet]')) {
        const kind = form.dataset.fleet;
        const power = kind === 'power';
        const guarded = kind === 'cancel' || kind === 'unbind';
        const selector = kind === 'unbind' ? form.elements.local_id : form.elements.service_id;
        const submit = form.querySelector('[data-fleet-apply]');
        const preview = form.querySelector('[data-fleet-preview]');
        const review = form.querySelector('[data-fleet-confirm]');
        const stop = form.querySelector('[data-fleet-stop]');
        const results = form.querySelector('[data-fleet-items]');
        const refresh = form.querySelector('[data-fleet-refresh]');
        const output = form.querySelector('output');
        let plan;
        let busy = false;
        let revision = 0;
        let timer;
        let completed = false;
        function update() {
            const ids = power ? selected() : [];
            if (power) form.querySelector('[data-fleet-selected]').textContent = t('selected') + ' ' + ids.length + ' / ' + selectionLimit;
            preview.disabled = busy || completed || (power && (!ids.length || ids.length > selectionLimit))
                || (kind === 'import' && form.dataset.match !== 'ready');
            submit.disabled = busy || !plan || review.hidden || (kind === 'import' && form.dataset.match !== 'ready')
                || (guarded && (!selector.value || form.elements.verify_id.value !== selector.value));
        }
        function invalidate() {
            revision++;
            clearTimeout(timer);
            plan = null;
            review.hidden = true;
            if (guarded) form.elements.verify_id.value = '';
            results.replaceChildren();
            output.textContent = '';
            output.classList.remove('wa-error');
            refresh.hidden = true;
            update();
        }
        function expired(focus = true) {
            invalidate();
            output.textContent = t('fleet_changed');
            output.classList.add('wa-error');
            if (focus) output.focus();
        }
        if (power) {
            inventory?.addEventListener('fleet-selection', invalidate);
        } else {
            const attr = 'data-fleet-' + (guarded ? kind : 'source');
            for (const button of root.querySelectorAll('[' + attr + ']')) {
                button.addEventListener('click', () => {
                    if (busy || completed) return;
                    invalidate();
                    selector.value = button.getAttribute(attr);
                    selector.dispatchEvent(new Event('change',{bubbles:true}));
                    const details = form.closest('details');
                    if (details) details.open = true;
                    form.closest('section').scrollIntoView({block: 'start'});
                    (guarded ? selector : form.querySelector('[data-client-picker]') || form.elements.customer).focus({preventScroll: true});
                });
            }
        }
        form.addEventListener('wls:match',update);
        form.addEventListener('input', event => review.contains(event.target) ? update() : invalidate());
        form.addEventListener('change', event => review.contains(event.target) ? update() : invalidate());
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const button = event.submitter;
            if (busy || completed || ![preview, submit].includes(button) || button.disabled) return;
            const apply = button === submit;
            const body = new FormData(form);
            if (power) for (const id of selected()) body.append('ids[]', id);
            if (kind === 'unbind') body.set('service_id', selector.selectedOptions[0].dataset.remote);
            const context = snapshot(body);
            const expires = Date.now() + 300000;
            if (apply) {
                if (!plan || plan.context !== context || Date.now() >= plan.expires) return expired();
                if (!window.confirm(plan.message)) return;
                if (!plan || Date.now() >= plan.expires) return expired();
                body.set('receipt', plan.receipt);
                body.set('confirm', '1');
                body.set('confirm_'+kind, '1');
                if (plan.forceStop) body.set('confirm_stop', '1');
            }
            for (const key of ['scope', 'token', 'server']) body.set(key, root.dataset[key]);
            body.set('operation', 'manage');
            body.set('action', button.value);
            busy = true;
            invalidate();
            const request = revision;
            const inputs = [...form.querySelectorAll('input,select')];
            for (const input of inputs) input.disabled = true;
            form.setAttribute('aria-busy', 'true');
            output.textContent = t('load');
            try {
                const response = await fetch(root.dataset.url, {
                    method: 'POST', body, credentials: 'same-origin', redirect: 'error',
                    headers: {'X-Requested-With': 'XMLHttpRequest'}
                });
                const data = await response.json();
                if (request !== revision && !apply) return;
                if (!response.ok || data.status !== 'successful') {
                    const allowed = ['fleet_local', 'fleet_duplicate', 'fleet_source', 'fleet_vm', 'fleet_price',
                        'fleet_product_match', 'fleet_due', 'fleet_cycle', 'fleet_changed', 'fleet_catalog_missing',
                        'fleet_unbind_error', 'fleet_cancel_error',
                        'fleet_busy', 'fleet_disabled', 'fleet_unsafe', 'fleet_unconfirmed'];
                    throw new Error(allowed.includes(data.code) ? data.code : 'fleet_error');
                }
                const {items, receipt: token} = data.result;
                if (!Array.isArray(items) || !items.length || (!apply && !token)) throw new Error('fleet_error');
                if (!apply && power) {
                    const ids = body.getAll('ids[]');
                    if (items.length !== ids.length || items.some((row,i) => String(row.local_id) !== ids[i])) throw new Error('fleet_changed');
                }
                if (!apply && kind === 'import' && (items.length !== 1 || ['service_id','product_id','customer'].some(key =>
                    String(items[0][key]) !== body.get(key)))) throw new Error('fleet_changed');
                if (guarded && (items.length !== 1 || String(items[0].service_id) !== body.get('service_id')
                    || (kind === 'unbind' && String(items[0].local_id) !== body.get('local_id')))) throw new Error('fleet_changed');
                for (const row of items) results.append(guarded ? serviceDetails(row, kind)
                    : (power ? powerDetails(row) : importDetails(row)));
                const uncertain = items.some(row => row.command === 'review' || row.status === 'review');
                const available = !power || items.some(row => ['start', 'stop', 'verify'].includes(row.command));
                if (!apply && available) {
                    if (Date.now() >= expires) return expired();
                    const forceStop = power && items.some(row => row.command === 'stop');
                    plan = {context, expires, receipt:token, forceStop, message:fleetPrompt(kind, items)};
                    review.hidden = false;
                    if (power) stop.hidden = !forceStop;
                    timer = setTimeout(() => expired(false), expires - Date.now());
                }
                completed = apply && !power;
                refresh.hidden = !apply;
                const success = {power: 'fleet_complete', import: 'fleet_imported', unbind: 'fleet_unbound',
                    cancel: uncertain ? 'fleet_cancel_pending' : 'fleet_requested'};
                output.textContent = t(apply ? success[kind] : (available ? 'fleet_ready' : 'fleet_unchanged'));
                if (power && uncertain) output.textContent += ' ' + t('fleet_check');
                if (apply) {
                    root.wlsToast?.show(button.value, uncertain ? 'warning' : 'success');
                    results.scrollIntoView({block: 'nearest'});
                }
            } catch (error) {
                if (request !== revision && !apply) return;
                output.textContent = t(error.message?.startsWith('fleet_') ? error.message : 'fleet_error');
                output.classList.add('wa-error');
                root.wlsToast?.show('fleet-' + kind, 'error');
                refresh.hidden = false;
                output.focus();
            } finally {
                for (const input of inputs) input.disabled = completed;
                form.removeAttribute('aria-busy');
                busy = false;
                update();
            }
        });
        update();
    }
})();
