<?php
defined('CORE_FOLDER') or exit;
require __DIR__.'/_theme.php';
require __DIR__.'/_icons.php';
$poolLabels=require __DIR__.'/../../lang/pool/'.$locale.'.php';
$pt=static fn(string $key)=>$h($poolLabels[$key]);
$review=!empty($data['review']);
$pending=!empty($data['pending']) || $review;
$manage=!empty($data['manage']);
$write=$manage && !$pending && !empty($data['revision']);
$vms=$data['vms'] ?? [];
$poll=$pending;
foreach ($vms as $vm) {
    if (in_array($vm['status']??'',['creating','rebooting','pending'],true) ||
        (!empty($vm['locked']) && ($vm['status']??'')==='running')) $poll=true;
}
if ($review) $poll=false;
$free=$capacity=[];
foreach (['cpu','mem','disk','ips'] as $key) {
    $capacity[$key]=max(0,(int)($data['total'][$key] ?? 0));
    $free[$key]=max(0,min($capacity[$key],(int)($data['limit'][$key] ?? 0)));
}
$images=array_values(array_filter($data['templates'] ?? [],static fn($image)=>
    (string)($image['id'] ?? '')!=='' && max(10,(int)($image['size_gb'] ?? 0))<=$free['disk']));
$reason=match(true) {
    !$free['ips']=>'no_ip',
    !$free['cpu'] || $free['mem']<1024 || $free['disk']<10=>'no_space',
    !empty($data['create_restricted'])=>'no_permission',
    !$images=>'no_image',
    default=>'',
};
$create=$write && !empty($data['can_create']) && !$reason;
$memory=static fn(int $mb)=>$mb%1024===0 ? intdiv($mb,1024).' GB' : $mb.' MB';
?>
<style><?php readfile(__DIR__.'/../../assets/tools.css'); readfile(__DIR__.'/../../assets/pool.css'); ?></style>
<section class="wls-tools wls-pool" data-wls-pool <?= $attributes ?>
    data-target="<?= (int)$data['target'] ?>" data-revision="<?= $h($data['revision'] ?? '') ?>"
    data-confirm="<?= $t('confirm') ?> #<?= (int)$data['target'] ?>" data-poll="<?= (int)$poll ?>">
    <header class="wls-header">
        <div class="wls-top">
            <div><div class="wls-title"><h2><?= $pt('title') ?></h2></div>
                <?php if ($show('identity')): ?><div class="wls-meta"><bdi>#<?= (int)$data['target'] ?></bdi><?php if (!empty($brand['title'])): ?><bdi><?= $h($brand['title']) ?></bdi><?php endif; ?></div><?php endif; ?>
            </div>
            <div class="wls-utility">
                <button type="button" data-refresh aria-label="<?= $t('refresh') ?>"><?= $icon('refresh') ?><span><?= $t('refresh') ?></span></button>
                <?php if (!$theme && $show('appearance')): ?><button type="button" data-switch aria-label="<?= $t('appearance') ?>"><?= $icon('theme') ?></button><?php endif; ?>
            </div>
        </div>
    </header>
    <?php $banners(); ?>
    <?php $poolReview=true; require __DIR__.'/_review.php'; ?>
    <?php if ($poll): ?>
        <div class="alert alert-warning wls-notice" data-poll-stopped hidden>
            <span role="status"><?= $t('poolPaused') ?></span>
            <button type="button" class="wls-soft" data-poll-retry><?= $t('refresh') ?></button>
        </div>
    <?php endif ?>
    <?php if ($pending && !$review): ?><p class="alert alert-warning wls-notice" role="status"><?= $icon('activity-log').$t('pending') ?></p>
    <?php elseif (!$manage): ?><p class="alert alert-info wls-notice" role="status"><?= $icon('info').$t('readonly') ?></p><?php endif; ?>
    <?php if ($show('history') && $manage && !empty($data['activity'])): ?>
        <details class="wls-surface" data-pool-history>
            <summary><?= $icon('activity-log').$t('activity-log') ?></summary>
            <?php foreach ($data['activity'] as $entry):
                $target=$show('identity') && is_string($entry['target'] ?? null)?trim($entry['target']):'';
                $state=in_array($entry['status'],['pending','success','failed','unknown','reviewed'],true)?$entry['status']:'unavailable'; ?>
                <div class="wls-line wls-event">
                    <time dir="ltr" datetime="<?= gmdate('c',(int)$entry['at']) ?>"><?= gmdate('Y-m-d H:i',(int)$entry['at']) ?> UTC</time>
                    <span><?= $t($entry['action']==='create'?'create':'delete') ?><?php if ($target!=='' && !ctype_digit($target)): ?>
                        · <bdi data-activity-target dir="ltr"><?= $h($target) ?></bdi><?php endif; ?></span>
                    <strong data-outcome="<?= $state ?>"><?= $t($state) ?></strong>
                </div>
            <?php endforeach; ?>
        </details>
    <?php endif; ?>
    <?php if ($show('usage')): ?>
    <section class="wls-surface pool-capacity">
        <h3><?= $pt('available') ?></h3>
        <div class="pool-resources">
        <?php foreach (['cpu'=>['cpu','vCPU'],'mem'=>['ram',$t('ram')],'disk'=>['disk',$t('disk')],'ips'=>['network-config','IPv4']] as $key=>[$glyph,$label]):
            $count=$free[$key]; $max=$capacity[$key]; $unit=$key==='disk'?' GB':'';
            if ($key==='mem') {
                $unit=' MB';
                if ($count%1024===0 && $max%1024===0) { $count=intdiv($count,1024); $max=intdiv($max,1024); $unit=' GB'; }
            }
        ?>
            <div class="pool-metric" data-empty="<?= (int)($count===0) ?>">
                <span><?= $icon($glyph).$label ?></span>
                <bdi dir="ltr"><strong><?= $count ?></strong> / <?= $max.$unit ?></bdi>
                <progress aria-label="<?= $label.' · '.$pt('available') ?>" value="<?= $count ?>" max="<?= max(1,$max) ?>"></progress>
            </div>
        <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
    <section class="wls-surface pool-list">
        <div class="pool-toolbar">
            <h3><?= $pt('machines') ?> <span>(<?= count($vms) ?>)</span></h3>
            <?php if ($create && $vms): ?><button type="button" class="btn-primary" data-open-create aria-expanded="false">
                <svg class="wls-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10 3v14M3 10h14"/></svg><?= $pt('create') ?>
            </button><?php endif; ?>
        </div>
        <?php if (!$vms): ?><p class="pool-note"><?= $pt('empty') ?></p><?php endif; ?>
        <?php if ($write && $reason): ?><p class="alert alert-warning pool-limit wls-notice" role="status"><?= $icon('info').$pt($reason) ?></p><?php endif; ?>
        <?php if ($create): $minDisk=max(10,(int)$images[0]['size_gb']); ?>
        <form method="dialog" data-pool-form="create" <?= $vms?'hidden':'' ?>>
            <div class="pool-fields">
                <label><?= $pt('hostname') ?><input name="hostname" dir="ltr" required maxlength="128" autocapitalize="none" autocomplete="off" spellcheck="false"
                    pattern="(?:[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?" placeholder="web01.example.com"></label>
                <label><?= $t('os') ?><select required name="template">
                    <?php foreach ($images as $image): ?><option value="<?= $h($image['id']) ?>" data-min-disk="<?= max(10,(int)$image['size_gb']) ?>"><?= $h($image['name']) ?></option><?php endforeach; ?>
                </select></label>
            </div>
            <div class="pool-fields pool-sizes">
                <label>vCPU<input name="cpu" type="number" min="1" max="<?= $free['cpu'] ?>" value="1" required></label>
                <label><?= $t('ram') ?> (MB)<input name="memory" type="number" aria-describedby="wls-pool-memory-help" min="1024" step="1024" max="<?= intdiv($free['mem'],1024)*1024 ?>" value="1024" required>
                    <small id="wls-pool-memory-help"><?= $pt('memory_step') ?> <bdi dir="ltr">1024 MB = 1 GB</bdi></small></label>
                <label><?= $t('disk') ?> (GB)<input name="disk" type="number" min="<?= $minDisk ?>" max="<?= $free['disk'] ?>" value="<?= $minDisk ?>" required></label>
            </div>
            <div class="pool-end"><span><?= $icon('network-config').$pt('ip_rule') ?></span>
                <div><?php if ($vms): ?><button type="button" data-cancel><?= $pt('cancel') ?></button><?php endif; ?>
                <button type="submit" class="btn-primary"><?= $pt('create') ?></button></div>
            </div>
        </form>
        <?php endif; ?>
        <?php foreach ($vms as $vm):
            $status=strtolower((string)$vm['status']);
            $ready=empty($vm['locked']) && (($status==='running' && !empty($vm['ready'])) || ($status==='stopped' && !empty($vm['built'])));
            $state=match (true) {
                in_array($status,['creating','paused','suspended','pending','rebooting'],true)=>$status,
                !empty($vm['locked'])=>'locked',
                $ready=>$status,
                default=>'unavailable',
            };
            $delete=$write && !empty($data['can_delete']) && $ready && $status==='stopped' && trim($vm['label'])!=='';
            $ownerAccess=$show('access') && $write && ($data['can_credentials'] ?? false)===true && $ready && $status==='running';
            $credentials=$ownerAccess && !empty($vm['has_password']);
        ?>
        <article class="pool-machine">
            <div class="pool-row">
                <div class="pool-identity">
                    <div><strong><bdi><?= $h($vm['label']) ?></bdi></strong><span class="pool-state" data-state="<?= $state ?>"><?= $pt($state) ?></span></div>
                    <?php if ($show('addresses') && !empty($vm['ip'])): ?>
                        <div class="pool-ip"><bdi dir="ltr"><?= $ipText($vm['ip']) ?></bdi><?php $copy($vm['ip'],'IP'); ?></div>
                    <?php endif; ?>
                    <?php if ($ownerAccess && !$credentials): ?>
                        <small><?= $pt('no_password') ?></small>
                        <?php if (empty($data['can_reset_password'])): ?><small data-service-help><?= $pt('contact_support') ?></small><?php endif; ?>
                    <?php endif; ?>
                </div>
                <div class="pool-specs"><?php if ($show('specs')): ?><bdi dir="ltr"><?= (int)$vm['cpu'] ?> vCPU</bdi><bdi><?= $icon('ram').$memory((int)$vm['memory']) ?></bdi><bdi><?= $icon('disk').(int)$vm['disk'] ?> GB</bdi><?php endif; ?></div>
                <div class="pool-buttons">
                    <?php if ($ready): ?><button type="button" class="wls-soft" data-pool-vm="<?= $h($vm['id']) ?>" aria-label="<?= $pt($manage?'manage':'view').' · '.$h($vm['label']) ?>"><?= $pt($manage?'manage':'view') ?></button><?php endif; ?>
                    <?php if ($ownerAccess && !$credentials && !empty($data['can_reset_password'])): ?>
                        <button type="button" data-pool-password="<?= $h($vm['id']) ?>" aria-label="<?= $t('reset-password').' · '.$h($vm['label']) ?>"><?= $icon('reset-password').$t('reset-password') ?></button>
                    <?php endif; ?>
                    <?php if ($credentials): ?><button type="button" data-credentials="<?= $h($vm['id']) ?>" title="<?= $pt('credentials') ?>" aria-label="<?= $pt('credentials').' · '.$h($vm['label']) ?>"><?= $icon('reset-password').$pt('credentials') ?></button><?php endif; ?>
                    <?php if ($delete): ?><button type="button" class="btn-outline-danger" data-delete-vm="<?= $h($vm['id']) ?>" aria-label="<?= $t('delete').' · '.$h($vm['label']) ?>" aria-expanded="false"><?= $t('delete') ?></button><?php endif; ?>
                </div>
            </div>
            <?php if ($credentials): ?>
            <div class="pool-access" hidden>
                <div><?= $pt('username') ?><bdi dir="ltr" data-user></bdi></div>
                <div><?= $pt('password') ?><bdi dir="ltr" data-secret></bdi></div>
                <div class="pool-end"><span><?= $pt('expiry') ?></span><button type="button" data-hide><?= $pt('hide') ?></button></div>
            </div>
            <?php endif; ?>
            <?php if ($delete): ?>
            <form method="dialog" data-pool-form="delete" hidden>
                <strong><?= $pt('delete_warning') ?></strong>
                <label><?= $pt('type_label') ?> <bdi><?= $h($vm['label']) ?></bdi>
                    <input type="text" name="delete_label" required dir="ltr" autocapitalize="none" autocomplete="off" spellcheck="false" data-mismatch="<?= $pt('mismatch') ?>"></label>
                <div class="pool-buttons"><button type="button" data-cancel><?= $pt('cancel') ?></button>
                    <button type="submit" class="btn-outline-danger" disabled><?= $t('delete') ?></button></div>
            </form>
            <?php endif; ?>
        </article>
        <?php endforeach; ?>
    </section>
    <?php require __DIR__.'/_feedback.php'; ?>
</section>
<script>(() => {
<?php readfile(__DIR__.'/../../assets/tools.shared.js'); readfile(__DIR__.'/../../assets/pool.js'); ?>
})();</script>
