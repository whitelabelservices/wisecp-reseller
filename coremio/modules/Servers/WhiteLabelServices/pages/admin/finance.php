<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$currency=$data['currency'];
$money=static fn($value,$code=null)=>is_numeric($value) ? $amountText($value).' '.($code??$currency) : '—';
$runway=$data['runway'];
$full=!empty($runway['balances']);
$pending=!$full && !empty($data['forecast_revision']);
$forecast=$full ? $runway['balances'] : $data['forecast'];
$detail=$data['detail'];
$cap=$data['fields']['order_cap'];
$auto=!empty($data['fields']['auto_credit']);
$gatewayList=[];
foreach ($data['deposit']['gateways'] ?? [] as $gateway) {
    if (empty($gateway['id']) || !ctype_digit((string)$gateway['id'])) continue;
    $gatewayList[(int)$gateway['id']]=ClientView::text($gateway['name'] ?? '','#'.(int)$gateway['id']);
}
$canDeposit=$currency && $gatewayList && is_numeric($data['deposit']['min_amount'] ?? null)
    && is_numeric($data['deposit']['max_amount'] ?? null);
$tr=$language==='tr';
require __DIR__.'/invoice-actions.php';
$invoiceDate=static function($raw) use ($tr) {
    $ymd=AdminReport::date($raw);
    return $tr && $ymd ? implode('.',array_reverse(explode('-',$ymd))) : $ymd;
};
$credit=$data['balance']['acc_credit'] ?? null;
// The runway already removes any overlap between invoices and upcoming renewals.
$charges=$full ? round((float)$credit-$forecast[30],2) : null;
$coverage=$charges>0 && $credit>=0 ? min(100,100*((float)$credit/$charges)) : null;
?>
<div class="wd-desk wd-finance">
<nav class="wd-sections" aria-label="<?=$tr?'Finans bölümleri':'Finance sections'?>">
    <a href="#wd-wallet"><?=$icon('finance')?><?=$tr?'Bakiye':'Balance'?></a>
    <a href="#wd-invoices"><?=$icon('file-text')?><?=$tr?'Faturalar':'Invoices'?><span><?=count($data['invoices'])?></span></a>
    <a href="#wd-quote"><?=$icon('bolt')?><?=$tr?'Teklif':'Quote'?></a>
    <a href="#wd-analytics"><?=$icon('rising')?><?=$tr?'Kârlılık':'Profitability'?></a>
    <a href="#wd-review"><?=$icon('check')?><?=$tr?'İncelemeler':'Reviews'?><span><?=count($data['reviews'])?></span></a>
