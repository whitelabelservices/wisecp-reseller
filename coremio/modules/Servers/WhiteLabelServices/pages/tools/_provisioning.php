<?php
defined('CORE_FOLDER') or exit;
require __DIR__.'/_theme.php';
require __DIR__.'/_icons.php';
?>
<style><?php readfile(__DIR__.'/../../assets/tools.css'); ?></style>
<section class="wls-tools" data-wls-tool="provisioning" <?= $attributes ?>>
    <?php $banners(); ?>
    <header class="wls-header">
        <div class="wls-top">
            <div>
                <div class="wls-title" role="status">
                    <h2><?= $t('preparing') ?></h2>
                    <span class="wls-status" data-status="creating"><?= $t('installing') ?></span>
                </div>
                <?php if ($show('identity')): ?><div class="wls-meta"><bdi>#<?= (int)$data['target'] ?></bdi>
                    <?php if (!empty($brand['title'])): ?><bdi><?= $h($brand['title']) ?></bdi><?php endif; ?>
                </div><?php endif; ?>
            </div>
            <button type="button" data-refresh><?= $icon('refresh') ?><?= $t('refresh') ?></button>
        </div>
        <div class="wls-actions"><p><?= $t('setup_hint') ?></p></div>
    </header>
</section>
<script>
(() => {
    const root = document.querySelector('[data-wls-tool="provisioning"]:not([data-mounted])');
    if (!root) return;
    root.dataset.mounted = '1';
    const refresh = () => {
        clearInterval(timer);
        if (typeof reload_module_content === 'function') reload_module_content('dashboard');
        else location.reload();
    };
    const timer = setInterval(() => {
        if (!root.isConnected) clearInterval(timer);
        else if (!document.hidden && root.getClientRects().length) refresh();
    }, 30000);
    root.querySelector('[data-refresh]').addEventListener('click', refresh);
})();
</script>
