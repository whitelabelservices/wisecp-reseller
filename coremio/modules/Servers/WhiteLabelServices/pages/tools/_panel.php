<?php
defined('CORE_FOLDER') or exit;
require __DIR__.'/_theme.php';
if (!empty($error) || empty($data['target'])) {
    echo '<div class="alert alert-danger" lang="'.$locale.'" dir="'.($locale==='ar'?'rtl':'ltr').'" role="alert">'.$t('denied').'</div>';
    return;
}
$items=$data['items'] ?? [];
$pending=!empty($data['pending']) || !empty($data['review']) || !empty($data['locked']);
$busy=in_array($tool,['snapshots','server-backups'],true) && in_array(true,array_column($items,'busy'),true);
$hostname=trim((string)($data['hostname'] ?? ''));
if ($hostname===(string)($data['vm_id'] ?? '') || ctype_digit($hostname)) $hostname='';
$tool_label=$labels[$tool] ?? $labels['overview'];
$available=static fn($action)=>in_array($action,$data['actions'] ?? [],true);
$button=static function($action,$label='',array $extra=[],bool $danger=false,string $warning='',string $subject='') use ($h,$t,$available,$pending,$busy) {
    if (!$available($action)) return;
    $caption=$label!==''?$h($label):$t($action);
    echo '<button class="btn btn-sm '.($danger?'btn-outline-danger':'btn-primary').'" type="button" data-command="'.$h($action)
        .'" data-values="'.$h(json_encode((object)$extra,JSON_INVALID_UTF8_SUBSTITUTE)).'"'
        .($subject!==''?' aria-label="'.$caption.' · '.$h($subject).'"':'')
        .($warning!==''?' data-risk="'.$t($warning).'"':'').($pending || $busy?' disabled':'').'>'
        .$caption.'</button>';
};
$select=static function($name,$label,$options,$selected='',bool $disabled=false) use ($h) {
    echo '<label>'.$h($label).'<select required class="form-select" name="'.$h($name).'"'.($disabled?' disabled':'').'>';
    foreach ($options as $key=>$value) echo '<option value="'.$h($key).'"'.((string)$key===(string)$selected?' selected':'').'>'.$h($value).'</option>';
    echo '</select></label>';
};
$empty='<p class="wls-empty">'.$t('empty').'</p>';
$canEdit=$available('edit') && !$pending;
?>
<style><?php readfile(__DIR__.'/../../assets/tools.css'); ?></style>
<section class="wls-tools" <?= $attributes ?> data-wls-tool="<?= $h($tool) ?>" data-target="<?= (int)$data['target'] ?>"
    data-vm-id="<?= $h($data['vm_id'] ?? '') ?>" data-revision="<?= $h($data['revision'] ?? '') ?>"
    data-confirm="<?= $t('confirm').' #'.(int)$data['target'].($show('identity') && $hostname?' · '.$h($hostname):'') ?>"
    data-pending="<?= ($pending || $busy) && empty($data['review'])?'1':'0' ?>">
