<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$balance=$data['balance']??[];
$currency=(string)($balance['currency']??'');
$money=static fn($value,$code=null)=>is_numeric($value) ? $amountText($value).' '.($code??$currency) : '—';
$health=$data['health'];
$online=$health['connection']==='ok';
$beat=(int)$data['heartbeat'];
$late=$beat<time()-600;
$finance=$this->allowed('finance');
$services=$this->allowed('services');
$support=$this->allowed('support');
$deferred=!empty($data['defer_activity']);
$system=$this->allowed('system');
$billRows=$data['latest']??null;
$accounts=(int)$finance+(int)$services+(int)$support+1;
$headingLink=static function($tab,$anchor='') use ($t,$icon,$href) {
    $subject=match($tab) { 'finance'=>'invoices','system'=>'queue',default=>$tab };
    return '<a class="wo-more" href="'.$href(['tab'=>$tab]).$anchor.'" aria-label="'.$t('view_all').' · '.$t($subject).'">'
        .$t('view_all').$icon('arrow-right').'</a>';
};
$day=static function($value) use($language) {
    $ymd=AdminReport::date($value);
    if (!$ymd) return '—';
    return date($language==='tr'?'d.m.Y':'d M Y',strtotime($ymd));
};
$badge=static function($value) use($statusLabel) {
    $tone=match(is_scalar($value)?strtolower((string)$value):'') {
        'active','paid','answered','completed'=>'ok',
        'unpaid','pending','open','in progress','customer-reply'=>'due',
        'overdue','cancelled','failed'=>'bad',
        default=>'neutral'
    };
    return '<span class="wo-badge" data-tone="'.$tone.'">'.$statusLabel($value).'</span>';
};
?>
<div class="wo-board">
<div class="wls-stat-grid wo-stats" data-count="<?=$accounts?>">
<?php if ($finance): ?>
    <section class="wo-balance" data-stat="finance">
        <svg class="wo-threads" viewBox="0 0 320 130" preserveAspectRatio="none" fill="none" aria-hidden="true">
            <?php for($j=0;$j<25;$j++): ?>
                <path d="M<?=65+3*$j?> 145 C<?=143+$j*2?> <?=124-4*$j?> 233 <?=173-$j?> 331 <?=57-3*$j?>" />
            <?php endfor ?>
        </svg>
        <div class="wo-balance-name"><?=$icon('finance')?><?=$ui('Bayi bakiyesi','Reseller balance')?>
            <button type="button" data-hide-money aria-pressed="false" aria-label="<?=$ui('Tutarları gizle','Hide amounts')?>"><?=$icon('eye')?><?=$icon('eye-off')?></button>
        </div>
        <div class="wo-credit wo-cash"><span data-amount><?=$e($money($balance['acc_credit']??null))?></span></div>
        <div class="wo-bottom"><span><?=$t('debt')?> <span class="wo-cash"><span data-amount><?=$e($money($balance['acc_balance']??null))?></span></span></span>
        <a href="<?=$href(['tab'=>'finance'])?>#wa-deposit"><?=$icon('plus')?><?=$ui('Bakiye yükle','Add funds')?></a></div>
    </section>
<?php endif ?>
<?php if ($services): ?>
    <a class="wo-metric" data-stat="services" href="<?=$href(['tab'=>'services'])?>">
        <span class="wo-lbl"><span class="wo-sigil"><?=$icon('services')?></span><?=$t('active_count')?><?=$icon('next')?></span>
        <strong><?=$e($data['active_count']??'—')?></strong>
        <span class="wo-caption"><?=$ui('Toplam hizmet','Total services')?> <b><?=$e($data['service_total']??'—')?></b></span>
    </a>
<?php endif ?>
<?php if ($support): ?>
    <a class="wo-metric" data-stat="support" href="<?=$href(['tab'=>'support'])?>#wd-tickets">
        <span class="wo-lbl"><span class="wo-sigil"><?=$icon('support')?></span><?=$t('ticket_count')?><?=$icon('next')?></span>
        <strong data-open-tickets><?=$deferred?'…':$e($data['ticket_count']??'—')?></strong>
        <span class="wo-caption"><?=$ui('Destek merkezi','Support centre')?> <?=$icon('arrow-right')?></span>
    </a>
<?php endif ?>
    <<?=$system?'a':'div'?> class="wo-metric" data-stat="system" <?=$system?'href="'.$href(['tab'=>'system']).'"':''?>>
        <span class="wo-lbl"><span class="wo-sigil"><?=$icon('pulse')?></span><?=$t('system_status')?><?=$system?$icon('next'):''?></span>
        <strong class="wo-health" data-online="<?=(int)$online?>"><?=$t($online?'connected':'connection_error')?></strong>
        <span class="wo-caption"><?=$t('latency')?> <b><?=$e($health['latency'])?></b></span>
    </<?=$system?'a':'div'?>>
