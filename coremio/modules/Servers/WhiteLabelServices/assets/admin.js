(() => {
    'use strict';
    const root = document.querySelector('#wls-admin');
    if (!root) return;
    const feedback = root.wlsToast;
    const labels = JSON.parse(root.dataset.labels);
    const label = key => Object.prototype.hasOwnProperty.call(labels, key) ? labels[key] : key;

    // Keep the WISECP route, CSRF tokens and permission-filtered links.
    // Move the panel outside theme containers that create their own stacking context.
    document.body.append(root);
    root.setAttribute('role', 'region');
    root.setAttribute('aria-label', labels.panel);
    const find = s => root.querySelector(s);
    const sidebar = find('.wls-sidebar');
    const toggle = find('[data-menu]');
    const mobile = window.matchMedia('(max-width: 960px)');
    function menu(show) {
        sidebar.classList.toggle('open', show);
        sidebar.inert = mobile.matches && !show;
        find('.wls-main').inert = find('.wls-topbar').inert = mobile.matches && show;
        find('.wls-overlay').classList.toggle('open', show);
        toggle.setAttribute('aria-expanded', String(show));
        if (show) sidebar.querySelector('.wls-sidebar-close').focus();
    }
    toggle.addEventListener('click', () => menu(true));
    // A queued resize can arrive after the first tap on the mobile menu.
    // Only close a visible drawer when going back to the desktop layout.
    mobile.addEventListener('change', () => {
        if (!mobile.matches || !sidebar.classList.contains('open')) menu(false);
    });
    root.querySelectorAll('[data-close-menu]').forEach(el => el.addEventListener('click', () => {
        menu(false);
        toggle.focus();
    }));
    menu(false);
    // Presentation preferences stay local. Navigation remains permission-filtered by WISECP.
    const rail = find('[data-rail]');
    const money = find('[data-hide-money]');
    const remember = (key,value) => { try { localStorage.setItem('wls-admin-'+key,value); } catch {} };
    const saved = key => { try { return localStorage.getItem('wls-admin-'+key); } catch { return null; } };
    function railState(compact) {
        root.toggleAttribute('data-compact-rail', compact);
        rail.setAttribute('aria-expanded',String(!compact));
    }
    railState(saved('rail')==='compact');
    rail.addEventListener('click', () => {
        railState(!root.hasAttribute('data-compact-rail'));
        remember('rail',root.hasAttribute('data-compact-rail')?'compact':'full');
    });
    if (money) {
        function showAmounts(hidden) {
            root.toggleAttribute('data-concealed',hidden);
            money.setAttribute('aria-pressed',String(hidden));
            money.title=money.getAttribute('aria-label');
        }
        showAmounts(saved('amounts')==='hidden');
        money.addEventListener('click', () => {
            showAmounts(!root.hasAttribute('data-concealed'));
            remember('amounts',root.hasAttribute('data-concealed')?'hidden':'visible');
        });
    }
    for (const button of root.querySelectorAll('[data-invoice-actions]')) {
        const dialog = find('#' + button.getAttribute('aria-controls'));
        let opener = button;
        button.addEventListener('click', () => {
            opener = button;
            dialog.showModal();
        });
        // Only surface actions already authorized and rendered by the finance view.
        for (const shortcut of button.parentElement.querySelectorAll('[data-invoice-shortcut]')) {
            const action = shortcut.dataset.invoiceShortcut;
            const form = dialog.querySelector(action === 'pay' ? '.wo-pay' : '.wd-download');
            if (!form) {
                shortcut.remove();
                continue;
            }
            shortcut.hidden = false;
            if (action === 'pdf') form.querySelector('[value=pdf]').textContent = shortcut.title;
            shortcut.addEventListener('click', () => {
                opener = shortcut;
                dialog.dataset.invoiceMode = action;
                dialog.showModal();
                const target = action === 'pdf' ? form.querySelector('[value=pdf]')
                    : root.hasAttribute('data-concealed') ? dialog.querySelector('[data-reveal-invoice]')
                    : form.querySelector('[value=pay]');
                target.focus();
            });
        }
        dialog.querySelector('[data-reveal-invoice]')?.addEventListener('click', () => {
            dialog.setAttribute('data-revealed','');
            dialog.querySelector('.wo-pay [value=pay]').focus();
        });
        dialog.addEventListener('close', () => {
            dialog.removeAttribute('data-revealed');
            dialog.removeAttribute('data-invoice-mode');
            for (const output of dialog.querySelectorAll('output')) output.replaceChildren();
            (opener.offsetWidth ? opener : button).focus({preventScroll:true});
        });
    }
    find('[data-refresh-view]')?.addEventListener('click',e => {
        if (root.querySelector('form[aria-busy=true]')) return;
        e.currentTarget.setAttribute('aria-busy','true');
        location.reload();
    });
    const focusFragment = () => {
        if (!/^#[a-z][a-z0-9-]{1,60}$/i.test(location.hash)) return;
        const target = find(location.hash);
        if (!target) return;
        for(let el=target; el && el!==root; el=el.parentElement) if (el.tagName==='DETAILS') el.open=true;
        requestAnimationFrame(()=>{
            if (target.hasAttribute('tabindex')) target.focus({preventScroll:true});
            target.scrollIntoView({block:'start'});
        });
    };
    window.addEventListener('hashchange',focusFragment);
    if (location.hash) requestAnimationFrame(focusFragment);
    const theme = find('[data-theme-switch]');
    function applyTheme(light) {
        root.dataset.wlsTheme = light ? 'pearl' : 'obsidian';
        theme.querySelector('span').textContent = light ? labels.theme_dark : labels.theme_light;
        theme.setAttribute('aria-label', theme.textContent.trim());
    }
    let preferLight = false;
    try { preferLight = localStorage.getItem('wls-admin-theme') === 'pearl'; } catch {}
    applyTheme(preferLight);
    theme.addEventListener('click', () => {
        applyTheme(root.dataset.wlsTheme !== 'pearl');
        try { localStorage.setItem('wls-admin-theme', root.dataset.wlsTheme); } catch {}
    });
    find('[data-servers]')?.addEventListener('change', e => location.assign(e.target.value));
    find('select[data-category]')?.addEventListener('change', e => {
        const href = e.currentTarget.selectedOptions[0]?.dataset.href;
        if (href) location.assign(href);
    });

    const jump = find('.wa-jump');
    const query = jump.querySelector('input');
    const results = jump.querySelector('[data-results]');
    const links = Array.from(sidebar.querySelectorAll('nav a'));
    const lower = text => text.toLocaleLowerCase(root.lang).trim();
    function filterLinks() {
        const items = links.filter(a => lower(a.textContent).includes(lower(query.value)));
        results.replaceChildren(...items.map(el => el.cloneNode(true)));
        if (!items.length) results.textContent = labels.no_matches;
    }
    function openJump() {
        if (root.querySelector('dialog[open]')) return;
        if (sidebar.classList.contains('open')) {
            menu(false);
            toggle.focus();
        }
        query.value = '';
        filterLinks();
        jump.showModal();
        query.focus();
    }
    find('[data-jump]').addEventListener('click', openJump);
    query.addEventListener('input', filterLinks);
    query.addEventListener('keydown', event => {
        if (event.key === 'Enter') results.querySelector('a')?.click();
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            results.querySelector('a')?.focus();
        }
    });
    results.addEventListener('keydown', event => {
        if (!['ArrowUp','ArrowDown','Home','End'].includes(event.key)) return;
        const links = [...results.querySelectorAll('a')];
        const index = links.indexOf(event.target);
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? links.length - 1
            : index + (event.key === 'ArrowUp' ? -1 : 1);
        event.preventDefault();
        (links[next] || query).focus();
    });
    root.querySelectorAll('[data-close-dialog]').forEach(el => el.addEventListener('click', () => el.closest('dialog').close()));
    document.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            event.stopImmediatePropagation();
            openJump();
        }
        if (event.key === 'Tab' && sidebar.classList.contains('open') && !root.querySelector('dialog[open]')) {
            const focusable = [...sidebar.querySelectorAll('a[href],button:not(:disabled)')].filter(el => el.getClientRects().length);
            const edge = event.shiftKey ? focusable[0] : focusable.at(-1);
            if (document.activeElement === edge || !sidebar.contains(document.activeElement)) {
                event.preventDefault();
                (event.shiftKey ? focusable.at(-1) : focusable[0])?.focus();
            }
        }
        if (event.key === 'Escape' && jump.open) {
            event.preventDefault();
            jump.close();
            return;
        }
        if (event.key === 'Escape' && sidebar.classList.contains('open') && !root.querySelector('dialog[open]')) {
            menu(false);
            toggle.focus();
        }
    }, true);

    for (const search of root.querySelectorAll('[data-filter]')) {
        const section = search.closest('.wa-panel');
        // Fleet owns its inventory filter, paged selection and confirmation state.
        if (!section || section.hasAttribute('data-inventory') || section.querySelector('[data-invoice-pages]')) continue;
        const state = section.querySelector('[data-filter-state]');
        const rows = [...section.querySelectorAll('tbody tr')];
        const empty = section.querySelector('[data-no-rows]');
        function filterRows() {
            const term = lower(search.value);
            let count = 0;
            for (const row of rows) {
                row.hidden = !lower(row.textContent).includes(term) || Boolean(state?.value && state.value !== row.dataset.state);
                if (!row.hidden) count++;
            }
            if (empty) empty.hidden = count !== 0;
        }
        search.addEventListener('input', filterRows);
        state?.addEventListener('change', filterRows);
        filterRows();
    }

    const binding = find('.wa-bind');
    if (binding) {
        function invalidate() {
            binding.elements.vm_id.value = '';
            binding.querySelector('[value=bind]').disabled = true;
            binding.querySelector('[data-match-confirm]').hidden = true;
            binding.querySelector('[data-match-summary]').replaceChildren();
            binding.querySelector('output').textContent = '';
        }
        binding.addEventListener('input', event => {
            invalidate();
        });
        for (const button of root.querySelectorAll('[data-match]')) {
            button.addEventListener('click', () => {
                invalidate();
                binding.elements[button.dataset.match].value = button.value;
                binding.elements.customer.value = '';
                binding.scrollIntoView({block:'center'});
                const next = [...binding.querySelectorAll('select')].find(select => !select.value);
                (next || binding.elements.customer).focus();
            });
        }
    }

    const rule = find('.wa-firewall-rule');
    if (rule) {
        const {family,preset,port,source,source_type:sourceType} = rule.elements;
        const peer = rule.querySelector('[data-peer-family]');
        function updateRule() {
            const custom = ['tcp','udp'].includes(preset.value);
            port.disabled = rule.querySelector('[data-rule-port]').hidden = !custom;
            port.required = custom;
            if (!custom) port.value = '';
            port.setCustomValidity('');
            if (custom && port.value) {
                const [first,last=first] = port.value.split('-').map(Number);
                if (!port.validity.valid || first>last || last>65535 || (first<=25 && last>=25)) {
                    port.setCustomValidity(labels.fw_port_hint);
                }
            }
            if (peer && sourceType.value==='myip') family.value = peer.dataset.peerFamily;
            source.disabled = rule.querySelector('[data-rule-source]').hidden = sourceType.value!=='cidr';
            source.required = !source.disabled;
            source.placeholder = family.value==='6' ? '2001:db8::/64' : '192.0.2.0/24';
            rule.querySelector('[data-rule-any]').hidden = sourceType.value!=='any';
            rule.querySelector('[data-rule-peer]').hidden = sourceType.value!=='myip';
        }
        rule.addEventListener('input',event=>{
            if (event.target===family && sourceType.value==='myip' && family.value!==peer?.dataset.peerFamily) sourceType.value='cidr';
            updateRule();
        });
        updateRule();
    }

    const prefill = find('[data-prefill-gap]');
    prefill?.addEventListener('click', () => {
        const form = find('.wa-deposit');
        if (!form || form.getAttribute('aria-busy') === 'true') return;
        const amount = form.elements.amount;
        amount.value = prefill.dataset.prefillGap;
        amount.dispatchEvent(new Event('input',{bubbles:true}));
        const out = form.querySelector('output');
        const valid = amount.checkValidity();
        out.textContent = valid ? '' : labels.fund_outside;
        out.classList.toggle('wa-error', !valid);
        amount.focus();
        form.scrollIntoView({block:'center'});
    });

    // Monetary values remain in integer cents. The suggested price covers percentage and fixed fees.
    const quoteForm = find('.wa-quote');
    let receiveQuote, resetQuote;
    if (quoteForm) {
        const currency = quoteForm.closest('[data-fee-simulator]').dataset.currency;
        const picker = quoteForm.querySelector('[data-quote-product]');
        const manual = quoteForm.querySelector('[data-manual-product]');
        const product = quoteForm.elements.product_id;
        const cycle = quoteForm.elements.cycle;
        const output = quoteForm.querySelector('output');
        const results = quoteForm.querySelector('[data-quote-results]');
        const inputs = [...quoteForm.querySelectorAll('[data-fee]')];
        const scale = (n,places) => {
            const [integer,fraction=''] = String(n).split('.');
            return BigInt(integer + fraction.padEnd(places,'0'));
        };
        const turkish = root.lang === 'tr';
        const format = (n,code=currency) => {
            const cents = n < 0n ? -n : n;
            const units = cents / 100n;
            return (n < 0n ? '-' : '') + (turkish ? units.toLocaleString('tr-TR') + ',' : String(units) + '.')
                + String(cents % 100n).padStart(2,'0') + ' ' + code;
        };
        const feeOptions = quoteForm.querySelector('[data-fee-options]');
        const feeMethods = quoteForm.querySelector('[data-fee-methods]');
        const feeHint = quoteForm.querySelector('[data-fee-hint]');
        const [,percentInput,fixedInput] = inputs;
        let quote, fx, manualFees = null;
        function chooseFees(method,button) {
            if (method) {
                manualFees ??= [percentInput.value,fixedInput.value];
                percentInput.value = method.percent_fee;
                fixedInput.value = method.fixed_fee;
            } else if (manualFees) {
                [percentInput.value,fixedInput.value] = manualFees;
                manualFees = null;
            }
            percentInput.readOnly = fixedInput.readOnly = Boolean(method);
            for (const control of feeMethods.children) control.setAttribute('aria-pressed',String(control===button));
        }
        function showFees(rows) {
            const methods = Array.isArray(rows) ? rows.filter(row=>row && typeof row.name==='string' && row.name
                && row.currency===currency && /^\d{1,2}\.\d{2}$/.test(row.percent_fee)
                && /^\d{1,9}\.\d{2}$/.test(row.fixed_fee)) : [];
            if (!methods.length) return;
            for (const method of [null,...methods]) {
                const button=document.createElement('button');
                button.type='button';
                button.dataset.feeMethod=method?'wls':'manual';
                button.setAttribute('aria-pressed',String(!method));
                const name=document.createElement('strong');
                name.textContent=method?.name || labels.fee_manual;
                const rate=document.createElement('span');
                if (method) {
                    const percent = turkish ? '%' + method.percent_fee.replace('.',',') : method.percent_fee + '%';
                    rate.textContent = percent + ' + ' + format(scale(method.fixed_fee,2));
                } else rate.textContent = labels.fee_manual_note;
                button.append(name,rate);
                button.addEventListener('click',()=>{
                    chooseFees(method,button);
                    calculate();
                });
                feeMethods.append(button);
            }
            feeOptions.hidden=false;
        }
        resetQuote = () => {
            chooseFees(null,null);
            feeMethods.replaceChildren();
            feeOptions.hidden=true;
            feeHint.hidden=false;
            quote = fx = null;
            results.hidden = true;
            output.textContent = '';
            output.classList.remove('wa-error');
        };
        function chooseProduct() {
            resetQuote();
            product.value = picker?.value || '';
            manual.hidden = Boolean(product.value);
            const terms = picker?.selectedOptions[0]?.dataset.terms;
            for (const option of cycle.options) option.hidden = option.disabled = Boolean(terms && !terms.includes(option.value));
            if (terms && !terms.includes(cycle.value)) cycle.value = terms[0];
        }
        chooseProduct();
        picker?.addEventListener('change', chooseProduct);
        cycle.addEventListener('change', resetQuote);
        product.addEventListener('input', resetQuote);

        function calculate() {
            results.hidden = true;
            if (!quote || inputs.some(el => !el.value || !el.checkValidity())) return;
            const [target,percent,fixed] = inputs.map(el => BigInt(Math.round(el.valueAsNumber * 100)));
            const cost = scale(quote.gross_total,2);
            const netRate = 10000n - percent;
            const sale = (cost * (10000n + target) + fixed * 10000n + netRate - 1n) / netRate;
            const fee = (sale * percent + 5000n) / 10000n + fixed;
            const values = {
                quote_cost:format(cost), quote_suggested:format(sale), quote_profit:format(sale-fee-cost),
                fee_total:format(fee), tax_total:format(scale(quote.tax_total,2)),
                quote_credit:format(scale(quote.credit,2)), quote_remaining:format(scale(quote.total,2))
            };
            // One-time charges are already included in gross_total. Only identify them when billed.
            if (quote.setup_fee && scale(quote.setup_fee,2)>0n) values.setup_fee=format(scale(quote.setup_fee,2));
            if (fx) values.quote_local = format((sale * scale(fx.rate,8) + 50000000n) / 100000000n,fx.currency);
            for (const field of results.querySelectorAll('[data-quote-value]')) {
                const value = values[field.dataset.quoteValue];
                field.parentElement.hidden = !value;
                field.textContent = value || '';
            }
            results.hidden = false;
        }
        for (const input of inputs) input.addEventListener('input', calculate);
        receiveQuote = (result,body) => {
            const item = result.items?.[0];
            if (result.items?.length !== 1 || !item || String(item.product_id) !== body.get('product_id')
                || item.cycle !== body.get('cycle') || item.currency !== currency
                || ['gross_total','tax_total','credit','total'].some(key => !/^\d{1,11}\.\d{2}$/.test(item[key]))
                || (item.setup_fee!=null && !/^\d{1,11}\.\d{2}$/.test(item.setup_fee))
                || scale(item.gross_total,2) <= 0n
                || scale(item.gross_total,2) !== scale(item.credit,2) + scale(item.total,2)) throw new Error('quote_error');
            const rate = result.fx;
            if (rate && /^[A-Z]{3}$/.test(rate.currency) && rate.currency !== currency
                && /^\d{1,12}(?:\.\d{1,8})?$/.test(rate.rate) && scale(rate.rate,8)>0n) fx = rate;
            quote = item;
            feeHint.hidden=true;
            showFees(result.fees);
            calculate();
            output.textContent = labels.quote_confirmed + (feeOptions.hidden ? ' '+labels.fee_unavailable : '');
        };
    }

    const alertSettings = find('[data-alert-settings]');
    let savedAlerts, showAlertResults;
    if (alertSettings) {
        const tr = root.lang === 'tr';
        const form = alertSettings.closest('form');
        const test = find('[data-alert-test]');
        const events = [...form.querySelectorAll('[data-alert-event]')];
        const channels = [...form.querySelectorAll('[data-alert-channel]')];
        const connections = [...form.querySelectorAll('[data-alert-credentials]')];
        const credentials = [...form.querySelectorAll('[type=password]')];
        const selected = options => options.filter(el => el.checked);
        const draft = () => JSON.stringify([selected(events).map(el=>el.value), selected(channels).map(el=>el.value), form.elements.threshold.value]);
        let saved = draft();
        function refreshAlerts() {
            const count = selected(events).length;
            const routes = selected(channels);
            const dirty = saved !== draft() || credentials.some(el=>el.value.trim());
            const missing = count && !routes.length;
            const choose = tr ? 'En az bir gönderim kanalı seçin.' : 'Select at least one delivery channel.';
            channels[0].setCustomValidity(missing ? choose : '');
            find('[data-alert-count=events]').textContent = count+' / '+events.length;
            find('[data-alert-count=channels]').textContent = routes.length+' / '+channels.length;
            const status = find('[data-alert-state]');
            status.dataset.tone = dirty || missing ? 'pending' : count ? 'on' : 'off';
            status.textContent = missing ? choose : dirty ? (tr ? 'Kaydedilmemiş değişiklikler' : 'Unsaved changes')
                : count ? (tr ? 'Bildirimler açık' : 'Notifications on') : (tr ? 'Otomatik bildirimler kapalı' : 'Automatic notifications off');
            for (const panel of connections) {
                const active = channels.some(el=>el.value===panel.dataset.alertCredentials && el.checked);
                const fields = [...panel.querySelectorAll('[type=password]')];
                for (const field of fields) field.required = active && field.dataset.saved !== '1';
                const ready = fields.every(el=>el.dataset.saved==='1');
                const badge = panel.querySelector('[data-field-state]');
                badge.dataset.fieldState = ready ? 'saved' : active ? 'needed' : 'empty';
                badge.textContent = ready ? (tr ? 'Kayıtlı' : 'Saved')
                    : active && !fields.every(el=>el.dataset.saved==='1' || el.value.trim())
                        ? (tr ? 'Bilgi gerekli' : 'Details needed')
                        : active ? (tr ? 'Kaydedilecek' : 'Pending save') : (tr ? 'Kurulmadı' : 'Not set up');
            }
            if (!test) return;
            const blocked = dirty || !routes.length || Boolean(missing);
            test.querySelector('button[value=test]').disabled = blocked;
            test.querySelector('[data-alert-targets]').textContent = dirty ? (tr ? 'Önce değişiklikleri kaydedin.' : 'Save changes before testing.')
                : !routes.length ? (tr ? 'Önce bir kanal seçip ayarları kaydedin.' : 'Select a channel and save your settings first.')
                : (tr ? 'Kayıtlı kanallar · ' : 'Saved channels · ') + routes.map(el=>el.dataset.targetName).join(', ');
        }
        form.addEventListener('input', e => {
            form.querySelector('output').textContent = '';
            if (test) test.querySelector('output').textContent = '';
            const route = e.target.dataset.alertChannel;
            const panel = connections.find(el=>el.dataset.alertCredentials===route);
            if (panel && e.target.checked && panel.querySelector('[data-saved="0"]')) panel.open = true;
            refreshAlerts();
        });
        form.addEventListener('invalid', e => {
            const panel = e.target.closest('[data-alert-credentials]');
            if (panel) panel.open = true;
        },true);
        form.addEventListener('formdata', e => {
            e.formData.set('threshold', form.elements.threshold.value.replace(',','.'));
        });
        showAlertResults = (out, deliveries = {}) => {
            const messages = {
                accepted: tr ? 'İstek kabul edildi' : 'Request accepted',
                recorded: tr ? 'Kaydedildi' : 'Recorded',
                failed: tr ? 'Doğrulanamadı' : 'Unconfirmed'
            };
            const rows = document.createElement('span');
            rows.className = 'bs-outcomes';
            let failed = false;
            // Only known channel names and acknowledgement codes may appear in the output.
            for (const option of channels) {
                const key = option.value;
                if (!option.checked && !Object.hasOwn(deliveries || {}, key)) continue;
                const value = deliveries?.[key];
                const status = value === 'accepted' || value === 'recorded' ? value : 'failed';
                failed ||= status === 'failed';
                const item = document.createElement('span');
                item.dataset.deliveryChannel = key;
                item.dataset.deliveryStatus = status;
                const name = document.createElement('strong');
                name.textContent = option.dataset.targetName;
                const state = document.createElement('span');
                state.textContent = messages[status];
                item.append(name, state);
                rows.append(item);
            }
            const hint = document.createElement('span');
            hint.className = 'bs-result-note';
            hint.textContent = failed
                ? (tr ? 'Doğrulanamayan kanalların bağlantı ayarlarını kontrol edin. Yeniden sınarsanız tüm kayıtlı kanallara tekrar istek gider.'
                    : 'Check the connection settings of unconfirmed channels. Testing again contacts every saved channel.')
                : (tr ? 'Mesajın ulaştığını her kanalda ayrıca kontrol edin.' : 'Check each destination to confirm the message arrived.');
            out.classList.toggle('wa-warning', failed);
            out.replaceChildren(rows, hint);
        };
        savedAlerts = () => {
            for (const field of credentials) {
                if (!field.value.trim()) continue;
                field.dataset.saved = '1';
                field.placeholder = tr ? 'Kayıtlı değeri korumak için boş bırakın' : 'Leave blank to keep the saved value';
                field.value = '';
            }
            saved = draft();
            refreshAlerts();
        };
        refreshAlerts();
    }

    const studio = find('[data-studio]');
    if (studio) {
        const form = studio.closest('form');
        const preview = find('[data-brand-preview]');
        const product = find('[data-rules-product]');
        const rules = JSON.parse(form.elements.product_rules.value);
        const rulesByTool = new Map([...studio.querySelectorAll('[data-rule-tool]')].map(el => [el.dataset.ruleTool, el]));
        const accountBoxes = [...studio.querySelectorAll('[data-visible-tool]')];
        const sectionBoxes = [...studio.querySelectorAll('[data-visible-component]')];
        const exclusions = new Map([...studio.querySelectorAll('input[type=hidden][name$="[]"]')].map(el => [el.name + el.value, el]));
        function syncVisibility() {
            const productHidden = new Set(product ? rules[product.value] : []);
            let enabled = 0, available = 0;
            // The server stores exclusions. Positive checkboxes have no submitted name.
            for (const box of sectionBoxes) exclusions.get('components[]'+box.dataset.visibleComponent).disabled = box.checked;
            for (const box of accountBoxes) {
                const key = box.dataset.visibleTool;
                exclusions.get('hidden[]'+key).disabled = box.checked;
                if (box.checked) enabled++;
                const local = rulesByTool.get(key);
                if (!local) continue;
                local.disabled = !box.checked;
                local.checked = box.checked && !productHidden.has(key);
                if (local.checked) available++;
            }
            find('[data-visibility-count=account]').textContent = enabled + ' / ' + accountBoxes.length;
            if (product) find('[data-visibility-count=product]').textContent = available + ' / ' + accountBoxes.length;
        }
        const presets = [...studio.querySelectorAll('[data-brand-preset]')];
        const reset = find('[data-reset-appearance]');
        const resetNote = find('[data-reset-note]');
        const opening = find('[data-opening-preview]');
        const banners = find('[data-banners]');
        const add = find('[data-banner-add]');
        const auto = window.matchMedia('(prefers-color-scheme: dark)');
        let index = banners.childElementCount;
        function choosePane(key) {
            for (const el of studio.querySelectorAll('[data-pane]')) el.setAttribute('aria-pressed',String(el.dataset.pane === key));
            for (const el of studio.querySelectorAll('[data-pane-body]')) el.hidden = el.dataset.paneBody !== key;
        }
        for (const button of studio.querySelectorAll('[data-pane]')) {
            button.addEventListener('click', () => choosePane(button.dataset.pane));
        }
        form.addEventListener('invalid', event => {
            const pane = event.target.closest('[data-pane-body]');
            if (pane && form.querySelector(':invalid') === event.target) choosePane(pane.dataset.paneBody);
        }, true);
        for (const button of studio.querySelectorAll('[data-viewport]')) {
            button.addEventListener('click', () => {
                preview.dataset.device = button.dataset.viewport;
                for (const el of studio.querySelectorAll('[data-viewport]')) el.setAttribute('aria-pressed', String(el === button));
            });
        }
        // Match the client header's lightest gradient stop and automatic contrast correction.
        const luminance = colors => {
            const [r,g,b] = colors.map(x => x <= 10 ? x/3294.6 : ((x/255+.055)/1.055)**2.4);
            return .2126*r+.7152*g+.0722*b;
        };
        function update() {
            syncVisibility();
            const fields = new FormData(form);
            const title = fields.get('title').trim();
            const accent = fields.get('color');
            const theme = fields.get('theme');
            const header = fields.get('header');
            const layout = fields.get('layout');
            const dark = theme === 'dark' || (theme === 'auto' && auto.matches);
            const components = fields.getAll('components[]');
            const disabled = new Set([...fields.getAll('hidden[]'), ...((product && rules[product.value]) || [])]);
            preview.dataset.theme = dark ? 'dark' : 'light';
            preview.dataset.header = header;
            preview.dataset.layout = layout;
            preview.dataset.radius = fields.get('radius');
            preview.dataset.density = fields.get('density');
            const preferred = fields.get('default_tab');
            preview.dataset.start = disabled.has(preferred) ? 'dashboard' : preferred;
            opening.textContent = disabled.has(preferred) ? labels.opening_fallback
                : labels.default_tab + ' · ' + form.elements.default_tab.selectedOptions[0].textContent;
            find('[data-sample-title]').textContent = title;
            find('[data-hex]').textContent = accent.toUpperCase();
            for (const el of preview.querySelectorAll('[data-component]')) el.hidden = components.includes(el.dataset.component);
            for (const el of preview.querySelectorAll('[data-demo-tool]')) el.hidden = disabled.has(el.dataset.demoTool);
            for (const el of presets) {
                const on = el.dataset.color === accent && el.dataset.mode === theme
                    && el.dataset.header === header && el.dataset.layout === layout
                    && el.dataset.density === preview.dataset.density && el.dataset.radius === preview.dataset.radius;
                el.setAttribute('aria-pressed', String(on));
            }
            let rgb = accent.slice(1).match(/../g).map(s => parseInt(s,16));
            const end = () => [rgb[0]*.8+34, rgb[1]*.8+34, rgb[2]*.8+51];
            while (luminance(end()) > .18) rgb = rgb.map(x => Math.floor(x*.94));
            preview.style.setProperty('--sample-color', 'rgb(' + rgb.join(',') + ')');
            const ratio = 1.05 / (.05 + luminance(header === 'solid' ? rgb : end()));
            find('[data-contrast]').textContent = 'WCAG AA · ' + ratio.toFixed(2) + '∶1';
            const notices = [];
            for (const row of banners.children) {
                const text = row.querySelector('input').value.trim();
                if (!text) continue;
                const entry = document.createElement('div');
                const [level,location] = row.querySelectorAll('select');
                entry.dataset.level = level.value;
                entry.textContent = location.selectedOptions[0].textContent + ' · ' + text;
                notices.push(entry);
            }
            find('[data-sample-banners]').replaceChildren(...notices);
            add.disabled = banners.childElementCount >= 20;
        }
        // Only stage the appearance fields. A normal, confirmed save publishes the preview.
        reset.addEventListener('click', () => {
            for (const [key,value] of Object.entries(JSON.parse(reset.dataset.resetAppearance))) form.elements[key].value = value;
            resetNote.textContent = labels.reset_preview;
            update();
        });
        for (const button of presets) button.addEventListener('click', () => {
            resetNote.textContent = '';
            for (const key of ['color','layout','header','density','radius']) form.elements[key].value = button.dataset[key];
            form.elements.theme.value = button.dataset.mode;
            update();
        });
        if (product) {
            product.addEventListener('change', update);
            for (const box of rulesByTool.values()) box.addEventListener('input', () => {
                if (box.disabled) return;
                // Change only this override. Hiding a tool globally must not lose product exclusions.
                const hidden = new Set(rules[product.value]);
                if (box.checked) hidden.delete(box.dataset.ruleTool);
                else hidden.add(box.dataset.ruleTool);
                if (hidden.size) rules[product.value] = [...hidden];
                else delete rules[product.value];
                form.elements.product_rules.value = JSON.stringify(rules);
            });
        }
        form.addEventListener('submit', syncVisibility);
        window.addEventListener('pageshow', update);
        add.addEventListener('click', () => {
            if (banners.childElementCount >= 20) return;
            const entry = find('[data-banner-template]').content.firstElementChild.cloneNode(true);
            for (const el of entry.querySelectorAll('[name]')) el.name = el.name.replace('INDEX',String(index));
            index++;
            banners.append(entry);
            entry.querySelector('input').focus();
            update();
        });
        banners.addEventListener('click', event => {
            const remove = event.target.closest('[data-banner-remove]');
            if (!remove) return;
            remove.closest('[data-banner]').remove();
            update();
            add.focus();
        });
        form.addEventListener('input', event => {
            resetNote.textContent = '';
            update();
        });
        form.addEventListener('submit', () => { resetNote.textContent = ''; });
        auto.addEventListener('change',update);
        update();
    }

    function bindingFacts(parent, item) {
        const list = document.createElement('dl');
        for (const key of ['local_id','local_status','local_due','customer','service_id','status','due','vm_id']) {
            const value = String(item[key] ?? '');
            const title = document.createElement('dt');
            title.textContent = label(key);
            const text = document.createElement('dd');
            if (key === 'status' || key === 'local_status') text.textContent = labels['status_' + value.toLowerCase()] || labels.unknown;
            else if (key === 'due' || key === 'local_due') text.textContent = /^\d{4}-\d\d-\d\d$/.test(value) ? value : '—';
            else text.textContent = '#' + value;
            list.append(title, text);
        }
        parent.append(list);
    }

    function syncReceipt(out, body, items) {
        const ids = body.getAll('ids[]').filter(id => /^[1-9]\d*$/.test(id));
        const confirmed = new Set((Array.isArray(items) ? items : [])
            .filter(item => item?.status === 'ok').map(item => String(item.local_id)));
        const pending = ids.filter(id => !confirmed.has(id));
        const tr = root.lang === 'tr';
        out.textContent = (tr ? 'Eşitlenen hizmet' : 'Services synced') + ' · ' + (ids.length - pending.length) + ' / ' + ids.length;
        if (pending.length) {
            out.textContent += (tr ? ' · İncelenecek kayıtlar ' : ' · Records to review ') + pending.map(id => '#' + id).join(', ');
            out.classList.add('wa-warning');
        }
        feedback?.show('sync', pending.length ? 'warning' : 'success');
    }

    function download(action, file, name) {
        const bytes = Uint8Array.from(atob(file), c => c.charCodeAt(0));
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([bytes], {type: action === 'ticket-file' ? 'application/octet-stream' : action === 'csv' ? 'text/csv' : 'application/pdf'}));
        link.download = action === 'ticket-file' ? (/^[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,199}$/.test(name || '') ? name : 'attachment')
            : action === 'csv' ? 'wls.csv' : 'invoice.pdf';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 60000);
    }

    const aboutInput = find('[data-reseller-about]');
    const aboutCount = find('[data-char-count]');
    if (aboutInput && aboutCount) {
        const updateCount = () => { aboutCount.textContent = [...aboutInput.value].length + ' / 1000'; };
        aboutInput.addEventListener('input', updateCount);
        updateCount();
    }

    const errors = new Set(['release_invalid','release_unavailable','quote_error','bind_error','brand_error','receipt_pending','finance_rejected','firewall_error','renew_changed','change_error',
        'publish_error','account_settings_error','account_settings_stale','reseller_error',
        'unauthorized','invalid_token','wronglogin','owner_only','invalid_brand_host','program_not_available',
        'already_reseller','already_applied','wait_before_applying_again','on_hold','invalid_form',
        'about_too_short','text_too_long','busy','internal_error']);
    // Only actions with material consequences ask again. Keep reads, ordinary edits and replies uninterrupted.
    function confirmationFor(action, form, body) {
        const ui=(tr,en)=>root.lang==='tr'?tr:en;
        const id=key=>'#'+body.get(key);
        const service='WLS '+id('service_id');
        const note=form.dataset.confirmPrompt || form.querySelector('[data-confirm-prompt]')?.dataset.confirmPrompt || '';
        if (note) {
            const plan=form.querySelector('[data-managed-product]')?.selectedOptions[0];
            return plan ? plan.textContent.trim()+' · '+note+' '+ui('Devam edilsin mi?','Continue?') : note;
        }
        switch (action) {
            case 'pay': {
                const target=form.querySelector('strong').textContent.trim();
                return target+' · '+ui('Bu fatura WLS bakiyenizden ödensin mi?', 'Pay this invoice from WLS credit?');
            }
            case 'deposit':
                return body.get('amount')+' '+form.elements.amount.dataset.currency+' · '+form.elements.gateway.selectedOptions[0].textContent.trim()+'\n'
                    +ui('Bakiye yükleme faturası oluşturulsun mu?', 'Create a top-up invoice?');
            case 'revoke':
                return id('invoice_id')+' · '+ui('Paylaşılan ödeme bağlantısı geçersiz olacak. Devam edilsin mi?', 'The shared payment link will stop working. Continue?');
            case 'renew':
                return service+' · '+ui('Bu hizmet WLS üzerinden yenilensin mi? Hesabınız ücretlendirilebilir.', 'Renew this WLS service? Your account may be charged.');
            case 'approve':
                return service+' · '+ui('İptal talebi WLS’ye gönderilsin mi? Hizmet ve veriler silinebilir.', 'Send the cancellation to WLS? This may delete the service and its data.');
            case 'bind':
                return 'WISECP '+id('local_id')+' → '+service+'\n'+ui('Müşteriye bu hizmetin yönetim yetkisi verilsin mi?', 'Allow this customer to manage the linked service?');
            case 'review-task': case 'review-power': case 'review-pool':
                return 'WISECP '+id('local_id')+' · '+ui('WLS’de işlem sonucunu kontrol ettiniz mi? Devam ederseniz bekleyen işlem kilidi kaldırılır.', 'Have you checked the result in WLS? Continuing clears the pending operation lock.');
            case 'forward': {
                const target=(form.querySelector('[data-forward-target]')?.dataset.forwardTarget
                    || form.querySelector('[name=forward_department]')?.selectedOptions[0]?.textContent || '')
                    .replace(/[\s\u202a-\u202e\u2066-\u2069]+/g,' ').trim().slice(0,150);
                return 'WISECP '+id('ticket')+(target?' → '+target:'')+'\n'+ui('Müşterinin ilk mesajı, konu ve hizmet numarası WLS ekibiyle paylaşılsın mı?', 'Share the customer’s first message, subject and service number with WLS?');
            }
            case 'test':
                return form.querySelector('[data-alert-targets]').textContent+'\n'+ui('Bu kanallara test bildirimi gönderilsin mi?', 'Send a test notification to these channels?');
            case 'pricing-save':
                if (form.elements.pricing_automatic?.checked) return ui('Bu hesapta kur değişiklikleri satış fiyatlarını otomatik güncelleyebilir. Kaydedilsin mi?', 'Exchange rate changes can update selling prices automatically for this account. Save?');
                break;
            case 'release-apply':
                return ui('Modül bu sürüme güncellensin mi? ', 'Install this module version? ')+body.get('version');
            case 'release-rollback':
                return ui('Seçilen yedeğe dönülsün mü? Otomatik güncellemeler duraklatılacak.', 'Restore the selected backup? Automatic updates will pause.');
            case 'release-delete':
                return ui('Seçili modül yedeği kalıcı olarak silinsin mi?', 'Permanently delete this module backup?');
            case 'release-policy':
                if (body.get('policy')!=='notify') return ui('Uygun sürümler otomatik yüklensin mi?', 'Automatically install eligible releases?');
                break;
            case 'reseller-apply':
                return ui('Bayilik başvurusu bu hesap adına sağlayıcıya gönderilsin mi?', 'Submit a reseller application to the provider for this account?');
        }
        return '';
    }

    for (const form of root.querySelectorAll('.wa-form')) {
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const action = event.submitter && event.submitter.value;
            if (!action || form.getAttribute('aria-busy') === 'true') return;
            const out = form.querySelector('output');
            out.tabIndex = -1;
            const fields = [...form.querySelectorAll('input,select,textarea,button')].filter(el => !el.disabled);
            const body = new FormData(form);
            if (action === 'quote') resetQuote();
            const prompt=confirmationFor(action,form,body);
            if (prompt && !window.confirm(prompt)) return;
            if (!['preview','pdf','csv','quote','bind-preview','ticket-file','release-check','change-check'].includes(action)) body.set('confirm','1');
            if (action==='review-task') body.set('checked_remote','1');
            for (const key of ['scope', 'token', 'server']) body.set(key, root.dataset[key]);
            body.set('operation', 'manage');
            body.set('action', action);
            form.setAttribute('aria-busy','true');
            for (const el of fields) el.disabled = true;
            if (action === 'test' && alertSettings) alertSettings.inert = true;
            out.textContent = labels.load;
            out.classList.remove('wa-error','wa-warning');
            try {
                const response = await fetch(root.dataset.url, {
                    method: 'POST', body, credentials: 'same-origin', redirect: 'error',
                    headers: {'X-Requested-With':'XMLHttpRequest'}
                });
                const data = await response.json();
                if (!response.ok || data.status !== 'successful') {
                    const code = errors.has(data.code) ? data.code : 'request_failed';
                    throw new Error(code);
                }
                const result = data.result || {};
                out.replaceChildren();
                if (action === 'alerts') savedAlerts?.();
                if (action === 'test') {
                    showAlertResults(out, result.deliveries);
                    feedback?.show(action, out.classList.contains('wa-warning') ? 'warning' : 'success');
                    return;
                }
                if (action === 'quote') {
                    receiveQuote(result,body);
                    return;
                }
                if (action === 'notification-ack-all' && result.unconfirmed > 0) {
                    out.textContent = labels.notification_partial.replace('{marked}',result.marked).replace('{pending}',result.unconfirmed);
                    out.classList.add('wa-error');
                    feedback?.show(action, 'warning');
                    return;
                }
                if (action === 'change-check') {
                    if (!['change_matched','change_different'].includes(result.message)) throw new Error('change_error');
                    out.textContent = label(result.message);
                    out.classList.toggle('wa-warning',result.message === 'change_different');
                    const reason = form.closest('tr')?.querySelector('[data-change-reason]');
                    if (reason) reason.textContent = label(result.message);
                }
                if (result.file && ['pdf','ticket-file','csv'].includes(action)) download(action, result.file, result.filename);
                if (action === 'bind-preview') {
                    const item = result.items?.[0];
                    if (!/^[A-Za-z0-9_-]{1,64}$/.test(String(item?.vm_id ?? '')) || ['local_id','customer','service_id'].some(key => String(item[key]) !== body.get(key))) throw new Error('bind_error');
                    const panel = form.querySelector('[data-match-summary]');
                    panel.replaceChildren();
                    bindingFacts(panel,item);
                    form.elements.vm_id.value = item.vm_id;
                    form.querySelector('[data-match-confirm]').hidden = false;
                    form.querySelector('[value=bind]').disabled = false;
                    return;
                }
                if (action === 'link') {
                    if (typeof result.url !== 'string' || new URL(result.url).protocol !== 'https:') throw new Error('request_failed');
                    const copy = document.createElement('input');
                    copy.setAttribute('aria-label', labels.copy_link);
                    copy.readOnly = true;
                    copy.value = result.url;
                    copy.addEventListener('focus', () => copy.select());
                    const button = document.createElement('button');
                    button.textContent = labels.copy_link;
                    button.type = 'button';
                    button.className = 'wa-row-link';
                    button.addEventListener('click', async () => {
                        try { await navigator.clipboard.writeText(copy.value); button.textContent = labels.copied; }
                        catch { copy.focus(); copy.select(); }
                    });
                    out.append(copy,button);
                }
                if (action === 'deposit') {
                    const invoice = String(result.items?.[0]?.invoice_id ?? '');
                    if (!/^[1-9]\d{0,18}$/.test(invoice)) throw new Error('receipt_pending');
                    out.textContent = labels.invoice_id + ' · #' + invoice;
                }
                if (action === 'sync') return syncReceipt(out, body, result.items);
                if (['approve','renew','forward','pay','bind','review-power','review-task','review-pool','create','rename','delete','addrule','delrule','attach','detach','reapply','protect',
                    'review-ack','ticket-create','ticket-open','ticket-close','ticket-reply','ticket-sync','notification-ack','notification-ack-all',
                    'pricing-save','product-revalidate','product-resync','product-lock','product-publish',
                    'settings-helpdesk','settings-renewal','settings-billing','reseller-apply','reseller-refresh',
                    'release-check','release-apply','release-rollback','release-backup','release-delete','release-policy'].includes(action)) {
                    feedback?.defer(action);
                    const target = new URL(location.href);
                    if (action === 'delete') target.searchParams.delete('group');
                    if (action === 'ticket-create' && result.ticket_number) {
                        target.searchParams.set('ticket_number',result.ticket_number);
                        target.hash = 'wd-thread';
                    }
                    // An assignment to the current fragment does not fetch the updated form or data.
                    if (action.startsWith('settings-')) {
                        form.dispatchEvent(new Event('wls:settings-saved'));
                        location.reload();
                    } else if (target.href === location.href && target.hash) location.reload();
                    else location.assign(target);
                } else feedback?.show(action);
                for (const password of form.querySelectorAll('[type="password"]')) password.value = '';
            } catch (error) {
                out.textContent = action === 'notification-ack-all' ? labels.notification_reload : errors.has(error.message)
                    ? label(error.message) : (['pay','renew','deposit'].includes(action) ? labels.receipt_pending : labels.request_failed);
                if (action === 'test') showAlertResults?.(out);
                feedback?.show(action, 'error', action === 'test' ? 'delivery_error' : error.message);
                out.classList.add('wa-error');
            } finally {
                if (action === 'test' && alertSettings) alertSettings.inert = false;
                for (const el of fields) el.disabled = false;
                form.removeAttribute('aria-busy');
                if (action === 'renew' && out.classList.contains('wa-error')) {
                    const decision = form.closest('.wf-decision');
                    const refresh = decision?.querySelector('[data-recheck-renewal]');
                    if (refresh) {
                        decision.querySelector('.wf-ready').hidden = true;
                        const submit = form.querySelector('[value=renew]');
                        submit.hidden = submit.disabled = true;
                        refresh.hidden = false;
                    }
                }
                if (out.classList.contains('wa-error') || action === 'change-check' || action === 'test') out.focus();
                else if (action === 'bind-preview') form.querySelector('button[value=bind]')?.focus();
                else if (document.activeElement === document.body) event.submitter.focus();
            }
        });
    }
})();

