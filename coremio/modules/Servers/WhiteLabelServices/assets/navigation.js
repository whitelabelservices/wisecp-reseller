(() => {
    'use strict';
    const root=document.getElementById('wls-admin');
    if (!root) return;
    const feedback=document.createElement('span');
    feedback.className='wa-navigation-status';
    feedback.setAttribute('role','status');
    root.append(feedback);
    let active, timer, delay;
    function clear() {
        clearTimeout(timer);
        clearTimeout(delay);
        feedback.removeAttribute('data-delayed');
        active?.removeAttribute('aria-busy');
        active=null;
        root.removeAttribute('data-navigating');
        feedback.textContent='';
    }
    function begin(link) {
        clear();
        active=link;
        active?.setAttribute('aria-busy','true');
        root.setAttribute('data-navigating','');
        const title=link?.querySelector('.wls-nav-left')?.textContent.trim();
        feedback.textContent=root.lang==='tr'
            ? (title ? title+' açılıyor' : 'Sayfa yükleniyor')
            : (title ? 'Opening '+title : 'Loading page');
        delay=setTimeout(()=>feedback.setAttribute('data-delayed',''),550);
        timer=setTimeout(clear,20000);
    }
    // Keep native navigation, browser history, cancellation and the host's access checks.
    root.addEventListener('click',event=>{
        if (event.defaultPrevented || event.button!==0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
        const link=event.target.closest('a[href]');
        if (!link || link.hasAttribute('download') || link.target && link.target!=='_self') return;
        const url=new URL(link.href,location.href);
        if (url.origin!==location.origin || url.pathname!==location.pathname || !url.searchParams.has('tab')) return;
        if (url.search===location.search && (url.hash || location.hash)) return;
        begin(link);
    });
    root.addEventListener('change',event=>{
        if (event.target.matches('select[data-servers],select[data-category]')) begin();
    });
    root.querySelector('[data-refresh-view]')?.addEventListener('click',event=>{
        if (event.currentTarget.hasAttribute('aria-busy')) begin(event.currentTarget);
    });
    document.addEventListener('keydown',event=>{if (event.key==='Escape') clear();});
    window.addEventListener('pageshow',clear);
    window.addEventListener('pagehide',clear);
    window.addEventListener('hashchange',clear);
})();
