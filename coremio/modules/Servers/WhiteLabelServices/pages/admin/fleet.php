<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$workflow=static function(string $kind) use ($e,$t,$href,$fleet,$icon,$offPageText,$ui) {
    $action='fleet-'.$kind;
    $power=$kind==='power';
    $guarded=in_array($kind,['unbind','cancel'],true);
    ?>
    <form method="post" class="wf-form" data-fleet="<?=$kind?>">
        <?php if ($kind==='unbind'): ?>
            <div class="wf-fields">
                <label><?=$t('fleet_unbind_select')?>
                    <select name="local_id" required>
                        <option value="">—</option>
                        <?php foreach ($fleet['unbind'] as $id=>$entry): ?>
                            <option value="<?=(int)$id?>" data-remote="<?=(int)$entry['service_id']?>"><?=$e($entry['label'])?></option>
                        <?php endforeach ?>
                    </select>
                </label>
            </div>
        <?php elseif ($kind==='cancel'): ?>
            <div class="wf-fields">
                <label><?=$t('service_id')?>
                    <select name="service_id" required>
                        <option value="">—</option>
                        <?php foreach ($fleet['cancel'] as $sid=>$label): ?><option value="<?=(int)$sid?>"><?=$e($label)?></option><?php endforeach ?>
                    </select>
                </label>
            </div>
        <?php elseif (!$power): ?>
            <?php require __DIR__.'/import.php'; ?>
        <?php endif ?>
        <div class="wa-tools">
            <button type="submit" class="wls-btn wls-btn-secondary" value="<?=$action?>-preview" data-fleet-preview disabled><?=$icon('search')?><?=$t($action.'-preview')?></button>
            <?php if ($power): ?>
                <span class="wa-muted" data-fleet-selected></span>
                <span data-fleet-other hidden><?=$offPageText?> <b></b></span>
            <?php endif ?>
        </div>
        <div data-fleet-items></div>
        <div data-fleet-confirm hidden>
            <p class="wa-muted wf-hint"><?=$icon('clock')?><?=$t('fleet_expiry')?></p>
            <?php if ($guarded): ?>
                <label class="wf-verify"><?=$t('fleet_verify_'.$kind)?>
                    <input name="verify_id" inputmode="numeric" autocomplete="off" pattern="[1-9][0-9]*" maxlength="18">
                </label>
            <?php endif ?>
            <?php if ($power): ?>
                <p data-fleet-stop class="wf-hint" hidden><?=$icon('alert')?><?=$ui(
                    'Zorla kapatılacak makinelerde kaydedilmemiş veriler kaybolabilir.',
                    'Unsaved data may be lost on virtual machines marked for a forced stop.')?></p>
            <?php endif ?>
            <button type="submit" value="<?=$action?>" class="wls-btn wls-btn-primary" data-fleet-apply disabled><?=$icon($guarded?'alert':'check')?><?=$t($action)?></button>
        </div>
        <output aria-live="polite" tabindex="-1"></output>
        <a href="<?=$href(['tab'=>'services'])?>" data-fleet-refresh hidden><?=$t('fleet_refresh')?></a>
    </form>
    <?php
};
?>
<?php if ($canPower): ?>
<section class="wa-panel wf-panel" id="wf-power">
    <h3><?=$icon('bolt')?><?=$t('fleet_power_title')?></h3>
    <?php $note('fleet_power_help');$workflow('power'); ?>
</section>
<?php endif ?>
<?php if (!empty($fleet['sources'])): ?>
<section class="wa-panel wf-panel" id="wf-import">
    <h3><?=$icon('download')?><?=$t('fleet_import_title')?></h3>
        <?php if (empty($fleet['canLookup'])): ?>
            <p><?=$ui('Müşteri seçmek için WISECP müşteri görüntüleme izni gerekir.','The WISECP client viewing permission is required to select a customer.')?></p>
        <?php else: ?>
            <p class="wi-about"><?=$ui('Etkin hizmeti bir WISECP müşterisine aktarın. Yeni sipariş, fatura veya ödeme oluşturulmaz. Hoş geldiniz e-postası gönderilmez.','Assign an active service to a WISECP client. No new order, invoice, payment or welcome email is generated.')?></p>
            <?php $workflow('import'); ?>
        <?php endif ?>
</section>
<?php endif ?>

<?php foreach (['unbind','cancel'] as $kind): if (empty($fleet[$kind])) continue; ?>
<section class="wa-panel wf-panel" id="wf-<?=$kind?>">
    <details>
        <summary><?=$icon($kind==='cancel'?'x-circle':'unlink')?><?=$t('fleet_'.$kind.'_title')?></summary>
        <?php $note('fleet_'.$kind.'_help');$workflow($kind); ?>
    </details>
</section>
<?php endforeach ?>
<?php if (!empty($fleet['requests'])): ?>
<section class="wa-panel wf-panel" data-fleet-requests>
    <div class="wa-heading">
        <h3><?=$icon('clock')?><?=$t('fleet_cancel_requests')?></h3>
        <?php $fleetPages('wf-requests','fleet_cancel_requests'); ?>
    </div>
    <div class="wa-scroll" id="wf-requests" role="region" tabindex="0" aria-label="<?=$t('fleet_cancel_requests')?>">
        <table class="pricing-table wa-responsive">
            <thead><tr><?php foreach (['service_id','due','staff','date','status'] as $key): ?><th scope="col"><?=$t($key)?></th><?php endforeach ?></tr></thead>
            <tbody>
            <?php foreach ($fleet['requests'] as $request): $sent=$request['status']==='requested'; ?>
                <tr>
                    <td data-label="<?=$t('service_id')?>">#<?=(int)$request['service_id']?></td>
                    <td data-label="<?=$t('due')?>"><?=$e($request['due'])?></td>
                    <td data-label="<?=$t('staff')?>">#<?=(int)$request['staff']?></td>
                    <td data-label="<?=$t('date')?>"><?=$e(date('Y-m-d H:i',(int)$request['time']))?></td>
                    <td data-label="<?=$t('status')?>"><span class="wa-badge" data-tone="<?=$sent?'good':'warn'?>"><?=$icon($sent?'check':'alert')?><?=$t($sent?'fleet_request_sent':'fleet_request_review')?></span></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    </div>
    <?php $fleetPages('wf-requests','fleet_cancel_requests',true); ?>
</section>
<?php endif ?>
