<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$rows=$data['rows'];
$formatDate=static fn($value)=>$language==='tr' ? preg_replace('/^(\d{4})-(\d\d)-(\d\d)(?= |$)/','$3.$2.$1',$value) : $value;
$remote=$local=$owners=[];
$canAutofill=\Admin::isPrivilege(['USERS_OPERATION']) && \Admin::isPrivilege(['USERS_LOOK']) && AdminGuard::allows('services',fn($p)=>\Admin::isPrivilege([$p]));
$counts=$deliveries=$openCounts=$openDeliveries=[];
$risks=$openRisks=$ended=0;
$categories=$openCategories=$life=[];
$unknown=$language==='tr'?'Kategorisiz':'Uncategorized';
$categoryFor=static fn($row)=>empty($row['service_id'])?'':(($row['category']??'')?:$unknown);
$fleet=$data['fleet'] ?? [];
$canPower=$hasCustomers=$hasIdentity=false;
foreach ($rows as $row) {
    if (isset($row['identity'])) $hasIdentity=true;
    if (!empty($row['can_sync'])) $canPower=true;
    if (!empty($row['customer_name']) || !empty($row['customer_domain'])) $hasCustomers=true;
    $delivery=$row['delivery'];
    $deliveries[$delivery]=($deliveries[$delivery] ?? 0)+1;
    if ($row['risk']) ++$risks;
    $state=$row['state'];
    $counts[$state]=($counts[$state] ?? 0)+1;
    $category=$categoryFor($row);
    if ($category!=='') $categories[$category]=($categories[$category]??0)+1;
    $stage=$row['lifecycle']??'';
    if ($stage!=='') $life[$stage]=($life[$stage]??0)+1;
    if (!empty($row['ended'])) ++$ended;
    else {
        if ($category!=='') $openCategories[$category]=($openCategories[$category]??0)+1;
        $openCounts[$state]=($openCounts[$state]??0)+1;
        $openDeliveries[$delivery]=($openDeliveries[$delivery]??0)+1;
        if ($row['risk']) ++$openRisks;
    }
    if (($row['virtual'] ?? true) && !empty($row['can_bind'])) $remote[$row['service_id']]='#'.$row['service_id'].' · '.$row['product'];
    if (!empty($row['can_match'])) {
        $local[$row['local_id']]='#'.$row['local_id'].' · '.$labels['customer'].' #'.$row['customer'];
        if ($canAutofill) $owners[$row['local_id']]=(int)$row['customer'];
    }
}
uksort($categories,'strnatcasecmp');
$searchLabel=$t($hasCustomers?'service_search_customer':'service_search');
if ($hasIdentity) {
    require __DIR__.'/flags.php';
    $searchLabel=$language==='tr'?'Hizmet, kategori, müşteri, etiket veya IP':'Service, category, client, label or IP';
}
$fleetPages=static function(string $target,string $caption,bool $below=false) use ($e,$t,$icon) { ?>
    <nav class="wf-pages" data-fleet-pages hidden aria-label="<?=$t($caption)?> · <?=$t('change_page')?>">
        <span data-page-range <?=$below?'':'aria-live="polite" aria-atomic="true"'?>></span>
        <div>
            <button type="button" data-page-prev aria-controls="<?=$e($target)?>" aria-label="<?=$t('change_previous')?>" title="<?=$t('change_previous')?>"><?=$icon('next')?></button>
            <select data-page-pick aria-controls="<?=$e($target)?>" aria-label="<?=$t('change_page')?>"></select>
            <button type="button" data-page-next aria-controls="<?=$e($target)?>" aria-label="<?=$t('change_next')?>" title="<?=$t('change_next')?>"><?=$icon('next')?></button>
        </div>
    </nav>
<?php };
$offPageText=$language==='tr'?'Diğer sayfalarda seçili':'Selected on other pages';
$selectPageText=$language==='tr'?'Bu sayfadakileri seç':'Select this page';
$serviceCards=static fn($values,$all)=>[
    'linked'=>count(array_filter($rows,fn($r)=>!empty($r['can_sync']) && ($all || empty($r['ended'])))),
    'unbound'=>$values['unbound'] ?? 0,'orphan'=>$values['orphan'] ?? 0,
    'mismatches'=>array_sum(array_diff_key($values,array_flip(['ok','closed','unbound','orphan'])))];