</nav>
<div class="wd-balance" id="wd-wallet" tabindex="-1">
<section class="wa-panel wd-sheet wd-forecast" data-forecast-state="<?=$pending?'loading':($full?'complete':'partial')?>"
    <?php if ($pending): ?>data-forecast-revision="<?=$e($data['forecast_revision'])?>" data-forecast-currency="<?=$e($currency)?>"<?php endif ?>>
    <dl class="wd-amounts">
        <div><dt><?=$t('balance')?></dt><dd><?=$currency?$e($money($credit)):'—'?></dd></div>
        <div><dt><?=$t('shortfall')?></dt><dd data-forecast-gap class="<?=$full && $runway['shortfall']>0?'wa-error':''?>"><?=$full?$e($money($runway['shortfall'])):'—'?></dd></div>
    </dl>
    <?php if ($coverage!==null || $pending): ?>
    <div class="wd-coverage" <?=$pending?'hidden':''?>>
        <label for="wd-funded"><?=$tr?'30 günlük ödemeler':'Payments due in 30 days'?> · <span><?=$e($money($charges))?></span></label>
        <strong><?=$coverage===null?'':($tr?'%'.number_format($coverage,1,',','').' karşılanıyor':number_format($coverage,1,'.','').'% covered')?></strong>
        <meter id="wd-funded" min="0" max="100" value="<?=number_format($coverage??0,4,'.','')?>"></meter>
    </div>
    <?php endif ?>
    <h3 data-forecast-heading="<?=$t('forecast_combined')?>"><?=$t($full?'forecast_combined':'forecast')?></h3>
    <?php if ($pending): ?>
        <div class="wd-forecast-update">
            <span role="status" data-forecast-message><?=$ui('Faturalar yenilemelerle eşleştiriliyor…','Matching invoices to renewals…')?></span>
            <button class="wa-row-link" type="button" data-forecast-retry hidden><?=$ui('Tekrar dene','Try again')?></button>
            <button class="wa-row-link" type="button" data-forecast-refresh hidden><?=$ui('Finansı yenile','Reload finance')?></button>
        </div>
    <?php elseif (!$full && !empty($data['forecast_limited'])): ?>
        <p class="wa-warning"><?=$ui(
            'Ayrıntısı eksik fatura sayısı '.AdminForecast::LIMIT.' sınırını aştığı için yenilemeler tahmine eklenmedi. Açık tutarları Faturalar sekmesinden inceleyin.',
            'More than '.AdminForecast::LIMIT.' invoices need line details. The forecast excludes renewals. Review open amounts under Invoices.')?></p>
    <?php elseif (!$full): ?><p class="wa-warning"><?=$t('forecast_partial')?></p><?php endif ?>
    <?php if ($forecast || $pending): ?>
    <div class="wa-projections"><?php foreach ($forecast ?: array_fill_keys([7,14,30],null) as $days=>$value): ?>
        <div><span><?=(int)$days?> <?=$t('days_after')?></span><strong data-horizon="<?=(int)$days?>" class="<?=$value<0?'wa-error':''?>"><?=$e($money($value))?></strong></div>
    <?php endforeach ?></div>
    <?php else: $note('unknown'); endif ?>
    <?php if ($full || $pending): ?>
    <div data-forecast-extra <?=$pending?'hidden':''?>>
        <p class="wa-muted"><?=$t('forecast_note')?> <?=$t('already_invoiced')?> (<span data-covered><?=(int)($runway['covered']??0)?></span>)</p>
        <p class="wa-muted" data-forecast-funding <?=empty($runway['includes_funding'])?'hidden':''?>><?=$ui(
            'Tahmine açık bakiye yükleme faturaları da dâhil. Yeni bir yükleme yapmadan önce Faturalar sekmesindeki bekleyen işlemleri kontrol edin.',
            'The forecast includes unpaid top-up invoices. Check pending requests under Invoices before adding more funds.')?></p>
        <details><summary><?=$t('upcoming')?> (<span data-upcoming-count><?=count($runway['upcoming']??[])?></span>)</summary>
            <?php if ($full): ?>
                <?php $table(array_map(static fn($row)=>['due'=>$invoiceDate($row['due'] ?? null)]+$row,$runway['upcoming']),['service_id','due','total','currency']); ?>
            <?php else: ?>
                <p class="wa-muted" data-upcoming-empty hidden><?=$t('empty')?></p>
                <div class="wa-scroll" tabindex="0" role="region" aria-label="<?=$t('upcoming')?>">
                    <table class="pricing-table wa-responsive"><thead><tr>
                        <?php foreach (['service_id','due','total','currency'] as $column): ?><th scope="col"><?=$t($column)?></th><?php endforeach ?>
                    </tr></thead><tbody></tbody></table>
                </div>
            <?php endif ?>
        </details>
    </div>
    <?php endif ?>
</section>
<section class="wa-panel wd-sheet wd-topup" id="wa-deposit" tabindex="-1">
    <h3><?=$icon('finance')?><?=$tr?'Bakiye yükle':'Add funds'?></h3>
    <?php if ($canDeposit): ?>
    <p class="wa-muted"><?=$t('fund_review')?></p>
    <?php $start([],'wa-deposit'); $select('gateway',$gatewayList); ?>
        <label><?=$t('amount')?> (<?=$e($currency)?>)
            <input name="amount" data-currency="<?=$e($currency)?>" type="number" step="0.01" inputmode="decimal" required aria-describedby="wa-topup-range"
                min="<?=$e($data['deposit']['min_amount'])?>" max="<?=$e($data['deposit']['max_amount'])?>">
        </label>
        <span class="wa-muted" id="wa-topup-range"><?=$t('fund_limits')?> · <?=$e($money($data['deposit']['min_amount']))?> – <?=$e($money($data['deposit']['max_amount']))?></span>
        <?php if ($pending || ($full && empty($runway['includes_funding']) && $runway['shortfall']>0)): ?>
            <button type="button" class="wa-row-link wd-gap" data-prefill-gap="<?=$pending?'':number_format($runway['shortfall'],2,'.','')?>" <?=$pending?'hidden disabled':''?>>
                <?=$icon('bolt')?><?=$t('fund_gap')?> · <span><?=$pending?'':$e($money($runway['shortfall']))?></span>
            </button>
        <?php endif ?>
        <?php $end('deposit'); ?>
    <?php else: ?>
        <p class="wa-muted"><?=$tr?'Ödeme yöntemi, para birimi veya yükleme sınırları doğrulanamadı. Bilgileri tekrar almak için sayfayı yenileyin.':'The payment method, currency or funding limits could not be verified. Refresh the page to check again.'?></p>
        <a class="wd-inline" href="<?=$href([])?>#wa-deposit"><?=$icon('renewals')?><?=$t('retry_view')?></a>
    <?php endif ?>
