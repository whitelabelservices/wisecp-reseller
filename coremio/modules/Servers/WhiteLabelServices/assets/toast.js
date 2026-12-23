(() => {
    'use strict';
    const root = document.getElementById('wls-admin');
    if (!root || root.wlsToast) return;
    const tr = root.lang === 'tr';
    const ui = (turkish, english) => tr ? turkish : english;
    const pair = (title, text, enTitle, enText) => tr ? [title, text] : [enTitle, enText];

    // Only fixed local copy is eligible for the overlay. Never accept a message or URL from an API.
    const copy = {
        brand: pair('Marka ayarları kaydedildi','Yeni görünüm ve araç tercihleri müşteri panelinde geçerli.','Brand settings saved','The client panel now uses your appearance and tool settings.'),
        alerts: pair('Bildirim ayarları kaydedildi','Seçtiğiniz olaylar ve kanallar bu hesap için geçerli.','Notification settings saved','This account now uses the selected events and channels.'),
        test: pair('Kanallar sınandı','Her kanalın yanıtını test alanında görebilirsiniz.','Channels tested','See the test area for each channel’s response.'),
        'settings-helpdesk': pair('Talep iletimi güncellendi','Yeni müşteri taleplerinde kayıtlı iletim tercihi kullanılacak.','Ticket forwarding updated','New client tickets will use the saved forwarding settings.'),
        'settings-renewal': pair('Hizmet ayarları kaydedildi','Bu hesabın yenileme ve iptal tercihleri güncellendi.','Service settings saved','Renewal and cancellation preferences were updated for this account.'),
        'settings-billing': pair('Ödeme ayarları kaydedildi','Yeni işlemlerde bu hesabın ödeme tercihleri kullanılacak.','Payment settings saved','New transactions will use this account’s payment settings.'),
        'ticket-create': pair('Destek talebi açıldı','Yanıtları talebin yazışma alanından takip edebilirsiniz.','Support ticket opened','Follow replies in the ticket conversation.'),
        'ticket-reply': pair('Yanıtınız gönderildi','Mesajınız destek yazışmasına eklendi.','Reply sent','Your message was added to the conversation.'),
        'ticket-open': pair('Talep yeniden açıldı','Yazışmaya devam edebilirsiniz.','Ticket reopened','You can continue the conversation.'),
        'ticket-close': pair('Talep kapatıldı','Yazışma geçmişine kapalı taleplerden ulaşabilirsiniz.','Ticket closed','You can still find the conversation under closed tickets.'),
        'ticket-sync': pair('Talep kontrol edildi','Yeni sağlayıcı yanıtları varsa özel personel notlarına eklendi.','Ticket checked','Any new supplier replies were added as private staff notes.'),
        forward: pair('Talep iletildi','Yanıtları İletilenler sekmesinden takip edebilirsiniz.','Ticket forwarded','Follow replies in the Forwarded tab.'),
        'notification-ack': pair('Bildirim okundu','Bu bildirim artık okunmamışlar arasında görünmez.','Notification marked as read','It no longer appears in the unread list.'),
        'notification-ack-all': pair('Bildirimler okundu','Seçilen bildirimlerin okundu bilgisi güncellendi.','Notifications marked as read','Read status was updated for the selected notifications.'),
        sync: pair('Hizmetler eşitlendi','Seçilen hizmetlerin durumları kontrol edildi.','Services synced','The selected service states were checked.'),
        bind: pair('Hizmet eşleştirildi','Müşteri hizmeti WISECP üzerinden yönetebilir.','Service linked','The customer can now manage the service through WISECP.'),
        'fleet-import': pair('Hizmet içe aktarıldı','Müşterinin WISECP hesabında etkin bir hizmet açıldı.','Service imported','An active service was added to the customer’s WISECP account.'),
        'fleet-power': pair('Güç durumları kontrol edildi','Her makinenin sonucunu işlem listesinde görebilirsiniz.','Power states checked','See the action list for individual VM results.'),
        'fleet-unbind': pair('Eşleştirme kaldırıldı','Yerel hizmet yeni bir eşleştirme yapılana kadar beklemede.','Service unlinked','The local service is on hold until it is linked again.'),
        'fleet-cancel': pair('İptal talebi alındı','Dönem sonunda hizmet ve faturalandırma durumunu kontrol edin.','Cancellation requested','Check service and billing status at the end of the term.'),
        renew: pair('Yenileme işlendi','Hizmetin yeni vadesini kontrol edin.','Renewal processed','Check the new service due date.'),
        approve: pair('İptal onayı kaydedildi','Sonlandırma durumunu hizmet kaydından takip edin.','Cancellation approval saved','Track termination on the service record.'),
        'review-ack': pair('İnceleme kaydedildi','Kayıt inceleme listesinden kaldırıldı.','Review recorded','The item was removed from the review queue.'),
        'review-power': pair('Güç işlemi incelendi','Önceki komut yeniden gönderilmedi.','Power action reviewed','The previous command was not resent.'),
        'review-task': pair('Görev incelemesi kaydedildi','Yeni işlemler için bekleme kilidi kaldırıldı.','Task review recorded','The hold on new actions was released.'),
        'review-pool': pair('Havuz işlemi incelendi','Yeni işlemler için bekleme kilidi kaldırıldı.','Pool action reviewed','The hold on new actions was released.'),
        deposit: pair('Bakiye yükleme faturası oluşturuldu','Ödeme için formdaki fatura numarasını kullanın.','Top-up invoice created','Use the invoice number in the form to complete payment.'),
        pay: pair('Ödeme işlendi','Fatura durumunu ve güncel bakiyeyi kontrol edin.','Payment processed','Check the invoice status and current credit.'),
        link: pair('Ödeme bağlantısı hazır','Bağlantıyı fatura alanından kopyalayabilirsiniz.','Payment link ready','Copy the link from the invoice area.'),
        revoke: pair('Ödeme bağlantısı iptal edildi','Önceki bağlantı artık ödeme almak için kullanılamaz.','Payment link revoked','The old link can no longer accept payment.'),
        create: pair('Güvenlik grubu oluşturuldu','Hizmetleri bağlamadan önce kuralları gözden geçirin.','Firewall group created','Review the rules before attaching services.'),
        rename: pair('Grup adı değiştirildi','Mevcut güvenlik kuralları korundu.','Group renamed','Its existing firewall rules were preserved.'),
        delete: pair('Güvenlik grubu silindi','Boş grup ve kuralları kaldırıldı.','Firewall group deleted','The empty group and its rules were removed.'),
        addrule: pair('Kural eklendi','Gelen bağlantılar için grup izinleri güncellendi.','Rule added','The group’s inbound permissions were updated.'),
        delrule: pair('Kural kaldırıldı','Bağlı hizmetlerde yönetim erişimini kontrol edin.','Rule removed','Check management access on linked services.'),
        attach: pair('Hizmet gruba bağlandı','Yeni kurallarla yönetim erişimini kontrol edin.','Service attached','Check management access under the new rules.'),
        detach: pair('Hizmet gruptan ayrıldı','Grubun kuralları artık bu hizmeti korumuyor.','Service detached','This group’s rules no longer protect the service.'),
        protect: pair('Koruma grubu oluşturuldu','Yeni grup seçilen hizmete bağlandı.','Protection group created','The new group was linked to the selected service.'),
        reapply: pair('Kurallar yeniden uygulandı','Hizmetin bağlantılarını kontrol edin.','Rules reapplied','Check connectivity to the service.'),
        'pricing-save': pair('Fiyat kuralları kaydedildi','Katalog güncellemelerinde yeni tercihler kullanılacak.','Pricing rules saved','Catalog updates will use the new preferences.'),
        'product-revalidate': pair('Ürün doğrulandı','Ürünün kurulum durumunu katalogdan kontrol edebilirsiniz.','Product verified','Check its setup status in the catalog.'),
        'product-resync': pair('Ürün seçenekleri eşitlendi','Güncellenen seçenekler yeni siparişlerde kullanılacak.','Product options synced','New orders will use the updated options.'),
        'product-specs-sync': pair('Donanım özellikleri eşitlendi','Özel pazarlama satırları korundu.','Hardware specs synced','Custom marketing lines were preserved.'),
        'product-lock': pair('Otomatik kurulum kilitlendi','Bu ürünün yeni siparişlerinde otomatik kurulum durduruldu.','Automatic setup locked','Automatic setup was paused for new orders of this product.'),
        'product-publish': pair('Ürün yayımlandı','Ürün, kayıtlı WISECP fiyatlarıyla satışa açıldı.','Product published','The product is available at its saved WISECP prices.'),
        import: pair('Katalog işlendi','Ürünlerin son durumunu sonuç listesinden inceleyebilirsiniz.','Catalog processed','See the results list for each product’s status.'),
        'catalog-prices': pair('Katalog fiyatları güncellendi','Her ürünün sonucunu listede inceleyebilirsiniz.','Catalog prices updated','See the results list for each product’s status.'),
        'release-check': pair('Sürüm kontrolü yapıldı','Sonucu Güncellemeler ekranında görebilirsiniz.','Version check complete','See the result under Updates.'),
        'release-apply': pair('Güncelleme işlendi','Kurulu sürümü Güncellemeler ekranından kontrol edin.','Update processed','Check the installed version under Updates.'),
        'release-rollback': pair('Yedek geri yüklendi','Kurulu sürümü ve otomatik güncelleme tercihini kontrol edin.','Backup restored','Check the installed version and automatic update setting.'),
        'release-backup': pair('Yedek oluşturuldu','Yeni kayıt yedek listesine eklendi.','Backup created','A new entry was added to the backup list.'),
        'release-delete': pair('Yedek silindi','Seçilen geri yükleme noktası kaldırıldı.','Backup deleted','The selected restore point was removed.'),
        'release-policy': pair('Güncelleme tercihi kaydedildi','Yeni tercih sonraki sürüm kontrollerinde kullanılacak.','Update preference saved','Future version checks will use this setting.'),
        'reseller-apply': pair('Bayilik başvurusu gönderildi','Başvuru sonucunu Bayilik Programı ekranından takip edebilirsiniz.','Reseller application submitted','Track review status under Reseller Program.'),
        'reseller-refresh': pair('Bayilik bilgileri yenilendi','Güncel durum, plan ve paket listesi yüklendi.','Reseller data refreshed','Latest status, plans and packages were loaded.')
    };
    const warnings = {
        test: pair('Kanal sonuçlarını kontrol edin','Doğrulanamayan kanalları test alanında görebilirsiniz.','Check the channel results','See the test area for unconfirmed destinations.'),
        sync: pair('Hizmetler incelenmeli','Doğrulanamayan hizmetler eşitleme sonucunda listelendi.','Services need review','Unconfirmed services are listed in the sync results.'),
        'notification-ack-all': pair('Bazı bildirimler doğrulanamadı','İşlemi yinelemeden önce okundu durumunu kontrol edin.','Some notifications are unconfirmed','Check their read status before retrying.'),
        'fleet-power': pair('Makine durumlarını kontrol edin','Doğrulanamayan komutları tekrar göndermeden önce inceleyin.','Check VM states','Review unconfirmed actions before repeating a command.'),
        'fleet-cancel': pair('İptal talebi doğrulanamadı','Yeni bir talep göndermeden önce hizmet kaydını kontrol edin.','Cancellation unconfirmed','Check the service record before making another request.')
    };
    warnings.import = warnings['catalog-prices'] = pair('Katalogda inceleme gerekiyor','Atlanan ve kontrol bekleyen ürünleri sonuç listesinde inceleyin.','Catalog needs review','Check skipped products and items awaiting review in the results.');
    const failed = pair('İşlem doğrulanamadı','Ayrıntıları işlem alanında kontrol edin. Yeniden denemeden önce kaydı doğrulayın.','Action unconfirmed','Read the details next to the action and check the record before retrying.');
    const finance = pair('İşlem sonucu belirsiz','Tekrar denemeden önce faturayı ve hesap hareketlerini kontrol edin.','Transaction unconfirmed','Check the invoice and account history before trying again.');
    const fallback = {
        'account_settings_error': pair('Ayarlar doğrulanamadı','Seçtiğiniz değerleri kontrol edin. Kaydetmeden önce güncel ayarları gözden geçirin.','Settings unconfirmed','Check your selections and review the latest settings before saving again.'),
        'finance_rejected': pair('İşlem reddedildi','Girilen tutar, para birimi veya ödeme yöntemi doğrulanamadı.','Request rejected','The submitted amount, currency, or payment method could not be validated.'),
        'delivery_error': pair('Test sonucu doğrulanamadı','Kaydedilen kanalları kontrol edin. Tekrar sınarsanız tüm kanallara yeni bir istek gider.','Test unconfirmed','Check the saved channels. A new test will contact all of them again.'),
        'account_settings_stale': pair('Ayarlar değişti','Son ayarları görmek için sayfayı yenileyin.','Settings changed','Refresh the page to see the latest settings.'),
        'brand_error': pair('Marka ayarları kaydedilemedi','Formdaki alanları ve ürün seçimlerini kontrol edin.','Brand settings could not be saved','Review the form fields and selected products.'),
        'firewall_error': pair('Kural değişikliği doğrulanamadı','Tekrar denemeden önce grubu ve hizmet bağlantılarını yenileyin.','Firewall change unconfirmed','Refresh the group and service assignments before retrying.'),
        'renew_changed': pair('Yenileme bilgileri değişti','Güncel hizmet ve fatura bilgilerini kontrol edin.','Renewal details changed','Check the latest service and invoice details.'),
        'quote_error': pair('Teklif doğrulanamadı','Paket ve dönem seçimini kontrol edin.','Quote unconfirmed','Check the selected plan and term.'),
        'bind_error': pair('Eşleştirme doğrulanamadı','Müşteriyi ve iki hizmet kaydını yeniden kontrol edin.','Link unconfirmed','Recheck the customer and both service records.'),
        'publish_error': pair('Yayın durumu doğrulanamadı','Tekrar denemeden önce ürün listesini yenileyin.','Publication unconfirmed','Refresh the product list before trying again.'),
        'write_error': pair('Katalog değişikliği doğrulanamadı','Tekrar denemeden önce ürün listesini yenileyin.','Catalog change unconfirmed','Refresh the product list before trying again.')
    };
    const paths = {
        success:'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0m-14 0 3 3 5-6',
        error:'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0m-10-5v6m0 4v-.5',
        warning:'M10 4 2 18a2 2 0 0 0 2 3h16a2 2 0 0 0 2-3L14 4a2.3 2.3 0 0 0-4 0m2 5v4m0 4v-.5',
        close:'m6 6 12 12M6 18 18 6'
    };
    function icon(kind) {
        const ns='http://www.w3.org/2000/svg';
        const svg=document.createElementNS(ns,'svg');
        const path=document.createElementNS(ns,'path');
        svg.setAttribute('aria-hidden','true');
        svg.setAttribute('viewBox','0 0 24 24');
        path.setAttribute('d',paths[kind]);
        svg.append(path);
        return svg;
    }
    const stack=document.createElement('div');
    stack.dataset.wlsToasts='';
    stack.setAttribute('role','region');
    stack.setAttribute('aria-label',ui('İşlem bildirimleri','Action notifications'));
    const visible=new Map();
    function mount() {
        const dialog=root.querySelector('dialog[open]');
        const host=dialog || root;
        if (stack.parentElement!==host) host.append(stack);
    }
    function dismiss(card) {
        const active=visible.get(card);
        if (!active) return;
        clearTimeout(active.timer);
        const focused=card.contains(document.activeElement);
        card.remove();
        visible.delete(card);
        if (focused) {
            const next=stack.querySelector('button') || active.origin;
            if (next?.isConnected) next.focus({preventScroll:true});
        }
    }
    function resume(card, state) {
        const paused=document.hidden || card.matches(':hover,:focus-within');
        card.toggleAttribute('data-paused',paused);
        if (paused===state.paused) return;
        state.paused=paused;
        if (paused) {
            clearTimeout(state.timer);
            state.remaining-=performance.now()-state.start;
        } else {
            state.start=performance.now();
            state.timer=setTimeout(()=>dismiss(card),state.remaining);
        }
    }
    function show(action, tone='success', reason='') {
        if (typeof action!=='string') return;
        const known=Object.hasOwn(copy,action);
        if (!known && !['quote','bind-preview','change-check','preview','csv','pdf','ticket-file'].includes(action)) return;
        let message=known ? copy[action] : null;
        if (tone==='warning') message=warnings[action] || failed;
        if (tone==='error') message=Object.hasOwn(fallback,reason) ? fallback[reason] :
            (['pay','deposit','renew'].includes(action) ? finance : failed);
        if (!message || !['success','warning','error'].includes(tone)) return;
        for (const card of visible.keys()) if (card.dataset.toastAction===action) dismiss(card);
        if (visible.size>=2) dismiss(visible.keys().next().value);
        mount();
        const card=document.createElement('div');
        card.dataset.toast='';
        card.dataset.toastAction=action;
        card.dataset.toastTone=tone;
        const text=document.createElement('div');
        text.setAttribute('role',tone==='error'?'alert':'status');
        text.setAttribute('aria-atomic','true');
        const title=document.createElement('strong');
        title.dataset.toastTitle='';
        const detail=document.createElement('span');
        detail.dataset.toastMessage='';
        const close=document.createElement('button');
        close.type='button';
        close.dataset.toastClose='';
        close.setAttribute('aria-label',ui('Bildirimi kapat','Dismiss notification'));
        close.append(icon('close'));
        close.addEventListener('click',()=>dismiss(card));
        card.append(icon(tone),text,close);
        const state={remaining:tone==='success'?5500:9000,paused:true,origin:document.activeElement};
        card.style.setProperty('--toast-duration',state.remaining+'ms');
        visible.set(card,state);
        stack.prepend(card);
        // Register the live region before inserting its accessible text.
        title.textContent=message[0];
        detail.textContent=message[1];
        text.append(title,detail);
        const update=()=>{if (visible.has(card)) resume(card,state);};
        for (const event of ['pointerenter','pointerleave','focusin']) card.addEventListener(event,update);
        card.addEventListener('focusout',()=>queueMicrotask(update));
        resume(card,state);
    }
    stack.addEventListener('keydown',event=>{
        if (event.key!=='Escape') return;
        event.preventDefault();
        event.stopPropagation();
        dismiss(event.target.closest('[data-toast]'));
    });
    document.addEventListener('keydown',event=>{
        if (event.key!=='Escape' || event.defaultPrevented || !visible.size || root.querySelector('dialog[open],.wls-sidebar.open')) return;
        if (event.target.matches('input,select,textarea,[contenteditable]')) return;
        dismiss(stack.firstElementChild);
    });
    document.addEventListener('visibilitychange',()=>visible.forEach((state,card)=>resume(card,state)));
    new MutationObserver(()=>{if (visible.size) mount();}).observe(root,{subtree:true,attributes:true,attributeFilter:['open']});
    window.addEventListener('pagehide',()=>{for (const card of visible.keys()) dismiss(card);});

    // One short-lived, single-use receipt. Never store text, token, endpoint, ticket or form values.
    const storage='wls.admin.notice.v1';
    const page=root.dataset.wlsTab;
    const scope=root.dataset.scope || '';
    const account=root.dataset.server+(/^[a-f0-9]{64}$/.test(scope) ? '-'+scope.slice(0,16) : '');
    function defer(action) {
        if (typeof action!=='string' || !Object.hasOwn(copy,action) || !page || !scope) return;
        try { sessionStorage.setItem(storage,JSON.stringify({action,account,page,at:Date.now()})); }
        catch { show(action); }
    }
    root.wlsToast=Object.freeze({show,defer});
    try {
        const pending=sessionStorage.getItem(storage);
        if (!pending) return;
        sessionStorage.removeItem(storage);
        const item=JSON.parse(pending);
        const age=Date.now()-item.at;
        if (page && scope && item.page===page && item.account===account && typeof item.action==='string' && Object.hasOwn(copy,item.action)
            && Number.isSafeInteger(item.at) && age>=0 && age<=15000) requestAnimationFrame(()=>show(item.action));
    } catch { /* Storage can be unavailable, outdated or managed by the browser. */ }
})();
