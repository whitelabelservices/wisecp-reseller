(() => {
    'use strict';
    const root = document.querySelector('#wls-admin');
    const form = root?.querySelector('[data-fleet="import"]');
    if (!form) return;
    const tr = root.lang === 'tr';
    const choose = (turkish, english) => tr ? turkish : english;
    const get = selector => form.querySelector(selector);
    const wrap = get('.wi-client');
    const query = get('[data-client-picker]');
    const toggle = get('[data-toggle-clients]');
    const popup = get('.wi-results');
    const list = get('#wi-clients');
    const previous = get('[data-client-previous]');
    const next = get('[data-client-next]');
    const status = get('[data-client-status]');
    const picked = form.elements.customer;
    const required = choose('Listeden bir WISECP müşterisi seçin.','Select a WISECP client from the list.');
    let searchTimer, request, results = [], current = 0, page = 1, generation = 0;
    const disabled = () => query.disabled || form.hasAttribute('aria-busy');
    const name = row => [row.company,row.name].filter((item,i,all)=>item && all.indexOf(item) === i).join(' · ') || choose('Müşteri','Client');
    const tag = (el, text) => {const node = document.createElement(el);node.textContent = text;return node;};
    const expand = open => {
        query.setAttribute('aria-expanded', String(open));
        toggle.setAttribute('aria-expanded', String(open));
        popup.hidden = !open;
    };
    function close() {
        generation++;
        clearTimeout(searchTimer);
        request?.abort();
        expand(false);
        query.removeAttribute('aria-activedescendant');
        list.removeAttribute('aria-busy');
    }
    function highlight(index, scroll = false) {
        current = index;
        for (const [i, li] of Array.from(list.children).entries()) li.setAttribute('aria-selected',String(i===index));
        const option = list.children[current];
        if (option) {
            query.setAttribute('aria-activedescendant',option.id);
            if (scroll) option.scrollIntoView({block:'nearest'});
        } else query.removeAttribute('aria-activedescendant');
    }
    function select(index) {
        const row = results[index];
        if (!row || disabled()) return;
        picked.value = String(row.id);
        query.value = name(row) + '  ·  #' + row.id;
        query.setCustomValidity('');
        wrap.classList.add('wi-chosen');
        picked.dispatchEvent(new Event('change',{bubbles:true}));
        close();
        query.focus({preventScroll:true});
        query.select();
    }
    function open(index = 1, delay = 0) {
        if (disabled()) return;
        clearTimeout(searchTimer);
        request?.abort();
        const serial = ++generation;
        const term = picked.value ? '' : query.value.trim();
        page = index;
        previous.disabled = next.disabled = true;
        results = [];
        list.replaceChildren();
        list.setAttribute('aria-busy','true');
        query.removeAttribute('aria-activedescendant');
        status.textContent = choose('Müşteriler yükleniyor…','Loading clients…');
        expand(true);
        searchTimer = setTimeout(async () => {
            const active = request = new AbortController();
            const timeout = setTimeout(() => active.abort(),15000);
            const body = new FormData();
            for (const key of ['server','scope','token']) body.set(key, root.dataset[key]);
            body.set('operation','manage');
            body.set('action','customer-lookup');
            body.set('q',term);
            body.set('page',String(index));
            try {
                const response = await fetch(root.dataset.url,{method:'POST',body,redirect:'error',credentials:'same-origin',
                    signal:active.signal,headers:{'X-Requested-With':'XMLHttpRequest'}});
                const data = await response.json();
                if (serial !== generation || disabled()) return;
                if (!response.ok || data.status!=='successful' || !Array.isArray(data.result?.items)) throw Error();
                results = data.result.items;
                for (const [i,row] of results.entries()) {
                    const option = document.createElement('div');
                    option.id = 'wi-item-' + i;
                    option.setAttribute('role','option');
                    option.append(tag('span',name(row)), tag('b','#'+row.id));
                    option.addEventListener('click',()=>select(i));
                    list.append(option);
                }
                previous.disabled = index<=1;
                next.disabled = !data.result.more;
                status.textContent = results.length ? choose('Sayfa ','Page ')+page+' · '+results.length+choose(' müşteri',' clients')
                    : choose('Müşteri bulunamadı','No client found');
                highlight(results.length ? 0 : -1);
                list.scrollTop = 0;
            } catch {
                if (serial === generation) status.textContent = choose('Liste alınamadı. Tekrar deneyin.','Could not load clients. Try again.');
            } finally {
                clearTimeout(timeout);
                if (serial === generation) list.removeAttribute('aria-busy');
            }
        }, delay);
    }
    query.setCustomValidity(required);
    query.addEventListener('input',()=>{
        picked.value='';
        query.setCustomValidity(required);
        wrap.classList.remove('wi-chosen');
        open(1,240);
    });
    query.addEventListener('click',()=>{ if (popup.hidden) { if(picked.value)query.select(); open(); } });
    query.addEventListener('keydown',e=>{
        if (e.key==='Escape' && !popup.hidden) {e.preventDefault();close();return;}
        if (e.key==='Enter' && !popup.hidden) {e.preventDefault();select(current);return;}
        if (e.key==='ArrowDown' || e.key==='ArrowUp') {
            e.preventDefault();
            if (popup.hidden) open();
            else if (results.length) highlight((current+(e.key==='ArrowDown'?1:-1)+results.length)%results.length,true);
        } else if (!popup.hidden && (e.key==='PageUp'||e.key==='PageDown')) {
            e.preventDefault();
            if (e.key==='PageUp' && !previous.disabled) open(page-1);
            if (e.key==='PageDown' && !next.disabled) open(page+1);
        }
    });
    toggle.addEventListener('click',()=>{query.focus();if (popup.hidden) open();else close();});
    previous.addEventListener('click',()=>{query.focus();open(page-1);});
    next.addEventListener('click',()=>{query.focus();open(page+1);});
    document.addEventListener('pointerdown',e=>{if (!popup.hidden && !wrap.contains(e.target)) close();});
    wrap.addEventListener('focusout',()=>setTimeout(()=>{if(!wrap.contains(document.activeElement))close();},0));
    list.addEventListener('mousedown',e=>e.preventDefault());
    form.addEventListener('submit',close,true);
    const source = form.elements.service_id;
    const product = form.elements.product_id;
    const amount = form.elements.amount;
    const summary = get('#wi-details');
    const match = get('#wi-match');
    const priceNote = get('#wi-price-note');
    const sale = get('.wi-sale');
    const labels = JSON.parse(root.dataset.labels);
    const cycleLabels = tr ? {m:'Aylık',q:'3 aylık',s:'6 aylık',a:'Yıllık',b:'2 yıllık',t:'3 yıllık'}
        : {m:'Monthly',q:'Quarterly',s:'Semiannual',a:'Annual',b:'2 years',t:'3 years'};
    let selected = 0, matchRequest, minimum = '';
    function mark(state) {
        form.dataset.match = state;
        form.dispatchEvent(new Event('wls:match'));
    }
    function retry(label, action) {
        const button = tag('button',label);
        button.type = 'button';
        button.addEventListener('click',action);
        return button;
    }
    function validatePrice() {
        if (!minimum) return;
        const value = amount.value.trim().replace(',','.');
        const invalid = !/^\d{1,9}(?:\.\d{1,2})?$/.test(value);
        const low = !invalid && Math.round(Number(value)*100) < Math.round(Number(minimum)*100);
        const label = get('#wi-currency').textContent;
        const base = Number(minimum).toLocaleString(tr?'tr-TR':'en-US',{minimumFractionDigits:2,maximumFractionDigits:2})+' '+label;
        priceNote.textContent = invalid ? choose('Tutarı 21,55 gibi girin.','Enter an amount such as 21.55.') : low
            ? choose('Bu dönem için en az '+base+' girin.','Enter at least '+base+' for this term.')
            : choose('Taban fiyat '+base+'. Varsa ek kaynakların ücretini tutara ekleyin.',
                'Base price '+base+'. Include the price of any extra resources.');
        priceNote.classList.toggle('wa-error',invalid || low);
        amount.setAttribute('aria-invalid',String(invalid || low));
        amount.setCustomValidity(invalid || low ? priceNote.textContent : '');
    }
    amount.addEventListener('input',validatePrice);
    form.addEventListener('formdata',event => {
        if (event.formData.has('amount')) event.formData.set('amount',amount.value.trim().replace(',','.'));
    });
    function problem(message, info) {
        match.replaceChildren(tag('span',message));
        if (info?.plan) {
            const url = new URL(match.dataset.catalogUrl, location.href);
            if (info.category) url.searchParams.set('category',info.category);
            url.searchParams.set('focus_product',info.plan);
            url.hash = 'wa-catalog-table';
            const link = tag('a',choose('Ürünü katalogda aç','Open in catalog'));
            link.href = url.href;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            match.append(link);
        }
        match.append(retry(choose('Tekrar kontrol et','Check again'),()=>source.dispatchEvent(new Event('change',{bubbles:true}))));
        match.hidden = false;
        mark('blocked');
    }
    async function lookup(id, requestId, term) {
        const active = matchRequest = new AbortController();
        const timeout = setTimeout(()=>active.abort(),45000);
        const body = new FormData();
        for (const key of ['server','scope','token']) body.set(key,root.dataset[key]);
        body.set('operation','manage');
        body.set('action','import-match');
        body.set('service_id',id);
        try {
            const response = await fetch(root.dataset.url,{method:'POST',body,redirect:'error',credentials:'same-origin',
                signal:active.signal,headers:{'X-Requested-With':'XMLHttpRequest'}});
            const data = await response.json();
            if (requestId!==selected) return;
            if (!response.ok || data.status!=='successful' || !data.result) {
                if (['fleet_source','fleet_cycle','fleet_due','fleet_duplicate','fleet_product_match'].includes(data.code) && labels[data.code])
                    return problem(labels[data.code]);
                throw Error();
            }
            const item = data.result;
            term.textContent = cycleLabels[item.cycle] || term.textContent;
            term.hidden = !term.textContent;
            const reason = {
                missing:choose('Bu paketin WISECP ürünü yok. Önce ürünü içe aktarın ve etkinleştirin.',
                    'No local product matches this plan. Import and activate the product first.'),
                review:choose('Mevcut ürün bağlantısı doğrulanamadı. Katalogda eşleşmeyi kontrol edin.',
                    'The product mapping could not be verified. Review it in the catalog.'),
                inactive:choose('Eşleşen WISECP ürünü etkin değil. Ürünü etkinleştirdikten sonra tekrar kontrol edin.',
                    'The matching WISECP product is inactive. Activate it before retrying.'),
                price:choose('Bu dönem için tek bir geçerli satış fiyatı yok. Ürünün dönem fiyatlarını kontrol edin.',
                    'A single valid price for this term is required. Check the product prices.')
            };
            if (Object.hasOwn(reason,item.status)) return problem(reason[item.status],item);
            if (item.status!=='ready' || !Number.isSafeInteger(item.id) || item.id<=0 || !item.name
                || !/^\d+\.\d{2}$/.test(item.base) || !(Number(item.base)>0) || !/^[A-Z]{3}$/.test(item.currency)) throw Error();
            product.value = String(item.id);
            get('#wi-product').value = '#'+item.id+' · '+item.name;
            get('#wi-currency').textContent = item.currency;
            minimum = item.base;
            amount.value = tr ? minimum.replace('.',',') : minimum;
            validatePrice();
            sale.hidden = priceNote.hidden = false;
            match.hidden = true;
            mark('ready');
        } catch {
            if (requestId===selected) problem(choose('Ürün ve dönem fiyatı alınamadı.','Could not load the product and term price.'));
        } finally { clearTimeout(timeout); }
    }
    async function identity(id, requestId) {
        if (!root.wlsServiceIdentity) return;
        const loading = tag('span',choose('Ayrıntılar alınıyor…','Loading details…'));
        summary.append(loading);
        try {
            const vm = await root.wlsServiceIdentity(id);
            if (requestId !== selected) return;
            for (const item of [vm.label,vm.ipv4,vm.ipv6,vm.location]) if (item) summary.append(tag('span',item));
            if (vm.members?.length) summary.append(tag('span',vm.members.length+' VM'));
        } catch {
            if (requestId!==selected) return;
            const again = retry(choose('VM bilgisi alınamadı · Tekrar dene','VM details unavailable · Retry'),()=>{
                again.remove();
                identity(id,requestId);
            });
            summary.append(again);
        } finally {loading.remove();}
    }
    function details() {
        const requestId = ++selected;
        matchRequest?.abort();
        const row = source.selectedOptions[0];
        const id = source.value;
        product.value = get('#wi-product').value = minimum = amount.value = form.elements.hostname.value = '';
        get('#wi-currency').textContent = '';
        amount.setCustomValidity('');
        amount.removeAttribute('aria-invalid');
        sale.hidden = priceNote.hidden = true;
        summary.hidden = match.hidden = !id;
        summary.replaceChildren();
        match.replaceChildren();
        mark(id?'loading':'empty');
        if (!id) return;
        summary.append(tag('strong','#'+id));
        if (row.dataset.date) summary.append(tag('span',choose('Vade ','Due ')+row.dataset.date));
        const term = tag('span',cycleLabels[row.dataset.term] || '');
        term.hidden = !term.textContent;
        summary.append(term);
        match.textContent = choose('WISECP ürünü ve dönem fiyatı kontrol ediliyor…','Checking the WISECP product and term price…');
        lookup(id,requestId,term);
        identity(id,requestId);
    }
    source.addEventListener('change',details);
    if (source.value) details();
})();
