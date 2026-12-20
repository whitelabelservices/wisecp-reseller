<?php
defined('CORE_FOLDER') or exit;
$disks=$data['disks'] ?? [];
foreach ($disks as $disk): ?>
    <div class="wls-line wls-device">
        <strong><?= $icon('disk') ?> <bdi dir="ltr"><?= $h($disk['device']) ?></bdi></strong>
        <span><?= $disk['boot']?$t('boot'):'' ?></span>
        <bdi dir="ltr"><?= $h(strtoupper($disk['format'])) ?></bdi>
        <strong dir="ltr"><?= $disk['size']>0?$h($disk['size']).' GB':'—' ?></strong>
    </div>
<?php endforeach; if (!$disks) echo $empty; ?>