</section>
</div>
<section class="wa-panel wa-charge-help wd-sheet" data-order-limit>
    <div class="wa-heading"><h3><?=$icon('finance')?><?=$ui('Ödeme ve sipariş limitleri','Payment and order limits')?></h3>
        <?php if ($prefsRevision && $currency): ?>
            <button type="button" data-edit-settings="billing" data-focus-setting="auto_credit" aria-controls="wp-billing" aria-expanded="false" class="wc-shortcut"><?=$icon('system')?><?=$ui('Limitleri düzenle','Edit limits')?></button>
        <?php elseif ($settingsUrl): ?><a class="wc-shortcut" href="<?=$settingsUrl?>"><?=$icon('system')?><?=$ui('Limitleri düzenle','Edit limits')?></a><?php endif ?>
    </div>
    <?php $cards(['auto_credit'=>$auto?'cap_on':'cap_off',
        'credit_cap'=>$money($data['fields']['credit_cap'] ?? null,$data['fields']['credit_currency'] ?? ''),
        'order_cap'=>$cap===null || !$currency ? 'renew_unknown'
            : $labels[$cap>0?'cap_on':'cap_off'].' · '.$money($cap)]);
    if (!empty($data['credit_hold'])) $note('credit_hold'); ?>
    <?php if ($prefsRevision && $currency) require __DIR__.'/preferences.php'; ?>
    <p><strong><?=$t('credit_scope')?></strong> <?=$t('order_scope')?><?php if ($cap!==null && $cap==0): ?> <?=$t('order_unchecked')?><?php endif ?></p>
</section>
<section class="wa-panel wd-sheet wd-register" id="wd-invoices" tabindex="-1">
    <div class="wa-heading"><h3><?=$icon('file-text')?><?=$t('invoices')?></h3><div class="wa-tools">
        <input type="search" data-filter aria-label="<?=$t('invoice_search')?>" placeholder="<?=$t('invoice_search')?>">
        <select data-filter-state aria-label="<?=$t('status')?>">
            <option value=""><?=$t('all_states')?></option>
            <?php foreach (array_unique(array_map('strtolower',array_column($data['invoices'],'status'))) as $status): ?>
                <option value="<?=$e($status)?>"><?=$statusLabel($status)?></option>
            <?php endforeach ?>
        </select>
    </div></div>
    <?php if (!$data['invoices']): $note('empty'); else: ?>
    <div class="wa-scroll" role="region" tabindex="0" aria-label="<?=$t('invoices')?>">
    <table id="wd-invoice-list" class="pricing-table wa-responsive">
        <thead><tr><?php foreach (['invoice_id','status','duedate','total','outstanding'] as $key): ?><th scope="col"><?=$t($key)?></th><?php endforeach ?></tr></thead>
        <tbody>
        <?php $invoiceRows=[];
        foreach ($data['invoices'] as $id=>$bill):
            $state=strtolower($bill['status'] ?? '');
            $code=$bill['currency'] ?? '';
            if (!is_string($code) || !preg_match('/^[A-Z]{3}$/D',$code)) $code='';
            $due=AdminReport::date($bill['duedate'] ?? null);
            $open=$state==='unpaid' ? AdminReport::outstanding($bill) : ($state==='paid' ? 0 : null);
            // The browser filters all permitted rows but only needs markup for the first visible page.
            // Use the same searchable fields and localized values at every list size.
            $invoiceRows[]=[(string)$id,$state,html_entity_decode($statusLabel($state),ENT_QUOTES|ENT_HTML5,'UTF-8'),
                $due,$due?$invoiceDate($due):'—',$money($bill['total']??null,$code),$money($open,$code),
                $state==='unpaid' && $due && $due<date('Y-m-d')];
            if (count($invoiceRows)>10) continue;
            $invoiceLink=$href(['invoice'=>$id]).'#wa-invoice'; ?>
            <tr data-state="<?=$e($state)?>" <?=($detail['id'] ?? 0)==$id?'class="wa-selected"':''?>>
                <td data-label="<?=$t('invoice_id')?>"><a href="<?=$invoiceLink?>" aria-label="<?=$t('invoice_view')?> #<?=$id?>">#<?=$id?><?=$icon('next')?></a></td>
                <td data-label="<?=$t('status')?>"><span class="wa-badge" data-tone="<?=$state==='paid'?'good':($state==='unpaid'?'warn':'')?>"><?=$statusLabel($state)?></span></td>
                <td data-label="<?=$t('duedate')?>"><span class="wo-due-label"><?=$t('duedate')?> </span><?php if ($due): ?><time datetime="<?=$e($due)?>"><?=$e($invoiceDate($due))?></time><?php else: ?>—<?php endif ?>
                    <?php if ($state==='unpaid' && $due && $due<date('Y-m-d')): ?><small class="wa-error"><?=$t('overdue')?></small><?php endif ?>
                </td>
                <td data-label="<?=$t('total')?>"><?=$e($money($bill['total'] ?? null,$code))?></td>
                <td data-label="<?=$tr?'Kalan':'Balance due'?>"><strong><?=$e($money($open,$code))?></strong></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
    </div>
    <?php if ($invoiceRows): ?>
    <template data-invoice-pages data-href="<?=$href(['invoice'=>'__id__'])?>#wa-invoice"
        data-view="<?=$t('invoice_view')?>" data-overdue="<?=$t('overdue')?>" data-selected="<?=(int)($detail['id']??0)?>"><?=json_encode($invoiceRows,JSON_HEX_TAG|JSON_HEX_AMP|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)?></template>
    <?php endif ?>
    <nav class="wd-pager" aria-label="<?=$t('invoices')?>" hidden
        data-size-label="<?=$tr?'Sayfa başına satır':'Rows per page'?>" data-size-short="<?=$tr?'Satır':'Rows'?>">
        <?=$icon('next')?>
    </nav>
    <p data-no-rows hidden role="status"><?=$t('no_matches')?></p>
    <?php endif ?>
