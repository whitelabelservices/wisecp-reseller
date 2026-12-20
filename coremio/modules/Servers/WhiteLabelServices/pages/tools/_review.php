<?php defined('CORE_FOLDER') or exit; ?>
<div class="alert alert-warning wls-notice wls-review" data-review role="alert" tabindex="-1" <?= empty($data['review'])?'hidden':'' ?>>
    <?= $icon('warning') ?>
    <div>
        <strong><?= $t('unknownHint') ?></strong>
        <?php if ($show('history') && $poolReview && $manage): ?>
            <button type="button" data-view-history><?= $icon('activity-log').$t('activity-log') ?></button>
        <?php elseif ($show('history') && !$poolReview && $tool!=='activity-log' && isset($routes['activity-log'])): ?>
            <?php $route('activity-log'); ?>
        <?php endif; ?>
    </div>
</div>
