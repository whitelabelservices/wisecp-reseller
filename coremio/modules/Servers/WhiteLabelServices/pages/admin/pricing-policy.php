<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$controls=$data['pricing_policy'];
$run=$controls['last'];
$managed=$locked=$unlocked=$editLinks=[];
foreach ($data['listing'] as $remote=>$meta) {
    if (empty($meta['local_id'])) continue;
    $ref=$remote.'-'.$meta['local_id'];
    $city=['de'=>'Frankfurt','tr'=>'İstanbul','us'=>'New York'][$meta['location'] ?? ''] ?? '';
    $state=match ($meta['outcome'] ?? '') {
        'review'=>$ui('Kurulum kilitli','Setup locked'),
        'published'=>$ui('Yayında','Published'),
        default=>$ui('Taslak','Draft')
    };
    $managed[$ref]=implode(' · ',array_filter(['#'.(int)$meta['local_id'],$meta['local_name'] ?: 'Cloud Server',$city,$state]));
    $editLinks[$ref]=$productUrl((int)$meta['local_id']);
    if (($meta['outcome'] ?? '')==='review') $locked[$ref]=$managed[$ref];
    else $unlocked[$ref]=$managed[$ref];
}
?>
<section id="pricing-policy" class="wa-panel wa-catalog-policy" aria-labelledby="wa-policy-title">
    <div class="wa-heading">
        <h3 id="wa-policy-title"><?=$icon('renewals')?><?=$t('pricing_policy')?></h3>
        <span class="wa-policy-state" data-auto="<?=$controls['automatic']?'on':'off'?>"><?=$t($controls['automatic']?'pricing_on':'pricing_off')?></span>
    </div>
    <dl class="wa-policy-values">
        <?php if ($data['policy'] && $data['source']===$data['policy']['currency']): ?>
            <div><dt><?=$t('currency')?></dt><dd><?=$e($data['policy']['currency'])?></dd></div>
        <?php elseif ($data['policy'] && $data['source']):
            $rate=(string)$data['policy']['rate'];
            if (str_contains($rate,'.')) $rate=rtrim(rtrim($rate,'0'),'.'); ?>
            <div><dt><?=$t('rate')?></dt><dd>1 <?=$e($data['source'])?> = <?=$e($rate)?> <?=$e($data['policy']['currency'])?></dd></div>
        <?php endif ?>
        <div><dt><?=$ui('Kur değişimi eşiği','Exchange rate threshold')?></dt><dd><?=$e($controls['threshold'])?>%</dd></div>
        <div><dt><?=$ui('Fiyatı ,99’a yuvarla','Round up to .99')?></dt><dd><?=$t($controls['round99']?'yes':'no')?></dd></div>
    </dl>
    <?php
    if ($run) {
        $cards(['pricing_day'=>$run['day'].' UTC','pricing_checked'=>$run['checked'],'pricing_updated'=>$run['updated'],'pricing_skipped'=>$run['review']]);
        if ($run['review_ids']) echo '<p class="wa-warning">'.$t('pricing_review_ids').' #'.$e(implode(', #',$run['review_ids'])).'</p>';
    }
    if ($controls['allowed']): ?>
        <details>
            <summary><?=$icon('system')?><?=$t('pricing_edit')?></summary>
            <?php
            $note('pricing_help');
            $start([],'wa-price-rules');
            $check('pricing_automatic','1',$controls['automatic']);
            $check('pricing_round99','1',$controls['round99']);
            ?>
            <label><?=$t('pricing_threshold')?>
                <input type="number" min="0.1" max="50" step="any" name="pricing_threshold" value="<?=$e($controls['threshold'])?>" required>
            </label>
            <?php $end('pricing-save'); ?>
        </details>
    <?php endif ?>
    <?php if ($managed): ?>
        <details>
            <summary><?=$icon('server')?><?=$t('product_maintenance')?></summary>
            <?php
            $note('product_maintenance_help');
            foreach (['product-resync'=>$managed,'product-revalidate'=>$locked,'product-lock'=>$unlocked] as $action=>$choices) {
                if (!$choices) continue;
                $start(['category_id'=>$data['category']],'wa-product-maintenance');
                $consent=match($action) {
                    'product-resync'=>$ui('Yeni siparişler için seçenekleri eşitle.','Sync options for new orders.'),
                    'product-revalidate'=>$ui('Fiyatlar doğrulanırsa kilidi kaldır.','Unlock after prices are verified.'),
                    default=>$ui('Yeni otomatik kurulumları durdur.','Pause new automatic setups.'),
                }; ?>
                <div class="wc-managed">
                    <label><?=$t('product_ref')?>
                        <select name="product_ref" data-managed-product>
                            <?php foreach ($choices as $value=>$caption): ?>
                            <option value="<?=$e($value)?>" data-edit-href="<?=$editLinks[$value]?>"><?=$e($caption)?></option>
                            <?php endforeach ?>
                        </select>
                    </label>
                    <a data-edit-product class="wc-shortcut" hidden target="_blank" rel="noopener noreferrer" href="<?=$editLinks[array_key_first($choices)]?>"><?=$icon('system')?><?=$ui('WISECP’de düzenle','Edit in WISECP')?> ↗</a>
                </div>
                <?php
                echo '<input type="hidden" data-confirm-prompt="'.$consent.'">';
                $end($action);
            }
            ?>
        </details>
    <?php endif ?>
</section>