<div class="wls-shell">
<?php require __DIR__.'/_header.php'; ?>
<div class="wls-main">
<?php $banners(); ?>
<?php $poolReview=false; require __DIR__.'/_review.php'; ?>
<?php if (($pending || $busy) && empty($data['review'])): ?><p class="alert alert-warning wls-notice" role="status"><?= $icon('activity-log').$t('pending') ?></p><?php endif; ?>
<?php
$watch=$data['power_watch'] ?? [];
if ($show('power') && !$pending && $status!=='' && $tool==='dashboard' && $watch):
    $age=(int)$watch['age'];
    $observed=!empty($watch['observed']);
    $timedOut=!$observed && $age>=120;
    $hint=$observed?'powerObserved':($age>=120?'powerTimeout':'powerChecking');
    ?>
    <div class="alert <?= $timedOut?'alert-warning':'alert-info' ?> wls-notice wls-follow" data-power-watch data-power-age="<?= $age ?>"
        data-timeout="<?= $t('powerTimeout') ?>" <?= $observed?'data-power-observed':'' ?>>
        <?= $icon('activity-log') ?>
        <div><strong><?= $t($watch['tool']) ?> · <span data-power-title data-expired="<?= $t('powerUnconfirmed') ?>"><?= $t($timedOut?'powerUnconfirmed':'accepted') ?></span></strong>
            <p data-power-message role="status"><?= $t($hint) ?></p>
            <?php if (!$observed): ?>
            <div data-power-check <?= $timedOut?'':'hidden' ?>>
                <?php if (!empty($watch['sampled_at'])): ?>
                <small><?= $t('powerLastRead') ?> <bdi data-last-check="<?= (int)$watch['sampled_at'] ?>"></bdi></small>
                <?php endif; ?>
                <?php if ($show('history') && isset($routes['activity-log'])) $route('activity-log','wls-soft');
                      if ($console) $route('vnc-console','wls-soft');
                      if (isset($routes['dashboard'])) $route('dashboard','wls-soft'); ?>
            </div>
            <?php endif; ?>
        </div>
        <?php if (!$observed && $age<120): ?><bdi dir="ltr" role="timer" data-power-elapsed><?= gmdate('i:s',$age) ?></bdi><?php endif; ?>
    </div>
<?php elseif ($show('power') && !$pending && !$busy && $status==='stopped' && !empty($data['restore_stopped']) && isset($routes['start-server'])): ?>
    <div class="alert alert-info wls-notice wls-follow" data-restore-start>
        <?= $icon('info') ?><div><?= $t('restoreStopped') ?></div><?php $route('start-server','wls-soft'); ?>
    </div>
