<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
// Only render the current page. The summary remains useful with JavaScript disabled.
$guide=match ($tab) {
    'overview'=>[
        $ui('Bugün neyi kontrol etmeliyim?', 'What needs attention today?'),
        $ui('Önce bakiye ve bekleyen işlemlere bakın.', 'Start with the balance and pending work.'),
        $ui('Sağ üstteki hesap numarasını kontrol edin. Rakamlar yalnızca seçili bayi hesabına aittir.', 'Check the account at the top right. The figures belong to that account only.'),
        $ui('Uyarı varsa ilgili kaydı açın. Ödemeyi yeniden denemeden önce faturanın durumunu kontrol edin.', 'Open an alert to see the record. Check the invoice before retrying a payment.'),
        $ui('Son faturalar bölümünde numaraya basarak kalemleri inceleyin. Tutarları ekranda gizlemek için göz simgesini kullanın.', 'Select an invoice number to inspect its items. Use the eye icon to hide amounts on screen.')],
    'finance'=>[
        $ui('Bakiye ve kâr nasıl okunur?', 'How do I read the numbers?'),
        $ui('Ödeme limitlerinizi buradan ayarlayın. WLS maliyetlerinizi müşteri gelirleriyle karşılaştırın.', 'Adjust payment limits here and compare WLS costs with customer revenue.'),
        $ui('Bakiye, WLS hesabınızdaki kullanılabilir kredidir. 30 günlük tahmin, yaklaşan ödemeleri karşılayıp karşılamadığını gösterir.', 'Balance is your available WLS credit. Use the 30-day projection to check upcoming payments.'),
        $ui('Fatura numarası ödeme ayrıntılarını açar. Teklif bölümü satış fiyatı hesaplar, sipariş oluşturmaz.', 'Open an invoice for payment details. The quote calculator estimates a selling price without placing an order.'),
        $ui('Kârlılıkta kırmızı satırlar maliyeti satıştan yüksek hizmetlerdir. Fiyatı değiştirmeden önce dönemleri ve ek kaynakları karşılaştırın.', 'Red profit figures mean cost exceeds revenue. Check the billing term and add-ons before changing a price.')],
    'catalog'=>[
        $ui('Bir ürünü nasıl satışa açarım?', 'How do I start selling a plan?'),
        $ui('Ürünü seçin, satış fiyatını önizleyin ve mağaza görünürlüğünü kontrol edin.', 'Select a plan, preview its price and check storefront visibility.'),
        $ui('Önce kategoriyi ve lokasyonu seçin. WLS alış fiyatını bayi hesabınızın para birimiyle getirir.', 'Choose a category and location. WLS supplies the cost in the reseller account currency.'),
        $ui('Kâr oranını girip önizleyin. Taslak olarak aktardığınız ürün müşterilere gösterilmez.', 'Enter a markup and preview the prices. Customers cannot see products imported as drafts.'),
        $ui('Kurulu ürünler sekmesinde taslağın yanındaki Yayımla’ya tıklayın. Kayıtlı fiyatları ve kurulum şeklini kontrol edip onaylayın.', 'Under Installed products, click Publish beside the draft. Check the saved prices and setup mode, then confirm.')],
    'services'=>[
        $ui('Hizmeti nasıl bulur ve bağlarım?', 'How do I find and link a service?'),
        $ui('Ürüne, kategoriye veya hizmet numarasına göre arayın.', 'Search by product, category or service number.'),
        $ui('İptal edilen ve sonlandırılan hizmetler başlangıçta gizlidir. Hepsini görmek için işareti kaldırın. Diğer sayfalarda IP aramak için Tümünü tara’yı kullanın.', 'Cancelled and terminated services start hidden. Clear the checkbox to show both. Scan all pages to search by IP.'),
        $ui('WISECP’de hizmet zaten varsa Eşleştir’i kullanın. İçe aktar seçeneği mevcut WLS hizmetine yeni bir yerel kayıt açar.', 'Link an existing WISECP service. Import creates a new local record for an existing WLS service.'),
        $ui('Bir kategorinin listelenmesi satışa açık olduğu anlamına gelmez. VM işlemleri yalnızca uygun sunucularda görünür.', 'A listed category may not yet be available for resale. VM controls appear only on eligible servers.')],
    'firewall'=>[
        $ui('Trafiğe nasıl izin veririm?', 'How do I allow traffic?'),
        $ui('Aynı gruba bağlı sunucular aynı kuralları kullanır.', 'All servers in a group share its rules.'),
        $ui('Önce grubu seçin ve hangi sunucuların etkileneceğine bakın. Bağlı sunucu yoksa koruma bölümünden bir sunucu seçin.', 'Choose a group and inspect its servers. Use the protection section to connect a server if none is attached.'),
        $ui('Yeni kuralda uygulamayı ve erişecek IP adresini seçin. Örneğin SSH için yalnız yönetim IP’nize izin verin.', 'Choose the application and source address. For example, restrict SSH to your management IP.'),
        $ui('Onaylamadan önce portu ve kaynak aralığını kontrol edin. Erişim için kullandığınız son kuralı kaldırmak bağlantınızı kesebilir.', 'Verify the port and source range. Removing your last access rule may lock you out.')],
    'renewals'=>[
        $ui('Ödeme sonrası ne olur?', 'What happens after payment?'),
        $ui('Müşterinin ödemesiyle WLS’deki yenilemeyi buradan karşılaştırın.', 'Compare the customer payment with the WLS renewal.'),
        $ui('Müşterinin WISECP faturasını ve ödediği dönemi kontrol edin. Otomatik yenileme ayarı WLS’ye talep gönderilip gönderilmeyeceğini belirler.', 'Check the WISECP invoice and paid term. The renewal setting controls automatic submission to WLS.'),
        $ui('İnceleme bekleyen kayıtta WLS vadesine bakın. Vade zaten uzadıysa ikinci kez yenilemeyin.', 'Check the WLS due date for a flagged record. Do not renew a second time if the term has already advanced.'),
        $ui('İptal ve yenileme kurallarını bu sayfadaki Ayarı düzenle düğmesiyle değiştirin. Hizmeti WISECP’de kapatmanız tek başına WLS ücretlerinin durduğunu göstermez.', 'Use Edit setting here to change cancellation and renewal rules. Closing a service in WISECP alone does not confirm that supplier billing has stopped.')],
    'upgrades'=>[
        $ui('Paket değişikliği nasıl izlenir?', 'How do I track plan changes?'),
        $ui('Eski ve yeni paketi, fark faturasını ve işlem durumunu kontrol edin.', 'Review both plans, the adjustment invoice and the current status.'),
        $ui('Hizmet numarasıyla arayın. Geçerli ürün ile istenen ürünü karşılaştırın.', 'Search by service number and compare the current and requested plans.'),
        $ui('Fark faturasının ödenmesini ve sağlayıcı işleminin sonucunu ayrı ayrı kontrol edin.', 'Check payment of the adjustment invoice and the supplier result separately.'),
        $ui('İşlem bekliyorsa durumunu tekrar kontrol edin. Sonuç kesinleşmeden aynı değişikliği yeniden başlatmayın.', 'Refresh a pending change before taking action. Wait for confirmation before submitting it again.')],
    'support'=>[
        $ui('Hangi talebi açmalıyım?', 'Which ticket should I open?'),
        $ui('Kendi sorunuz için yeni talep açın. Müşteri talepleri için WISECP iletimi sekmesinden otomatik iletimi ve hedef bölümü ayarlayın.', 'Open a new ticket for your own issue. Manage automatic forwarding and the destination department under WISECP forwarding.'),
        $ui('Doğrudan WLS’ye yazmak için yeni talep açın. Mevcut yazışmayı sürdürmek için listeden konuyu seçin.', 'Open a new ticket to contact WLS directly. Select a subject to continue a conversation.'),
        $ui('Müşterinin talebi için iletim bölümünden ilgili WISECP kaydını seçin. Paylaşma izniniz olmayan bilgileri göndermeyin.', 'For a customer issue, choose its WISECP ticket in the forwarding section. Only share information you are authorized to send.'),
        $ui('İletilen bir talebe gelen yanıt özel personel notudur. Müşteriye göndereceğiniz yanıtı WISECP’de ayrıca hazırlayın.', 'A forwarded reply is a private staff note. Prepare the customer-facing reply separately in WISECP.')],
    'brand'=>[
        $ui('Müşterim hangi araçları görür?', 'Which tools will customers see?'),
        $ui('İşaretli araçlar görünür. Gizlemek için işareti kaldırın.', 'Checked tools are visible. Clear a checkbox to hide a tool.'),
        $ui('Önce tüm ürünlerde kullanılacak görünümü ve araçları seçin. Önizleme değişiklikleri hemen gösterir.', 'Choose the shared appearance and tools first. Changes appear in the preview.'),
        $ui('Ürün seçerek o paketteki araçları ayrıca kısıtlayabilirsiniz. Hesap genelinde gizli araçlar ürün ayarıyla açılamaz.', 'Choose a product to restrict it further. Product rules cannot enable tools hidden for the whole account.'),
        $ui('Masaüstü ve telefon önizlemesini kontrol edip kaydedin. Bir aracı göstermek ek kota veya kullanım izni vermez.', 'Check both previews and save. Visibility does not grant a quota or override permissions.')],
    'alerts'=>[
        $ui('Uyarıları nasıl alırım?', 'How do I receive alerts?'),
        $ui('Bir olay ve teslim kanalı seçin, kaydedin ve ardından test edin.', 'Choose an event and a channel, save your settings and then test.'),
        $ui('Hangi durumlarda haber almak istediğinizi seçin. Bakiye uyarısı için işletmenize uygun bir alt sınır belirleyin.', 'Choose the events you want to hear about. Set a low balance threshold that fits your business.'),
        $ui('Uyarıyı alacak kanalı seçin. Harici bir kanal için gereken bağlantı bilgilerini girip kaydedin.', 'Select a destination. Enter and save the connection details if you use an external channel.'),
        $ui('Test düğmesi kayıtlı kanallara gerçek bir mesaj gönderir. WLS hesabınıza gelen mesajlar ise Destek bölümündedir.', 'The test button sends a real message to saved channels. Incoming WLS account messages live under Support.')],
    'system'=>[
        $ui('Sistemin çalıştığını nasıl anlarım?', 'How do I check system health?'),
        $ui('Bağlantıya, son görev zamanına ve bekleyen kayıtlara bakın.', 'Check connectivity, scheduled activity and queued items.'),
        $ui('Bağlantı uyarısı varsa seçili hesabın WISECP bağlantı ayarlarını kontrol edin.', 'If the connection is down, check the selected account in WISECP.'),
        $ui('Görev zamanı geride kaldıysa WISECP zamanlanmış görevlerini kontrol edin. Bekleyen işlemler bu görevlerle güncellenir.', 'If the last run is stale, check the WISECP scheduler. It keeps pending work up to date.'),
        $ui('İşlem geçmişinde hizmet numarasını arayın. Ödeme veya komutun sonucunu doğrulamadan işlemi tekrarlamayın.', 'Search the activity log by service number. Confirm the outcome before retrying any payment or command.')],
    'updates'=>[
        $ui('Sürümü nasıl güncellerim?', 'How do I update the module?'),
        $ui('Kurulu sürümü karşılaştırın ve geri dönüş için yedek hazırlayın.', 'Compare the installed version and prepare a rollback copy.'),
        $ui('GitHub veya yerel paketi seçin. Güncellemeleri denetleyip yeni sürümün imzasını kontrol edin.', 'Select GitHub or a local package. Check for updates and review the signature status.'),
        $ui('Yedeğinizi doğruladıktan sonra yetkili hesapla güncellemeyi onaylayın.', 'Verify your backup before approving the update with an authorized account.'),
        $ui('İşlemden sonra Sistem bölümünden bağlantıyı kontrol edin. Gerekirse doğrulanmış yedeğe dönün.', 'Check the connection under System after installation. Restore a verified backup if necessary.')],
    'reseller'=>[
        $ui('Bayilik programı nasıl çalışır?', 'How does the reseller program work?'),
        $ui('Planınızı, tasarrufunuzu, bayilere özel paketleri ve başvurunuzu buradan yönetin.', 'Track your tier, savings, reseller-exclusive packages and application here.'),
        $ui('Özet bilgiler 10 dakika önbellekte tutulur. Güncel veriyi görmek için Verileri yenile düğmesini kullanın.', 'Summary data is cached for 10 minutes. Use Refresh data to fetch the latest status.'),
        $ui('Kategori #77 altındaki bayilere özel ürünler zaten temel fiyata sahiptir ve plan indirimi (Silver/Gold) ayrıca uygulanmaz.', 'Reseller-exclusive products under category #77 already carry base pricing and do not receive plan discounts (Silver/Gold).'),
        $ui('Uygunsanız başvuru formunu en az 10 karakterlik açıklamayla gönderin. Başvuru sonucu bu ekrandan izlenir.', 'If eligible, submit the application form with at least 10 characters describing what you sell. Track its status here.')],
    default=>[
        $ui('Bu ekran nasıl kullanılır?', 'How do I use this screen?'),
        $ui('İşlem yapmadan önce seçili bayi hesabını ve uyarıları kontrol edin.', 'Check the selected reseller account and notices before making changes.'),
        $ui('Sağ üstteki hesap numarası aktif bayi hesabını gösterir.', 'The account indicator at the top right shows the active reseller account.')],
};
?>
<details class="wc-guide" data-page-guide>
    <summary><?=$icon('info')?><strong><?=$guide[0]?></strong><span><?=$guide[1]?></span><em><?=$ui('Adımları gör','View steps')?><?=$icon('next')?></em></summary>
    <ol><?php foreach (array_slice($guide,2) as $step): ?><li><?=$step?></li><?php endforeach ?></ol>
</details>
