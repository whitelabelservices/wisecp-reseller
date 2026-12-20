// Loaded inside the same private scope as the selected WISECP page.
function mountPortal(root) {
    root.dataset.mounted = '1';
    const find = selector => root.querySelector(selector);
    const saved = key => { try { return sessionStorage.getItem('wls.' + key); } catch (_) { return null; } };
    const save = (key,value) => { try { sessionStorage.setItem('wls.' + key,value); } catch (_) {} };
    const theme = find('[data-switch]');
    if (!root.dataset.bsTheme) {
        const inherited = root.parentElement.closest('[data-bs-theme]')?.dataset.bsTheme;
        const paint = dark => {
            root.dataset.bsTheme = dark ? 'dark' : 'light';
            theme?.setAttribute('aria-pressed', String(dark));
        };
        paint((saved('theme') || inherited || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')) === 'dark');
        theme?.addEventListener('click', () => {
            paint(root.dataset.bsTheme !== 'dark');
            save('theme',root.dataset.bsTheme);
        });
    }
    const notice = find('[data-notice]');
    const toast = find('[data-announcement]');
    const dismissNotice = find('[data-dismiss-notice]');
    let timer, returnFocus;
    function hideNotice() {
        clearTimeout(timer);
        toast.textContent = '';
        notice.hidden = true;
        delete notice.dataset.error;
    }
    dismissNotice.addEventListener('click',() => {
        hideNotice();
        if (returnFocus?.isConnected) returnFocus.focus({preventScroll:true});
    });
    const notify = (message, error = false) => {
        clearTimeout(timer);
        if (!notice.contains(document.activeElement)) returnFocus = document.activeElement;
        notice.dataset.error = String(error);
        notice.hidden = false;
        toast.setAttribute('role',error ? 'alert' : 'status');
        toast.textContent = message;
        if (error) return;
        let remaining = 4500;
        const advance = () => {
            if (!root.isConnected) return;
            if (progress.hidden && !document.hidden && !notice.matches(':hover,:focus-within')) remaining -= 250;
            if (remaining <= 0) hideNotice();
            else timer = setTimeout(advance,250);
        };
        timer = setTimeout(advance,250);
    };
    // WISECP can replace the module immediately. Persist only an allowlisted state and its expiry.
    const receiptKey = ['receipt',root.dataset.target,root.dataset.wlsTool || 'pool',root.dataset.vmId || ''].join('.');
    const clearReceipt = () => {
        hideNotice();
        try { sessionStorage.removeItem('wls.'+receiptKey); } catch (_) {}
    };
    const progress = find('[data-request-status]');
    const viewLabel = find('[data-view-label]');
    const abortView = find('[data-abort-view]');
    const waiting = viewLabel.textContent;
    let generation = 0;
    let commandReceipt = '';
    const beginRequest = () => {
        clearReceipt();
        commandReceipt = '';
        abortView.hidden = true;
        viewLabel.textContent = waiting;
        progress.hidden = false;
        const current = ++generation;
        return () => {
            if (current !== generation || !root.isConnected) return false;
            progress.hidden = true;
            ++generation;
            return true;
        };
    };
    const messages = {accepted:root.dataset.accepted,pending:root.dataset.waiting,success:root.dataset.success};
    const stored = (saved(receiptKey) || '').split('|');
    clearReceipt();
    if (!find('[data-review]:not([hidden])') && root.dataset.pending !== '1' && root.dataset.poll !== '1' &&
        Object.hasOwn(messages,stored[0]) && Number(stored[1]) > Date.now()) notify(messages[stored[0]]);
    const denied = () => {
        if (!root.isConnected || root.hasAttribute('data-uncertain')) return;
        clearReceipt();
        notify(root.dataset.denied,true);
    };
    // WStyle and Basic expose the read transport but their page helper replaces the
    // host before it resolves. Own just the deliberate GET so late results can be discarded.
    function readView(host, route, controller, current) {
        const [page,...params] = route.split('&');
        const endpoint = new URL(window.controllerLink,location.href);
        if (endpoint.origin !== location.origin || !/^[a-z0-9-]+$/.test(page)) throw new Error();
        const data = {operation:'get_management_details',page};
        const url = new URL(location.href);
        url.searchParams.set('page',page);
        for (const [name,value] of new URLSearchParams(params.join('&'))) {
            if (!['vm_id','period','cf'].includes(name)) throw new Error();
            data[name] = value;
            url.searchParams.set(name,value);
        }
        const {signal} = controller;
        return new Promise(resolve => {
            const fail = () => controller.abort();
            signal.addEventListener('abort',() => resolve(false),{once:true});
            window.WcpRequest(endpoint.href,{method:'GET',data,options:{signal,redirect:'error'},followRedirect:false,
                done:()=>{},fail,afterFail:fail,afterDone:result => {
                    if (signal.aborted || !current() || !host.contains(root) ||
                        typeof result?.page_content !== 'string' || result.redirect || result.status==='error') return fail();
                    const fragment = document.createElement('template');
                    fragment.innerHTML = result.page_content;
                    const pages = fragment.content.querySelectorAll('.wls-tools');
                    if (pages.length !== 1 || !root.dataset.target || pages[0].dataset.target !== root.dataset.target) return fail();
                    const next = pages[0].dataset;
                    if (data.vm_id === '') {
                        if (page !== 'dashboard' || !Object.hasOwn(next,'wlsPool')) return fail();
                    } else if (next.wlsTool !== page || data.vm_id && next.vmId !== data.vm_id) return fail();
                    history.replaceState(history.state,'',url);
                    host.replaceChildren(fragment.content);
                    window.evalModuleScripts(result);
                    window.WCPTheme?.initTooltips?.(host);
                    resolve(true);
                }});
        });
    }
    const viewFailure = message => {
        if (!root.isConnected || root.hasAttribute('data-uncertain')) return;
        notify(commandReceipt ? commandReceipt+' · '+progress.dataset.receiptError : message,true);
    };
    let navigation;
    const loadPage = (route,focus = false) => {
        if (navigation) return navigation;
        if (focus && root.getAttribute('aria-busy')==='true') return;
        const host = focus && root.closest('#modulePageContent');
        const generationAtStart = generation;
        const controller = host && window.controllerLink && typeof window.WcpRequest==='function' &&
            typeof window.evalModuleScripts==='function' && typeof AbortController==='function' ? new AbortController() : null;
        let loaded;
        try {
            loaded = controller ? readView(host,route,controller,() => root.isConnected && generation===generationAtStart)
                : reload_module_content(route);
        } catch (error) { if (focus) return viewFailure(progress.dataset.loadFailed); throw error; }
        // Show a delayed indicator only on deliberate navigation. Polling stays silent.
        if (!focus || typeof loaded?.then !== 'function') return loaded;
        navigation = loaded;
        const ownsIndicator = progress.hidden;
        const slug = route.split('&',1)[0];
        const nav = [...root.querySelectorAll('[data-route],[data-pool-vm],[data-pool-password],[data-navigate],[data-pool-return]')];
        const target = nav.find(el => el.dataset.route===slug) || document.activeElement;
        const title = target?.getAttribute('aria-label') || target?.textContent?.trim();
        const marked = nav.filter(el => !el.disabled && !el.hasAttribute('aria-disabled'));
        for (const el of marked) {
            if (el.dataset.route===slug || el===target) el.setAttribute('aria-busy','true');
            el.setAttribute('aria-disabled','true');
            if (el.tagName==='SELECT') el.disabled = true;
        }
        const indicator = setTimeout(() => {
            if (!ownsIndicator || !root.isConnected || generation !== generationAtStart) return;
            if (title && nav.includes(target)) viewLabel.textContent = title+' · '+waiting;
            abortView.hidden = !controller;
            progress.hidden = false;
        },350);
        const finish = () => {
            if (navigation !== loaded) return false;
            navigation = null;
            clearTimeout(indicator);
            clearTimeout(timeout);
            if (ownsIndicator && generation === generationAtStart) progress.hidden = true;
            abortView.hidden = true;
            abortView.removeEventListener('click',cancel);
            document.removeEventListener('keydown',escape);
            viewLabel.textContent = waiting;
            for (const el of marked) {
                el.removeAttribute('aria-busy');
                el.removeAttribute('aria-disabled');
                if (el.tagName==='SELECT') {
                    el.disabled = false;
                    if (el.hasAttribute('data-navigate')) el.value = root.dataset.wlsTool;
                }
            }
            return root.isConnected ? generation === generationAtStart : true;
        };
        const loadFailed = (message = progress.dataset.loadFailed) => viewFailure(message);
        const cancel = () => {
            if (!finish()) return;
            controller.abort();
            const back = target?.getClientRects().length ? target : find('[data-navigate]');
            back?.focus({preventScroll:true});
        };
        const escape = event => {
            // Disabling a native select can return focus to the body before a keyboard user presses Escape.
            if (event.key !== 'Escape' || event.defaultPrevented || dialog.open || generation !== generationAtStart ||
                !root.isConnected || (event.target !== document.body && !root.contains(event.target))) return;
            event.preventDefault();
            cancel();
        };
        if (controller) {
            abortView.addEventListener('click',cancel);
            document.addEventListener('keydown',escape);
        }
        const timeout = setTimeout(() => {
            controller?.abort();
            if (finish()) loadFailed(progress.dataset.loadTimeout);
        },40000);
        loaded.then(ok => {
            if (!finish()) return;
            if (ok === false) return loadFailed();
            if (!ok || !host || root.isConnected || !host.isConnected || document.activeElement !== document.body) return;
            const page = host.querySelector('.wls-tools');
            if (page?.dataset.target !== root.dataset.target) return;
            const title = page.querySelector('.wls-heading h3') || page.querySelector('.wls-title h2');
            if (!title) return;
            title.tabIndex = -1;
            title.focus({preventScroll:true});
            title.scrollIntoView({block:'nearest',inline:'nearest'});
        },() => { if (finish()) loadFailed(); });
        return loaded;
    };
    const uncertain = () => {
        if (!root.isConnected || root.hasAttribute('data-uncertain')) return;
        clearReceipt();
        root.setAttribute('data-uncertain','');
        root.querySelectorAll('[data-command],[data-power-toggle],.wls-power,[data-open-create],[data-delete-vm],[data-credentials],[data-pool-form] [type=submit]')
            .forEach(el => { el.disabled = true; });
        const notice = find('[data-review]');
        notice.hidden = false;
        notice.focus();
    };
    const unknown = result => result?.outcome === 'unknown' || result?.message === root.dataset.unknown;
    const failure = (error,mutation) => {
        // WcpRequest attaches a cause on network and JSON errors. A write may have been delivered.
        if (mutation && (unknown(error) || error?.cause || error?.status >= 500 || error?.name === 'AbortError')) uncertain();
        else denied();
    };
    const received = result => {
        if (!result?.status || unknown(result)) { uncertain(); return false; }
        if (result.status !== 'successful') { denied(); return false; }
        // Some wrappers retain the message but omit extension fields. Never display a response string.
        const state = Object.hasOwn(messages,result.outcome) ? result.outcome :
            result.pending === true ? 'pending' : Object.keys(messages).find(key => messages[key] === result.message) || 'accepted';
        save(receiptKey,state+'|'+(Date.now()+10000));
        commandReceipt = messages[state];
        notify(commandReceipt);
        return true;
    };
    root.querySelectorAll('[data-copy]').forEach(button => {
        button.addEventListener('click',async () => {
            try {
                await navigator.clipboard.writeText(button.dataset.copy);
                notify(root.dataset.copied);
            } catch (_) {
                const field = Array.from(button.parentElement.querySelectorAll('bdi')).find(el => el.textContent === button.dataset.copy);
                if (!field) return notify(root.dataset.denied,true);
                const range = document.createRange();
                range.selectNodeContents(field);
                const selection = window.getSelection();
                selection.removeAllRanges();
                selection.addRange(range);
                notify(root.dataset.copyHint);
            }
        });
    });
    const dialog = find('dialog');
    const approve = find('[data-approve]');
    const cancel = find('[data-dismiss-confirm]');
    cancel.onclick = () => dialog.close('cancel');
    approve.onclick = () => dialog.close('approve');
    function ask(button, detail, risk = '') {
        if (dialog.open || !root.isConnected) return Promise.resolve(false);
        clearReceipt();
        const title = button.textContent.trim();
        const service = root.dataset.confirm;
        if (!dialog.showModal) return Promise.resolve(window.confirm([title,service,detail,risk].filter(Boolean).join('\n')));
        find('dialog h3').textContent = title;
        find('[data-confirm-service]').textContent = service;
        find('[data-confirm-detail]').textContent = detail;
        const warning = find('[data-confirm-risk]');
        warning.hidden = !risk;
        warning.textContent = risk;
        approve.textContent = title;
        approve.className = button.classList.contains('btn-outline-danger') ? 'btn-outline-danger' : 'btn-primary';
        dialog.returnValue = '';
        return new Promise(resolve => {
            dialog.addEventListener('close',() => {
                button.focus({preventScroll:true});
                resolve(dialog.returnValue === 'approve' && root.isConnected && !document.hidden);
            },{once:true});
            dialog.showModal();
            cancel.focus({preventScroll:true});
        });
    }
    const visible = () => root.isConnected && !document.hidden && root.getClientRects().length > 0;
    const active = () => Boolean(navigation) || dialog.open || root.hasAttribute('data-uncertain') || root.getAttribute('aria-busy') === 'true' ||
        (root.contains(document.activeElement) && document.activeElement.matches('input:not([type=checkbox]),select,textarea,[role=slider],[contenteditable=true]'));
    // An AJAX navigation replaces the entire module. End timers and credential lifetimes with it.
    const onLeave = fn => {
        const observer = new MutationObserver(() => {
            if (root.isConnected) return;
            observer.disconnect();
            window.removeEventListener('pagehide',fn);
            fn();
        });
        observer.observe(document.body,{childList:true,subtree:true});
        window.addEventListener('pagehide',fn);
    };
    return {find,saved,save,notify,ask,denied,loadPage,beginRequest,received,failure,visible,active,onLeave};
}