$cards($serviceCards($openCounts,false),$serviceCards($counts,true));
?>
<section class="wa-panel wf-list wf-inventory" id="wf-inventory" data-inventory>
    <?php if ($hasIdentity): ?>
        <?php foreach (['tr','de','us'] as $country): ?><template data-wf-country="<?=$country?>"><?=$flag($country,'xs')?></template><?php endforeach ?>
        <template data-wf-identity-labels data-retry="<?=$language==='tr'?'Tekrar dene':'Retry'?>"
            data-empty="<?=$language==='tr'?'Atanmış IP yok':'No assigned IP'?>" data-label="<?=$language==='tr'?'VM etiketi':'VM label'?>"
            data-unavailable="<?=$language==='tr'?'VM bilgisi alınamadı':'VM details unavailable'?>"
            data-loading="<?=$language==='tr'?'VM bilgisi alınıyor…':'Loading VM details…'?>"
            data-start="<?=$language==='tr'?'Tümünü tara':'Scan all'?>" data-stop="<?=$language==='tr'?'Durdur':'Stop'?>"
            data-resume="<?=$language==='tr'?'Kalanları tara':'Scan remaining'?>" data-stopped="<?=$language==='tr'?'Tarama durdu':'Scan stopped'?>"
            data-scanning="<?=$language==='tr'?'Taranıyor…':'Scanning…'?>" data-complete="<?=$language==='tr'?'Tarama tamamlandı':'Scan complete'?>"
            data-failed="<?=$language==='tr'?'alınamadı':'failed'?>"></template>
    <?php endif ?>
    <div class="wa-heading">
        <h3 data-short="<?=$language==='tr'?'Kayıt':'Rows'?>"><?=$icon('services')?><span class="wf-inventory-title"><?=$t('inventory')?></span> <small data-result-label hidden><?=$language==='tr'?'Eşleşen':'Matches'?></small> <span class="wf-count" data-fleet-count aria-live="polite"><?=$ended?(count($rows)-$ended).' / ':''?><?=count($rows)?></span></h3>
        <button type="button" class="wa-row-link wf-summary-toggle" aria-expanded="false" data-wf-summary aria-controls="wf-summary" hidden><?=$language==='tr'?'Özet':'Summary'?><?=$icon('next')?></button>
        <button type="button" class="wa-row-link wf-more" aria-expanded="false" data-wf-more aria-controls="wf-filters" hidden><?=$icon('system')?><?=$language==='tr'?'Filtreler':'Filters'?> <span data-filter-count></span></button>
        <button type="button" class="wa-row-link" data-fleet-clear hidden aria-label="<?=$t('change_clear')?>" title="<?=$t('change_clear')?>"><?=$icon('close')?><span><?=$t('change_clear')?></span></button>
        <?php $fleetPages('wf-results','inventory'); ?>
    </div>
    <?php if (!$rows): ?><p class="wf-empty"><?=$icon('services')?><?=$t('empty')?></p><?php else: ?>
    <div id="wf-filters" class="wa-tools wa-inventory-filters" role="search" aria-label="<?=$t('inventory')?>">
        <label class="wf-search"><?=$icon('search')?>
            <input type="search" data-filter placeholder="<?=$language==='tr'?'Hizmet, etiket veya IP ara':'Find service, label or IP'?>" aria-label="<?=$searchLabel?>" <?=$hasIdentity?'aria-describedby="wf-coverage wf-scan-help"':''?>>
        </label>
        <select data-filter-category aria-label="<?=$language==='tr'?'Hizmet kategorisi':'Service category'?>">
            <option value="" data-short="<?=$language==='tr'?'Kategori':'Category'?>"><?=$language==='tr'?'Tüm kategoriler':'All categories'?></option>
            <?php foreach ($categories as $cat=>$n): ?>
                <option value="<?=$e($cat)?>" data-title="<?=$e($cat)?>" data-open-count="<?=$openCategories[$cat]??0?>" data-all-count="<?=$n?>"><?=$e($cat)?> (<?=$openCategories[$cat]??0?>)</option>
            <?php endforeach ?>
        </select>
        <select data-filter-state aria-label="<?=$language==='tr'?'WLS durumu veya eşleşme':'WLS status or match'?>">
            <option value=""><?=$t('state_filter')?></option>
            <?php if ($life): ?><optgroup label="<?=$language==='tr'?'WLS durumu':'WLS status'?>">
                <?php foreach (['active','suspended','pending','other','cancelled','terminated'] as $stage): if (empty($life[$stage])) continue; ?>
                    <option value="wls:<?=$stage?>"><?=$t('status_'.$stage)?> (<?=$life[$stage]?>)</option>
                <?php endforeach ?>
            </optgroup><?php endif ?>
            <optgroup label="<?=$t('state')?>">
            <?php foreach ($counts as $state=>$n): ?><option value="<?=$e($state)?>" data-title="<?=$t($state)?>" data-open-count="<?=$openCounts[$state]??0?>" data-all-count="<?=$n?>"><?=$t($state)?> (<?=$openCounts[$state]??0?>)</option><?php endforeach ?>
            </optgroup>
        </select>
        <select data-filter-delivery aria-label="<?=$t('delivery')?>">
            <option value=""><?=$t('delivery_filter')?></option>
            <?php foreach ($deliveries as $key=>$n): ?><option value="<?=$e($key)?>" data-title="<?=$t($key)?>" data-open-count="<?=$openDeliveries[$key]??0?>" data-all-count="<?=$n?>"><?=$t($key)?> (<?=$openDeliveries[$key]??0?>)</option><?php endforeach ?>
        </select>
        <label class="wa-check"><input type="checkbox" data-filter-risk aria-describedby="wa-risk-help"> <span><?=$t('renewal_risk')?> (<span data-open-count="<?=$openRisks?>" data-all-count="<?=$risks?>"><?=$openRisks?></span>)</span></label>
        <label class="wa-check wf-hide-ended" title="<?=$language==='tr'?'İptal edilen ve sonlandırılan WLS hizmetleri':'Cancelled and terminated WLS services'?>"><input type="checkbox" data-filter-ended checked autocomplete="off" aria-controls="wf-results">
            <span><?=$language==='tr'?'Sonlandırılanları gizle':'Hide terminated'?> (<?=$ended?>)<?php if ($life['cancelled']??0): ?><small><?=$life['cancelled']?> <?=$language==='tr'?'iptal dahil':'cancelled included'?></small><?php endif ?></span>
        </label>
    </div>
    <?php if ($hasIdentity): ?>
    <div class="wf-scan" hidden data-wf-scan-tools>
        <span id="wf-coverage"><span class="wf-coverage-long"><?=$language==='tr'?'Etiket ve IP arama kapsamı':'Label and IP search coverage'?></span><span class="wf-coverage-short"><?=$language==='tr'?'Etiket / IP':'Label / IP'?></span> · <b data-wf-coverage></b> <span class="wf-coverage-long"><?=$language==='tr'?'WLS hizmeti':'WLS services'?></span></span>
        <progress aria-labelledby="wf-coverage" data-wf-progress></progress>
        <span role="status"><span data-wf-state></span> <span data-wf-failed></span></span>
        <button type="button" class="wa-row-link" data-wf-scan aria-describedby="wf-coverage wf-scan-help" aria-controls="wf-results"></button>
        <span id="wf-scan-help" hidden><?=$language==='tr'?'Diğer sayfalardaki etiket ve IP adreslerini aramak için tümünü tarayın.':'Scan all to search labels and IP addresses on other pages.'?></span>
    </div>
    <?php endif ?>
    <p class="wa-muted wf-hint" data-scope-note hidden><?=$icon('info')?><?=$language==='tr'?'Filtreler yalnızca listeyi daraltır. Özet ve filtre seçeneklerindeki sayılar, sonlandırılanları gösterme tercihinize göre tüm hesabı kapsar.':'Filters narrow the list. Summary and filter counts cover the whole account, respecting your choice to hide terminated services.'?></p>
    <p class="wa-muted wf-hint" id="wa-risk-help"><?=$icon('info')?><?=$t('renewal_risk_note')?></p>
    <div class="wf-selection" data-wf-selection-undo hidden>
        <span role="status"><strong data-dropped></strong> <?=$language==='tr'?'hizmet filtre dışında kaldığı için seçimden çıkarıldı.':'service(s) removed from the selection by the filter.'?></span>
        <button type="button" data-wf-undo class="wa-row-link"><?=$icon('back')?><?=$language==='tr'?'Seçimi ve filtreleri geri al':'Restore selection and filters'?></button>
    </div>
    <div class="wf-selection" data-fleet-selection hidden>
        <a href="#wf-sync"><strong data-page-selected></strong><?=$icon('arrow-right')?></a>
        <span data-fleet-other hidden><?=$offPageText?> <b></b></span>
        <button type="button" data-clear-selection class="wa-row-link"><?=$icon('close')?><?=$language==='tr'?'Tüm seçimi temizle':'Clear all selections'?></button>
    </div>
    <?php $start([],'wa-fleet'); ?>
    <div class="wa-scroll" id="wf-results" role="region" tabindex="0" aria-label="<?=$t('inventory')?>">
        <table class="pricing-table wa-responsive">
            <thead><tr><th scope="col"><label class="wf-select"><input type="checkbox" data-select-visible aria-label="<?=$selectPageText?>" title="<?=$selectPageText?>"><span><?=$selectPageText?></span></label></th>
            <?php foreach (['product','local_id','service_id','delivery','state','actions'] as $key): ?>
                <th scope="col"><?=$hasIdentity && $key==='local_id'?'WISECP / IP':$t($key)?></th>
            <?php endforeach ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $row):
                $id=(int)$row['local_id'];
                $sid=(int)$row['service_id'];
                $state=$row['state'];
                $delivery=$row['delivery'];
                $customer=(int)$row['customer'];
                $identity=$row['identity'] ?? null;
                $deliveryIcon=match($delivery) {
                    'delivery_ready'=>'check','delivery_preparing'=>'clock','delivery_empty','delivery_pool'=>'server',default=>'info'
                };
                $matched=in_array($state,['ok','closed'],true);
                $stateIcon=$matched?'check':(in_array($state,['unbound','orphan'],true)?'unlink':'alert'); ?>
            <tr data-state="<?=$e($state)?>" data-category="<?=$e($categoryFor($row))?>" data-lifecycle="<?=$e($row['lifecycle']??'')?>" data-ended="<?=!empty($row['ended'])?'1':'0'?>" <?=!empty($row['ended'])?'hidden':''?> <?php if ($identity!==null): ?>data-wls-service="<?=$sid?>"
                data-wls-identity="<?=$e(json_encode($identity,JSON_UNESCAPED_UNICODE))?>" data-wls-ttl="<?=(int)$row['identity_ttl']?>"<?php endif ?> data-delivery="<?=$e($delivery)?>" data-risk="<?=$row['risk']?'1':'0'?>" <?=$state==='orphan'?'data-orphan="'.$id.'"':''?>>
                <td data-label="<?=$t('sync')?>"><?php if (!empty($row['can_sync'])): ?>
                    <input type="checkbox" name="ids[]" value="<?=$id?>" aria-label="<?=$t('sync')?> #<?=$id?>">
                <?php endif ?></td>
                <td class="wf-product" data-label="<?=$t('product')?>">
                    <div class="wf-product-title"><strong><?=$e($row['product'] ?: '—')?></strong>
                        <?php if ($sid): ?><span class="wf-category" title="<?=$language==='tr'?'Hizmet kategorisi':'Service category'?>"><?=$e($categoryFor($row))?></span><?php endif ?>
                    </div>
                    <?php if ($identity!==null): ?><div class="wf-identity" data-wf-name></div><?php endif ?>
                    <?php if ($id && $state!=='conflict'): ?>
                        <?php if ($customer): ?><small class="wf-owner"><?=$t('customer')?> #<?=$customer?></small><?php endif ?>
                        <?php if (!empty($row['customer_name'])): ?><small class="wa-customer"><?=$e($row['customer_name'])?></small><?php endif ?>
                        <?php if (!empty($row['customer_domain'])): ?><small class="wa-customer"><?=$e($row['customer_domain'])?></small><?php endif ?>
                    <?php endif ?>
                    <?php if (!empty($row['last_sync'])): ?><small><?=$t('last_sync')?> · <?=$e($formatDate($row['last_sync']))?></small><?php endif ?>
                </td>
                <?php if ($identity!==null): ?>
                <td class="wf-identity-network" data-label="<?=$language==='tr'?'Atanmış IP':'Assigned IP'?>" data-wf-network>—</td>
                <?php else: ?>
                <td data-label="<?=$t('local_id')?>">
                    <?php if ($id && $state!=='conflict'): ?><a href="<?=$record('services',$id)?>">#<?=$id?></a>
                    <?php else: ?><?=$id?'#'.$id:'—'?><?php endif ?>
                    <?php if ($row['local_status']): ?><small><?=$statusLabel($row['local_status'])?></small><?php endif ?>
                    <?php if (!empty($row['local_due'])): ?><small><time datetime="<?=$e($row['local_due'])?>"><?=$e($formatDate($row['local_due']))?></time></small><?php endif ?>
                </td>
                <?php endif ?>
                <td data-label="<?=$t('service_id')?>">
                    <?=$sid?'#'.$sid:'—'?>
                    <?php if ($row['status']): ?><small><?=$statusLabel($row['status'])?></small><?php endif ?>
                    <?php if (!empty($row['due'])): ?><small><time datetime="<?=$e($row['due'])?>"><?=$e($formatDate($row['due']))?></time></small><?php endif ?>
                </td>
                <td data-label="<?=$t('delivery')?>">
                    <?php if ($delivery==='delivery_na'): ?><small class="wf-not-applicable"><?=$t('delivery_na')?></small>
                    <?php else: ?><span class="wa-badge" data-tone="<?=in_array($delivery,['delivery_ready','delivery_pool'],true)?'good':($delivery==='delivery_preparing'?'warn':'')?>"><?=$icon($deliveryIcon)?><?=$t($delivery)?></span><?php endif ?>
                    <?php if ($identity!==null): ?><div class="wf-identity" data-wf-power></div><?php endif ?>
                    <?php if (!empty($row['pool'])): ?><small><?=$t('pool')?></small><?php elseif (!empty($row['vm_id'])): ?><small>VM <?=$e($row['vm_id'])?></small><?php endif ?>
                    <?php if (!empty($row['power'])): ?><small><?=$t('power')?> · <?=$statusLabel($row['power'])?></small><?php endif ?>
                    <?php if (!empty($row['pool_time'])): ?><small><?=(int)$row['members']?> VM · <?=$e($formatDate($row['pool_time']))?></small><?php endif ?>
                    <?php if (!empty($row['held'])): ?><small><?=$t('fleet_held')?></small><?php endif ?>
                </td>
                <td data-label="<?=$t('state')?>"><span class="wa-badge" data-tone="<?=$matched?'good':'warn'?>"><?=$icon($stateIcon)?><?=$t($state)?></span>
                    <?php if ($row['risk']): ?><small class="wa-risk"><?=$icon('clock')?><?=$t('renewal_risk')?></small><?php endif ?>
                </td>
                <td data-label="<?=$t('actions')?>">
                    <div class="wf-actions">
                    <?php if ($id && $state!=='conflict'): ?><a href="<?=$record('services',$id,['content'=>'management'])?>"><?=$icon('system')?><?=$t('manage')?></a><?php endif ?>
                    <?php if (!empty($row['quick_views'])): ?>
                        <div class="wf-quick-views">
                        <?php foreach ($row['quick_views'] as $view): ?>
                            <a href="<?=$record('services',$id,['content'=>'management','page'=>$view])?>" title="<?=$t('fleet_'.$view)?>" aria-label="<?=$t('fleet_'.$view)?> · #<?=$id?>"><?=$icon($view)?></a>
                        <?php endforeach ?>
                        </div>
                    <?php endif ?>
                    <?php if ($remote && $local && (!empty($row['can_match']) || isset($remote[$sid]))): ?>
                        <button type="button" class="wa-row-link" data-match="<?=$id?'local_id':'service_id'?>" value="<?=$id ?: $sid?>"><?=$icon('link')?><?=$t('match')?></button>
                    <?php endif ?>
                    <?php if (!empty($fleet['sources'][$sid])): ?>
                        <button type="button" class="wa-row-link" data-fleet-source="<?=$sid?>"><?=$icon('download')?><?=$t('fleet_new')?></button>
                    <?php endif ?>
                    <?php if (isset($fleet['unbind'][$id])): ?>
                        <button type="button" class="wa-row-link" data-fleet-unbind="<?=$id?>"><?=$icon('unlink')?><?=$t('fleet_unbind_link')?></button>
                    <?php endif ?>
                    <?php if (isset($fleet['cancel'][$sid])): ?>
                        <button type="button" class="wa-row-link" data-fleet-cancel="<?=$sid?>"><?=$icon('x-circle')?><?=$t('fleet_cancel_link')?></button>
                    <?php endif ?>
                    </div>
                    <?php if ($row['history']): ?>
                    <details data-service-history><summary><?=$t('service_history')?> (<?=count($row['history'])?>)</summary>
                        <ul><?php foreach ($row['history'] as $entry): ?>
                            <li><time datetime="<?=date('c',$entry['time'])?>"><?=$formatDate(date('Y-m-d H:i',$entry['time']))?></time>
                                <span><?=$t('staff')?> #<?=(int)$entry['staff']?> · <?=$t($entry['action'])?></span>
                                <strong><?=$statusLabel($entry['status'])?></strong></li>
                        <?php endforeach ?></ul>
                    </details>
                    <?php endif ?>
                </td>
            </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    </div>
    <p data-no-rows hidden role="status" class="wf-empty"><?=$icon('search')?><?=$t('no_matches')?>
        <span data-ended-hint hidden><?=$language==='tr'?'Eşleşen kayıtları görmek için “Sonlandırılanları gizle” seçimini kaldırın.':'Clear “Hide terminated” to see matching services.'?></span>
        <?php if ($hasIdentity): ?><span><?=$language==='tr'?'Etiket ve IP araması yüklenmiş VM bilgilerini kapsar.':'Label and IP search covers loaded VM details.'?></span><?php endif ?>
    </p>
    <?php $fleetPages('wf-results','inventory',true); ?>
    <div class="wf-sync" id="wf-sync" tabindex="-1">
        <div class="wa-muted">
            <div id="wf-sync-count" aria-live="polite" aria-atomic="true">
                <strong data-selected-count></strong>
                <span data-fleet-other hidden><?=$offPageText?> <b></b></span>
            </div>
            <details data-selected-list hidden>
                <summary><?=$language==='tr'?'Seçili WISECP hizmetleri':'Selected WISECP services'?></summary>
                <span></span>
            </details>
            <?=$t('sync_note')?>
        </div>
        <button class="wls-btn wls-btn-primary" type="submit" value="sync" aria-describedby="wf-sync-count" disabled><?=$icon('renewals')?><?=$t('sync')?></button>
        <output aria-live="polite"></output>
    </div>
    </form>
    <?php endif ?>
