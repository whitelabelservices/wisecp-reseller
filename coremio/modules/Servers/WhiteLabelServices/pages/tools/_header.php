<?php
defined('CORE_FOLDER') or exit;
require __DIR__.'/_icons.php';
$routes=['dashboard'=>$labels['overview']];
foreach ($tools ?? [] as $group) {
    foreach ($group['tools'] ?? [] as $item) {
        $slug=$item['_key'] ?? '';
        if (!empty($item['supported']) && isset($labels[$slug])) $routes[$slug]=$labels[$slug];
    }
}
$info=$summary['server_info'] ?? [];
$status=$info['status']['raw'] ?? '';
$network=['network-config','additional-ips','ipv6-management','reverse-dns','bandwidth-usage'];
$groups=[
    'compute'=>['dashboard','graphs','disks','snapshots','server-backups','backup-schedules','firewall-rules'],
    'infrastructure'=>array_merge($show('network')?$network:[],['reinstall-os','hostname-change','reset-password'],$show('history')?['activity-log']:[]),
];
$console=$show('access') && isset($routes['vnc-console']);
$power=$show('power')?array_intersect(['start-server','restart-server','stop-server','poweroff-server','reset-server'],array_keys($routes)):[];
$route=static function(string $slug,string $class='') use ($tool,$routes,$h,$icon,$pending,$labels) {
    if (!isset($routes[$slug])) return;
    $title=$h($routes[$slug]);
    $short=$labels['quick-'.$slug] ?? null;
    $caption=$short?'<span class="wls-full">'.$title.'</span><span class="wls-short">'.$h($short).'</span>':'<span>'.$title.'</span>';
    $disabled=$pending && ($slug==='vnc-console' || str_ends_with($slug,'-server'));
    echo '<button type="button" class="'.$class.'" data-route="'.$slug.'" title="'.$title.'" aria-label="'.$title.'"'
        .($tool===$slug?' aria-current="page"':'').($disabled?' disabled':'').'>'.$icon($slug).$caption.'</button>';
};
$title=($brand['title'] ?? '') ?: '#'.(int)$data['target'];
?>
<nav class="wls-nav" aria-label="<?= $t('menu') ?>">
    <div class="wls-nav-top"><strong><?= $show('identity')?$h($title):$t('menu') ?></strong>
        <button type="button" class="wls-small" data-collapse aria-label="<?= $t('menu') ?>" aria-expanded="true"><?= $icon('menu') ?></button>
    </div>
    <?php foreach ($groups as $group=>$slugs): if (!array_intersect($slugs,array_keys($routes))) continue; ?>
    <div class="wls-nav-group"><strong><?= $t($group) ?></strong>
    <?php foreach ($slugs as $slug) $route($slug,'wls-tab'); ?>
    </div>
    <?php endforeach; ?>
    <label class="wls-picker"><?= $icon('menu') ?><span class="wls-sr"><?= $t('menu') ?></span>
        <select data-navigate>
        <?php foreach ($groups as $group=>$slugs): if (!array_intersect($slugs,array_keys($routes))) continue; ?>
            <optgroup label="<?= $t($group) ?>">
            <?php foreach ($slugs as $slug): if (!isset($routes[$slug])) continue; ?>
                <option value="<?= $slug ?>" <?= $tool===$slug?'selected':'' ?>><?= $h($routes[$slug]) ?></option>
            <?php endforeach; ?>
            </optgroup>
        <?php endforeach; ?>
        <?php if (!in_array($tool,array_merge(...array_values($groups)),true)): ?>
            <option value="" selected disabled><?= $h($tool_label) ?></option>
        <?php endif; ?>
        </select>
    </label>
</nav>
<header class="wls-header">
    <div class="wls-top">
        <div>
            <div class="wls-title">
                <h2><bdi><?= $show('identity')?$h($hostname ?: $title):$t('overview') ?></bdi></h2>
                <?php if ($show('identity') && isset($routes['hostname-change'])): ?>
                    <button type="button" class="wls-small" data-route="hostname-change" aria-label="<?= $h($routes['hostname-change']) ?>"><?= $icon('hostname-change') ?></button>
                <?php endif; if ($status): ?>
                    <span class="wls-status" data-status="<?= $h($status) ?>"><?= $h(in_array($status,['running','stopped','suspended'],true)?$labels[$status]:$labels['unavailable']) ?></span>
                <?php endif; ?>
            </div>
            <div class="wls-meta">
                <?php if ($show('identity') && ($hostname || !empty($brand['title']))): ?><bdi>#<?= (int)$data['target'] ?></bdi><?php endif; ?>
                <?php foreach (['location'=>'location','ip_address'=>'addresses','os'=>'os','virtualization'=>'specs'] as $key=>$component):
                    if (!$show($component) || empty($info[$key]['value'])) continue; ?>
                    <span><?= $icon($key==='virtualization'?'cpu':$key) ?><bdi><?= $key==='ip_address'?$ipText($info[$key]['value']):$h($info[$key]['value']) ?></bdi></span>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="wls-utility">
            <?php if (!empty($data['vm_id'])): ?>
                <button type="button" data-pool-return><?= $icon('dashboard').$t('pool') ?></button>
            <?php endif; ?>
            <button type="button" data-refresh aria-label="<?= $t('refresh') ?>"><?= $icon('refresh') ?><span><?= $t('refresh') ?></span></button>
            <?php if (!$theme && $show('appearance')): ?><button type="button" data-switch aria-label="<?= $t('appearance') ?>"><?= $icon('theme') ?></button><?php endif; ?>
        </div>
    </div>
    <?php if ($console || $power): ?>
        <div class="wls-actions">
            <?php if ($console) $route('vnc-console','wls-power'); ?>
            <?php if ($power): ?>
                <button type="button" class="wls-power" data-power-toggle aria-expanded="false" aria-controls="wls-power-<?= (int)$data['target'] ?>" <?= $pending?'disabled':'' ?>>
                    <?= $icon('stop-server').$t('powerMenu').$icon('chevron') ?>
                </button>
                <div role="group" data-power-list id="wls-power-<?= (int)$data['target'] ?>" aria-label="<?= $t('powerMenu') ?>">
                    <?php foreach ($power as $slug) $route($slug,'wls-power'); ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</header>
