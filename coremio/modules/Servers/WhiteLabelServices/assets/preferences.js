(() => {
    'use strict';
    const root=document.getElementById('wls-admin');
    const form=root?.querySelector('form[data-settings]');
    if (!form) return;
    const area=form.dataset.settings, tr=root.lang==='tr';
    const ui=(a,b)=>tr?a:b;
    const controls=[...form.querySelectorAll('input:not([type=hidden]),select')];
    const initial=controls.map(el=>el.type==='checkbox'?el.checked:el.value);
    const toggle=form.querySelector('[role=switch]'), status=form.querySelector('[data-pref-status]');
    const mode=form.elements.cancel_mode, department=form.elements.ticket_department;
    const invoice=form.elements.credit_cap;
    const forward=root.querySelector('.wd-forward-form');
    const triggers=[...root.querySelectorAll('[data-edit-settings="'+area+'"]')];
    let opener;
    function refresh(event) {
        if (event?.target===toggle && !toggle.checked && department?.selectedOptions[0]?.hasAttribute('data-unverified')) {
            department.value='';
        }
        const dirty=controls.some((el,i)=>(el.type==='checkbox'?el.checked:el.value)!==initial[i]);
        status.textContent=toggle.checked?status.dataset.on:status.dataset.off;
        for (const el of form.querySelectorAll('[data-pref-when]')) el.hidden=(el.dataset.prefWhen==='on')!==toggle.checked;
        for (const el of form.querySelectorAll('[data-pref-mode]')) el.hidden=el.dataset.prefMode!==mode.value;
        form.querySelector('.wp-footer').hidden=area==='helpdesk' && !dirty;
        form.querySelector('.wp-draft').hidden=!dirty;
        form.querySelector('button[type=submit]').disabled=!dirty;
        let warning='';
        if (department) {
            if (forward) forward.inert=dirty;
            department.setCustomValidity((toggle.checked && !department.value) || department.selectedOptions[0]?.hasAttribute('data-unverified')
                ?department.dataset.targetError:'');
            if (toggle.checked) {
                const target=department.selectedOptions[0]?.textContent.trim();
                warning=ui('Uygun müşteri taleplerinin konusu, hizmet numarası ve ilk mesajı otomatik olarak '+target+' bölümüne gönderilecek. Devam edilsin mi?',
                    'Eligible customer ticket subjects, service numbers and first messages will be sent automatically to '+target+'. Continue?');
            }
        } else if (mode) {
            const changes=[];
            if (mode.value==='auto' && mode.selectedOptions[0]?.defaultSelected!==true) changes.push(ui('İptaller WLS’ye onaysız iletilebilir.','Cancellations may go to WLS without further approval.'));
            if (mode.value==='disabled' && !mode.selectedOptions[0].defaultSelected) changes.push(ui('WLS hizmeti açık kalabilir ve ücret işlemeye devam edebilir.','WLS services may remain active and continue accruing charges.'));
            if (toggle.checked && !toggle.defaultChecked) changes.push(ui('Ödenen yenilemeler otomatik işleme alınır.','Paid renewals will be processed automatically.'));
            if (changes.length) warning=changes.join(' ')+' '+ui('Bu hesap için kaydedilsin mi?','Save for this account?');
        } else if (invoice) {
            invoice.setCustomValidity(toggle.checked && !(Number(invoice.value.replace(',','.'))>0)?invoice.dataset.positive:'');
            const limits=invoice.value+' '+form.elements.credit_currency.value;
            const order=form.elements.order_cap.value;
            const changes=[];
            if (toggle.checked) changes.push(ui('WLS bakiyesinden fatura başına en fazla '+limits+' otomatik ödenebilir.','WLS credit may be applied automatically up to '+limits+' per invoice.'));
            if (Number(order.replace(',','.'))===0 && Number(form.elements.order_cap.defaultValue.replace(',','.'))>0)
                changes.push(ui('İlk sipariş tutarı artık kontrol edilmeyecek.','The initial order amount will no longer be checked.'));
            if (changes.length) warning=changes.join(' ')+' '+ui('Kaydedilsin mi?','Save these settings?');
        }
        form.dataset.confirmPrompt=warning;
    }
    function cancel() {
        if (form.getAttribute('aria-busy')==='true') return;
        form.reset();
        form.querySelector('output').replaceChildren();
        refresh();
        if (area!=='helpdesk') {
            form.hidden=true;
            triggers.forEach(el=>el.setAttribute('aria-expanded','false'));
        }
        (opener||toggle).focus({preventScroll:true});
    }
    for (const button of triggers) button.addEventListener('click',()=>{
        opener=button;
        form.hidden=false;
        triggers.forEach(el=>el.setAttribute('aria-expanded','true'));
        const target=form.elements[button.dataset.focusSetting];
        target.focus({preventScroll:true});
        form.scrollIntoView({block:'nearest'});
    });
    form.addEventListener('input',refresh);
    form.addEventListener('change',refresh);
    form.querySelector('[data-pref-reset]').addEventListener('click',cancel);
    form.addEventListener('keydown',event=>{if(event.key==='Escape') {event.preventDefault();cancel();}});
    // Guard keyboard submits as well as clicks while the destination changes.
    forward?.addEventListener('submit',event=>{
        if (forward.inert) {event.preventDefault();event.stopImmediatePropagation();}
    },true);
    refresh();
})();
