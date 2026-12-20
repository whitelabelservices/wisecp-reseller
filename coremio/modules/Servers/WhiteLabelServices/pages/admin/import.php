<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
?>
<div class="wi-import">
    <div class="wf-fields wi-source">
        <label><?=$t('service_id')?>
            <select name="service_id" required aria-describedby="wi-details">
                <option value=""><?=$ui('Aktarılacak hizmeti seçin','Select an active service')?></option>
                <?php foreach ($fleet['sources'] as $id=>$name):
                    $info=$fleet['sourceDetails'][$id]??[];
                    $date=AdminReport::date($info['due']??'');
                    $cycle=$info['cycle']??'';
                ?>
                    <option value="<?=(int)$id?>" data-date="<?=$date?$e(date($ui('d.m.Y','d M Y'),strtotime($date))):''?>" data-term="<?=isset(Catalog::TERMS[$cycle])?$e($cycle):''?>"><?=$e($name)?></option>
                <?php endforeach ?>
            </select>
        </label>
        <div class="wi-client">
            <label for="wi-query"><?=$ui('WISECP müşterisi','WISECP client')?></label>
            <div class="wi-search">
                <?=$icon('search')?>
                <input id="wi-query" data-client-picker type="search" autocomplete="off" required role="combobox" aria-autocomplete="list"
                    aria-haspopup="listbox" spellcheck="false" aria-controls="wi-clients" aria-expanded="false"
                    placeholder="<?=$ui('Ad, e-posta veya müşteri no.','Name, email or client ID')?>">
                <button type="button" data-toggle-clients aria-label="<?=$ui('Müşteri listesini aç','Browse clients')?>" aria-controls="wi-clients" aria-expanded="false"><?=$icon('next')?></button>
            </div>
            <input type="hidden" name="customer">
            <div class="wi-results" hidden>
                <div role="listbox" id="wi-clients" aria-label="<?=$ui('Aktif müşteriler','Active clients')?>"></div>
                <div class="wi-paging">
                    <button type="button" data-client-previous><?=$t('change_previous')?></button>
                    <span data-client-status role="status" aria-live="polite"></span>
                    <button type="button" data-client-next><?=$t('change_next')?></button>
                </div>
            </div>
        </div>
    </div>
    <div class="wi-detail" id="wi-details" role="status" hidden></div>
    <div id="wi-match" data-catalog-url="<?=$href(['tab'=>'catalog'])?>" role="status" aria-live="polite" hidden></div>
    <div class="wf-fields wi-sale" hidden>
        <label><?=$t('fleet_product')?>
            <input type="hidden" name="product_id">
            <input id="wi-product" type="text" readonly aria-describedby="wi-price-note">
        </label>
        <label><?=$t('fleet_amount')?>
            <span class="wi-price"><input name="amount" type="text" required maxlength="12"
                inputmode="decimal" aria-describedby="wi-price-note wi-currency" placeholder="<?=$ui('0,00','0.00')?>"><b id="wi-currency"></b></span>
        </label>
        <label><?=$ui('Sunucu adı (isteğe bağlı)','Hostname (optional)')?><input name="hostname" type="text" maxlength="253" autocomplete="off"></label>
    </div>
    <p class="wa-muted wf-hint" id="wi-price-note" aria-live="polite" hidden></p>
</div>