</div>
<?php if ($data['review_counts']): ?>
<section class="wo-attention" aria-labelledby="wa-review-title">
    <h3 id="wa-review-title"><?=$icon('inbox')?><?=$t('queue')?> <b><?=(int)$health['queue']?></b></h3>
    <nav aria-label="<?=$t('queue')?>">
        <?php foreach ($data['review_counts'] as $section=>$count): if (!$this->allowed($section)) continue; ?>
            <a data-review-tab="<?=$e($section)?>" href="<?=$href(['tab'=>$section])?>"><?=$t($section)?> <b><?=(int)$count?></b><?=$icon('next')?></a>
        <?php endforeach ?>
    </nav>
    <?php if ($system) echo $headingLink('system','#wa-reviews'); ?>
</section>
<?php endif ?>
<?php if (!$online || $late): ?>
<div class="wo-caution" role="status"><?=$icon('alert')?><div>
    <?php if (!$online): ?><p><?=$ui('Bağlantı kurulamadı. Sunucu erişim ayarlarını kontrol edin.','Connection failed. Check the server access settings.')?></p><?php endif ?>
    <?php if ($late): ?><p><?=$beat?$ui('Cron gecikti. Son çalışma','Cron is delayed. Last run').' · '.$e($health['cron']):$ui('Henüz cron kaydı yok. WISECP zamanlayıcısını kontrol edin.','No cron run recorded yet. Check the WISECP scheduler.')?></p><?php endif ?>
</div></div>
<?php endif ?>

<?php if ($finance): ?>
<div class="wo-finances">
    <section class="wo-sheet wo-ledger">
        <div class="wo-heading"><h3><?=$icon('file-text')?><?=$t('latest')?></h3><?=$headingLink('finance','#wd-invoices')?></div>
        <?php if ($billRows): require __DIR__.'/invoice-actions.php'; ?>
        <div class="wa-scroll wo-scroll" role="region" aria-label="<?=$t('latest')?>" tabindex="0">
            <table class="wo-ledger-table">
                <thead><tr><th scope="col"><?=$ui('Fatura no','Invoice')?></th><th scope="col"><?=$t('duedate')?></th><th scope="col"><?=$t('status')?></th><th scope="col"><?=$ui('Tutar','Amount')?></th><th scope="col" aria-label="<?=$t('actions')?>"></th></tr></thead>
                <tbody>
                <?php foreach ($billRows as $bill):
                    $billId=(int)$bill['id'];
                    $billUrl=$href(['tab'=>'finance','invoice'=>$billId]).'#wa-invoice';
                    $cc=is_string($bill['currency']??null) && preg_match('/^[A-Z]{3}$/D',$bill['currency'])?$bill['currency']:'';
                ?>
                    <tr>
                        <td><a href="<?=$billUrl?>" aria-label="<?=$t('invoice_view')?> #<?=$billId?>">#<?=$billId?></a></td>
                        <td><span class="wo-due-label"><?=$ui('Vade','Due')?> </span><?=$e($day($bill['duedate']??null))?></td>
                        <td><?=$badge($bill['status']??'')?></td>
                        <td class="wo-cash"><span data-amount><?=$e($money($bill['total']??null,$cc))?></span></td>
                        <td><div class="wo-ledger-actions">
                            <?php foreach (['pay'=>['finance',$t('pay')],'pdf'=>['file-text',$ui('PDF indir','Download PDF')]] as $action=>[$symbol,$title]): ?>
                            <button type="button" hidden data-invoice-shortcut="<?=$action?>" aria-haspopup="dialog"
                                aria-controls="wo-invoice-<?=$billId?>" aria-label="<?=$title?> #<?=$billId?>" title="<?=$title?>"><?=$icon($symbol)?></button>
                            <?php endforeach ?>
                            <button type="button" data-invoice-actions aria-haspopup="dialog" aria-controls="wo-invoice-<?=$billId?>"
                                aria-label="<?=$ui('Fatura işlemleri','Invoice actions')?> #<?=$billId?>" title="<?=$t('actions')?>">
                                <svg aria-hidden="true" viewBox="0 0 20 20" width="18" height="18" fill="currentColor"><circle cx="4" cy="10" r="1.6"/><circle cx="10" cy="10" r="1.6"/><circle cx="16" cy="10" r="1.6"/></svg>
                            </button>
                        </div></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
        <?php foreach ($billRows as $bill): $billId=(int)$bill['id']; ?>
        <dialog class="wo-invoice-dialog" id="wo-invoice-<?=$billId?>" aria-labelledby="wo-invoice-title-<?=$billId?>">
            <div class="wa-dialog-head">
                <h2 id="wo-invoice-title-<?=$billId?>"><?=$t('invoice_id')?> #<?=$billId?></h2>
                <?=$badge($bill['status']??'')?>
                <button type="button" data-close-dialog aria-label="<?=$t('close')?>"><?=$icon('close')?></button>
            </div>
            <div class="wa-dialog-body">
                <p class="wo-invoice-date"><?=$t('duedate')?> <strong><?=$e($day($bill['duedate']??null))?></strong></p>
                <?php $invoiceActions($bill,true); ?>
            </div>
        </dialog>
        <?php endforeach ?>
        <?php else: ?><p class="wo-empty"><?=$t($billRows===null?'unknown':'empty')?></p><?php endif ?>
    </section>
    <section class="wo-sheet wo-outlook">
        <div class="wo-heading"><h3><?=$icon('rising')?><?=$ui('Bakiye tahmini','Balance forecast')?></h3></div>
        <?php if (empty($data['forecast'])): ?><p class="wo-empty"><?=$t('unknown')?></p><?php else:
            $forecast=$data['forecast'];
            $maximum=max(1,abs((float)($balance['acc_credit']??0)),...array_map('abs',array_values($forecast)));
        ?>
        <div class="wo-trend">
        <?php foreach ($forecast as $days=>$credit): ?>
            <div class="wo-horizon" data-deficit="<?=(int)($credit<0)?>">
                <span><?=(int)$days?> <?=$t('days_after')?></span>
                <strong class="wo-cash"><span data-amount><?=$e($money($credit))?></span></strong>
                <meter min="0" max="<?=$e($maximum)?>" value="<?=$e(abs($credit))?>" aria-hidden="true"></meter>
            </div>
        <?php endforeach ?>
        </div>
        <p class="wo-footnote"><?=$icon('info')?><?=$ui('Açık faturalar düşüldükten sonra kalan tutar.','Balance after unpaid invoices are deducted.')?></p>
        <?php endif ?>
    </section>
