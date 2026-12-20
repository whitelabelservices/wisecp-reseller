<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$heading('queue');
if (!$data['reviews']) { $note('no_reviews'); return; }
?>
<section class="wa-panel wa-reviews" id="wa-reviews">
    <p class="wa-muted"><?=$t('review_help')?></p>
    <?php foreach ($data['reviews'] as $review):
        $link=['tab'=>AdminHistory::destination($review)];
        if ($review['invoice_id'] && $review['tab']==='finance') $link['invoice']=$review['invoice_id'];
    ?>
    <article>
        <div>
            <strong><?=$t($review['type'])?></strong>
            <div class="wa-muted"><?=$e($review['time'])?>
            <?php if ($review['local_id']): ?> · <?=$t('local_id')?> #<?=(int)$review['local_id']?><?php endif ?>
            <?php if ($review['invoice_id']): ?> · <?=$t('invoice_id')?> #<?=(int)$review['invoice_id']?><?php endif ?>
            </div>
        </div>
        <a href="<?=$href($link)?>"><?=$t($link['tab'])?></a>
        <?php if ($this->allowed('system')): ?>
        <details><summary><?=$t('review-ack')?></summary>
            <?php $start(['ref'=>$review['ref']]); $end('review-ack'); ?>
        </details>
        <?php endif ?>
    </article>
    <?php endforeach ?>
</section>
