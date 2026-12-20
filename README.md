# WhiteLabelServices · WISECP 1.0.1

WISECP üzerinden WLS ürünlerini satışa açın, teslimatı takip edin ve müşterilerinize kendi markanızla sunucu yönetimi sağlayın.

[Son kararlı sürümü indir](https://github.com/whitelabelservices/wisecp-reseller/releases/latest) · [Tüm sürümler](https://github.com/whitelabelservices/wisecp-reseller/releases)

Başlık kaynak koddaki sürümü gösterir. Yayımlanan sürümü Releases bölümünden kontrol edin. 1.0.0 paketinin imzalı dosyaları da releases/v1.0.0 klasöründe saklanır.

## Kurulumdan önce

- WISECP 5.1 ve PHP 8.2 üzerinde cURL, mbstring, BCMath, PDO MySQL, OpenSSL, ZipArchive ve tokenizer gerekir. Web ve cron için aynı PHP eklentilerini etkinleştirin.
- Modül dosyalarını ve veritabanını yedekleyin. İlk kurulumu bir test mağazasında yapın.
- Releases bölümündeki Assets listesinden kurulum ZIP’ini, .zip.sig, .zip.sha256 ve WLS-WISECP-public.pem dosyalarını aynı klasöre indirin. manifest.json ve manifest.json.sig dosyalarını güncelleyici otomatik kullanır. İmza, kurulum ZIP’ine aittir. GitHub’ın otomatik oluşturduğu kaynak kodu arşivinin içeriği farklıdır.

## İmzayı doğrulayın

Açık anahtarın DER biçimindeki SHA-256 parmak izi aşağıdadır. İlk kurulumda bu değeri ayrıca güvendiğiniz bir dağıtım kanalından teyit edin.

~~~text
73366d95376feb80914beb625d056224906a56223a4b59b6ea06071d4fffb37b
~~~

Aşağıdaki komutlarda indirdiğiniz sürümün dosya adını kullanın.

~~~sh
openssl pkey -pubin -in WLS-WISECP-public.pem -outform DER | sha256sum
zip=WhiteLabelServices-WISECP-1.0.1.zip
sha256sum -c "$zip.sha256"
openssl dgst -sha256 -verify WLS-WISECP-public.pem -signature "$zip.sig" "$zip"
~~~

Parmak izi veya dosya özeti uyuşmazsa ya da imza denetimi **Verified OK** sonucunu vermezse kurulumu durdurun.

## İlk kurulum

1. ZIP’i geçici bir klasöre açın. İçindeki **coremio/modules/Servers/WhiteLabelServices/** dizinini WISECP kurulumunda aynı konuma kopyalayın. Dosya sahibi site hesabı olmalı. Dizinler için 0755 ve dosyalar için 0644 izinleri yeterlidir.
2. **Ürünler → Hosting ve Sunucu → Sunucular** bölümünde WhiteLabelServices sunucusu ekleyin. WLS hesabınızın UserAPI ana makine adını protokol ve dizin kullanmadan girin. Kullanıcı adı ve parolayı WISECP sunucu alanlarına kaydedin. Bağlantı testini çalıştırın.
3. **WhiteLabelServices → Sistem** sayfasında hesabı ve son görev zamanını kontrol edin. Modül, WISECP’nin dakikalık sistem göreviyle çalışır. Ek cron tanımı gerekmez.
4. **Ürünler ve fiyatlar** ekranında kategori ve lokasyonu seçin. Bir ürünü taslak olarak aktarın. Dönemleri, fiyatı ve kurulum ayarını kontrol edip hazır olduğunuzda **Yayımla** düğmesini kullanın. Kurulum ücreti yalnızca ücretli dönemlerde görünür.
5. Otomatik kurulum ve yenileme ayarlarını gözden geçirin. İlk siparişi sınırlı bir deneme hesabıyla doğrulayın.

## Bakiye kullanımı ve limitler

**WLS sipariş anında bakiyenizi kullanabilir.** Modülün otomatik kredi ödemesini kapatsanız bile WLS sipariş sırasında mevcut bakiyeyi düşebilir.

- **İlk sipariş teklif sınırı** hesap para biriminde vergi dahil tutarı denetler. Sıfır bu denetimi kapatır. Pozitif bir sınır belirlediğinizde, tutar doğrulanamazsa veya sınırı aşarsa sipariş incelemeye alınır. Teklif alındığı sırada limiti değiştirirseniz yeni teklif gerekir.
- **Fatura başına otomatik ödeme limiti** modülün sonradan yapacağı kredi ödemelerini sınırlar. Sıfır otomatik kredi ödemesini kapatır. İlk sipariş teklif sınırını ayrıca belirleyin.

## Günlük işlemler

- **Hizmetler** bölümünden mevcut bir hizmeti önizleyip WISECP müşterisine bağlayabilirsiniz. İçe aktarım yeni bir tedarikçi siparişi oluşturmaz.
- **Cloud Flex** bir kaynak havuzudur. Müşteri havuzdaki kotasına göre sanal makinelerini portaldan oluşturur.
- **Destek** bölümünde otomatik iletim açıldığında, uygun talebin konusu, WLS hizmet numarası ve müşterinin ilk herkese açık mesajı seçili WLS bölümüne gider. Ekler ve özel notlar iletilmez. Sağlayıcı yanıtları personel notu olarak kaydedilir. Filtre bazı parolaları ve anahtarları algılar. Her kişisel veya hassas bilgiyi yakalayamaz. Yalnızca paylaşım izniniz olan içerikleri iletin. Her talebi gözden geçirmeniz gerekiyorsa otomatik iletimi kapalı tutun.
- **Yenilemeler ve iptaller** sayfasında inceleme bekleyen dönemleri takip edin. Sonucu doğrulanmamış bir işlemi tekrarlamadan önce hizmeti ve sağlayıcı faturasını kontrol edin.
- **Marka stüdyosu** müşteri araçlarının görünürlüğünü yönetir. Konsol, yedek ve ağ araçlarının kullanılabilirliği ürün, hesap ve sağlayıcı izinlerine bağlıdır.

## Güncelleme ve geri dönüş

**1.0.0 ve önceki sürümler** için ilk geçişi yerel paketle yapın. ZIP, .zip.sig ve .zip.sha256 dosyalarını web kökünün bir üstündeki **.wisecp-releases/** klasörüne koyun. Site hesabına ait klasör 0700, dosyalar 0600 olmalı. Güncellemeler ekranında paketi denetleyip yükleyin.

**1.0.1 ve sonrası** için **Güncellemeler → Güncelleme kaynağı → GitHub** seçeneğini kaydedin. Önceki yerel tercihler korunur. Yeni kurulumlarda varsayılan GitHub ve yalnız bildirimdir. GitHub’a erişimi olmayan sunucularda yerel kaynağı kullanın.

**Güncellemeleri denetle** ile son kararlı sürümü kontrol edin. Yeni sürümün imzalı bildirimi, dosya özeti ve ZIP imzası doğrulanır. Yedek aldıktan sonra **Doğrulanmış güncellemeyi yükle** düğmesini kullanın. Otomatik kontroller 12 saatte bir yapılır. Yama veya küçük sürümler için otomatik yükleme isteğe bağlıdır. Ana sürüm geçişleri her zaman elle yapılır.

Kurulumdan sonra **Sistem** sayfasında sürümü, görevleri ve inceleme kuyruğunu tekrar kontrol edin. Gerekirse doğrulanmış geri yükleme noktasını seçin. Dosyaları geri almak tedarikçiye gönderilmiş işlemleri veya veritabanındaki kayıtları geri almaz.

Disk alanı azaldığında aktif bir indirme veya kurulum olmadığını doğrulayın. Özel paket dizinindeki hasarlı indirmeleri içeren **damaged-** klasörlerini ve artık kullanılmayan eski **github-** sürüm klasörlerini inceleyip kaldırabilirsiniz. Kurulu ve yüklenmeyi bekleyen sürümü, elle eklenen paketleri ve **backup-** geri yükleme noktalarını koruyun.

Bir sorun bildirirken anahtar, parola, oturum bilgisi, müşteri verisi veya ham sunucu yanıtı paylaşmayın.
