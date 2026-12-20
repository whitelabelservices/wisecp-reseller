(() => {
    const root = document.querySelector('[data-wls-tool]:not([data-mounted])');
    if (!root) return;
    const {find,saved,save,ask,denied,loadPage,beginRequest,received,failure,visible,active,onLeave} = mountPortal(root);
    const tool = root.dataset.wlsTool;
    const vmId = root.dataset.vmId;
    const chart = find('[data-chart]');
    const navigate = route => {
        const params = new URLSearchParams();
        if (chart && route === tool) {
            for (const field of chart.querySelectorAll('select')) params.set(field.name,field.value);
        } else if (route === 'graphs' || route === 'bandwidth-usage') {
            params.set('period','hour');
            params.set('cf','AVERAGE');
        }
        if (vmId) params.set('vm_id',vmId);
        return loadPage(route + (params.size ? '&' + params : ''),route !== tool);
    };
    const reload = () => navigate(tool);
    find('[data-pool-return]')?.addEventListener('click', () => loadPage('dashboard&vm_id=',true));
    find('[data-refresh]').addEventListener('click',reload);
    const collapse = find('[data-collapse]');
    const setCollapsed = state => {
        root.toggleAttribute('data-collapsed',state);
        collapse.setAttribute('aria-expanded',String(!state));
    };
    setCollapsed(saved('rail') === 'closed');
    collapse.addEventListener('click', () => {
        const closed = !root.hasAttribute('data-collapsed');
        setCollapsed(closed);
        save('rail',closed ? 'closed' : 'open');
    });
    for (const button of root.querySelectorAll('[data-route]')) {
        button.addEventListener('click', () => navigate(button.dataset.route));
    }
    find('[data-navigate]').addEventListener('change',event => navigate(event.target.value));
    const power = find('[data-power-toggle]');
    if (power) {
        const group = find('[data-power-list]');
        const options = [...group.querySelectorAll('button:not(:disabled)')];
        const expanded = () => power.getAttribute('aria-expanded') === 'true';
        const set = open => power.setAttribute('aria-expanded',String(open));
        const outside = event => {
            if (expanded() && !power.contains(event.target) && !group.contains(event.target)) set(false);
        };
        power.addEventListener('click',() => set(!expanded()));
        power.closest('.wls-actions').addEventListener('keydown',event => {
            if (!power.getClientRects().length || !options.length || power.disabled) return;
            if (event.key === 'Escape' && expanded()) {
                event.preventDefault();
                set(false);
                power.focus();
                return;
            }
            const index = options.indexOf(event.target);
            if (index < 0 && event.target !== power) return;
            const last = options.length - 1;
            const next = {Home:0,End:last,ArrowUp:index<=0?last:index-1,ArrowDown:index>=last?0:index+1}[event.key];
            if (next === undefined) return;
            event.preventDefault();
            set(true);
            options[next].focus();
        });
        for (const event of ['pointerdown','focusin']) {
            document.addEventListener(event,outside);
            onLeave(() => document.removeEventListener(event,outside));
        }
    }
    const upgrade = find('[data-upgrade-addon]');
    if (upgrade) {
        // WStyle and Basic expose offers inside the current service, sometimes grouped into tabs.
        const host = root.closest('[data-service-detail]');
        const id = upgrade.dataset.upgradeAddon;
        const availableOffer = () => {
            if (host?.dataset.id !== root.dataset.target || !/^[1-9][0-9]*$/.test(id)) return null;
            const tab = host.querySelector('#sd-addons-tab[data-bs-toggle=tab][data-bs-target="#sd-addons"]');
            const offer = host.querySelector('#sd-addons [data-addons=available] [data-addon-offer="'+id+'"]');
            const open = offer?.querySelector('[data-role=addon-open]');
            const trigger = open?.matches('button[data-bs-toggle=modal]') ? open : open?.querySelector('button[data-bs-toggle=dropdown]');
            const pane = offer?.closest('[id^=sdAddonGrp]');
            const group = pane && document.getElementById(pane.getAttribute('aria-labelledby'));
            const enabled = el => el && !el.closest('[disabled],[aria-disabled=true],[hidden],.disabled,.d-none');
            if (!enabled(tab) || !enabled(trigger) || (pane && (!enabled(group) || !host.contains(group) ||
                group.dataset.bsToggle !== 'tab' || group.dataset.bsTarget !== '#'+pane.id))) return null;
            if (trigger.dataset.bsToggle === 'modal' && (trigger.dataset.bsTarget !== '#sdAddonModal'+id ||
                !document.querySelector('#sdAddonModal'+id+' [data-addon-panel][data-addon-id="'+id+'"]'))) return null;
            return {tab,group,trigger};
        };
        upgrade.hidden = !availableOffer();
        upgrade.addEventListener('click',() => {
            const offer = availableOffer();
            if (!offer) { upgrade.hidden = true; denied(); return; }
            offer.tab.click();
            offer.group?.click();
            requestAnimationFrame(() => {
                if (!offer.trigger.isConnected || !offer.trigger.getClientRects().length) return;
                offer.trigger.scrollIntoView({block:'center',inline:'nearest'});
                offer.trigger.focus({preventScroll:true});
                if (offer.trigger.getAttribute('aria-expanded') !== 'true') offer.trigger.click();
            });
        });
    }
    const tabs = [...root.querySelectorAll('.wls-tab')];
    find('.wls-nav').addEventListener('keydown',event => {
        const current = tabs.indexOf(event.target);
        if (current < 0) return;
        const rtl = root.dir === 'rtl';
        const offset = {ArrowUp:-1,ArrowDown:1,ArrowLeft:rtl?1:-1,ArrowRight:rtl?-1:1}[event.key];
        const pos = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 :
            offset ? (current + offset + tabs.length) % tabs.length : null;
        if (pos === null) return;
        event.preventDefault();
        tabs[pos].focus();
    });
    const selected = find('.wls-tab[aria-current]');
    const nav = find('.wls-nav');
    if (selected && nav.scrollWidth > nav.clientWidth) {
        const tabBox = selected.getBoundingClientRect(), navBox = nav.getBoundingClientRect();
        nav.scrollLeft += root.dir === 'rtl' ? tabBox.right - navBox.right + 8 : tabBox.left - navBox.left - 8;
    }
    if (chart) {
        const live = find('[data-live]');
        live.checked = saved('live') !== 'off';
        live.addEventListener('change',() => save('live',live.checked ? 'on' : 'off'));
        for (const menu of chart.querySelectorAll('select')) menu.addEventListener('change',reload);
        const date = new Intl.DateTimeFormat(root.lang,{timeZone:'UTC',dateStyle:'medium',timeStyle:'short',hourCycle:'h23'});
        // Keep the date, 24-hour time and UTC suffix in one LTR run inside Arabic text.
        const stampText = value => root.dir === 'rtl' ? value.toISOString().slice(0,16).replace('T',' ') : date.format(value);
        const number = new Intl.NumberFormat(root.lang,{maximumFractionDigits:2});
        for (const figure of root.querySelectorAll('[data-series]')) {
            const samples = JSON.parse(figure.dataset.samples);
            const plot = figure.querySelector('[role=slider]');
            const cursor = figure.querySelector('[data-cursor]');
            const value = figure.querySelector('[data-reading]');
            const stamp = figure.querySelector('[data-sample-time]');
            const range = figure.querySelector('[data-time-range]');
            const first = new Date(samples[0][0]*1000), last = new Date(samples[samples.length-1][0]*1000);
            if (range && first <= last) {
                const start = stampText(first), end = stampText(last);
                const span = root.dir === 'rtl' && start.slice(0,10) === end.slice(0,10) ? start+' – '+end.slice(11) :
                    root.dir !== 'rtl' && date.formatRange ? date.formatRange(first,last) : start+' – '+end;
                range.textContent = span+' UTC';
            }
            let index;
            const show = i => {
                index = Math.max(0,Math.min(i,samples.length - 1));
                const [time,v,x,y] = samples[index];
                const d = new Date(time * 1000);
                if (Number.isNaN(d.valueOf())) return;
                stamp.textContent = stampText(d)+' UTC';
                stamp.dateTime = d.toISOString();
                value.textContent = number.format(v)+' '+figure.dataset.unit;
                if (!plot) return;
                cursor.style.left = (x / 5)+'%';
                cursor.style.top = y+'%';
                plot.setAttribute('aria-valuenow',index);
                plot.setAttribute('aria-valuetext',stamp.textContent+' · '+value.textContent);
            };
            show(samples.length - 1);
            if (!plot) continue;
            const inspect = event => {
                const rect = plot.getBoundingClientRect();
                const x = 500 * (event.clientX - rect.left) / rect.width;
                let lo = 0, hi = samples.length - 1;
                while (lo < hi) {
                    const mid = (lo+hi) >> 1;
                    if (x < (samples[mid][2]+samples[mid+1][2])/2) hi=mid;
                    else lo=mid+1;
                }
                show(lo);
            };
            plot.addEventListener('pointermove',inspect);
            plot.addEventListener('pointerdown',inspect);
            plot.addEventListener('pointerleave',() => {
                if (!plot.matches(':focus')) show(samples.length-1);
            });
            plot.addEventListener('keydown',event => {
                const target = {Home:0,End:samples.length-1,ArrowLeft:index-1,ArrowDown:index-1,ArrowRight:index+1,ArrowUp:index+1}[event.key];
                if (target === undefined) return;
                event.preventDefault();
                show(target);
            });
        }
    }
    // The journal supplies the command age on each dashboard GET. One read per mount,
    // with longer gaps between reads and a hard stop after two minutes.
    const watch = find('[data-power-watch]');
    const elapsed = find('[data-power-elapsed]');
    const powerCheck = find('[data-power-check]');
    if (powerCheck) {
        const sampled = find('[data-last-check]');
        if (sampled) sampled.textContent = new Date(Number(sampled.dataset.lastCheck)*1000).toLocaleTimeString(root.lang,{timeZoneName:'short'});
        if (!elapsed) powerExpired();
    }
    function powerExpired() {
        const title = find('[data-power-title]');
        title.textContent = title.dataset.expired;
        find('[data-power-message]').textContent = watch.dataset.timeout;
        watch.classList.replace('alert-info','alert-warning');
        powerCheck.hidden = false;
        if (power) {
            power.disabled = true;
            power.setAttribute('aria-expanded','false');
            find('[data-power-list]').hidden = true;
            find('[data-power-list]').querySelectorAll('button').forEach(button => { button.disabled = true; });
        }
    }
    if (watch && elapsed) {
        const age = Number(watch.dataset.powerAge);
        const started = Date.now();
        const next = [5,13,25,43,70,110].find(second => second > age);
        let requested = false;
        const stop = () => {
            clearInterval(timer);
            elapsed.hidden = true;
            powerExpired();
        };
        const timer = setInterval(() => {
            if (!root.isConnected) return clearInterval(timer);
            const seconds = age + Math.max(0,Math.floor((Date.now()-started)/1000));
            if (seconds >= 120) return stop();
            elapsed.textContent = [Math.floor(seconds/60),seconds%60].map(n => String(n).padStart(2,'0')).join(':');
            if (requested || !next || seconds<next || !visible() || active()) return;
            requested = true;
            try {
                const read = reload();
                if (typeof read?.then === 'function') read.then(ok => { if (!ok && root.isConnected) stop(); },stop);
            } catch (_) { stop(); }
        },1000);
        onLeave(() => clearInterval(timer));
    }
    if (chart || root.dataset.pending === '1') {
        const timer = setInterval(() => {
            if (!root.isConnected) return clearInterval(timer);
            if (!visible() || active() || (chart && !find('[data-live]').checked)) return;
            reload();
        },root.dataset.pending === '1' ? 15000 : 30000);
        onLeave(() => clearInterval(timer));
    }
    const firewall = find('[data-firewall]');
    if (firewall) {
        const port = find('[name=port]');
        const preset = find('[name=preset]');
        const family = find('[name=family]');
        const type = find('[name=source_type]');
        const source = find('[name=source]');
        const current = type.querySelector('option[value=myip]');
        const validate = () => {
            const range = /^([1-9][0-9]{0,4})(?:-([1-9][0-9]{0,4}))?$/.exec(port.value);
            const start = Number(range?.[1]), end = Number(range?.[2] || start);
            const valid = start <= end && end <= 65535 && (end < 25 || start > 25);
            port.setCustomValidity(!port.disabled && port.value && !valid ? port.dataset.portError : '');
            const v6 = family.value === '6';
            const [ip,mask,...rest] = source.value.split('/');
            let address = ip.split('.').length === 4 && ip.split('.').every(n => /^(0|[1-9][0-9]{0,2})$/.test(n) && Number(n) <= 255);
            if (v6) {
                address = false;
                if (/^[0-9a-f:.]+$/i.test(ip) && ip.includes(':')) {
                    try { address = new URL('https://['+ip+']/').hostname.startsWith('['); } catch (_) {}
                }
            }
            const prefix = mask === undefined || (/^(0|[1-9][0-9]{0,2})$/.test(mask) && Number(mask) <= (v6 ? 128 : 32));
            source.setCustomValidity(!source.disabled && source.value && (!address || !prefix || rest.length) ? source.dataset.sourceError : '');
        };
        const update = () => {
            const custom = ['tcp','udp'].includes(preset.value);
            port.disabled = !custom;
            port.required = custom;
            port.closest('label').hidden = !custom;
            if (current) {
                current.disabled = family.value !== firewall.dataset.clientFamily;
                if (current.disabled && type.value === 'myip') type.value = 'cidr';
            }
            source.required = type.value === 'cidr';
            source.disabled = !source.required;
            source.closest('label').hidden = source.disabled;
            source.placeholder = family.value === '6' ? '2001:db8::/64' : '192.0.2.1/32';
            validate();
        };
        update();
        firewall.addEventListener('change',update);
        firewall.addEventListener('input',validate);
    }
    const password = find('[name=password]');
    const measurePassword = () => {
        const bytes = new TextEncoder().encode(password.value).length;
        find('[data-password-bytes]').textContent = String(bytes);
        password.setCustomValidity(bytes && (bytes<12 || bytes>128 || /[\x00-\x1f]/.test(password.value)) ? password.dataset.sizeHint : '');
    };
    const clearPassword = () => {
        password.value = '';
        measurePassword();
    };
    if (password) {
        const toggle = find('[data-reveal]');
        const reveal = show => {
            password.type = show ? 'text' : 'password';
            toggle.setAttribute('aria-pressed',String(show));
            toggle.textContent = show ? toggle.dataset.hide : toggle.dataset.show;
        };
        toggle.addEventListener('click',() => reveal(password.type === 'password'));
        password.addEventListener('input',measurePassword);
        password.addEventListener('change',measurePassword);
        measurePassword();
        onLeave(() => { clearPassword(); reveal(false); });
    }
    const schedule = find('.wls-schedule');
    if (schedule) {
        const update = () => {
            const first = find('[data-day]');
            first.setCustomValidity(find('[data-day]:checked')?'':find('[data-choose-day]').dataset.chooseDay);
            const end = find('[name=end]');
            end.setCustomValidity(find('[name=start]').value===end.value ? find('[data-hours-differ]').dataset.hoursDiffer : '');
        };
        schedule.addEventListener('change',update);
        update();
    }
    const viewport = find('[data-viewport]');
    const consoleSession = viewport && makeConsole(viewport);
    const buttons = root.querySelectorAll('[data-command]');
    let submitting = false;
    for (const button of buttons) {
        button.addEventListener('click',async () => {
            if (submitting || button.disabled || root.hasAttribute('data-uncertain') || consoleSession?.connected()) return;
            const row = button.closest('.wls-line');
            const payload = JSON.parse(button.dataset.values);
            const details = [row?.querySelector('[data-detail]')?.textContent.trim().replace(/\s*\n\s*/g,' · ') || payload.ip];
            for (const field of row?.querySelectorAll('input,select') || []) {
                if (field.matches(':disabled')) continue;
                if (field === password) measurePassword();
                if (!field.reportValidity()) return;
                if (!field.name) continue;
                payload[field.name] = field.type === 'checkbox' && !field.checked ? '0' : field.value;
                if (field.name === 'password' || !field.value) continue;
                if (field.matches('select')) details.push(field.selectedOptions[0].textContent);
                else if (field.type === 'checkbox') { if (field.checked) details.push(field.closest('label').textContent.trim()); }
                else details.push(field.value);
            }
            if (schedule) {
                const days = [...row.querySelectorAll('[data-day]:checked')];
                payload.days = days.map(day => day.value).join(',');
                details.push(days.map(day => day.closest('label').textContent.trim()).join(' '));
            }
            if (!viewport && !await ask(button,details.filter(Boolean).join(' · '),button.dataset.risk)) return;
            if (submitting || !visible()) return;
            Object.assign(payload, {target:root.dataset.target, revision:root.dataset.revision, confirm:'yes'});
            if (vmId) payload.vm_id = vmId;
            if (password) {
                clearPassword();
                if (password.type === 'text') find('[data-reveal]').click();
            }
            submitting = true;
            root.setAttribute('aria-busy','true');
            if (!viewport) button.disabled = true;
            const release = () => {
                root.removeAttribute('aria-busy');
                submitting = false;
                if (!viewport && !root.hasAttribute('data-uncertain')) button.disabled = false;
            };
            const settle = beginRequest();
            const fail = error => { if (settle()) { release(); failure(error,!viewport); } };
            try {
                request_tool_action(tool,button.dataset.command,payload,{
                    // Defining done suppresses WcpRequest's automatic raw message and redirect handling.
                    button:viewport ? button : null,done:() => {},fail,afterFail:fail,followRedirect:false,
                    afterDone:result => {
                        if (!settle()) return;
                        if (viewport) { release(); consoleSession.open(result,button); }
                        else if (!received(result)) release();
                        // The selected tool may no longer be available once the power state changes.
                        else if (button.dataset.command==='execute' && tool.endsWith('-server')) {
                            // Finish the write independently of the follow-up GET. The old action stays
                            // disabled until a fresh view confirms the server's state.
                            root.removeAttribute('aria-busy');
                            submitting = false;
                            navigate('dashboard');
                        }
                        else reload();
                    }
                });
            } catch (_) { fail(); }
        });
    }
    root.querySelectorAll('.wls-line').forEach(row => row.addEventListener('keydown',event => {
        if (event.key === 'Enter' && event.target.matches('input:not([type=checkbox])') && !event.isComposing) {
            const commands = row.querySelectorAll('[data-command]');
            if (commands.length === 1) { event.preventDefault(); commands[0].click(); }
        }
    }));
    function makeConsole(view) {
        const panel = find('.wls-console');
        const controls = find('[data-console-actions]');
        const state = find('[data-state]');
        const close = find('[data-close]');
        const scale = find('[data-scale]');
        const fullscreen = find('[data-fullscreen]');
        const type = find('[data-type]');
        const field = find('[data-text]');
        let connection, opening = false;
        const toggleText = show => {
            field.value = '';
            find('[data-type-panel]').hidden = !show;
            type.setAttribute('aria-expanded',String(show));
            if (show) field.focus();
        };
        const disconnect = () => {
            toggleText(false);
            connection?.disconnect();
        };
        const hideText = () => { if (document.hidden) toggleText(false); };
        document.addEventListener('visibilitychange',hideText);
        onLeave(() => {
            document.removeEventListener('visibilitychange',hideText);
            disconnect();
        });
        close.onclick = disconnect;
        find('[data-cad]').onclick = () => { connection?.sendCtrlAltDel(); connection?.focus(); };
        type.onclick = () => toggleText(find('[data-type-panel]').hidden);
        find('[data-clear-text]').onclick = () => { toggleText(false); type.focus(); };
        field.onkeydown = event => {
            if (event.key === 'Escape') { event.preventDefault(); toggleText(false); type.focus(); }
        };
        find('[data-send]').onclick = () => {
            if (!connection || !field.reportValidity()) return;
            const text = field.value;
            toggleText(false);
            // No clipboard synchronization. Only printable keysyms go to this live console.
            for (const character of text) {
                const cp = character.codePointAt(0);
                if (cp < 32 || (cp >= 127 && cp < 160)) continue;
                connection.sendKey(cp <= 255 ? cp : 0x01000000 | cp);
            }
            connection.focus();
        };
        scale.onclick = () => {
            if (!connection) return;
            connection.scaleViewport = !connection.scaleViewport;
            scale.setAttribute('aria-pressed',String(connection.scaleViewport));
        };
        fullscreen.hidden = !panel.requestFullscreen || !document.fullscreenEnabled;
        panel.onfullscreenchange = () => fullscreen.setAttribute('aria-pressed',String(document.fullscreenElement === panel));
        fullscreen.onclick = async () => {
            try {
                if (document.fullscreenElement === panel) await document.exitFullscreen();
                else await panel.requestFullscreen();
            } catch (_) { denied(); }
        };
        const open = async (session,button) => {
            if (opening || connection) return;
            opening = true;
            state.textContent = view.dataset.loading;
            button.disabled = true;
            const lost = () => {
                if (document.fullscreenElement === panel) document.exitFullscreen().catch(() => {});
                toggleText(false);
                controls.hidden = view.hidden = true;
                view.replaceChildren();
                state.textContent = view.dataset.lost;
                close.disabled = true;
                button.textContent = view.dataset.reconnect;
                button.disabled = opening = false;
                connection = null;
            };
            try {
                const url = new URL(session.url);
                const module = new URL(view.dataset.rfb,location.href);
                if (url.protocol !== 'wss:' || url.username || url.password || url.hash || !session.password ||
                    module.origin !== location.origin) throw Error();
                const {default:RFB} = await import(module.href);
                if (!visible()) return lost();
                view.hidden = false;
                connection = new RFB(view,session.url,{credentials:{password:session.password}});
                connection.scaleViewport = true;
                scale.setAttribute('aria-pressed','true');
                close.disabled = false;
                connection.addEventListener('connect',() => {
                    controls.hidden = opening = false;
                    state.textContent = view.dataset.connected;
                    connection.focus();
                },{once:true});
                connection.addEventListener('disconnect',lost,{once:true});
            } catch (_) { lost(); }
        };
        return {open,connected:() => opening || !!connection};
    }
})();
