// Loaded after admin.js. Large invoice registers use compact, permission-scoped row data.
(() => {
    'use strict';
    const root = document.getElementById('wls-admin');
    if (!root) return;
    const labels = JSON.parse(root.dataset.labels);

    // Preserve native URLs for bookmarks and WISECP's staff navigation.
    const desk = root.querySelector('.wd-support');
    if (desk) {
        const tabs = desk.querySelector('.wd-sections');
        const panes = [...desk.querySelectorAll('[data-desk-pane]')];
        const controls = [...tabs.querySelectorAll('a')];
        const initial = desk.dataset.defaultPane;
        const getPane = hash => {
            const id = hash.slice(1);
            if (id === 'wd-thread' || id === 'wd-reply') return panes[0];
            return panes.find(node => node.id === id) || panes.find(node => node.id === initial) || panes[0];
        };
        tabs.setAttribute('role','tablist');
        controls.forEach(link => {
            const panel = getPane(link.hash);
            link.id = panel.id + '-tab';
            link.setAttribute('role','tab');
            link.setAttribute('aria-controls',panel.id);
            panel.setAttribute('role','tabpanel');
            panel.setAttribute('aria-labelledby',link.id);
            panel.tabIndex = 0;
        });
        function activate(hash, focus = false) {
            const selected = getPane(hash);
            for (const pane of panes) pane.hidden = pane !== selected;
            for (const link of controls) {
                const active = link.hash === '#' + selected.id;
                link.setAttribute('aria-selected',String(active));
                link.tabIndex = active ? 0 : -1;
                if (active && focus) link.focus({preventScroll:true});
            }
            const top = root.querySelector('.wls-topbar').getBoundingClientRect().bottom;
            if (focus && tabs.getBoundingClientRect().top < top) tabs.scrollIntoView({block:'start'});
        }
        function choose(link) {
            if (location.hash !== link.hash) history.pushState(history.state,'',link.hash);
            activate(link.hash,true);
        }
        desk.addEventListener('click',event => {
            const link = event.target.closest('a[href^="#wd-"]');
            if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return;
            const tab = controls.find(item => item.hash === link.hash);
            if (!tab) return;
            event.preventDefault();
            choose(tab);
        });
        tabs.addEventListener('keydown',event => {
            if (event.altKey || event.ctrlKey || event.metaKey) return;
            const index = controls.indexOf(event.target);
            if (index < 0) return;
            const next = {ArrowLeft:index-1, ArrowRight:index+1, Home:0, End:controls.length-1}[event.key];
            if (next === undefined) return;
            event.preventDefault();
            choose(controls[(next+controls.length)%controls.length]);
        });
        window.addEventListener('hashchange',() => activate(location.hash));
        activate(location.hash);
        const compose = desk.querySelector('#wd-compose-dialog');
        const opener = desk.querySelector('[data-desk-compose]');
        opener.addEventListener('click',() => {
            compose.showModal();
            compose.querySelector('select')?.focus();
        });
        compose.querySelector('[data-dismiss-compose]').addEventListener('click',() => compose.close());
        compose.addEventListener('close',() => {
            opener.focus({preventScroll:true});
        });
        const transcript = desk.querySelector('.wd-transcript');
        if (transcript) transcript.scrollTop = transcript.scrollHeight;
        const inbox = desk.querySelector('.wd-inbox');
        inbox.querySelector('[data-reset-inbox]')?.addEventListener('click',() => {
            const field = inbox.querySelector('[data-filter]');
            field.value = '';
            inbox.querySelector('[data-filter-state]').value = '';
            field.dispatchEvent(new Event('input',{bubbles:true}));
            field.focus();
        });
        const form = desk.querySelector('.wd-forward-form');
        const pick = form?.querySelector('[data-local-ticket]');
        if (form) {
            const number = form.querySelector('[data-enter-local] input');
            const inspect = form.querySelector('[data-check-local]');
            const toggle = form.querySelector('[data-toggle-lookup]');
            const update = () => {
                let href = pick && !pick.disabled ? pick.selectedOptions[0]?.dataset.record : '';
                if (!number.disabled && /^[1-9][0-9]{0,15}$/.test(number.value)) {
                    href = inspect.dataset.ticketLink.replace(/([?&]id=)0(?=&|$)/,(_,prefix)=>prefix+number.value);
                    if (href===inspect.dataset.ticketLink) href='';
                }
                if (href) inspect.setAttribute('href',href);
                else inspect.removeAttribute('href');
                inspect.hidden = !inspect.hasAttribute('href');
            };
            pick?.addEventListener('change',update);
            number.addEventListener('input',update);
            toggle?.addEventListener('click',() => {
                const manual = !pick.disabled;
                pick.disabled = form.querySelector('[data-pick-local]').hidden = manual;
                number.disabled = form.querySelector('[data-enter-local]').hidden = !manual;
                toggle.textContent = manual ? toggle.dataset.return : toggle.dataset.number;
                update();
                (manual ? number : pick).focus();
            });
            update();
        }
    }

    const notices = root.querySelector('#wd-notifications');
    const refresh = notices?.querySelector('[data-notice-refresh]');
    if (refresh) {
        notices.addEventListener('click', event => {
            if (!event.target.closest('[data-notice-refresh]')) return;
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            // A fragment-only navigation would keep the old list and revision.
            if (refresh.pathname === location.pathname && refresh.search === location.search) {
                event.preventDefault();
                location.reload();
            }
        });
        // A dismissed browser prompt keeps the current notification list usable.
        const updates = new MutationObserver(records => {
            for (const {target, oldValue} of records) {
                if (oldValue !== 'true' || !target.querySelector('output.wa-error')) continue;
                notices.classList.add('wd-stale');
                root.querySelector('.wd-sections .wd-unread')?.remove();
                refresh.hidden = false;
                // Keep the panel link available even if this individual row is paged away.
                if (target.classList.contains('wd-ack')) target.after(refresh.cloneNode(true));
                break;
            }
        });
        for (const form of notices.querySelectorAll('.wa-notifications, .wd-ack')) {
            updates.observe(form, {attributeFilter: ['aria-busy'], attributeOldValue: true});
        }
    }

    function invoices(panel, list, source) {
        const labels = source.dataset;
        const base = list.tBodies[0].rows[0];
        const records = JSON.parse(source.content.textContent);
        const normalize = text => text.normalize('NFD').replace(/\p{M}/gu,'').toLowerCase().replace(/ı/g,'i');
        const entries = records.map(row => ({row, text:normalize(['#'+row[0],...row.slice(1,7),row[7]?labels.overdue:''].join(' '))}));
        const search = panel.querySelector('[data-filter]');
        const state = panel.querySelector('[data-filter-state]');
        const empty = panel.querySelector('[data-no-rows]');
        function render({row}) {
            const [id,status,text,day,date,total,open,late] = row;
            const tr = base.cloneNode(true);
            tr.dataset.state = status;
            tr.classList.toggle('wa-selected',id===labels.selected);
            const link = tr.querySelector('a');
            link.href = labels.href.replace('__id__',id);
            link.setAttribute('aria-label',labels.view+' #'+id);
            link.firstChild.textContent = '#'+id;
            const badge = tr.querySelector('.wa-badge');
            badge.dataset.tone = status==='paid'?'good':status==='unpaid'?'warn':'';
            badge.textContent = text;
            const cell = tr.cells[2];
            cell.replaceChildren(cell.querySelector('.wo-due-label'));
            if (day) {
                const time = document.createElement('time');
                time.dateTime = day;
                time.textContent = date;
                cell.append(time);
            } else cell.append('—');
            if (late) {
                const notice = document.createElement('small');
                notice.className = 'wa-error';
                notice.textContent = labels.overdue;
                cell.append(notice);
            }
            tr.cells[3].textContent = total;
            tr.cells[4].querySelector('strong').textContent = open;
            return tr;
        }
        return {entries, selected:labels.selected, render, filter() {
            const term = normalize(search.value.trim());
            const matches = entries.filter(e => (!state.value || e.row[1]===state.value) && e.text.includes(term));
            empty.hidden = matches.length!==0;
            return matches;
        }};
    }

    for (const pager of root.querySelectorAll('.wd-sheet .wd-pager')) {
        const panel = pager.closest('.wd-sheet');
        const feed = pager.hasAttribute('data-feed-pages');
        const list = panel.querySelector(feed ? '.wd-feed' : 'table');
        const source = panel.querySelector('[data-invoice-pages]');
        const register = source && invoices(panel,list,source);
        const rows = register ? register.entries : [...(feed ? list.children : list.tBodies[0].rows)];
        const sizes = feed ? [5, 10, 25] : [10, 25, 50];
        function revealSelected() {
            if (feed || !panel.classList.contains('wd-inbox')) return;
            const row = list.querySelector('.wa-selected');
            if (!row) return;
            const viewport = list.closest('.wa-scroll');
            viewport.scrollTop += row.getBoundingClientRect().top - viewport.getBoundingClientRect().top - 4;
        }
        if (!register && rows.length <= sizes[0]) {
            revealSelected();
            continue;
        }

        const arrow = pager.querySelector('svg');
        const control = (tag, name, title) => {
            const node = document.createElement(tag);
            node.setAttribute('data-page-' + name, '');
            node.setAttribute('aria-controls', list.id);
            node.setAttribute('aria-label', title);
            if (tag === 'button') {
                node.type = 'button';
                node.title = title;
                node.append(arrow.cloneNode(true));
            }
            return node;
        };
        const size = control('select', 'size', pager.dataset.sizeLabel);
        for (const count of sizes) size.add(new Option(count, count));
        const sizeLabel = document.createElement('label');
        sizeLabel.append(pager.dataset.sizeShort, size);
        const range = document.createElement('span');
        range.setAttribute('role', 'status');
        range.setAttribute('aria-atomic', 'true');
        range.setAttribute('data-page-range', '');
        const previous = control('button', 'prev', labels.change_previous);
        const index = control('select', 'index', labels.change_page);
        const total = document.createElement('span');
        const next = control('button', 'next', labels.change_next);
        const pages = document.createElement('div');
        pages.append(previous, index, total, next);
        pager.replaceChildren(range, sizeLabel, pages);

        let matches = rows.filter(row => !row.hidden);
        function show(page) {
            const limit = Number(size.value);
            const count = Math.ceil(matches.length / limit);
            pager.hidden = !count || rows.length <= sizes[0];
            if (!count) {
                if (register) list.tBodies[0].replaceChildren();
                return;
            }
            const start = (page - 1) * limit;
            const end = Math.min(start + limit, matches.length);
            if (register) list.tBodies[0].replaceChildren(...matches.slice(start,end).map(register.render));
            else matches.forEach((row, i) => {
                const hide = i < start || i >= end;
                if (row.hidden !== hide) row.hidden = hide;
            });
            if (index.length !== count) {
                index.replaceChildren();
                for (let i = 1; i <= count; i++) index.add(new Option(i, i));
            }
            index.value = String(page);
            total.textContent = '/ ' + count;
            range.textContent = root.lang === 'tr'
                ? (start + 1) + '–' + end + ' / ' + matches.length + ' kayıt'
                : (start + 1) + '–' + end + ' of ' + matches.length;
            previous.disabled = page === 1;
            next.disabled = page === count;
            index.disabled = count === 1;
        }

        // Filtering restores every matching row before these listeners run.
        function filtered() {
            matches = register ? register.filter() : rows.filter(row => !row.hidden);
            show(1);
        }
        if (!feed) {
            panel.querySelector('[data-filter]').addEventListener('input', filtered);
            panel.querySelector('[data-filter-state]').addEventListener('change', filtered);
        }
        function turn(page) {
            const button = document.activeElement;
            show(page);
            const viewport = feed ? list : list.closest('.wa-scroll');
            if (viewport.getBoundingClientRect().top < root.querySelector('.wls-topbar').getBoundingClientRect().bottom) {
                viewport.focus({preventScroll:true});
                viewport.scrollIntoView({block:'start'});
            } else if (button?.disabled) index.focus({preventScroll:true});
        }
        previous.addEventListener('click', () => turn(Number(index.value) - 1));
        next.addEventListener('click', () => turn(Number(index.value) + 1));
        index.addEventListener('change', () => turn(Number(index.value)));
        size.addEventListener('change', () => turn(1));
        const selected = matches.findIndex(row => register ? row.row[0]===register.selected : row.classList.contains('wa-selected'));
        show(1 + Math.floor(Math.max(0, selected) / Number(size.value)));
        revealSelected();
    }
})();