</section>
<?php if ($detail):
    $id=(int)$detail['id'];
    $code=$detail['currency'];
    $lines=[];
    foreach ($detail['items'] ?? [] as $item) {
        $service=in_array(strtolower($item['type'] ?? ''),['service','hosting','upgrade','renewal'],true);
        $lines[]=['id'=>(int)($item['id'] ?? 0) ?: null,'type'=>SupportDesk::displayText($item['type'] ?? '') ?: '—',
            'service_id'=>$service?(int)($item['service_id'] ?? $item['item_id'] ?? 0) ?: null:null,
            'description'=>SupportDesk::displayText($item['description'] ?? '') ?: '—','qty'=>is_numeric($item['qty'] ?? '')?$item['qty']:null,
            'total'=>$money($item['linetotal'] ?? $item['amount'] ?? null,$code)];
    } ?>
<section class="wa-panel wd-sheet wd-detail" id="wa-invoice" tabindex="-1" data-invoice-detail>
    <div class="wa-heading"><h3><?=$t('invoice_id')?> #<?=$id?> · <?=$statusLabel($detail['status'] ?? null)?></h3>
        <a class="wd-inline" href="<?=$href([])?>#wd-invoices"><?=$icon('close')?><?=$t('close')?></a></div>
    <?php $cards(['date'=>$invoiceDate($detail['date'] ?? null),'duedate'=>$invoiceDate($detail['duedate'] ?? null),
        'subtotal'=>$money($detail['subtotal'] ?? null,$code),'tax_total'=>$money($detail['tax'] ?? null,$code),
        'credit'=>$money($detail['credit'] ?? null,$code),'gross_total'=>$money($detail['total'] ?? null,$code)]);
    $table($lines,['id','type','service_id','description','qty','total']);
    $invoiceActions($detail); ?>
