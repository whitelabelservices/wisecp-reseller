// Progressive enhancement. Group selection is a normal, account-scoped GET.
// admin.js owns the native confirmation and the POST for each firewall form.
(() => {
    'use strict';
    const root = document.querySelector('#wls-admin [data-fw-workspace]');
    if (!root) return;
    const group = root.querySelector('#wa-group');
    const servers = root.querySelector('#wf-servers');
    const links = [...root.querySelectorAll('[data-fw-nav] a')];
    const search = servers.querySelector('[data-fw-search-service]');
    const state = servers.querySelector('[data-fw-filter-service]');
    const rows = [...servers.querySelectorAll('[data-fw-service]')];
    const tr = root.closest('#wls-admin').lang === 'tr';
    const normalize = value => value.trim().toLocaleLowerCase(tr ? 'tr' : 'en').replace(/ı/g,'i').replace(/\u0307/g,'');
    const reset = editor => {
        for (const out of editor.querySelectorAll('output')) {
            if (out.closest('[aria-busy=true]')) continue;
            out.textContent='';
            out.classList.remove('wa-error','wa-warning');
        }
    };
    // Capture the current rule or target immediately before the shared submit listener prompts.
    function describeChange(form, describe) {
        const marker=form.querySelector('[data-confirm-prompt]');
        const message=marker.dataset.confirmPrompt;
        form.addEventListener('submit',()=>{
            const detail=String(describe() || '').replace(/[\s\u202a-\u202e\u2066-\u2069]+/g,' ').trim().slice(0,180);
            marker.dataset.confirmPrompt=message+(detail?'\n'+detail:'');
        },true);
    }
    for (const form of root.querySelectorAll('.wa-form')) {
        form.addEventListener('input',()=>reset(form));
        const target=form.querySelector('select[name=group]');
        const template=form.querySelector('select[name=template]');
        if (target) describeChange(form,()=> (tr?'Hedef grup':'Target group')+' · #'+target.value);
        if (template && form.querySelector('[value=protect]')) describeChange(form,()=>template.selectedOptions[0]?.textContent);
    }

    function updateServices() {
        if (!state) return;
        const term = normalize(search.value);
        let count = 0;
        for (const row of rows) {
            const name = [...row.cells].slice(0,5).map(el=>el.textContent).join(' ');
            row.hidden = Boolean(state.value && row.dataset.state !== state.value) || !normalize(name).includes(term);
            if (!row.hidden) count++;
        }
        servers.querySelector('[data-fw-no-service]').hidden = count > 0;
    }
    function display(hash) {
        const map = hash === '#wf-servers' || hash === '#wf-unprotected';
        const target = map ? hash : '#wa-group';
        for (const link of links) {
            if (link.hash === target) link.setAttribute('aria-current','page');
            else link.removeAttribute('aria-current');
        }
        group.hidden = map;
        servers.hidden = !map;
        if (map && state) {
            search.value = '';
            state.value = hash === '#wf-unprotected' ? 'unprotected' : '';
            updateServices();
        }
        if (map) reset(group);
    }
    function switchView(hash) {
        if (location.hash !== hash) history.replaceState(history.state,'',hash);
        display(hash);
    }
    for (const link of root.querySelectorAll('a[href^="#wf-servers"],[data-fw-nav] a')) {
        link.addEventListener('click', e=>{
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button) return;
            e.preventDefault();
            switchView(link.hash);
            if (link.dataset.fwManage) {
                const row=rows.find(tr=>tr.dataset.fwService===link.dataset.fwManage);
                const opener=row?.querySelector('summary');
                if (opener) {
                    opener.focus();
                    opener.click();
                    return;
                }
            }
            root.scrollIntoView({block:'start'});
            if (!link.closest('[data-fw-nav]')) servers.focus({preventScroll:true});
        });
    }
    window.addEventListener('hashchange',()=>display(location.hash));
    display(location.hash);
    search?.addEventListener('input',updateServices);
    state?.addEventListener('change',()=>{
        const hash = state.value === 'unprotected' ? '#wf-unprotected' : '#wf-servers';
        history.replaceState(history.state,'',hash);
        for (const link of links) {
            if (link.hash===hash) link.setAttribute('aria-current','page');
            else link.removeAttribute('aria-current');
        }
        updateServices();
    });
    const picker = group.querySelector('[data-fw-picker]');
    if (picker) {
        picker.hidden=false;
        picker.addEventListener('change',()=>{
            const link=[...group.querySelectorAll('[data-fw-group-id]')].find(a=>a.dataset.fwGroupId===picker.value);
            if (link) location.assign(link.href);
        });
    }
    const groupSearch = group.querySelector('[data-fw-group-search]');
    groupSearch?.addEventListener('input',()=>{
        const query=normalize(groupSearch.value);
        const cards=[...group.querySelectorAll('.wa-group')];
        for (const card of cards) card.hidden=!normalize(card.querySelector('strong').textContent).includes(query);
        group.querySelector('[data-fw-no-group]').hidden=cards.some(card=>!card.hidden);
    });

    // Dialog contents are moved, never cloned. This preserves the validated form,
    // its account and target, and avoids duplicate IDs or duplicate submit listeners.
    const dialog = root.querySelector('.wf-dialog');
    let active;
    const busy = () => Boolean(dialog.querySelector('[aria-busy=true]'));
    function selectAction(body) {
        const control = body.querySelector('[data-fw-operation]');
        if (!control) return;
        control.closest('label').hidden=false;
        const refresh=()=>{
            reset(body);
            for (const form of body.querySelectorAll('.wa-form')) {
                form.hidden=form.querySelector('button[type=submit]').value !== control.value;
            }
        };
        control.addEventListener('change',refresh);
        refresh();
    }
    if (typeof dialog?.showModal === 'function') {
        for (const box of root.querySelectorAll('[data-fw-box]')) {
            const trigger = box.querySelector('summary');
            const body = box.querySelector('.wf-editor');
            selectAction(body);
            trigger.setAttribute('aria-haspopup','dialog');
            trigger.addEventListener('click',event=>{
                event.preventDefault();
                if (active) return;
                active={trigger,box,body};
                reset(body);
                dialog.append(body);
                body.querySelector('h3').id='wf-dialog-title';
                dialog.showModal();
                dialog.scrollTop=0;
                body.querySelector('select:not([disabled]),input:not([type=hidden])')?.focus({preventScroll:true});
            });
        }
        dialog.addEventListener('cancel',event=>{if (busy()) event.preventDefault();});
        dialog.querySelector('[data-fw-close]').addEventListener('click',()=>{if (!busy()) dialog.close();});
        dialog.addEventListener('close',()=>{
            if (!active) return;
            const {trigger,box,body}=active;
            active=null;
            reset(body);
            body.querySelector('h3').removeAttribute('id');
            for (const item of body.querySelectorAll('details[open]')) item.open=false;
            box.append(body);
            trigger.focus({preventScroll:true});
        });
        const status = new MutationObserver(()=>{
            for (const element of dialog.querySelectorAll('[data-fw-operation],[data-fw-close]')) element.disabled=busy();
        });
        status.observe(dialog,{subtree:true,attributes:true,attributeFilter:['aria-busy']});
    }
    const editor = group.querySelector('.wa-firewall-rule');
    if (editor) {
        const {preset,source_type:sourceMode,source,port,family}=editor.elements;
        function preview() {
            const incoming = sourceMode.value === 'cidr' ? source.value.trim() || (tr?'IP girin':'Enter IP') : sourceMode.selectedOptions[0].textContent.split(' · ')[0];
            const service = ['tcp','udp'].includes(preset.value) && port.value
                ? preset.value.toUpperCase()+' · '+port.value : preset.selectedOptions[0].textContent;
            editor.querySelector('[data-fw-preview]').textContent = ['IPv'+family.value,incoming,service].join(' → ');
        }
        describeChange(editor,()=>{
            preview();
            return editor.querySelector('[data-fw-preview]').textContent;
        });
        editor.addEventListener('input', preview);
        editor.addEventListener('change', preview);
        preview();
    }
    const filter = group.querySelector('[data-fw-filter-rule]');
    if (filter) {
        const family=group.querySelector('[data-fw-family]');
        const rules=[...group.querySelectorAll('[data-fw-rule]')];
        const count = group.querySelector('[data-fw-rule-count]');
        const searchRules=()=>{
            const term=normalize(filter.value);
            let total=0;
            for (const row of rules) {
                row.hidden=Boolean(family.value && row.dataset.ipFamily!==family.value) || !normalize(row.textContent).includes(term);
                if (!row.hidden) total++;
            }
            count.textContent=total+' / '+rules.length;
            group.querySelector('[data-fw-no-rule]').hidden=total>0;
            const removal=group.querySelector('#wf-remove');
            if (removal?.open && !removal.querySelector('[aria-busy=true]')) {
                reset(removal);
                removal.open=false;
            }
        };
        filter.addEventListener('input',searchRules);
        family.addEventListener('change',searchRules);
        count.textContent=rules.length+' / '+rules.length;
    }
    const panel = group?.querySelector('#wf-remove');
    if (!panel) return;
    const form = panel.querySelector('.wf-remove-form');
    const select = form.elements.rule_id;
    describeChange(form,()=>select.selectedOptions[0]?.textContent);
    const description = form.querySelector('[data-remove-description]');
    const result = form.querySelector('output');
    const cancel = form.querySelector('[data-remove-cancel]');
    const choices = [...group.querySelectorAll('[data-remove-rule]')];
    if (choices.length) panel.classList.add('wf-remove-inline');
    let origin;

    function update() {
        result.textContent = '';
        result.classList.remove('wa-error', 'wa-warning');
        description.textContent = select.selectedOptions[0]?.textContent ?? '';
        for (const link of choices) {
            const selected = panel.open && link.dataset.removeRule === select.value;
            link.closest('tr').classList.toggle('wa-selected', selected);
        }
    }
    for (const link of choices) {
        link.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
            event.preventDefault();
            if (select.disabled || form.getAttribute('aria-busy') === 'true') return;
            origin = link;
            select.value = link.dataset.removeRule;
            panel.open = true;
            update();
            panel.scrollIntoView({block:'nearest'});
            select.focus({preventScroll:true});
        });
    }
    function close() {
        if (form.getAttribute('aria-busy') === 'true') return;
        panel.open = false;
        (origin || panel.querySelector('summary')).focus();
    }
    select.addEventListener('change', update);
    panel.addEventListener('toggle', () => {
        if (form.getAttribute('aria-busy') !== 'true') update();
        if (!panel.open) origin = null;
    });
    panel.addEventListener('keydown', event => {
        if (event.key === 'Escape' && panel.open) {
            event.preventDefault();
            close();
        }
    });
    cancel.hidden = false;
    cancel.addEventListener('click', close);
    update();
})();
