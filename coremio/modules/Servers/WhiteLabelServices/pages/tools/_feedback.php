<?php defined('CORE_FOLDER') or exit; ?>
<div class="wls-feedback">
<div class="wls-toast" data-notice hidden>
    <span role="status" data-announcement aria-atomic="true"></span>
    <button type="button" data-dismiss-notice aria-label="<?= $t('hide') ?>">×</button>
</div>
<div class="wls-toast" role="status" data-request-status data-load-failed="<?= $t('viewFailed') ?>" data-load-timeout="<?= $t('viewTimeout') ?>" data-receipt-error="<?= $t('receiptViewFailed') ?>" hidden>
    <span data-view-label><?= $t('waitingForReply') ?></span>
    <button type="button" data-abort-view hidden><?= $t('cancelView') ?></button>
</div>
</div>
<dialog class="wls-confirm" aria-labelledby="wls-confirm-title" aria-describedby="wls-confirm-body">
    <h3 id="wls-confirm-title"></h3>
    <div id="wls-confirm-body">
        <p data-confirm-service></p>
        <bdi data-confirm-detail></bdi>
        <p class="alert alert-warning" data-confirm-risk hidden></p>
    </div>
    <div class="wls-buttons">
        <button type="button" data-dismiss-confirm autofocus><?= $t('cancel') ?></button>
        <button type="button" data-approve></button>
    </div>
</dialog>