<?php endif; ?>
<?php if ($tool==='dashboard'): require __DIR__.'/_overview.php'; else: ?>
<section class="wls-surface wls-page">
    <div class="wls-heading"><span class="wls-symbol"><?= $icon($tool) ?></span><h3 tabindex="-1"><?= $h($tool_label) ?></h3></div>
    <?php if (str_ends_with($tool,'-server')):
        $risk=match ($tool) {
            'stop-server'=>'shutdownRisk','restart-server'=>'restartRisk',
            'poweroff-server'=>'powerOffRisk','reset-server'=>'hardResetRisk',
            'start-server'=>'',default=>'risk',
        }; ?>
        <?php if ($risk!==''): ?><p class="alert alert-warning"><?= $t($risk) ?></p><?php endif; ?>
        <div class="wls-line"><?php $button('execute',$tool_label,[],$risk!=='',$risk); ?></div>
    <?php elseif ($tool==='reinstall-os'): ?>
        <?php if ($data['templates']): ?>
            <p class="alert alert-warning"><?= $t('danger') ?></p>
            <div class="wls-line">
                <?php
                // Derive families from the public OS captions, keeping the opaque form values unchanged.
                $families=[];
                foreach ($data['templates'] as $ref=>$image) {
                    $family=preg_replace('/\s+(?:\d.*|LTS|Standard|Datacenter|Desktop|Server|Pro|Home|Core|Minimal|Enterprise|R2|Cloud)$/i','',$image);
                    if (preg_match('/^Windows\b/i',$family)) $family='Windows';
                    $key=strtolower($family);
                    $families[$key]['name'] ??= $family;
                    $families[$key]['images'][$ref]=$image;
                }
                ksort($families,SORT_NATURAL|SORT_FLAG_CASE);
                ?>
                <label><?= $t('os') ?><select required class="form-select" name="os_template" <?= $pending || !$available('create')?'disabled':'' ?>>
                    <option value="" selected><?= $t('chooseOS') ?></option>
                    <?php foreach ($families as $family): ?>
                        <optgroup label="<?= $h($family['name']) ?>">
                            <?php foreach ($family['images'] as $ref=>$image): ?>
                                <option value="<?= $h($ref) ?>"><?= $h($image) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select></label>
                <?php $button('create',$tool_label,[],true,'danger'); ?>
            </div>
        <?php else: echo $empty; endif; ?>
    <?php elseif ($tool==='reset-password'): ?>
        <div class="wls-line">
            <label><?= $t('password') ?><input type="password" name="password" dir="ltr" class="form-control" required aria-describedby="wls-password-help"
                autocomplete="new-password" data-size-hint="<?= $t('passwordSize') ?>" <?= $pending || !$available('reset')?'disabled':'' ?>></label>
            <button type="button" data-reveal data-show="<?= $t('show') ?>" data-hide="<?= $t('hide') ?>" aria-pressed="false" <?= $pending?'disabled':'' ?>><?= $t('show') ?></button>
            <?php $button('reset',$tool_label); ?>
            <small id="wls-password-help"><span><?= $t('passwordSize') ?></span>
                <bdi dir="ltr"><span data-password-bytes>0</span> / 128</bdi>
            </small>
        </div>
    <?php elseif ($tool==='hostname-change' || $tool==='reverse-dns'): ?>
        <?php if ($tool==='reverse-dns'): ?><p data-ptr-cache><?= $t('ptr_cache') ?></p><?php endif; ?>
        <?php foreach ($tool==='hostname-change' ? [''=>$hostname] : $items as $ip=>$name): ?>
        <div class="wls-line">
            <label><bdi dir="ltr"><?= $ipText($ip ?: 'FQDN') ?></bdi>
                <input class="form-control" name="hostname" dir="ltr" spellcheck="false" autocapitalize="none" placeholder="server.example.com"
                    pattern="(?:[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?\.?"
                    required value="<?= $h($name) ?>" maxlength="253" <?= !$canEdit?'disabled':'' ?>></label>
            <?php if ($ip) $copy($ip,'IP'); $button('edit','',$ip ? ['ip'=>$ip] : [],false,'',(string)$ip); ?>
        </div>
        <?php endforeach; if (!$items && $tool==='reverse-dns') echo $empty; ?>
    <?php elseif (in_array($tool,['server-backups','snapshots','backup-schedules'],true)): require __DIR__.'/_storage.php'; ?>
    <?php elseif ($tool==='disks'): require __DIR__.'/_disks.php'; ?>
    <?php elseif (in_array($tool,['additional-ips','ipv6-management','network-config','firewall-rules'],true)): require __DIR__.'/_network.php'; ?>
    <?php elseif (in_array($tool,['graphs','bandwidth-usage'],true)): require __DIR__.'/_graphs.php'; ?>
    <?php elseif ($tool==='activity-log'): ?>
        <?php foreach (array_diff(array_unique($data['news'] ?? []),array_column($brand['banners'] ?? [],'text')) as $notice): ?><p class="alert alert-info" dir="auto"><?= $h($notice) ?></p><?php endforeach; ?>
        <?php foreach ($items as $item):
            $state=in_array($item['status'],['pending','success','failed','unknown','accepted','reviewed'],true)?$item['status']:'unavailable'; ?>
            <div class="wls-line wls-event">
                <time dir="ltr" datetime="<?= gmdate('c',(int)$item['at']) ?>"><?= gmdate('Y-m-d H:i',(int)$item['at']) ?> UTC</time>
                <span><?= $h($labels[$item['tool']] ?? $labels['activity-log']) ?>
                    <?php if (!in_array($item['action'],['execute','reset'],true) && isset($labels[$item['action']])): ?> · <?= $t($item['action']) ?><?php endif; ?>
                </span>
                <strong data-outcome="<?= $state ?>"><?= $t($state) ?></strong>
            </div>
        <?php endforeach; if (!$items) echo $empty; ?>
    <?php elseif ($tool==='vnc-console'): require __DIR__.'/_console.php'; ?>
    <?php else: echo $empty; endif; ?>
</section>
<?php endif; ?>
</div>
</div>
<?php require __DIR__.'/_feedback.php'; ?>
</section>
<script>(() => {
<?php readfile(__DIR__.'/../../assets/tools.shared.js'); readfile(__DIR__.'/../../assets/tools.js'); ?>
})();</script>
