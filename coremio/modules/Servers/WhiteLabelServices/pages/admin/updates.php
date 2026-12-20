<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$tr=($language??'en')==='tr';
$caption=static fn($a,$b)=>$e($tr?$a:$b);
$canRelease=$canRelease??(method_exists(AdminGuard::class,'root') && AdminGuard::root());
$state=[
    'idle'=>['Kontrol bekleniyor','Not checked yet'],'current'=>['Yeni paket yok','No newer package'],
    'cached'=>['GitHub’a ulaşılamadı. Kayıtlı paketin imzası yeniden doğrulandı. Bu paketi elle kurabilirsiniz.','GitHub is unavailable. The cached package was verified again and can be installed manually.'],
    'unavailable'=>['GitHub’a ulaşılamadı. Daha sonra tekrar deneyin veya yerel paket seçin.','GitHub is unavailable. Retry later or use a local package.'],
    'ready'=>['İmza doğrulandı','Signature verified'],'invalid'=>['Paket uygulanamadı. Dosyaları ve kurulum koşullarını kontrol edin.','Check the package and installation requirements.'],
    'saved'=>['Tercihler kaydedildi','Policy saved'],'installed'=>['Güncelleme tamamlandı','Update installed'],
    'backed_up'=>['Modül yedeği doğrulandı ve kaydedildi','Module backup verified and saved'],
    'backup_deleted'=>['Seçilen yedek silindi','Selected backup deleted'],
    'restored'=>['Önceki sürüm geri yüklendi','Previous version restored'],
];
$conditions=['runtime'=>['PHP 8.2 ve sözdizimi denetimi','PHP 8.2 and syntax checks'],'zip'=>['ZIP desteği','ZIP support'],
    'signature'=>['İmza anahtarı','Signing key'],'hash'=>['Dosya bütünlüğü','File integrity'],
    'private'=>['Özel paket dizini','Private package directory'],'target'=>['Modül yazma izni','Module write access'],
    'disk'=>['Geri dönüş için alan','Rollback space'],'native'=>['WISECP bileşenleri','WISECP components']];
$checks=$data['checks']??[];
$ready=count($checks)===count($conditions) && !in_array(false,$checks,true);
$sources=['github'=>$tr?'GitHub · Kararlı sürümler':'GitHub · Stable releases','local'=>$tr?'Yerel imzalı paketler':'Local signed packages'];
$source=$data['release_source']??'github';
$policy=['notify'=>$tr?'Yalnız bildir':'Notify only','patch'=>$tr?'Yama sürümleri':'Patch releases','minor'=>$tr?'Küçük sürümler ve yamalar':'Minor and patch releases'];
?>
<div class="wa-grid ws-release">
    <section class="wa-card">
        <h3><?=$icon('updates')?><?=$caption('Kurulu sürüm','Installed version')?> · v<?=$e($data['version']??$version??'')?></h3>
        <p><?=$icon('link')?> <?=$e($sources[$source]??'')?></p>
        <p role="status"><?=$caption(...($state[$data['result']??'idle']??$state['idle']))?></p>
        <?php if (!empty($data['checked'])): ?><small><?=$caption('Son kontrol','Last check')?> · <?=gmdate('Y-m-d H:i',(int)$data['checked'])?> UTC</small><?php endif; ?>
        <?php $start();$end('release-check'); ?>
        <?php if (!empty($data['available'])): ?>
            <h4><?=$caption('Yeni sürüm','New version')?> · v<?=$e($data['available'])?></h4>
            <?php if (!empty($data['verified'])): ?>
            <code style="overflow-wrap:anywhere">SHA-256 <?=$e($data['digest'])?></code>
            <?php if ($canRelease && $ready) {
                $start(['version'=>$data['available'],'installed'=>$data['version'],'digest'=>$data['digest']]);
                $end('release-apply');
            } endif; ?>
        <?php endif; ?>
    </section>
    <section class="wa-card ws-preflight"><h3><?=$icon('firewall')?><?=$caption('Kurulum denetimleri','Installation checks')?> · <?=count(array_filter($checks))?> / 8</h3>
    <?php foreach ($conditions as $key=>$pair): ?>
        <div class="wa-row"><span><?=$caption(...$pair)?></span>
            <strong data-ok="<?=(int)!empty($checks[$key])?>"><?=!empty($checks[$key])?$caption('Hazır','Ready'):$caption('Kontrol et','Check')?></strong></div>
    <?php endforeach; ?></section>
