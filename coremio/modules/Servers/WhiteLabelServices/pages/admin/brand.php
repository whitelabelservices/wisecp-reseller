<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$brand=$data['brand']+AdminActions::APPEARANCE+['title'=>'Cloud',
    'components'=>[],'hidden'=>[],'products'=>[],'banners'=>[]];
$presets=[
    'indigo_cloud'=>['#4f46e5','light','cards','gradient','comfortable','rounded'],
    'midnight_obsidian'=>['#4f46e5','dark','cards','glass','comfortable','rounded'],
    'emerald_corporate'=>['#047857','light','cards','solid','comfortable','rounded'],
    'ocean_enterprise'=>['#0369a1','light','topbar','gradient','compact','sharp'],
    'slate_minimal'=>['#0f172a','light','compact','minimal','compact','sharp'],
    'crimson_pro'=>['#e11d48','dark','topbar','gradient','comfortable','pill'],
];
$bannerEditor=static function($index,array $row) use ($e,$t):void {
    $prefix='banners['.$index.']';
    $format=static fn($stamp)=>$stamp?date('Y-m-d\TH:i',(int)$stamp):'';
    ?>
    <div data-banner>
        <label class="wa-wide"><?=$t('announcement')?><input type="text" required maxlength="240" name="<?=$prefix?>[text]" value="<?=$e($row['text'] ?? '')?>"></label>
        <div class="wa-tools">
            <label><?=$t('level')?><select name="<?=$prefix?>[level]">
                <?php foreach (['info','warning','danger','success'] as $level): ?>
                <option value="<?=$level?>" <?=($row['level'] ?? '')===$level?'selected':''?>><?=$t('level_'.$level)?></option>
                <?php endforeach ?>
            </select></label>
            <label><?=$t('location')?><select name="<?=$prefix?>[location]">
                <?php foreach (['ALL','TR','DE','US'] as $loc): ?>
                <option value="<?=$loc?>" <?=($row['location'] ?? '')===$loc?'selected':''?>><?=$t('loc_'.strtolower($loc))?></option>
                <?php endforeach ?>
            </select></label>
            <?php foreach (['starts','ends'] as $name): ?>
            <label><?=$t($name)?><input type="datetime-local" name="<?=$prefix?>[<?=$name?>]" value="<?=$e($format($row[$name] ?? 0))?>"></label>
            <?php endforeach ?>
            <button type="button" class="wa-row-link" data-banner-remove><?=$t('remove')?></button>
        </div>
    </div>
    <?php
};
$start([],'wa-studio');
?>
<div class="wa-studio-grid" data-studio>
    <div class="wa-editor">
        <div class="wa-tools wa-panes" role="group" aria-label="<?=$t('brand')?>">
            <?php foreach (['design','visibility','announcements'] as $pane): ?>
                <button type="button" data-pane="<?=$pane?>" aria-controls="wa-<?=$pane?>" aria-pressed="<?=$pane==='design'?'true':'false'?>"><?=$t($pane)?></button>
            <?php endforeach ?>
        </div>
        <section id="wa-design" data-pane-body="design">
            <h3><?=$t('presets')?></h3>
            <div class="wa-presets">
                <?php foreach ($presets as $key=>[$accent,$mode,$layout,$header,$density,$radius]): ?>
                <button type="button" data-brand-preset="<?=$key?>" data-color="<?=$accent?>" data-mode="<?=$mode?>"
                    data-layout="<?=$layout?>" data-header="<?=$header?>" data-density="<?=$density?>" data-radius="<?=$radius?>" aria-pressed="false">
                    <span style="--preview-swatch:<?=$accent?>" aria-hidden="true"></span>
                    <span><?=$t($key)?><small><?=$t($layout)?> · <?=$t($mode)?></small></span>
                </button>
                <?php endforeach ?>
            </div>
            <div class="wa-heading wa-design-heading">
                <h3><?=$t('design')?></h3>
                <button type="button" class="wa-row-link" data-reset-appearance="<?=$e(json_encode(AdminActions::APPEARANCE,JSON_THROW_ON_ERROR))?>"><?=$t('reset_appearance')?></button>
            </div>
            <div class="wa-muted" role="status" data-reset-note></div>
            <div class="wa-edit-fields">
                <label><?=$t('title')?><input name="title" type="text" required maxlength="80" value="<?=$e($brand['title'])?>"></label>
                <label><?=$t('color')?><span class="wa-color"><input name="color" type="color" required value="<?=$e($brand['color'])?>"><span data-hex></span></span></label>
                <?php $select('theme',$choices(['auto','light','dark']),$brand['theme']);
                $select('layout',$choices(['cards','topbar','compact']),$brand['layout']);
                $select('header',$choices(['gradient','solid','minimal','glass']),$brand['header']);
                $select('density',$choices(['comfortable','compact']),$brand['density']);
                $select('radius',$choices(['sharp','rounded','pill']),$brand['radius']);
                $select('default_tab',['dashboard'=>$labels['overview']]+$choices(AdminActions::OPENING_TABS),$brand['default_tab']); ?>
            </div>
            <p class="wa-muted"><?=$t('opening_help')?></p>
            <p class="wa-muted"><?=$t('contrast_help')?></p>
        </section>
        <section id="wa-visibility" data-pane-body="visibility" hidden>
            <?php
            // UI checkmarks mean visible. Existing records and the POST contract store exclusions.
            $productId=array_key_first($data['products']);
            $toolGroups=[
                [$ui('Güç yönetimi','Power controls'),['start-server','stop-server','restart-server','poweroff-server','reset-server']],
                [$ui('Sunucu ve erişim','Server and access'),['vnc-console','hostname-change','reinstall-os','reset-password','cloud-pool']],
                [$ui('Ağ ve güvenlik','Network and security'),['network-config','additional-ips','ipv6-management','reverse-dns','firewall-rules']],
                [$ui('Depolama ve yedekler','Storage and backups'),['disks','snapshots','server-backups','backup-schedules']],
                [$ui('Kullanım ve geçmiş','Usage and history'),['graphs','bandwidth-usage','activity-log']],
            ];
            ?>
            <div class="bs-intro">
                <h3><?=$icon('eye')?><?=$ui('Müşterinin göreceği araçlar','Tools shown to customers')?></h3>
                <p><?=$ui('İşaretli araçlar müşteriye görünür. Bir aracı gizlemek için işaretini kaldırın. Mevcut hizmet izinleri ve paket sınırları geçerlidir.','Checked tools are visible to customers. Clear a checkmark to hide a tool. Existing service permissions and plan limits still apply.')?></p>
            </div>
            <div class="bs-tools">
                <?php if ($productId!==null): ?>
                    <div class="bs-scope">
                        <label><?=$ui('Önizleme ve ürün ayarları','Preview and product settings')?>
                            <select data-rules-product aria-describedby="bs-rule-help">
                                <?php foreach ($data['products'] as $id=>$name): ?>
                                    <option value="<?=(int)$id?>">#<?=(int)$id?> · <?=$name!==''?$e($name):$ui('İsimsiz ürün','Unnamed product')?></option>
                                <?php endforeach ?>
                            </select>
                        </label>
                        <p id="bs-rule-help"><?=$ui('Soldaki işaret tüm ürünleri etkiler. Sağdaki yalnızca seçili ürünü etkiler. Tüm ürünlerde kapalı olan araç burada açılamaz.','The first column applies to all products, the second to the selected product only. A tool hidden for all products cannot be enabled for one product.')?></p>
                    </div>
                <?php else: ?><p class="bs-scope"><?=$t('no_product_rules')?></p><?php endif ?>
                <table class="bs-matrix" aria-label="<?=$ui('Araç görünürlüğü','Tool visibility')?>">
                    <thead><tr>
                        <th scope="col"><?=$ui('Araç','Tool')?></th>
                        <th scope="col"><?=$ui('Tüm ürünler','All products')?><small data-visibility-count="account"></small></th>
                        <?php if ($productId!==null): ?>
                        <th scope="col"><?=$ui('Bu ürün','This product')?><small data-visibility-count="product"></small></th>
                        <?php endif ?>
                    </tr></thead>
                    <?php foreach ($toolGroups as [$caption,$keys]): ?>
                    <tbody>
                        <tr><th scope="rowgroup" colspan="<?=$productId!==null?3:2?>"><?=$caption?></th></tr>
                        <?php foreach ($keys as $tool):
                            $global=in_array($tool,$brand['hidden'],true);
                            $excluded=$productId!==null && in_array($tool,$brand['products'][$productId]??[],true);
                        ?>
                        <tr>
                            <th scope="row"><?=$t($tool)?></th>
                            <td>
                                <label class="bs-choice">
                                    <input type="checkbox" autocomplete="off" data-visible-tool="<?=$tool?>" <?=$global?'':'checked'?>
                                        aria-label="<?=$t($tool)?> · <?=$ui('Tüm ürünler','All products')?>">
                                </label>
                                <input type="hidden" name="hidden[]" value="<?=$tool?>" <?=$global?'':'disabled'?>>
                            </td>
                            <?php if ($productId!==null): ?>
                            <td>
                                <label class="bs-choice">
                                    <input type="checkbox" autocomplete="off" data-rule-tool="<?=$tool?>" <?=$global?'disabled':($excluded?'':'checked')?>
                                        aria-label="<?=$t($tool)?> · <?=$ui('Seçili ürün','Selected product')?>" aria-describedby="bs-rule-help">
                                    <span class="bs-inherited" title="<?=$ui('Tüm ürünlerde kapalı','Hidden for all products')?>"><?=$icon('eye-off')?></span>
                                </label>
                            </td>
                            <?php endif ?>
                        </tr>
                        <?php endforeach ?>
                    </tbody>
                    <?php endforeach ?>
                </table>
            </div>
            <div class="bs-tools bs-sections">
                <h3><?=$icon('overview')?><?=$ui('Genel bakışta göster','Show on the overview')?></h3>
                <p><?=$ui('Bu bölümler tüm ürünlerin müşteri panelinde görünür. Bir bölümü gizlemek, ilgili araçların izinlerini değiştirmez.','These sections are shown across all products. Hiding a section does not change which tools a customer can use.')?></p>
                <div class="wa-check-grid">
                    <?php foreach (AdminActions::COMPONENTS as $key): $off=in_array($key,$brand['components'],true); ?>
                        <div>
                            <label class="wa-check"><input type="checkbox" autocomplete="off" data-visible-component="<?=$key?>" <?=$off?'':'checked'?>><?=$t('component_'.$key)?></label>
                            <input type="hidden" name="components[]" value="<?=$key?>" <?=$off?'':'disabled'?>>
                        </div>
                    <?php endforeach ?>
                </div>
            </div>
            <input type="hidden" name="product_rules" value="<?=$e(json_encode((object)array_intersect_key($brand['products'],$data['products']),JSON_THROW_ON_ERROR))?>">
        </section>
        <section id="wa-announcements" data-pane-body="announcements" hidden>
            <h3><?=$t('announcements')?></h3>
            <p class="wa-muted"><?=$t('banner_help')?> (<?=$e(date_default_timezone_get())?>)</p>
            <div data-banners><?php foreach ($brand['banners'] as $index=>$row) $bannerEditor((int)$index,$row); ?></div>
            <template data-banner-template><?php $bannerEditor('INDEX',[]); ?></template>
            <button type="button" class="wls-btn wls-btn-secondary" data-banner-add><?=$t('add_banner')?></button>
        </section>
    </div>
    <section class="wa-sample">
        <div class="wa-heading"><h3><?=$t('preview')?></h3>
            <div class="wa-tools wa-panes" role="group" aria-label="<?=$t('viewport')?>">
                <?php foreach (['desktop','tablet','mobile'] as $mode): ?>
                <button type="button" data-viewport="<?=$mode?>" aria-pressed="<?=$mode==='desktop'?'true':'false'?>"><?=$t($mode)?></button>
                <?php endforeach ?>
            </div>
        </div>
        <p class="wa-muted" data-opening-preview role="status"></p>
        <div class="wa-canvas">
            <div class="wa-client-preview" data-brand-preview data-device="desktop">
                <div class="wa-demo-head"><span data-component="identity"><b data-sample-title></b> · #204</span>
                    <small data-component="location">İstanbul</small><span data-component="appearance"><?=$icon('sun')?></span></div>
                <div data-sample-banners></div>
                <div class="wa-demo-layout">
                    <div class="wa-demo-nav">
                        <b><?=$t('overview')?></b>
                        <?php foreach (['graphs','disks','snapshots','server-backups','firewall-rules','vnc-console'] as $tool): ?>
                            <span data-demo-tool="<?=$tool?>"><?=$t($tool)?></span>
                        <?php endforeach ?>
                    </div>
                    <div class="wa-demo-main">
                        <div data-component="power"><b><?=$t('running')?></b><span data-demo-tool="restart-server"><?=$t('restart-server')?></span></div>
                        <div data-component="specs">4 vCPU · 8 GB RAM · 80 GB SSD</div>
                        <div data-component="usage"><b><?=$t('component_usage')?></b><meter min="0" max="100" value="42" aria-label="CPU"></meter> CPU 42%</div>
                        <div data-component="os"><?=$t('component_os')?> <b>Ubuntu 24.04</b></div>
                        <div data-component="addresses">IPv4 <b>192.0.2.12</b></div>
                        <div data-component="network"><?=$t('component_network')?> <b>1 Gbps</b></div>
                        <div data-component="access"><?=$t('component_access')?> <b>SSH</b></div>
                        <div data-component="history"><?=$t('component_history')?> <b><?=$t('status_active')?></b></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="wa-heading"><span class="wa-muted"><?=$t('sample_note')?></span><strong data-contrast aria-live="polite"></strong></div>
    </section>
</div>
<?php $end('brand'); ?>
