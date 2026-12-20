<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$renewDate=static function(?string $value) use ($language,$e,$t) {
    $date=AdminReport::date($value);
    if ($date===null) return $t('renew_unknown');
    return $e($language==='tr'?implode('.',array_reverse(explode('-',$date))):$date);
};
$renewEstimate=static function(?string $estimate) use ($amountText,$t,$e) {
    if (!$estimate || !preg_match('/^(\d+\.\d{2}) ([A-Z]{3})$/D',$estimate,$parts)) return $t('renew_unknown');
    return $e($amountText($parts[1]).' '.$parts[2]);
};
?>
<section class="wa-panel wf-renewals wc-queue">
    <h3><?=$icon('renewals')?><?=$t('renew_queue')?></h3>
    <?php if (!$data['renewals']): ?>
        <div class="wc-clear"><?=$icon('check')?><div>
            <strong><?=$ui('İnceleme bekleyen yenileme yok','No renewals waiting for review')?></strong>
            <p><?=$ui('Ödeme alındığında hizmet dönemi, vade ve WLS tutarı burada karşılaştırılır.','After payment, compare the service term, expiry date and WLS amount here.')?></p>
        </div><a class="wc-shortcut" href="<?=$href(['tab'=>'finance'])?>#wd-invoices"><?=$ui('Faturaları gör','View invoices')?><?=$icon('arrow-right')?></a></div>
    <?php else: ?>
    <p class="wa-muted wf-hint"><?=$icon('info')?><?=$t('renew_hint')?></p>
    <?php foreach ($data['renewals'] as $row): ?>
    <article class="wa-payment" data-reason="<?=$e($row['reason'])?>">
        <header class="wa-heading">
            <h4><?=$icon('services')?>
                <?php if ($row['service_id']): ?>
                    <a href="<?=$record('services',$row['local_id'])?>"><?=$t('local_id')?> #<?=(int)$row['local_id']?></a>
                    <?=$icon('link')?><span><?=$t('service_id')?> #<?=(int)$row['service_id']?></span>
                <?php else: ?><?=$t('local_id')?> #<?=(int)$row['local_id']?><?php endif ?>
            </h4>
            <?php if ($row['local_invoice']): ?>
                <a href="<?=$record('invoices',$row['local_invoice'])?>"><?=$icon('file-text')?><?=$t('local_invoice')?> #<?=(int)$row['local_invoice']?><?=$icon('arrow-right')?></a>
            <?php else: ?><span class="wa-muted"><?=$t('local_invoice')?> · <?=$t('renew_unknown')?></span><?php endif ?>
        </header>
        <dl class="wa-bill-facts">
            <?php foreach (['renew_paid'=>'paid_term','renew_term'=>'term','renew_remote'=>'remote_term'] as $name=>$key): ?>
            <div><dt><?=$t($name)?></dt><dd><?=$term($row[$key])?></dd></div>
            <?php endforeach ?>
            <div><dt><?=$t('renew_target')?></dt><dd><?=$renewDate($row['target']?date('Y-m-d',$row['target']):null)?></dd></div>
            <div><dt><?=$t('due')?></dt><dd><?=$renewDate($row['due'])?></dd></div>
            <div><dt><?=$t('renew_estimate')?></dt><dd><?=$renewEstimate($row['estimate'])?></dd></div>
        </dl>
        <div class="wf-decision">
            <p class="wf-hint <?=$row['can_renew']?'wf-ready':'wa-warning'?>">
                <?=$icon($row['can_renew']?'check':'alert')?>
                <span><?=$t($row['reason'])?>
                </span>
            </p>
            <?php if (!$row['can_renew']): ?>
            <details class="wa-reason-detail"><summary><?=$ui('Teknik ayrıntı','Technical detail')?></summary>
                <code class="wa-reason"><?=$e(strtoupper($row['reason']))?></code>
            </details>
            <?php endif ?>
            <?php if ($row['can_renew']) {
                $start(array_intersect_key($row,array_flip(['local_id','service_id','target','revision'])));
                $end('renew'); ?>
                <a class="wls-btn wls-btn-primary" data-recheck-renewal hidden href="<?=$href(['tab'=>'renewals','renew_page'=>$data['page']??1])?>">
                    <?=$icon('renewals')?><?=$ui('Güncel bilgileri getir','Refresh renewal details')?>
                </a>
            <?php
            } elseif ($row['reason']==='renew_term_mismatch') { ?>
                <a href="<?=$href(['tab'=>'upgrades'])?>"><?=$t('upgrades')?><?=$icon('arrow-right')?></a>
            <?php } elseif (in_array($row['reason'],['renew_receipt','renew_tracking'],true)) { ?>
                <a href="<?=$href(['tab'=>'finance'])?>"><?=$t('invoices')?><?=$icon('arrow-right')?></a>
            <?php } ?>
        </div>
    </article>
    <?php endforeach; $pagination('renew_page'); endif ?>
</section>
