<?php defined('CORE_FOLDER') or exit; ?>
<div class="wls-console">
    <div class="wls-buttons">
        <?php $button('create',$labels['connect']); ?>
        <button type="button" data-close disabled><?= $t('close') ?></button>
        <span role="status" data-state></span>
    </div>
    <div class="wls-buttons" data-console-actions hidden>
        <button type="button" data-cad><bdi dir="ltr">Ctrl + Alt + Del</bdi></button>
        <button type="button" data-type aria-expanded="false"><?= $icon('keyboard').$t('typeText') ?></button>
        <button type="button" data-scale aria-pressed="true"><?= $icon('scale').$t('scale') ?></button>
        <button type="button" data-fullscreen aria-pressed="false"><?= $icon('fullscreen').$t('fullscreen') ?></button>
    </div>
    <div class="wls-line" data-type-panel hidden>
        <label><?= $t('typeHint') ?><input data-text type="password" dir="ltr" maxlength="512" required autocomplete="off" autocapitalize="none" spellcheck="false"></label>
        <button type="button" class="btn-primary" data-send><?= $t('send') ?></button>
        <button type="button" data-clear-text><?= $t('cancel') ?></button>
    </div>
    <div data-viewport hidden data-rfb="<?= $h(View::$init->get_resources_url('assets/plugins/novnc/core/rfb.js')) ?>"
        data-loading="<?= $t('loading') ?>" data-connected="<?= $t('connected') ?>" data-reconnect="<?= $t('reconnect') ?>"
        data-lost="<?= $t('consoleLost') ?>"></div>
</div>