</section>
<?php require __DIR__.'/fleet.php'; ?>
<section class="wa-panel wf-panel" id="wa-bind">
    <h3><?=$icon('link')?><?=$t('bind')?></h3>
    <?php if (!$remote || !$local): $note('nothing_to_match'); else: ?>
    <p><?=$canAutofill ? ($language==='tr'
        ? 'WLS hizmetini ve WISECP siparişini seçin. Müşteri numarası siparişten alınır. Onaylamadan önce VM ve ödeme tarihlerini kontrol edin. Kaynak havuzları ayrı oluşturulur.'
        : 'Choose the WLS service and WISECP order. The customer ID comes from the order. Verify the VM and billing dates before confirming. Resource pools require separate provisioning.')
        : $t('bind_help')?></p>
    <?php $start(['vm_id'=>''],'wa-bind'); ?>
    <?php $select('service_id',[''=>'—']+$remote); ?>
    <label><?=$t('local_id')?><select name="local_id" required>
        <option value="">—</option>
        <?php foreach ($local as $id=>$caption): ?>
        <option value="<?=(int)$id?>" <?php if (isset($owners[$id])): ?>data-wf-owner="<?=$owners[$id]?>"<?php endif ?>><?=$e($caption)?></option>
        <?php endforeach ?>
    </select></label>
    <label><?=$t('customer')?><input name="customer" <?=$canAutofill?'readonly placeholder="—"':'required inputmode="numeric" pattern="[1-9][0-9]*"'?>></label>
    <button class="wls-btn wls-btn-secondary" type="submit" value="bind-preview"><?=$icon('check')?><?=$t('bind-preview')?></button>
    <div class="wa-wide" data-match-summary aria-live="polite"></div>
    <div class="wa-tools" data-match-confirm hidden>
        <button class="wls-btn wls-btn-primary" type="submit" value="bind" disabled><?=$t('bind')?></button>
    </div>
    <output aria-live="polite"></output></form>
    <?php endif ?>
</section>
