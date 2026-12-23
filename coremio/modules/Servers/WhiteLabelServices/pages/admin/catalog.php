<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
require __DIR__.'/flags.php';
$listing=$data['listing'];
$policy=$data['policy'];
$catalogAmount=static fn($value)=>is_numeric($value) ? ($language==='tr'?$amountText($value):$e($value)) : '—';
$source=$data['source'];
$pricing=$policy ? new CatalogPricing($policy) : null;
$installed=count(array_filter(array_column($listing,'local_id')));
$locations=['all','tr','de','us'];
$series=['all'=>$t('all_series'),'vds'=>'VDS','cloud'=>'Cloud','flex'=>'Cloud Flex','managed'=>'Managed','lxc'=>'LXC','other'=>$t('loc_other')];
$families=array_column($listing,'series');
$currency=$policy['currency'] ?? '';
$proposed=$ui('Önerilen fiyat','Proposed price');
$selectMatching=$ui('Tüm sayfalarda filtreye uyan ürünleri seç','Select matching products on all pages');
$catGroups=$data['category_groups'] ?? Catalog::splitCategories($data['categories'] ?? []);
$isResellerExclusive=!empty($data['is_reseller_exclusive']) || Catalog::isResellerExclusive((int)$data['category']);
$firstStandardCat=$catGroups['standard'][0]['id'] ?? null;
$firstResellerCat=$catGroups['reseller'][0]['id'] ?? null;
$resellerDiscount=$data['reseller_discount'] ?? ['rate'=>0,'effective_rate'=>0,'plan_name'=>null,'plan_key'=>null];
$effectiveDiscount=(int)($resellerDiscount['effective_rate'] ?? 0);
$fmtDiscountPct=static fn(int $rate):string=>$language==='tr' ? '%'.$rate : $rate.'%';
if (in_array('other',array_column($listing,'location'),true)) $locations[]='other';
$catalogPager=static function(bool $top) use ($ui,$t,$icon) { ?>
    <nav class="wa-catalog-pager" data-catalog-pager="<?=$top?'top':'bottom'?>" hidden
         aria-label="<?=$top?$ui('Katalog sayfaları, tablo üstü','Catalog pages above table'):$ui('Katalog sayfaları, tablo altı','Catalog pages below table')?>">
        <span class="wa-page-range" <?=$top?'role="status" aria-atomic="true"':''?>>
            <span data-range></span> <?=$ui('ürün','products')?>
        </span>
        <span class="wa-page-selection" data-page-selection hidden>
            <span <?=$top?'role="status" aria-atomic="true"':''?>>
                <?=$ui('Seçili','Selected')?> <b data-selected-total></b> · <?=$ui('Diğer sayfalarda','On other pages')?> <b data-outside-page></b>
            </span>
            <button type="button" data-clear-selection aria-label="<?=$ui('Tüm sayfalardaki seçimi temizle','Clear selection on all pages')?>"
                    title="<?=$ui('Seçimi temizle','Clear selection')?>"><?=$icon('close')?></button>
        </span>
        <div class="wa-page-controls">
            <button type="button" data-page-prev aria-controls="wa-catalog-table" aria-label="<?=$t('change_previous')?>" title="<?=$t('change_previous')?>"><?=$icon('next')?></button>
            <select data-page-select aria-controls="wa-catalog-table" aria-label="<?=$t('change_page')?>"></select>
            <button type="button" data-page-next aria-controls="wa-catalog-table" aria-label="<?=$t('change_next')?>" title="<?=$t('change_next')?>"><?=$icon('next')?></button>
        </div>
    </nav>
<?php };
?>
<div id="wa-import" tabindex="-1" data-catalog data-cycle-order="<?=implode(',',array_keys(Catalog::TERMS))?>" data-category-id="<?=(int)$data['category']?>" data-reseller-exclusive="<?=$isResellerExclusive?'1':'0'?>" data-rate="<?=$e($policy['rate'] ?? '')?>"
     data-round99="<?=!empty($policy['round99'])?'1':'0'?>" data-store-code="<?=$e($policy['currency'] ?? '')?>" data-source-code="<?=$e($source)?>">
    <?php if (!empty($data['cat77_unavailable'])): ?>
    <div class="wo-caution" role="alert"><?=$icon('alert')?><span><?=$t('reseller_cat77_unavailable')?></span></div>
    <?php endif ?>
    <?php if ($firstResellerCat!==null): ?>
    <nav class="wa-scope-bar" aria-label="<?=$t('catalog_listing_scope')?>">
        <div class="wa-scope-tabs">
            <?php if ($firstStandardCat!==null): ?>
            <a class="wa-scope-tab" href="<?=$href(['category'=>(int)$firstStandardCat])?>" <?=!$isResellerExclusive?'aria-current="page"':''?>>
                <?=$icon('catalog')?><span><?=$t('catalog_group_standard')?></span>
            </a>
            <?php endif ?>
            <a class="wa-scope-tab" href="<?=$href(['category'=>(int)$firstResellerCat])?>" <?=$isResellerExclusive?'aria-current="page"':''?>>
                <?=$icon('reseller')?><span><?=$t('catalog_group_reseller')?></span>
                <span class="wa-scope-tag">#<?=Catalog::RESELLER_CATEGORY_ID?></span>
            </a>
        </div>
        <small class="wa-muted"><?=$t($isResellerExclusive?'reseller_cat77_short':'reseller_cat77_switch_hint')?></small>
    </nav>
    <?php endif ?>
    <?php if ($isResellerExclusive): ?>
    <div class="wo-caution" role="status"><?=$icon('info')?><span><strong><?=$t('reseller_exclusive_badge')?> (#<?=Catalog::RESELLER_CATEGORY_ID?>):</strong> <?=$t('reseller_cat77_notice')?></span></div>
    <?php elseif ($effectiveDiscount>0): ?>
    <div class="wa-discount-banner" role="status">
        <?=$icon('reseller')?>
        <span>
            <strong><?=$t('reseller_discount_applied')?>: <?=$e(($resellerDiscount['plan_name'] ?? '').' ('.$fmtDiscountPct($effectiveDiscount).')')?></strong>
            — <?=$t('reseller_discount_applied_note')?>
        </span>
    </div>
    <?php endif ?>
    <?php if (!$pricing): ?><p class="wa-warning" role="alert"><?=$t('no_fx')?></p><?php endif ?>
    <div class="wc-location-mobile">
        <label><span><?=$t('location')?></span><select data-location-picker aria-describedby="wc-location-info"></select></label>
        <div id="wc-location-info" role="status" aria-atomic="true">
            <span><?=$ui('Konum toplamı','Location total')?> · <span data-location-total></span></span>
            <span><?=$ui('Filtre sonucu','Matches')?> <b data-location-result></b></span>
        </div>
    </div>
    <div class="loc-grid" role="group" aria-label="<?=$t('location')?>">
    <?php foreach ($locations as $loc):
        $subset=$loc==='all' ? $listing : array_filter($listing,fn($row)=>$row['location']===$loc);
        $placeName=explode(' (',$t('loc_'.$loc),2);
        $n=count(array_filter(array_column($subset,'local_id')));
        $ready=$pricing ? count(array_filter($subset,fn($m)=>!$m['local_id'] && $m['cost']!==null)) : 0; ?>
        <button type="button" class="loc-card<?=$loc==='all'?' active':''?>" data-loc="<?=$loc?>" aria-pressed="<?=$loc==='all'?'true':'false'?>">
            <span class="loc-flag" aria-hidden="true"><?=$flag($loc,'lg')?></span>
            <span><span class="loc-title" title="<?=$t('loc_'.$loc)?>"><?=$placeName[0]?><?php if (isset($placeName[1])): ?><span class="wa-city"> (<?=$placeName[1]?></span><?php endif ?></span>
                <span class="loc-counts"><span class="c-in"><b><?=$n?></b> <?=$t('placed')?></span>
                    <span class="c-av"><b><?=$ready?></b> <?=$t('ready')?></span></span>
            </span>
            <?=$icon('check')?>
        </button>
    <?php endforeach ?>
    </div>
    <div class="wa-catalog-list">
        <div class="wa-catalog-head">
            <div class="tab-buttons" role="group" aria-label="<?=$t('catalog_short')?>">
                <button type="button" class="tab-btn" data-mode="installed" aria-pressed="<?=$installed?'true':'false'?>">
                    <?=$icon('check')?><?=$t('installed_tab')?> <span class="badge"><?=$installed?></span>
                </button>
                <button type="button" class="tab-btn" data-mode="available" aria-pressed="<?=$installed?'false':'true'?>">
                    <?=$icon('download')?><?=$t('available_tab')?> <span class="badge"><?=count($listing)-$installed?></span>
                </button>
            </div>
            <label class="wa-catalog-search">
                <?=$icon('search')?>
                <input type="search" data-product-search aria-label="<?=$t('product_search')?>" placeholder="<?=$t('product_search')?>">
            </label>
        </div>
        <button type="button" data-clear-imported class="wa-row-link" hidden><?=$icon('close')?><?=$ui('Aktarılan ürünler · Filtreyi temizle','Imported products · Clear filter')?></button>
        <div class="wa-catalog-settings">
            <div class="setup-field wa-catalog-markup">
                <label for="wa-markup"><?=$ui('Ek oran','Markup on cost')?></label>
                <div><input id="wa-markup" name="markup" title="<?=$t('markup')?>" aria-describedby="wa-markup-help wc-markup-error" type="number" required min="0" max="500" step="any" value="<?=$e($policy['markup'] ?? '20')?>">
                    <span aria-hidden="true">%</span></div>
            </div>
            <button type="button" class="wls-btn wls-btn-secondary" data-new data-configure aria-expanded="false" aria-controls="wa-import-settings">
                <?=$icon('system')?><?=$ui('İçe aktarma ayarları','Import settings')?>
            </button>
            <div id="wa-import-settings" data-new>
                <div class="setup-field"><label for="wa-group-mode"><?=$t('group_mode')?></label>
                    <select id="wa-group-mode" name="group_mode">
                        <option value="by_location"><?=$t('by_location')?></option>
                        <option value="single"><?=$t('single')?></option>
                        <?php if ($data['groups']): ?><optgroup label="<?=$t('existing_groups')?>">
                            <?php foreach ($data['groups'] as $id=>$group): ?><option value="<?=(int)$id?>"><?=$e($group)?></option><?php endforeach ?>
                        </optgroup><?php endif ?>
                    </select>
                </div>
                <div class="setup-field"><label for="wa-brand-prefix"><?=$t('brand_prefix')?></label>
                    <input id="wa-brand-prefix" type="text" name="brand_prefix" maxlength="80" placeholder="<?=$t('brand_hint')?>">
                </div>
                <?php $check('strip_location'); ?>
            </div>
            <div class="wa-catalog-draft" data-new><?php $check('hidden','1',true,$labels['as_draft']); ?></div>
            <div class="wa-muted" data-existing hidden><?=$ui('Ek oran yalnızca fiyat güncellemelerinde kullanılır. Taslaklar WISECP’de kayıtlı fiyatlarıyla yayımlanır.',
                'Markup applies to price updates. Drafts are published at the prices already saved in WISECP.')?></div>
        </div>
        <p id="wc-markup-error" role="status" data-markup-error hidden class="wa-warning"><?=$ui('0 ile 500 arasında bir ek oran girin. Seçiminiz korunuyor.','Enter a markup from 0 to 500. Your selection is preserved.')?></p>
        <div class="filter-toolbar">
            <div class="wc-state" data-existing hidden>
                <select data-catalog-state aria-label="<?=$ui('Yayın durumu','Store visibility')?>">
                    <?php $states=array_count_values(array_column($listing,'outcome'));
                    foreach (['all','draft','published','review'] as $state):
                        if ($state!=='all' && empty($states[$state])) continue;
                        $text=$state==='all'?$ui('Tüm durumlar','All statuses'):$t($state==='review'?'catalog_locked':$state); ?>
                        <option value="<?=$state?>" data-caption="<?=$text?>"><?=$text?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="series-pills" role="group" aria-label="<?=$t('all_series')?>">
                <?php foreach ($series as $key=>$name): if ($key!=='all' && !in_array($key,$families,true)) continue; ?>
                    <button class="series-pill<?=$key==='all'?' active':''?>" type="button" data-series="<?=$key?>" aria-pressed="<?=$key==='all'?'true':'false'?>"><?=$name?></button>
                <?php endforeach ?>
            </div>
            <div class="bulk-actions">
                <?php if (in_array('vds',$families,true)): ?>
                <button type="button" class="btn-quick" data-quick data-new hidden title="<?=$ui('Tüm sayfalarda filtreye uyan VDS ürünlerini seç','Select matching VDS products on all pages')?>"><?=$icon('bolt')?><span></span></button>
                <?php endif ?>
                <button type="button" class="wls-btn wls-btn-success" data-bulk disabled>
                    <?=$icon('download')?><span><?=$t('import')?></span><span data-count>0</span>
                </button>
            </div>
        </div>
        <div class="wc-choices">
            <label data-select-matching>
                <input type="checkbox" data-all aria-describedby="wa-selection-scope">
                <span><?=$selectMatching?> (<span data-select-total>0</span>)</span>
            </label>
            <select data-mobile-order aria-label="<?=$ui('Ürünleri sırala','Sort products')?>">
                <option value="" disabled selected><?=$ui('Sırala','Sort by')?></option>
                <?php foreach (['name'=>$t('product'),'cost'=>$t('price_cost'),'current'=>$t('current_price'),'sale'=>$t('price_sale')] as $field=>$caption): ?>
                    <option value="<?=$field?>:asc" <?=$field==='current'?'data-existing':''?>><?=$caption?> ↑</option>
                    <option value="<?=$field?>:desc" <?=$field==='current'?'data-existing':''?>><?=$caption?> ↓</option>
                <?php endforeach ?>
            </select>
        </div>
        <?php $catalogPager(true); ?>
        <div class="table-responsive" role="region" tabindex="0" aria-label="<?=$t('catalog')?>">
            <table class="pricing-table" id="wa-catalog-table">
                <thead><tr>
                    <th scope="col" class="wa-tick"><?=$ui('Seç','Pick')?></th>
                    <th scope="col"><button type="button" data-sort="name"><span data-name-heading><?=$t('product_preview')?></span></button></th>
                    <th scope="col" class="wa-place"><?=$t('location')?></th>
                    <th scope="col" class="wa-specs"><?=$t('specs')?></th>
                    <th scope="col" class="wa-price wa-cost"><button type="button" data-sort="cost"><?=$t('price_cost')?></button></th>
                    <th scope="col" class="wa-price" data-existing hidden><button type="button" data-sort="current"><?=$t('current_price')?></button></th>
                    <th scope="col" class="wa-price"><button type="button" data-sort="sale" data-proposed="<?=$proposed?>"><?=$installed?$proposed:$t('price_sale')?></button></th>
                    <th scope="col" class="wa-item-action"><?=$t('actions')?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($data['products'] as $product):
                    $id=(int)$product['id'];
                    $row=$listing[$id];
                    $existing=$row['local_id']!==null;
                    $outcome=$row['outcome'] ?? 'existing';
                    $publish=$existing && $outcome==='draft' && $policy && $row['local_price']!==null
                        && ($row['publish']['currency'] ?? null)===$currency ? ($row['publish'] ?? null) : null;
                    $name=CatalogPortal::name((string)$product['name'],'',false);
                    $loc=$row['location'];
                    $cost=$row['cost'];
                    $cycle=$row['cycle'] ? ' / '.$t('plan_'.$row['cycle']) : '';
                    $valid=$pricing && $cost!==null;
                    try { $sale=$valid ? $pricing->sale($cost,true) : null; } catch (\DomainException) { $valid=false; $sale=null; } ?>
                    <tr data-product="<?=$id?>" data-place="<?=$loc?>" data-family="<?=$row['series']?>" data-name="<?=$e($name)?>"
                        data-reseller-exclusive="<?=$isResellerExclusive?'1':'0'?>"
                        data-publication="<?=$existing?$e($outcome):''?>" data-installed="<?=$existing?'1':'0'?>" data-cost="<?=$e($cost)?>" data-current="<?=$e($row['local_price'] ?? '')?>" data-cycle="<?=$e($row['cycle'])?>"
                        <?=$existing!==($installed>0)?'hidden':''?>>
                        <td class="wa-tick"><label><input type="checkbox" name="product_ids[]" value="<?=$id?>" aria-label="#<?=$id?> <?=$e($name)?>" <?=$valid?'':'disabled'?>></label></td>
                        <td class="wa-item">
                            <div class="wa-item-title">
                                <div class="product-name"><?=$e($existing ? ($row['local_name'] ?: $name) : $name)?></div>
                                <?php if ($isResellerExclusive): ?>
                                    <span class="wa-badge" data-exclusive-badge data-tone="warn"><?=$t('reseller_exclusive_short')?></span>
                                <?php endif ?>
                                <?php if ($existing): ?>
                                    <span class="wa-badge" data-publication-badge data-tone="<?=$outcome==='published'?'good':($outcome==='review'?'warn':'')?>"><?=$t($outcome==='review'?'catalog_locked':$outcome)?></span>
                                <?php endif ?>
                            </div>
                            <div class="wa-item-meta">
                                <span>WLS #<?=$id?></span>
                                <?php if ($existing): ?><a href="<?=$productUrl((int)$row['local_id'])?>" target="_blank" rel="noopener noreferrer"
                                    title="<?=$ui('WISECP’de düzenle','Edit in WISECP')?>">WISECP #<?=(int)$row['local_id']?> ↗</a><?php endif ?>
                                <span class="product-sub" <?=$existing && $row['local_name'] && $row['local_name']!==$name?'':'hidden'?>><?=$e($name)?></span>
                            </div>
                            <?php if ($outcome==='draft' && !$publish): ?>
                                <small class="wa-warning"><?=$ui('Yayımlamadan önce WISECP’de fiyatları, kategoriyi ve ürün bağlantısını kontrol edin.',
                                    'Review the prices, category and product link in WISECP before publishing.')?></small>
                            <?php elseif (!$valid): ?><small class="wa-warning"><?=$t('no_price')?></small>
                            <?php elseif ($row['series']==='flex'): ?><small class="wa-minimum"><?=$t('from_price')?></small><?php endif ?>
                        </td>
                        <td class="wa-place"><span title="<?=$t('loc_'.$loc)?>"><?=$flag($loc,'sm')?><?=$loc==='other'?$t('loc_other'):strtoupper($loc)?></span></td>
                        <td class="wa-specs"><div class="spec-tags"><?php foreach ($row['specs'] as $spec): ?><span class="spec-tag"><?=$e($spec==='Unlimited'?$t('spec_unlimited'):$spec)?></span><?php endforeach ?></div>
                        <?php if (!empty($row['spec_diff'])): ?>
                            <div class="wa-spec-diff" data-spec-diff="<?=$id?>">
                                <span class="wa-badge" data-tone="warn"><?=$t('spec_changed')?></span>
                                <?php foreach ($row['spec_diff'] as $specKey=>$delta):
                                    $oldVal=$delta['old']==='Unlimited'?$t('spec_unlimited'):($delta['old'] ?? '—');
                                    $newVal=$delta['new']==='Unlimited'?$t('spec_unlimited'):($delta['new'] ?? '—'); ?>
                                    <small class="wa-warning"><?=$t('spec_'.$specKey)?>: <?=$e($oldVal)?> → <?=$e($newVal)?></small>
                                <?php endforeach ?>
                            </div>
                        <?php endif ?></td>
                        <td class="wa-price wa-cost" data-label="<?=$t('price_cost')?>"><strong><?=$cost!==null && $source ? $catalogAmount(bcadd($cost,'0.005',2)):'—'?></strong>
                            <small><?=$e($source)?><?=$cycle?></small>
                            <?php if ($effectiveDiscount>0 && !empty($row['list_cost']) && $cost!==null && bccomp((string)$row['list_cost'],(string)$cost,8)>0): ?>
                            <small class="wa-list-cost"><del><?=$catalogAmount(bcadd((string)$row['list_cost'],'0.005',2))?> <?=$e($source)?></del> <span class="wa-badge" data-tone="good">-<?=$e($fmtDiscountPct($effectiveDiscount))?></span></small>
                            <?php endif ?></td>
                        <td class="wa-price" data-label="<?=$t('current_price')?>" data-existing hidden><strong><?=$catalogAmount($row['local_price'] ?? null)?></strong>
                            <small><?=$e($currency)?><?=$cycle?></small><small data-current-margin></small></td>
                        <td class="wa-price" data-label="<?=$existing?$proposed:$t('price_sale')?>"><strong data-sale><?=$catalogAmount($sale)?></strong>
                            <small><?=$e($currency)?><?=$cycle?></small><small data-sale-margin></small></td>
                        <td class="wa-item-action">
                            <?php if ($publish): ?>
                            <button class="wls-btn wls-btn-primary" type="button" data-publish-product="<?=$id?>" data-local-id="<?=(int)$row['local_id']?>"
                                    data-snapshot="<?=$e($publish['snapshot'])?>" aria-haspopup="dialog" aria-controls="wc-publish"
                                    aria-label="<?=$ui('Yayımla','Publish')?> · <?=$e($row['local_name'] ?: $name)?> · WISECP #<?=(int)$row['local_id']?>"><?=$ui('Yayımla','Publish')?></button>
                            <template data-publish-details>
                                <div class="wc-draft">
                                    <strong><?=$e($row['local_name'] ?: $name)?></strong>
                                    <span>WISECP #<?=(int)$row['local_id']?> · <?=$e($publish['category'])?></span>
                                </div>
                                <div class="wc-setup">
                                    <?=$icon('bolt')?>
                                    <span><?=$publish['auto_install']
                                        ? $ui('Ödeme sonrası otomatik kurulum açık kalacak.','Automatic setup after payment will stay on.')
                                        : $ui('Otomatik kurulum kapalı kalacak. Ödenen siparişleri sizin başlatmanız gerekir.',
                                            'Automatic setup will stay off. You will need to provision paid orders manually.')?></span>
                                </div>
                                <?php
                                $billableSetup=array_filter(array_intersect_key($publish['terms']['setup']??[],$publish['terms']['prices']),
                                    static fn($fee)=>is_numeric($fee) && (float)$fee>0);
                                ?>
                                <table class="wc-terms">
                                    <thead><tr><th scope="col"><?=$ui('Dönem','Period')?></th><th scope="col"><?=$t('current_price')?></th><?php if ($billableSetup): ?><th scope="col"><?=$t('setup_fee')?></th><?php endif ?></tr></thead>
                                    <tbody>
                                    <?php foreach (array_keys(Catalog::TERMS) as $term):
                                        if (!isset($publish['terms']['prices'][$term])) continue;
                                        $amount=$publish['terms']['prices'][$term]; ?>
                                        <tr><th scope="row"><?=$t('plan_'.$term)?></th>
                                            <td><?=$catalogAmount($amount)?> <?=$e($publish['currency'])?></td>
                                            <?php if ($billableSetup): ?><td><?=isset($billableSetup[$term])?$catalogAmount($billableSetup[$term]).' '.$e($publish['currency']):'—'?></td><?php endif ?>
                                        </tr>
                                    <?php endforeach ?>
                                    </tbody>
                                </table>
                            </template>
                            <?php endif ?>
                            <?php if ($existing && (!empty($row['spec_diff']) || (empty($row['specs_baseline']) && !empty($row['specs'])))): ?>
                            <button type="button" class="wls-btn wls-btn-secondary" data-sync-specs="<?=$id?>" data-local-id="<?=(int)$row['local_id']?>"
                                    aria-label="<?=$t(!empty($row['spec_diff'])?'spec_sync':'spec_save_baseline')?> · <?=$e($name)?> · WLS #<?=$id?>">
                                <?=$t(!empty($row['spec_diff'])?'spec_sync':'spec_save_baseline')?>
                            </button>
                            <?php endif ?>
                            <button type="button" class="wls-btn <?=$publish?'wls-btn-secondary':'wls-btn-primary'?>" data-row-action <?=$valid?'':'disabled'?>
                                    aria-label="<?=$existing?$ui('Fiyatı güncelle','Update price'):$t('import_one')?> · <?=$e($name)?> · WLS #<?=$id?>">
                                <?=$existing?$ui('Fiyatı güncelle','Update price'):$t('import_one')?>
                            </button>
                        </td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
            <div data-empty hidden>
                <?=$icon('catalog')?>
                <p role="status"><?=$t('no_results')?></p>
                <button type="button" class="wa-row-link" data-reset-catalog><?=$t('change_clear')?></button>
                <button type="button" class="wa-row-link" data-switch-catalog></button>
            </div>
        </div>
        <div class="wc-mobile-selection" data-mobile-selection hidden>
            <button type="button" class="wc-shortcut" data-clear-selected><?=$ui('Seçimi temizle','Clear selection')?></button>
            <button type="button" class="wls-btn wls-btn-primary" data-review-selected aria-haspopup="dialog">
                <?=$ui('Seçimi incele','Review selection')?> (<span data-chosen-total></span>)
            </button>
        </div>
        <?php $catalogPager(false); ?>
        <div class="wa-catalog-foot">
            <button type="button" class="wc-shortcut" data-undo-selection hidden><?=$ui('Seçimi ve filtreleri geri al','Restore selection and filters')?></button>
            <p class="wa-muted" id="wa-selection-scope" data-selection-scope role="status"><?=$ui('Seçimler tüm sayfalarda korunur. Filtre dışında kalan ürünlerin seçimi kaldırılır.','Selections carry across pages. Filtering out a product clears its selection.')?></p>
            <details>
                <summary><?=$ui('Marj nasıl hesaplanır?','How is margin calculated?')?></summary>
                <p id="wa-markup-help" class="wa-muted"><?=$t('markup_help')?></p>
            </details>
        </div>
    </div>
    <dialog id="wc-publish" data-publish-dialog aria-labelledby="wc-publish-title" aria-describedby="wc-publish-summary">
        <div class="wa-dialog-head">
            <h2 id="wc-publish-title"><?=$ui('Taslağı mağazada yayımla','Publish draft to store')?></h2>
            <button type="button" data-publish-close aria-label="<?=$t('close')?>"><?=$icon('close')?></button>
        </div>
        <div class="wa-dialog-body">
            <div data-publish-review></div>
            <p data-publish-risk class="wa-warning" hidden></p>
            <p id="wc-publish-summary"><?=$ui('Müşteriler ürünü bu fiyatlarla görüp sipariş verebilir. Mevcut fiyat ve ayarlar korunur. Yayımlama sipariş veya ödeme oluşturmaz.',
                'Customers can see and order this product at the listed prices. Publishing keeps your prices and settings and creates no order or payment.')?></p>
            <output data-publish-result role="status" aria-live="polite" tabindex="-1"
                    data-success="<?=$ui('Ürün mağazada yayında. Fiyatlar ve kurulum ayarları korundu.',
                        'The product is live. Prices and setup settings were preserved.')?>"></output>
        </div>
        <div class="wa-dialog-actions">
            <button type="button" class="wls-btn wls-btn-secondary" data-publish-close data-publish-dismiss><?=$t('catalog_cancel')?></button>
            <button type="button" class="wls-btn wls-btn-primary" value="product-publish" disabled
                    data-question="<?=$ui('Bu ürün mevcut fiyatlarıyla müşterilerin siparişine açılsın mı?',
                        'Make this product available to customers at its current prices?')?>"><?=$ui('Yayımla','Publish')?></button>
            <button type="button" class="wls-btn wls-btn-primary" data-publish-refresh hidden><?=$t('reload_list')?></button>
        </div>
    </dialog>
    <dialog class="wa-confirm" aria-labelledby="wa-confirm-title">
        <div class="wa-dialog-head"><h2 id="wa-confirm-title"><?=$t('catalog_preview')?></h2>
            <button type="button" data-close-dialog aria-label="<?=$t('close')?>"><?=$icon('close')?></button></div>
        <div class="wa-dialog-body"><p data-message tabindex="-1" aria-live="polite"></p><progress hidden></progress><div data-offers></div></div>
        <div class="wa-dialog-actions">
            <button type="button" class="wls-btn wls-btn-secondary" data-close-dialog><?=$t('catalog_cancel')?></button>
            <button type="button" class="wls-btn wls-btn-success" data-confirm disabled
                    data-import-question="<?=$ui('Ürünler önizlemede gösterildiği gibi WISECP’ye aktarılsın mı?',
                        'Import these products into WISECP as shown in the preview?')?>"
                    data-price-question="<?=$ui('Seçili ürünlerin WISECP fiyatları önizlemedeki tutarlarla güncellensin mi?',
                        'Update the selected WISECP prices to the amounts in the preview?')?>"><?=$t('import')?></button>
        </div>
    </dialog>
</div>