</div>
<?php endif ?>
<div class="wo-secondary" <?php if ($deferred): ?>data-overview-activity data-fallback="<?=$href(['activity'=>'full'])?>"
    data-reload="<?=$ui('Tam görünümü aç','Open the full overview')?>" data-unavailable="<?=$ui('Liste alınamadı.','Could not load the list.')?>"<?php endif ?>>
<?php if ($support): ?>
    <section class="wo-sheet">
        <div class="wo-heading"><h3><?=$icon('support')?><?=$ui('Son destek talepleri','Recent tickets')?></h3><?=$headingLink('support','#wd-tickets')?></div>
        <?php if ($deferred): ?>
        <div data-activity="tickets" data-empty="<?=$ui('Henüz destek talebi yok.','No support tickets yet.')?>"
             data-link="<?=$href(['tab'=>'support','ticket_number'=>'__id__'])?>#wd-thread" aria-live="polite">
            <p class="wo-empty"><?=$ui('Talepler yükleniyor…','Loading tickets…')?></p>
        </div>
        <?php elseif (empty($data['recent_tickets'])): ?>
        <p class="wo-empty"><?=$icon('inbox')?><?=isset($data['recent_tickets']) ? $ui('Henüz destek talebi yok.','No support tickets yet.') : $t('unknown')?></p>
        <?php else: foreach ($data['recent_tickets'] as $ticket): ?>
        <a class="wo-event" href="<?=$href(['tab'=>'support','ticket_number'=>$ticket['ticket_number']])?>#wd-thread">
            <span><?=$e(ClientView::text($ticket['subject']??'','#'.$ticket['ticket_number']))?></span><?=$badge($ticket['status']??'')?>
        </a>
        <?php endforeach;endif ?>
    </section>
<?php endif ?>
    <section class="wo-sheet">
        <div class="wo-heading"><h3><?=$icon('alerts')?><?=$t('news')?></h3></div>
        <?php if ($deferred): ?>
        <div data-activity="news" data-empty="<?=$ui('Yeni duyuru yok.','No announcements yet.')?>" aria-live="polite"
            <?php if ($support): ?>data-link="<?=$href(['tab'=>'support','news_id'=>'__id__'])?>#wd-news"<?php endif ?>>
            <p class="wo-empty"><?=$ui('Duyurular yükleniyor…','Loading announcements…')?></p>
        </div>
        <?php elseif (empty($data['news'])): ?><p class="wo-empty"><?=$icon('inbox')?><?=$data['news']===null?$t('unknown'):$ui('Yeni duyuru yok.','No announcements yet.')?></p>
        <?php else: foreach (array_slice($data['news'],0,5) as $notice): ?>
            <?php $readable=$support && !empty($notice['id']); ?>
            <<?=$readable?'a':'div'?> class="wo-event" <?=$readable?'href="'.$href(['tab'=>'support','news_id'=>$notice['id']]).'#wd-news"':''?>>
                <span><?=$e($notice['title'])?></span><time><?=$e($day($notice['date']))?></time>
            </<?=$readable?'a':'div'?>>
        <?php endforeach;endif ?>
    </section>
</div>
</div>
