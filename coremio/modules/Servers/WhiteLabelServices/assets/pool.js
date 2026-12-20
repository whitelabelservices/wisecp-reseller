(() => {
    const root = document.querySelector('[data-wls-pool]:not([data-mounted])');
    if (!root) return;
    const {find,saved,save,ask,visible,active,denied,loadPage,beginRequest,received,failure,onLeave} = mountPortal(root);
    let disclosure, expiry, timer, generation = 0;
    const clear = () => {
        ++generation;
        clearTimeout(expiry);
        if (!disclosure) return;
        disclosure.querySelector('[data-user]').textContent = '';
        disclosure.querySelector('[data-secret]').textContent = '';
        disclosure.hidden = true;
        disclosure = null;
    };
    const navigate = vm => {
        // active() pauses polling while a VM view is in flight. Keep the timer for a cancelled read.
        if (vm === '') clearInterval(timer);
        clear();
        return loadPage('dashboard&vm_id=' + encodeURIComponent(vm),vm !== '');
    };
    find('[data-refresh]').addEventListener('click', () => navigate(''));
    const history = find('[data-pool-history]');
    const historyKey = 'history.'+root.dataset.target;
    const revealHistory = () => {
        history.open = true;
        history.querySelector('summary').focus();
    };
    if (Number(saved(historyKey)) > Date.now()) {
        save(historyKey,'');
        if (history) revealHistory();
    }
    find('[data-view-history]')?.addEventListener('click',() => {
        if (history && !root.hasAttribute('data-uncertain')) return revealHistory();
        save(historyKey,String(Date.now()+15000));
        navigate('');
    });
    for (const button of root.querySelectorAll('[data-pool-vm]')) {
        button.addEventListener('click', () => navigate(button.dataset.poolVm));
    }
    for (const button of root.querySelectorAll('[data-pool-password]')) {
        button.addEventListener('click',() => {
            clear();
            loadPage('reset-password&vm_id='+encodeURIComponent(button.dataset.poolPassword),true);
        });
    }
    // Reuse the help link WISECP rendered for this service and account.
    const host = root.closest('[data-service-detail]');
    const help = host?.querySelector('.sd-help-actions a[href]');
    if (help && host.dataset.id === root.dataset.target) {
        const url = new URL(help.href,location.href);
        if (url.origin === location.origin && url.searchParams.get('service') === root.dataset.target) {
            for (const hint of root.querySelectorAll('[data-service-help]')) {
                const link = document.createElement('a');
                link.href = url.href;
                link.textContent = hint.textContent;
                hint.replaceChildren(link);
            }
        }
    }
    if (root.dataset.poll === '1') {
        let retries = 0;
        const stopped = find('[data-poll-stopped]');
        const refresh = find('[data-poll-retry]');
        refresh?.addEventListener('click',async () => {
            if (refresh.disabled || !visible() || root.getAttribute('aria-busy')==='true') return;
            refresh.disabled = true;
            try { await navigate(''); }
            catch (_) { /* The existing notice stays visible for another manual refresh. */ }
            finally { refresh.disabled = false; }
        });
        // The native refresh usually replaces this view. If the old view survives a
        // failed background GET, retry twice at normal intervals, never in parallel.
        const poll = () => {
            if (!root.isConnected) return clearInterval(timer);
            if (!visible() || active() || disclosure || find('[data-pool-form]:not([hidden])')) return;
            const retry = () => {
                if (!root.isConnected) return;
                if (retries++ < 2) timer = setInterval(poll,15000);
                else if (stopped) stopped.hidden = false;
            };
            try {
                const pending = navigate('');
                if (typeof pending?.then === 'function') pending.then(ok => { if (ok === false) retry(); },retry);
            } catch (_) { retry(); }
        };
        timer = setInterval(poll,15000);
    }
    const payload = {target:root.dataset.target,revision:root.dataset.revision,confirm:'yes'};
    const create = find('[data-pool-form="create"]');
    if (create) {
        const {template,disk} = create.elements;
        template.addEventListener('change', () => {
            disk.min = template.selectedOptions[0].dataset.minDisk;
            if (disk.valueAsNumber < Number(disk.min)) disk.value = disk.min;
        });
    }
    const panels = new Map();
    const closePanels = () => {
        clear();
        for (const [panel,open] of panels) {
            panel.hidden = true;
            open.setAttribute('aria-expanded','false');
            if (panel.dataset.poolForm === 'delete') {
                panel.reset();
                panel.querySelector('[type="submit"]').disabled = true;
            }
        }
    };
    let submitting = false;
    function request(button,action,fields,complete) {
        if (submitting || !visible() || root.hasAttribute('data-uncertain')) return;
        submitting = true;
        if (!complete) button.disabled = true;
        root.setAttribute('aria-busy','true');
        const release = () => {
            submitting = false;
            root.removeAttribute('aria-busy');
            if (!complete && !root.hasAttribute('data-uncertain')) button.disabled = false;
        };
        const settle = beginRequest();
        const fail = error => {
            if (!settle()) return;
            failure(error,!complete);
            if (root.hasAttribute('data-uncertain')) closePanels();
            release();
        };
        try {
            request_tool_action('cloud-pool',action,{...fields,...payload},{
                button:complete ? button : null, done:() => {}, fail, afterFail:fail, followRedirect:false,
                afterDone: result => {
                    if (!settle()) return;
                    if (complete) { release(); complete(result); }
                    else if (received(result)) navigate('');
                    else {
                        if (root.hasAttribute('data-uncertain')) closePanels();
                        release();
                    }
                }
            });
        } catch (_) { fail(); }
    }
    for (const form of root.querySelectorAll('[data-pool-form]')) {
        const action = form.dataset.poolForm;
        const machine = form.closest('.pool-machine');
        const open = machine ? machine.querySelector('[data-delete-vm]') : find('[data-open-create]');
        const submit = form.querySelector('[type="submit"]');
        const name = form.querySelector('bdi')?.textContent;
        const typed = form.elements.delete_label;
        if (typed) typed.addEventListener('input', () => {
            const exact = typed.value === name;
            typed.setCustomValidity(exact ? '' : typed.dataset.mismatch);
            submit.disabled = !exact || submitting;
        });
        if (open) {
            panels.set(form,open);
            open.addEventListener('click', () => {
                if (submitting) return;
                const show = form.hidden;
                closePanels();
                if (!show) return;
                open.setAttribute('aria-expanded','true');
                form.hidden = false;
                form.querySelector('input').focus();
            });
            const cancel = () => { closePanels(); open.focus(); };
            form.querySelector('[data-cancel]').addEventListener('click',cancel);
            form.addEventListener('keydown',event => {
                if (event.key === 'Escape') { event.preventDefault(); cancel(); }
            });
        }
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (submitting || root.hasAttribute('data-uncertain') || !form.reportValidity() || (typed && typed.value !== name)) return;
            const fields = machine ? {vm_id:open.dataset.deleteVm,delete_label:typed.value} : {};
            if (!machine) {
                for (const key of ['hostname','template','cpu','memory','disk']) fields[key] = form.elements[key].value;
            }
            const detail = machine ? name :
                [fields.hostname,form.elements.template.selectedOptions[0].textContent,
                 fields.cpu+' vCPU · '+fields.memory+' MB · '+fields.disk+' GB · 1 IPv4'].join('\n');
            if (!await ask(submit,detail,machine ? form.querySelector('strong').textContent : '')) return;
            clear();
            request(submit,action,fields);
        });
    }
    for (const button of root.querySelectorAll('[data-credentials]')) {
        const row = button.closest('.pool-machine');
        const panel = row.querySelector('.pool-access');
        const hide = panel.querySelector('[data-hide]');
        const conceal = () => { clear(); button.focus(); };
        hide.addEventListener('click',conceal);
        panel.addEventListener('keydown',event => { if (event.key === 'Escape') conceal(); });
        button.addEventListener('click', async () => {
            if (submitting) return;
            closePanels();
            if (!await ask(button,row.querySelector('.pool-identity strong').textContent)) return;
            const current = generation;
            request(button,'credentials',{vm_id:button.dataset.credentials},result => {
                if (generation !== current || !visible()) return;
                if (result?.status !== 'successful' || !result.username || !result.password) return denied();
                disclosure = panel;
                panel.querySelector('[data-user]').textContent = result.username;
                panel.querySelector('[data-secret]').textContent = result.password;
                panel.hidden = false;
                hide.focus();
                expiry = setTimeout(clear,30000);
            });
        });
    }
    const onVisibility = () => { if (document.hidden) clear(); };
    document.addEventListener('visibilitychange',onVisibility);
    const observer = new MutationObserver(() => {
        if (disclosure && !visible()) clear();
    });
    for (let el=root; el && el !== document.body; el=el.parentElement) {
        observer.observe(el,{attributes:true,attributeFilter:['hidden','class','style']});
    }
    onLeave(() => {
        clear();
        clearInterval(timer);
        observer.disconnect();
        document.removeEventListener('visibilitychange',onVisibility);
    });
})();
