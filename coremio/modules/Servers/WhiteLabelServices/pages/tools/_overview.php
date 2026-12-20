<?php
defined('CORE_FOLDER') or exit;
$resources=$summary['resource_allocation'] ?? [];
$gauges=$summary['gauges'] ?? [];
$cpu=$resources['cpu_cores']['value'] ?? null;
$ram=$gauges['ram']['total'] ?? null;
$disk=$resources['disk_space']['total'] ?? $gauges['disk']['total'] ?? null;
$specs=array_filter(['cpu'=>is_numeric($cpu)?$cpu.' vCPU':null,
    'ram'=>is_numeric($ram) ? round($ram/1024,2).' GB' : ($resources['ram']['value'] ?? null),
    'disk'=>is_numeric($disk)?$disk.' GB':null]);
$addressRows=array_filter(['IPv4'=>$resources['ipv4']['value'] ?? '','IPv6'=>$resources['ipv6']['value'] ?? '']);
$accessRows=array_filter(['FQDN'=>$show('identity')?$hostname:'','IP'=>$show('addresses')?($info['ip_address']['value'] ?? ''):'']);
if ($show('identity') && $show('addresses')) $accessRows+=array_intersect_key($data['connection']??[],['SSH'=>true,'RDP'=>true]);
$usage=array_filter($gauges,static fn($row)=>is_numeric($row['used'] ?? null));
$sample=$data['telemetry'] ?? [];
$sampled=(int)($sample['sampled_at'] ?? 0);
$duration=static function(int $seconds) use ($t): string {
    $days=intdiv($seconds,86400);
    return ($days?'<bdi>'.$days.' '.$t('dayUnit').'</bdi> ':'').'<bdi dir="ltr">'.gmdate('H:i:s',$seconds%86400).'</bdi>';
};
$traffic=static function(int $bytes): string {
    $units=['B','KiB','MiB','GiB','TiB','PiB','EiB'];
    $index=0;
    while ($bytes>=1024 && $index<count($units)-1) { $bytes/=1024; ++$index; }
    return round($bytes,2).' '.$units[$index];
};
?>
<?php if ($show('specs') && $specs): ?><div class="wls-grid wls-specs">
    <?php foreach ($specs as $key=>$value): ?>
        <div class="wls-surface wls-spec"><span class="wls-symbol <?= $key ?>"><?= $icon($key) ?></span>
            <div><strong><bdi dir="ltr"><?= $h($value) ?></bdi></strong><small class="wls-full"><?= $t($key) ?></small>
                <small class="wls-short"><?= $key==='disk'?$t('shortDisk'):strtoupper($key) ?></small></div>
        </div>
    <?php endforeach; ?>
</div><?php endif; ?>
<?php if ($show('addresses') && $addressRows): ?>
<div class="wls-grid">
    <?php foreach ($addressRows as $title=>$ip): ?>
    <div class="wls-surface wls-stat"><div><small><?= $title ?></small><bdi dir="ltr"><?= $ipText($ip) ?></bdi></div><?php $copy($ip,$title); ?></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
<?php if ($show('os') && !empty($info['os']['value'])): ?>
<div class="wls-surface wls-os">
    <span class="wls-symbol"><?= $icon('os') ?></span>
    <div><small><?= $t('os') ?></small><strong><bdi><?= $h($info['os']['value']) ?></bdi></strong></div>
    <?php $route('reinstall-os','wls-soft'); ?>
</div>
<?php endif; ?>
<?php if ($show('usage') && ($usage || $sampled>0)): ?>
<div class="wls-surface wls-usage">
    <div class="wls-heading"><?= $icon('graphs') ?><h3><?= $t('usage') ?></h3><?php $route('graphs','wls-soft'); ?></div>
    <?php if ($usage): ?><div class="wls-meters">
    <?php foreach ($usage as $key=>$row):
        $label=$labels[match($key){'cpu'=>'cpuUsage','bandwidth'=>'transfer',default=>$key}] ?? $labels['usage'];
        $limited=is_numeric($row['total'] ?? null) && $row['total']>0;
        $percent=$limited?round(100*$row['used']/$row['total']):0; ?>
        <div data-load="<?= $percent>=90?'high':($percent>=75?'medium':'normal') ?>">
            <span><?= $h($label) ?><bdi dir="ltr"><?= $h($row['used'].($limited && $key!=='cpu'?' / '.$row['total']:'').' '.$row['unit']) ?></bdi></span>
            <?php if ($limited): ?><progress aria-label="<?= $h($label) ?>" value="<?= min($row['used'],$row['total']) ?>" max="<?= $row['total'] ?>"></progress><?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div><?php endif; ?>
    <?php if ($sampled>0): ?>
    <dl class="wls-telemetry" data-telemetry>
        <div><dt><?= $t('lastRead') ?></dt>
            <dd><time dir="ltr" datetime="<?= gmdate('c',$sampled) ?>"><?= gmdate('Y-m-d H:i:s',$sampled) ?> UTC</time></dd></div>
        <?php if (isset($sample['uptime']) && $sample['uptime']>=0): ?>
            <div><dt><?= $t('uptime') ?></dt><dd><?= $duration((int)$sample['uptime']) ?></dd></div>
        <?php endif; ?>
        <?php foreach (['in_bytes'=>'netin','out_bytes'=>'netout'] as $field=>$key):
            if (!$show('network') || !isset($sample[$field]) || $sample[$field]<0) continue; ?>
            <div><dt><?= $t($key) ?></dt><dd><bdi dir="ltr"><?= $traffic((int)$sample[$field]) ?></bdi></dd></div>
        <?php endforeach; ?>
    </dl>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php if ($show('access') && $accessRows): ?>
<div class="wls-terminal">
    <div class="wls-heading"><?= $icon('vnc-console') ?><h3><?= $t('access') ?></h3><?php $route('vnc-console','wls-soft'); ?></div>
    <div class="wls-grid">
        <?php foreach ($accessRows as $title=>$value): ?>
        <div class="wls-stat"><div><small><?= $title ?></small><bdi dir="ltr"><?= $ipText($value) ?></bdi></div><?php $copy($value,$title); ?></div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