</section>
<?php endif ?>
<section class="wa-panel wd-sheet" id="wd-quote" tabindex="-1" data-fee-simulator data-currency="<?=$e($currency)?>">
    <h3><?=$icon('bolt')?><?=$t('fee_simulator')?></h3>
    <p class="wa-muted" id="wa-quote-help"><?=$t('fee_note')?></p>
    <?php if (!$currency): $note('renew_unknown'); else: $start([],'wa-quote'); ?>
        <?php if ($data['products']): ?>
        <label><?=$t('quote_product')?>
            <select data-quote-product>
                <?php foreach ($data['products'] as $id=>$option): ?>
                <option value="<?=(int)$id?>" data-terms="<?=$e(implode('',$option['terms']))?>">
                    <?=$e($option['name'])?> #<?=(int)$id?><?=$option['local_id']?' · WISECP #'.(int)$option['local_id']:''?>
                </option>
                <?php endforeach ?>
                <option value=""><?=$t('quote_manual')?></option>
            </select>
        </label>
        <?php endif ?>
        <label data-manual-product><?=$t('product_id')?>
            <input name="product_id" inputmode="numeric" pattern="[1-9][0-9]{0,17}" required>
        </label>
        <label><?=$t('quote_term')?><select name="cycle">
            <?php foreach (array_keys(Catalog::TERMS) as $code): ?><option value="<?=$e($code)?>"><?=$term($code)?></option><?php endforeach ?>
        </select></label>
        <?php foreach (['fee_target'=>25,'fee_percent'=>0,'fee_fixed'=>0] as $name=>$default): ?>
            <label><?=$t($name)?><?=$name==='fee_fixed'?' ('.$e($currency).')':''?>
                <input type="number" min="0" max="<?=match($name){'fee_target'=>'500','fee_percent'=>'99.99',default=>'999999999'}?>"
                    inputmode="decimal" step="0.01" data-fee="<?=$name?>" required value="<?=$default?>">
            </label>
        <?php endforeach ?>
        <button class="wls-btn wls-btn-primary" type="submit" value="quote" aria-describedby="wa-quote-help"><?=$t('quote')?></button>
        <p class="wa-muted wa-wide" data-fee-hint><?=$t('fee_on_quote')?></p>
        <output aria-live="polite"></output>
        <fieldset data-fee-options hidden>
            <legend><?=$t('fee_methods')?> · <?=$e($currency)?></legend>
            <p class="wa-muted"><?=$t('fee_reference')?></p>
            <div data-fee-methods></div>
        </fieldset>
        <dl class="wa-bill-facts" data-quote-results aria-live="polite" hidden>
            <?php foreach (['quote_suggested','quote_profit','fee_total','quote_cost','setup_fee','tax_total','quote_credit','quote_remaining','quote_local'] as $key): ?>
                <div><dt><?=$t($key)?></dt><dd data-quote-value="<?=$key?>"></dd></div>
            <?php endforeach ?>
        </dl>
    </form>
    <?php endif ?>
</section>
<section class="wa-panel wd-sheet wd-report" id="wd-analytics" tabindex="-1">
    <div class="wa-heading">
        <h3><?=$icon('rising')?><?=$t('analytics')?></h3>
        <?php if (empty($data['analytics_limited']) && $data['analytics']) { $start(); $end('csv'); } ?>
    </div>
    <?php if (!empty($data['analytics_limited'])): ?>
        <p class="wa-warning" role="alert" data-analytics-limit><?=$t('analytics_limit')?></p>
    <?php else: ?>
    <?php if ($data['analytics']): ?>
        <p class="wa-muted"><?=$t('monthly_note')?></p>
        <?php foreach (AdminReport::monthlyTotals($data['analytics']) as $code=>$total): ?>
        <section class="wa-monthly" data-monthly="<?=$e($code)?>">
            <h4><?=$t('monthly_summary')?> · <?=$code?$e($code):$t('monthly_unknown_currency')?></h4>
            <?php foreach ($total['rates'] ?? [] as $source=>$fx): ?>
            <p class="wa-muted" data-fx-rate>
                <strong>1 <?=$e($source)?> = <?=$fx['rate']===null?$t('fx_unknown'):$e(rtrim(rtrim($fx['rate'],'0'),'.').' '.$code)?></strong>
                · <?=$t('fx_read')?> <?=$e($fx['checked'])?>
            </p>
            <?php endforeach ?>
            <dl class="wa-bill-facts">
                <?php foreach (['mrr','cost','profit','complete','losses','unknown'] as $field):
                    $negative=$field==='profit' && $total[$field]<0;
                    $value=in_array($field,['mrr','cost','profit'],true) ? $money($total[$field],$code) : $total[$field]; ?>
                    <div><dt><?=$t($negative?'monthly_loss':'monthly_'.$field)?></dt>
                        <dd data-total="<?=$field?>" class="<?=$negative || ($field==='losses' && $value>0)?'wa-error':''?>"><?=$e($value)?></dd>
                    </div>
                <?php endforeach ?>
            </dl>
        </section>
        <?php endforeach ?>
    <?php endif ?>
    <?php if ($data['analytics'] === null): ?>
        <p class="wa-warning" role="alert"><?=$ui('Kârlılık verileri şu anda alınamadı. Daha sonra tekrar deneyin.', 'Profitability data is currently unavailable. Please try again later.')?></p>
    <?php elseif ($data['analytics']): require __DIR__.'/profit.php'; else: ?>
        <p class="wa-muted"><?=$ui('Bağlı bir hizmet için aylık tutarlar oluştuğunda rapor burada görünür.', 'The report appears once a linked service has monthly amounts.')?></p>
    <?php endif ?>
    <?php endif ?>
</section>
<section class="wa-panel wd-sheet wd-review" id="wd-review" tabindex="-1">
    <?php require __DIR__.'/reviews.php'; ?>
</section>
</div>
