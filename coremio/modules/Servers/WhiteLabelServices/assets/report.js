(() => {
    'use strict';
    const panel = document.querySelector('#wls-admin #wd-analytics');
    const selector = panel?.querySelector('[data-report-views]');
    if (!selector) return;
    const buttons = [...selector.querySelectorAll('[data-breakdown]')];
    const tables = [...panel.querySelectorAll('[data-report]')];
    const show = button => {
        buttons.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
        tables.forEach(table => {table.hidden = table.dataset.report !== button.dataset.breakdown;});
    };
    buttons.forEach(button => button.addEventListener('click', () => show(button)));
    show(buttons[0]);
    selector.hidden = false;
})();

// Fill the existing wallet card without touching invoice actions or submitting a top-up.
(() => {
    'use strict';
    const root = document.querySelector('#wls-admin[data-wls-tab="finance"]');
    const card = root?.querySelector('[data-forecast-revision]');
    if (!card) return;
    const {forecastRevision:revision, forecastCurrency:currency} = card.dataset;
    const find = selector => card.querySelector(selector);
    const retry = find('[data-forecast-retry]');
    const refresh = find('[data-forecast-refresh]');
    const message = find('[data-forecast-message]');
    const tr = root.lang === 'tr';
    const labels = JSON.parse(root.dataset.labels);
    const messages = {
        loading: message.textContent,
        retry: tr ? 'Yenilemeler doğrulanamadı. Yalnızca faturalar gösteriliyor.' : 'Renewals could not be verified. Only invoices are shown.',
        partial: labels.forecast_partial,
        changed: tr ? 'Hesap verileri değişti. Güncel tahmin için sayfayı yenileyin.' : 'Account data changed. Reload for a current estimate.'
    };
    const numbers = new Intl.NumberFormat(tr?'tr-TR':'en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
    const amount = value => numbers.format(value)+' '+currency;
    const horizons = [7,14,30];
    let active;
    function state(value) {
        card.dataset.forecastState = value;
        retry.hidden = !['retry','partial'].includes(value);
        refresh.hidden = value!=='changed';
        message.textContent = messages[value] || '';
        message.parentElement.hidden = value==='complete';
    }
    function display(data) {
        if (data.state==='changed' || data.state==='partial') return state(data.state);
        const valid = value => Number.isFinite(value) && Math.abs(value)<=Number.MAX_SAFE_INTEGER/100;
        if (data.state!=='complete' || data.revision!==revision || data.currency!==currency || !/^[A-Z]{3}$/.test(currency)
            || !horizons.every(day=>valid(data.balances?.[day])) || !valid(data.shortfall) || data.shortfall!==Math.max(0,-data.balances[30])
            || !valid(data.charges) || (data.coverage!==null && (!valid(data.coverage) || data.coverage<0 || data.coverage>100))
            || !Number.isSafeInteger(data.covered) || data.covered<0 || !Array.isArray(data.upcoming)) throw new Error();
        const extra = find('[data-forecast-extra]');
        const columns = [...extra.querySelectorAll('th')].map(header=>header.textContent);
        const rows = document.createDocumentFragment();
        for (const item of data.upcoming) {
            if (!Number.isSafeInteger(item.service_id) || item.service_id<1 || !valid(item.total) || item.total<0
                || item.currency!==currency || !/^\d{4}-\d{2}-\d{2}$/.test(item.due)) throw new Error();
            const date = tr ? item.due.split('-').reverse().join('.') : item.due;
            const row = document.createElement('tr');
            [item.service_id,date,numbers.format(item.total),currency].forEach((value,index)=>{
                const cell = row.insertCell();
                cell.dataset.label = columns[index];
                cell.textContent = value;
            });
            rows.append(row);
        }
        extra.querySelector('tbody').replaceChildren(rows);
        extra.querySelector('.wa-scroll').hidden = data.upcoming.length===0;
        find('[data-upcoming-empty]').hidden = data.upcoming.length>0;
        find('[data-upcoming-count]').textContent = data.upcoming.length;
        find('[data-covered]').textContent = data.covered;
        find('[data-forecast-funding]').hidden = !data.includes_funding;
        extra.hidden = false;
        const heading = find('[data-forecast-heading]');
        heading.textContent = heading.dataset.forecastHeading;
        for (const day of horizons) {
            const value = find('[data-horizon="'+day+'"]');
            value.classList.toggle('wa-error',data.balances[day]<0);
            value.textContent = amount(data.balances[day]);
        }
        if (data.coverage!==null) {
            const percent = data.coverage.toFixed(1);
            const bar = find('.wd-coverage');
            bar.querySelector('label span').textContent = amount(data.charges);
            bar.querySelector('strong').textContent = tr ? '%'+percent.replace('.',',')+' karşılanıyor' : percent+'% covered';
            bar.querySelector('meter').value = data.coverage;
            bar.hidden = false;
        }
        const gap = find('[data-forecast-gap]');
        gap.textContent = amount(data.shortfall);
        gap.classList.toggle('wa-error',data.shortfall>0);
        const prefill = root.querySelector('.wa-deposit [data-prefill-gap]');
        if (prefill && data.includes_funding===false && data.shortfall>0) {
            prefill.dataset.prefillGap = data.shortfall.toFixed(2);
            prefill.querySelector('span').textContent = amount(data.shortfall);
            prefill.disabled = prefill.hidden = false;
        }
        state('complete');
    }
    async function load() {
        if (active || !card.isConnected) return;
        state('loading');
        const request = active = new AbortController();
        const timer = setTimeout(()=>request.abort(),45000);
        const body = new FormData();
        for (const key of ['server','scope','token']) body.set(key,root.dataset[key]);
        body.set('operation','manage');
        body.set('action','finance-forecast');
        body.set('forecast_revision',revision);
        try {
            const response = await fetch(root.dataset.url,{method:'POST',body,credentials:'same-origin',mode:'same-origin',
                cache:'no-store',redirect:'error',signal:request.signal,headers:{'X-Requested-With':'XMLHttpRequest'}});
            const payload = await response.json();
            if (!response.ok || payload.status!=='successful' || !payload.result) throw new Error();
            if (card.isConnected && active===request) display(payload.result);
        } catch {
            if (card.isConnected && active===request) state('retry');
        } finally {
            clearTimeout(timer);
            if (active===request) active=null;
        }
    }
    retry.addEventListener('click',load);
    refresh.addEventListener('click',()=>location.reload());
    window.addEventListener('pagehide',()=>{active?.abort();active=null;});
    window.addEventListener('pageshow',event=>{if (event.persisted && card.dataset.forecastState==='loading') load();});
    requestAnimationFrame(load);
})();
