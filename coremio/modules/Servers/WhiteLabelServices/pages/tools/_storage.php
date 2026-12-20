<?php
defined('CORE_FOLDER') or exit;
if ($tool==='backup-schedules'):
    $sc=$data['schedule'];
    $days=$sc['days'] ?: ['mon'];
    $hours=array_map(static fn($n)=>sprintf('%02d:00',$n),range(0,23));
    $zones=timezone_identifiers_list();
?>
    <fieldset class="wls-line wls-schedule" <?= !$canEdit?'disabled':'' ?>>
        <label class="wls-check"><input type="checkbox" name="enabled" value="1" <?= $sc['enabled']?'checked':'' ?>><?= $t('enable') ?></label>
        <fieldset class="wls-week" data-choose-day="<?= $t('selectDay') ?>">
            <legend><?= $t('days') ?></legend>
            <?php foreach (['mon','tue','wed','thu','fri','sat','sun'] as $day): ?>
                <label class="wls-check"><input type="checkbox" data-day value="<?= $day ?>" <?= in_array($day,$days,true)?'checked':'' ?>><?= $t($day) ?></label>
            <?php endforeach; ?>
        </fieldset>
        <div class="wls-time" data-hours-differ="<?= $t('hoursDiffer') ?>">
            <?php $select('start',$labels['start'],$hours,$sc['start']); $select('end',$labels['end'],$hours,$sc['end']);
            $select('timezone',$labels['timezone'],array_combine($zones,$zones),in_array($sc['timezone'],$zones,true)?$sc['timezone']:'UTC'); ?>
        </div>
        <?php $button('edit'); ?>
    </fieldset>
    <?php if (!$available('edit')): ?><p class="wls-empty"><?= $t('readonly') ?></p><?php endif; ?>
<?php else:
    $poolQuota=array_key_exists('pool_used',$data);
    $used=$poolQuota?$data['pool_used']:count($items);
    $quota=max(0,(int)$data['quota']);
    $full=$used!==null && $used>=$quota;
    $extended=!empty($data['extended']);
    $canFree=$available('delete') && !$pending && !$busy && array_filter($items,
        static fn($row)=>empty($row['protected']) && ($row['deletable']??true));
?>
    <div class="wls-quota">
        <div><?= $t('quota').($poolQuota?' · '.$t('pool'):'') ?> <bdi dir="ltr"><?= $used===null?'—':(int)$used ?> / <?= $quota ?></bdi></div>
        <?php if ($used!==null && $quota>0): ?><progress aria-label="<?= $t('quota') ?>" value="<?= min($quota,(int)$used) ?>" max="<?= $quota ?>"></progress><?php endif; ?>
    </div>
    <?php if ($used===null || $full): ?>
        <div role="status" class="alert alert-warning wls-quota-notice">
            <span><?= $t($used===null?'quotaUnknown':($quota && $canFree?'quotaFull':'quotaLimit')) ?></span>
            <?php if ($full && !$pending && (int)($data['upgrade_addon']??0)>0): ?>
                <button type="button" hidden data-upgrade-addon="<?= (int)$data['upgrade_addon'] ?>"><?= $t('upgradeQuota') ?></button>
            <?php endif; ?>
        </div>
    <?php elseif ($available('create') && !$busy && !$pending): ?>
        <div class="wls-line wls-storage">
            <label><?= $t('name') ?><input name="name" required pattern="(?!current$)[A-Za-z][A-Za-z0-9_\-]{1,38}" minlength="2" maxlength="39"
                placeholder="<?= $tool==='snapshots'?'snapshot-01':'backup-01' ?>" dir="ltr" spellcheck="false" autocapitalize="none"
                class="form-control" title="<?= $t('nameHint') ?>" aria-describedby="wls-name-help"></label>
            <?php if ($extended && $tool==='server-backups'):
                $select('mode',$labels['backupMode'],['snapshot'=>$labels['snapshot'],'suspend'=>$labels['suspend'],'stop'=>$labels['stop']],'snapshot');
            elseif ($extended): ?>
                <label><?= $t('description') ?><input name="description" maxlength="200" class="form-control" dir="auto"></label>
                <?php if (!empty($data['memory_supported'])): ?>
                    <label class="wls-check"><input type="checkbox" name="memory" value="1"><?= $t('includeMemory') ?></label>
                <?php endif; ?>
            <?php endif; ?>
            <?php $button('create'); ?>
            <small id="wls-name-help"><?= $t('nameHint') ?></small>
        </div>
    <?php endif; ?>
    <?php if ($items && !empty($data['restore_requires_stop']) && !$available('restore')): ?>
        <p class="wls-stop-hint" data-stop-hint><?= $icon('info') ?><span><?= $t('stopHint') ?></span></p>
    <?php endif; ?>
    <?php foreach ($items as $row): ?>
        <div class="wls-line wls-artifact">
            <div><strong><bdi data-detail><?= $h($row['name']) ?></bdi></strong>
                <?php if (!empty($row['protected'])): ?><span class="wls-protected" data-protected><?= $icon('reset-password').$t('protected') ?></span><?php endif; ?>
                <?php if ($tool==='snapshots'): ?>
                    <?php if (!empty($row['is_current_parent'])): ?><span class="wls-protected" data-snapshot-current><?= $t('snapshotCurrent') ?></span><?php endif; ?>
                    <?php if (!empty($row['vmstate'])): ?><span class="wls-protected" data-snapshot-ram><?= $t('snapshotRam') ?></span><?php endif; ?>
                    <?php if (!empty($row['description'])): ?><small dir="auto" data-snapshot-note><?= $h($row['description']) ?></small><?php endif; ?>
                <?php endif; ?>
                <?php if (!empty($row['time'])): ?><time dir="ltr" datetime="<?= gmdate('c',(int)$row['time']) ?>"><?= gmdate('Y-m-d H:i',(int)$row['time']) ?> UTC</time><?php endif; ?>
                <?php if (isset($row['size']) && is_numeric($row['size'])): ?><small dir="ltr"><?= $row['size']>=1073741824?round($row['size']/1073741824,2).' GiB':round($row['size']/1048576,2).' MiB' ?></small><?php endif; ?>
            </div>
            <?php if (!empty($row['busy'])) echo $t('pending');
            else {
                $subject=$row['name'].(!empty($row['time'])?' · '.gmdate('Y-m-d H:i',(int)$row['time']).' UTC':'');
                $button('restore','',['artifact'=>$row['id']],true,'restoreRisk',$subject);
                if (empty($row['protected']) && ($row['deletable']??true)) $button('delete','',['artifact'=>$row['id']],true,'deleteRisk',$subject);
            } ?>
        </div>
    <?php endforeach; if (!$items && !$full && $used!==null) echo $empty; ?>
<?php endif; ?>
