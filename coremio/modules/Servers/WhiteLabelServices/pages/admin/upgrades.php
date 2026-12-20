<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$filters=$data['filters'];
parse_str((string)parse_url($url,PHP_URL_QUERY),$route);
$route=['tab'=>'upgrades','server'=>$server,'wls_lang'=>$language]+array_diff_key($route,array_flip(['change_q','change_state','change_page']));
$statesOnPage=array_count_values(array_column($data['changes'],'state'));
$changeIcons=['pending'=>'clock','review'=>'alert','completed'=>'check','failed'=>'x-circle','cancelled'=>'x-circle','archived'=>'folder'];
?>
<section class="wa-panel wf-list wf-changes">
    <div class="wa-heading">
        <h3><?=$icon('upgrades')?><?=$t('change_list')?> <span class="wf-count"><?=(int)$data['total']?></span></h3>
        <?php if ($statesOnPage): ?>
        <div class="wf-page-states">
            <span><?=$language==='tr'?'Bu sayfada':'On this page'?></span>
            <?php foreach ($statesOnPage as $state=>$amount): ?>
                <span data-state="<?=$e($state)?>"><?=$icon($changeIcons[$state])?><?=$statusLabel($state)?> <strong><?=$amount?></strong></span>
            <?php endforeach ?>
        </div>
        <?php endif ?>
    </div>
    <form class="wa-tools wa-change-search" data-change-search method="get" action="<?=$e(explode('?',$url,2)[0])?>" role="search" aria-label="<?=$t('change_list')?>">
        <?php foreach ($route as $name=>$value): if (!is_scalar($value)) continue; ?>
            <input type="hidden" name="<?=$e($name)?>" value="<?=$e($value)?>">
        <?php endforeach ?>
        <label class="wf-search"><?=$icon('search')?>
            <input type="search" name="change_q" maxlength="80" aria-label="<?=$t('change_search')?>" placeholder="<?=$t('change_search')?>" value="<?=$e($filters['change_q'] ?? '')?>">
        </label>
        <select name="change_state" aria-label="<?=$t('status')?>">
            <option value=""><?=$t('all_states')?></option>
            <?php foreach (AdminChanges::STATES as $state): ?>
                <option value="<?=$e($state)?>" <?=($filters['change_state'] ?? '')===$state?'selected':''?>><?=$statusLabel($state)?></option>
            <?php endforeach ?>
        </select>
        <button type="submit" class="wls-btn wls-btn-primary"><?=$t('change_find')?></button>
        <?php if ($filters): ?><a href="<?=$href([])?>"><?=$icon('close')?><?=$t('change_clear')?></a><?php endif ?>
    </form>
    <p class="wa-muted wf-hint"><?=$icon('info')?><?=$t('change_help')?></p>
    <?php if (!$data['changes']): ?>
        <p class="wf-empty"><?=$icon($filters?'search':'catalog')?><?=$t($filters?'no_matches':'empty')?></p>
    <?php else: ?>
    <div class="wa-scroll wa-changes" tabindex="0" role="region" aria-label="<?=$t('change_list')?>">
        <table class="pricing-table wa-responsive">
            <thead><tr><?php foreach (['change_task','change_current','change_target','status','change_reason'] as $key): ?>
                <th scope="col"><?=$t($key)?></th><?php endforeach ?></tr></thead>
            <tbody><?php foreach ($data['changes'] as $row):
                $state=$row['state'];
                $tone=match($state) {'completed'=>'good','review'=>'warn','failed'=>'error',default=>''}; ?>
            <tr data-state="<?=$e($state)?>" data-task="<?=$e($row['kind'])?>-<?=(int)$row['change_id']?>">
                <td data-label="<?=$t('change_task')?>">
                    <strong><?=$t('change_'.$row['kind'])?> #<?=(int)$row['change_id']?></strong>
                    <?php if ($row['service_id']): ?>
                    <small><a href="<?=$record('services',$row['local_id'])?>"><?=$t('local_id')?> #<?=(int)$row['local_id']?></a></small>
                    <small><?=$t('service_id')?> #<?=(int)$row['service_id']?></small>
                    <?php endif ?>
                    <?php if ($row['local_invoice']): ?><small><a href="<?=$record('invoices',$row['local_invoice'])?>"><?=$t('local_invoice')?> #<?=(int)$row['local_invoice']?></a></small><?php endif ?>
                </td>
                <td data-label="<?=$t('change_current')?>"><strong><?=$e($row['current_product'] ?? '—')?></strong><small><?=$term($row['term'])?></small>
                    <?php if (isset($row['original_product']) && $row['original_product']!==$row['current_product']): ?>
                        <small><?=$t('change_original')?> · <?=$e($row['original_product'])?></small>
                    <?php endif ?>
                </td>
                <td data-label="<?=$t('change_target')?>" class="wf-target"><?=$icon('arrow-right')?>
                    <strong><?=$e($row['target_product'] ?? '—')?></strong><small><?=$term($row['target_term'])?></small>
                    <?php if (isset($row['resource_id'])): ?><small>#<?=$e($row['resource_id'])?> <?=$icon('arrow-right')?> <?=$e($row['target_value'])?></small><?php endif ?>
                </td>
                <td data-label="<?=$t('status')?>">
                    <span class="wa-badge" data-tone="<?=$tone?>"><?=$icon($changeIcons[$state])?><?=$statusLabel($state)?></span>
                    <?php if (isset($row['native_status'])): ?><small><?=$t('change_native_status')?> · <?=$statusLabel($row['native_status'])?></small><?php endif ?>
                </td>
                <td data-label="<?=$t('change_reason')?>">
                    <span data-change-reason><?=$t($row['observed'] ?? $row['reason'])?></span>
                    <?php if ($row['history']): ?>
                        <details><summary><?=$t('change_history')?></summary>
                        <?php foreach ($row['history'] as $key=>$stamp): ?><small><?=$t($key)?> · <time datetime="<?=date('c',$stamp)?>"><?=date('Y-m-d H:i',$stamp)?></time></small><?php endforeach ?>
                        </details>
                    <?php endif ?>
                    <?php if ($row['can_check']): ?>
                        <?php $start(array_intersect_key($row,array_flip(['kind','change_id','local_id','service_id','revision']))); ?>
                        <button class="wls-btn wls-btn-secondary" type="submit" value="change-check"><?=$icon('renewals')?><?=$t('change-check')?></button>
                        <small><?=$t('change_safety')?></small>
                        <output aria-live="polite"></output></form>
                    <?php endif ?>
                </td>
            </tr><?php endforeach ?></tbody>
        </table>
    </div>
    <?php $pagination('change_page'); endif ?>
</section>
