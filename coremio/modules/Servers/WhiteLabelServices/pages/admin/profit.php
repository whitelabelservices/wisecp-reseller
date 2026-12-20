<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
require __DIR__.'/flags.php';
$reports=[
    'services'=>[$ui('Hizmetler','Services'),$data['analytics']],
    'location'=>[$ui('Lokasyonlar','Locations'),AdminReport::group($data['analytics'],'location')],
    'product'=>[$ui('Ürünler','Products'),AdminReport::group($data['analytics'],'product')],
];
$canOpen=$this->allowed('services');
$region=static function ($city) use ($flag,$e,$ui) {
    $country=match ($city) {'İstanbul'=>'tr','Frankfurt'=>'de','New York'=>'us',default=>''};
    return '<span data-region>'.($country ? $flag($country,'xs').$e($city) : $ui('Doğrulanamadı','Unverified')).'</span>';
};
$origins=['wls'=>$ui('WLS hizmeti','WLS service'),'sync'=>$ui('Son eşitleme','Last sync'),
    'wls_plan'=>$ui('WLS paketi','WLS plan'),'wisecp_category'=>$ui('WISECP kategorisi','WISECP category')];
$metricNames=['mrr'=>$ui('Gelir','Revenue'),'cost'=>$t('cost'),'profit'=>$t('profit'),
    'margin'=>$ui('Marj','Margin'),'commission'=>$t('commission')];
?>
<div class="wc-breakdown" hidden role="group" data-report-views aria-label="<?=$ui('Aylık raporu grupla','Group monthly report')?>">
    <?php foreach ($reports as $by=>[$name,$rows]): ?>
    <button type="button" data-breakdown="<?=$by?>" aria-controls="wc-<?=$by?>" aria-pressed="<?=$by==='services'?'true':'false'?>">
        <?=$name?> <span><?=count($rows)?></span>
    </button>
    <?php endforeach ?>
</div>
<?php foreach ($reports as $by=>[$name,$rows]):
    $detail=$by==='services';
    $reportHeading=$detail ? $ui('Hizmet ve ürün','Service and product') : $t($by);
    $second=$detail ? $ui('Son fatura','Last invoice') : $ui('Hizmet sayısı','Services');
    $columns=[$reportHeading,$second];
    if ($detail) $columns[]=$t('location');
    $columns[]=$t('currency');
?>
<div class="wc-profit wa-scroll" data-report="<?=$by?>" tabindex="0" role="region" id="wc-<?=$by?>" aria-label="<?=$name?>">
    <table class="pricing-table wa-responsive">
        <thead><tr>
        <?php foreach ($columns as $column): ?><th scope="col"><?=$column?></th><?php endforeach ?>
        <?php foreach ($metricNames as $column): ?><th scope="col" class="wc-num"><?=$column?></th><?php endforeach ?>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $row):
            $product=$row['product']??'';
            $product=$product!=='' ? $e($product) : $ui('Ürün bilgisi yok','Product unavailable'); ?>
            <tr>
            <?php if ($detail): $id=(int)$row['local_id']; $invoice=(int)$row['local_invoice']; ?>
                <td data-label="<?=$reportHeading?>"><span class="wc-identity">
                    <?php if ($canOpen): ?><a href="<?=$record('services',$id)?>">#<?=$id?></a><?php else: ?>#<?=$id?><?php endif ?>
                    <span><?=$product?></span></span>
                </td>
                <td data-label="<?=$second?>"><?php if ($invoice): ?><a href="<?=$record('invoices',$invoice)?>">#<?=$invoice?></a><?php else: ?><span class="wa-muted"><?=$ui('Fatura yok','No invoice')?></span><?php endif ?></td>
                <td data-label="<?=$t('location')?>"><?=$region($row['location'])?>
                    <?php $origin=$row['location_source'] ?? ''; if (isset($origins[$origin])): ?>
                        <small data-region-source="<?=$e($origin)?>"><?=$origins[$origin]?></small>
                    <?php endif ?>
                </td>
            <?php else: ?>
                <td data-label="<?=$reportHeading?>"><?=$by==='location'?$region($row['location']):$product?></td>
                <td data-label="<?=$second?>"><?=(int)$row['count']?></td>
            <?php endif ?>
            <td data-label="<?=$t('currency')?>"><?=$row['currency']?$e($row['currency']):$t('monthly_unknown_currency')?></td>
            <?php foreach ($metricNames as $field=>$column):
                $value=$row[$field];
                $negative=$field==='profit' && $value<0; ?>
                <td data-label="<?=$column?>" class="wc-num">
                <?php if (!is_numeric($value)): ?><span class="wa-muted" title="<?=$ui('Tutar doğrulanamadı','Amount unavailable')?>">—</span>
                <?php elseif ($field==='margin'): ?><?=$language==='tr'?'%'.$amountText($value):$amountText($value).'%'?>
                <?php elseif ($negative): ?><strong class="wa-error"><?=$t('monthly_loss')?> · <?=$amountText($value)?></strong>
                <?php elseif ($field==='profit' && $value>0): ?><strong class="wc-gain"><?=$amountText($value)?></strong>
                <?php else: ?><?=$amountText($value)?><?php endif ?>
                </td>
            <?php endforeach ?>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
</div>
<?php endforeach ?>
<p class="wc-legend"><?=$icon('info')?><span><?=$ui('Marj, satış gelirinin ne kadarının brüt kâr olarak kaldığını gösterir. Aynı gruptaki farklı para birimleri ayrı satırlardadır. Çizgi, tutarın hesaplanamadığını belirtir.', 'Margin is the share of revenue left as gross profit. Each currency has its own row within a group. A dash means the amount could not be calculated.')?></span></p>