// The wallet and service summary are immediately usable while the two secondary lists load.
(() => {
    const root = document.querySelector('#wls-admin[data-wls-tab="overview"]');
    const activity = root?.querySelector('[data-overview-activity]');
    if (!activity) return;
    const labels = JSON.parse(root.dataset.labels);
    const tickets = activity.querySelector('[data-activity=tickets]');
    const news = activity.querySelector('[data-activity=news]');
    const count = root.querySelector('[data-open-tickets]');
    const text = (tag,value) => {
        const node = document.createElement(tag);
        node.textContent = value;
        return node;
    };
    function render(panel,rows) {
        if (!panel) return;
        if (!Array.isArray(rows) || rows.length===0) {
            const row = text('p',Array.isArray(rows) ? panel.dataset.empty : activity.dataset.unavailable);
            row.className = 'wo-empty';
            if (!Array.isArray(rows)) {
                const fallback = text('a',activity.dataset.reload);
                fallback.href = activity.dataset.fallback;
                row.append(' ',fallback);
            }
            panel.replaceChildren(row);
            return;
        }
        panel.replaceChildren(...rows.map(item => {
            const ticket = panel === tickets;
            const id = ticket ? item.ticket_number : item.id;
            const link = panel.dataset.link && id;
            const node = document.createElement(link ? 'a' : 'div');
            node.className = 'wo-event';
            if (link) node.href = panel.dataset.link.replace('__id__',encodeURIComponent(id));
            node.append(text('span',ticket ? item.subject : item.title));
            if (ticket) {
                const key = item.status.toLowerCase();
                const badge = text('span',labels['status_'+key] || item.status);
                badge.className = 'wo-badge';
                badge.dataset.tone = key === 'answered' ? 'ok' : ['pending','open','in progress','customer-reply'].includes(key) ? 'due' : 'neutral';
                node.append(badge);
            } else {
                const date = item.date || '—';
                node.append(text('time',root.lang==='tr' ? date.split('-').reverse().join('.') : date));
            }
            return node;
        }));
    }
    let request;
    async function load() {
        if (request) return;
        const current = request = new AbortController();
        const timer = setTimeout(()=>current.abort(),20000);
        const body = new FormData();
        for (const key of ['server','scope','token']) body.set(key,root.dataset[key]);
        body.set('operation','manage');
        body.set('action','overview-activity');
        try {
            const response = await fetch(root.dataset.url,{method:'POST',body,credentials:'same-origin',mode:'same-origin',
                redirect:'error',signal:current.signal,headers:{'X-Requested-With':'XMLHttpRequest'}});
            const payload = await response.json();
            if (!response.ok || payload.status!=='successful' || !payload.result) throw new Error();
            if (request!==current) return;
            const result = payload.result;
            render(tickets,result.recent_tickets);
            render(news,result.news);
            if (count) count.textContent = Number.isSafeInteger(result.ticket_count) ? result.ticket_count : '—';
        } catch {
            if (request!==current) return;
            render(tickets,null);
            render(news,null);
            if (count) count.textContent = '—';
        } finally {
            clearTimeout(timer);
            if (request===current) request=null;
        }
    }
    window.addEventListener('pagehide',()=>{ request?.abort(); request=null; });
    window.addEventListener('pageshow',event=>{ if (event.persisted) load(); });
    requestAnimationFrame(load);
})();