</div>
<section class="wa-card"><h3><?=$caption('Güncelleme tercihi','Update policy')?></h3>
<p><?=$caption('WISECP görevi 12 saatte bir seçtiğiniz kaynağı kontrol eder. GitHub seçiliyken yeni kararlı sürüm indirilir, imza ve dosya özeti doğrulanır. “Yalnız bildir” seçeneğinde kurulumu siz başlatırsınız. Ana sürümler her zaman yönetici onayı gerektirir.',
    'WISECP checks the selected source every 12 hours. GitHub mode downloads new stable versions and verifies the signature and checksum. Notify only leaves installation to you. Major releases always require administrator approval.')?></p>
<?php if ($canRelease): ?>
<?php $start();$select('release_source',$sources,$source);$select('policy',$policy,$data['policy']??'notify');$end('release-policy'); ?>
<details><summary><?=$caption('İnternete kapalı sunucularda güncelleme','Updates on offline servers')?></summary>
<p><?=$caption('Yerel imzalı paketleri seçip kaydedin. ZIP, .sig ve .sha256 dosyalarını web dizininin dışında aşağıdaki klasöre koyun ve güncellemeleri denetleyin.',
    'Select and save local signed packages. Put the ZIP, .sig and .sha256 files in the folder below, outside the web root, and check for updates.')?></p>
<code>../.wisecp-releases/</code></details>
<?php else: ?><p><?=$e($policy[$data['policy']??'notify']??'')?></p><?php endif; ?>
</section>
<section class="wa-card"><h3><?=$caption('Geri yükleme noktaları','Rollback points')?></h3>
<p><?=$caption('Son üç modül kopyası saklanır. Geri dönüşte otomatik güncelleme durur. Sipariş, ödeme ve VM işlemleri değişmez.',
'The last three module backups are retained. Rolling back pauses automatic updates and leaves orders, payments and VM operations unchanged.')?></p>
<?php $form=['installed'=>$data['version']??'','revision'=>$data['revision']??'']; ?>
<?php if (!empty($data['current_backup'])): ?>
    <p><?=$caption('Son yedek kurulu sürümü içeriyor.','The latest backup contains this version.')?></p>
<?php elseif ($canRelease && $ready): ?>
    <p><?=$caption('Elle yedek almak için kurulu sürümün imzalı paketini özel dizinde saklayın. Dördüncü kopya en eski yedeğin yerini alır.',
        'Keep the signed package for this version in the private folder. The fourth backup replaces the oldest one.')?></p>
    <?php $start($form); $end('release-backup'); ?>
<?php endif; ?>
<?php if (empty($data['backups'])): ?><p><?=$caption('Henüz yedek yok.','No backups yet.')?></p><?php endif; ?>
<?php foreach ($data['backups']??[] as $point): ?>
    <details><summary>v<?=$e($point['version'])?> · <time><?=gmdate('Y-m-d H:i:s',(int)$point['at'])?> UTC</time></summary>
        <code style="overflow-wrap:anywhere">SHA-256 <?=$e($point['digest']??'')?></code>
        <?php if ($canRelease && $ready) { $start($form+['backup'=>$point['key']]); $end('release-rollback'); } ?>
        <?php if ($canRelease && !empty($checks['private'])): ?>
            <p><?=$caption('Yedeği silerseniz bu kopyaya geri dönemezsiniz. Kurulu modül değişmez.',
                'Deleting this backup permanently removes this restore point. The installed module stays in place.')?></p>
            <?php $start($form+['backup'=>$point['key']]); $end('release-delete'); ?>
        <?php endif; ?>
    </details>
<?php endforeach; ?></section>
