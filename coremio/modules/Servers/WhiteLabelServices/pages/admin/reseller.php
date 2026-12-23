<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

$resellerError=$data['error'] ?? null;
$summary=$data['summary'] ?? null;
$plansData=$data['plans'] ?? null;
$packagesData=$data['packages'] ?? null;
$servicesData=$data['services'] ?? null;
$historyData=$data['history'] ?? [];
$cacheAt=$data['cache_at'] ?? null;
$usdRate=$data['usd_rate'] ?? null;
$storeCurrency=$data['store_currency'] ?? null;
$pkgCurrency=is_string($packagesData['currency'] ?? null) ? $packagesData['currency'] : '';
$fmtPct=static fn(int $rate):string=>$language==='tr' ? '%'.$rate : $rate.'%';
$fmtDate=static function(?string $value) use ($e,$language): string {
    if ($value===null || $value==='') return '—';
    if ($language==='tr' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$p)) return $e($p[3].'.'.$p[2].'.'.$p[1]);
    return $e($value);
};
$fmtCycle=static function(string $raw) use ($e,$labels): string {
    $key=match (strtolower(trim($raw))) {
        'monthly','m'=>'reseller_term_m',
        'quarterly','q'=>'reseller_term_q',
        'semiannually','semi-annually','s'=>'reseller_term_s',
        'annually','yearly','a'=>'reseller_term_a',
        default=>'',
    };
    return $key!=='' && isset($labels[$key]) ? $e($labels[$key]) : $e($raw);
};
$fmtMoney=static function(?string $amount,?string $code) use ($e,$amountText,$language): string {
    if ($amount===null || $amount==='') return '—';
    return $e(($language==='tr' ? $amountText($amount) : number_format((float)$amount,2,'.','')).($code ? ' '.$code : ''));
};
$fmtPkgPrice=static function(?string $amount) use ($fmtMoney,$pkgCurrency,$usdRate,$storeCurrency): string {
    if ($amount===null) return '—';
    $out=$fmtMoney($amount,$pkgCurrency);
    if ($pkgCurrency==='USD' && $usdRate && $storeCurrency && $storeCurrency!=='USD'
        && function_exists('bcmul') && function_exists('bcadd')) {
        $est=bcadd(bcmul($amount,$usdRate,16),'0.005',2);
        $out.=' (~'.$fmtMoney($est,$storeCurrency).')';
    }
    return $out;
};
?>
<div class="wa-reseller">
    <section class="wa-card">
        <div class="wa-heading">
            <h3><?=$icon('reseller')?><?=$t('reseller_status_title')?></h3>
            <div class="wa-reseller-meta">
                <?php if ($cacheAt): ?>
                    <small class="wa-muted"><?=$t('reseller_cached_at')?>: <?=$e(date($language==='tr'?'d.m.Y H:i':'Y-m-d H:i',(int)$cacheAt))?></small>
                <?php endif ?>
                <?php $start(['tab'=>'reseller'],'wa-form-inline'); $end('reseller-refresh'); ?>
            </div>
        </div>

        <?php if ($resellerError): ?>
            <div class="wo-caution" role="alert"><?=$icon('alert')?><span><?=$t(isset($labels[$resellerError]) ? $resellerError : 'reseller_error')?></span></div>
        <?php elseif (!$summary): ?>
            <div class="wo-caution" role="alert"><?=$icon('alert')?><span><?=$t('reseller_error')?></span></div>
        <?php else:
            $status=$summary['status'];
            $plan=$summary['plan'];
            $app=$summary['application'];
            $next=$summary['next_plan'];
            $savings=$summary['savings'];
            $goldTopup=$summary['gold_topup'];
            $statusTone=match ($status) {
                'active'=>'good',
                'applied','on_hold'=>'warn',
                default=>'',
            };
        ?>
            <div class="wa-reseller-status">
                <span class="wa-badge" data-tone="<?=$statusTone?>"><?=$t('reseller_status_'.$status)?></span>
                <?php if ($plan): ?>
                    <strong><?=$e($plan['name'])?></strong>
                    <span class="wa-badge" data-tone="<?=$plan['discount_active']?'good':''?>"><?=$e($fmtPct((int)$plan['discount_rate']))?> <?=$t('reseller_discount')?></span>
                    <?php if ($plan['permanent']): ?>
                        <span class="wa-badge" data-tone="good"><?=$t('reseller_permanent')?></span>
                    <?php elseif ($plan['valid_until']): ?>
                        <small class="wa-muted"><?=$t('reseller_valid_until')?>: <?=$fmtDate($plan['valid_until'])?></small>
                    <?php endif ?>
                <?php endif ?>
            </div>
            <p><?=$t('reseller_status_note_'.$status)?></p>
            <?php if ($status==='refused' && !empty($app['can_apply_from'])): ?>
                <p class="wa-muted"><?=$t('reseller_can_apply_from')?>: <strong><?=$fmtDate($app['can_apply_from'])?></strong></p>
            <?php endif ?>

            <?php if ($plan && !empty($plan['downgrade'])): $dg=$plan['downgrade']; ?>
                <div class="wo-caution" role="status"><?=$icon('alert')?><span>
                    <strong><?=$t('reseller_downgrade_title')?></strong>
                    <?=$t('reseller_downgrade_note')?>
                    <?php if ($dg['date']): ?> · <strong><?=$fmtDate($dg['date'])?></strong><?php endif ?>
                    · <?=$t('reseller_downgrade_to')?>: <strong><?=$e(ucfirst($dg['to']))?></strong>
                    · <?=$t('reseller_servers_needed')?>: <strong><?=(int)$dg['servers_needed_to_keep']?></strong>
                </span></div>
            <?php endif ?>

            <dl class="wa-cards wa-reseller-cards">
                <div><dt><?=$t('reseller_counted_servers')?></dt><dd><?=(int)$summary['servers']['counted']?></dd></div>
                <?php if ($plan): ?>
                    <div><dt><?=$t('reseller_current_plan')?></dt><dd><?=$e($plan['name'].' ('.$fmtPct((int)$plan['discount_rate']).')')?></dd></div>
                    <div><dt><?=$t('reseller_earned_by')?></dt><dd><?=$t('reseller_earned_'.$plan['earned_by'])?></dd></div>
                <?php endif ?>
                <?php if ($savings): ?>
                    <div><dt><?=$t('reseller_saving_monthly')?></dt><dd><?=$fmtMoney($savings['saving_monthly'],$savings['currency'])?></dd></div>
                    <div><dt><?=$t('reseller_saving_yearly')?></dt><dd><?=$fmtMoney($savings['saving_yearly'],$savings['currency'])?></dd></div>
                <?php endif ?>
                <?php if ($goldTopup): ?>
                    <div><dt><?=$t('reseller_gold_topup')?></dt><dd><?=$fmtMoney($goldTopup['amount'],$goldTopup['currency'])?></dd></div>
                <?php endif ?>
                <div><dt><?=$t('reseller_packages_order')?></dt><dd><?=$t(!empty($summary['reseller_packages']['can_order'])?'yes':'no')?></dd></div>
            </dl>

            <?php if ($next): ?>
                <div class="wa-reseller-progress">
                    <div class="wa-reseller-progress-head">
                        <strong><?=$t('reseller_next_plan')?>: <?=$e($next['name'].' ('.$fmtPct((int)$next['discount_rate']).')')?></strong>
                        <small class="wa-muted"><?=$e(str_replace(['{count}','{pct}'],[(string)(int)$next['servers_needed'],$fmtPct((int)$next['progress_percent'])],$labels['reseller_progress_label']))?></small>
                    </div>
                    <progress max="100" value="<?=(int)$next['progress_percent']?>" aria-label="<?=$e($labels['reseller_next_plan'].': '.$next['name'].' '.$fmtPct((int)$next['progress_percent']))?>"><?=(int)$next['progress_percent']?>%</progress>
                </div>
            <?php endif ?>

            <?php if (!empty($app['can_apply'])): ?>
                <hr class="wa-reseller-divider">
                <h4><?=$t('reseller_apply_title')?></h4>
                <p class="wa-muted"><?=$t('reseller_apply_note')?></p>
                <?php $start(['tab'=>'reseller'],'wa-reseller-form'); ?>
                    <label><?=$t('reseller_about')?>
                        <textarea name="about" data-reseller-about rows="4" minlength="10" maxlength="1000" required placeholder="<?=$t('reseller_about_placeholder')?>"></textarea>
                        <span class="wa-reseller-about-foot">
                            <small class="wa-muted"><?=$t('reseller_about_hint')?></small>
                            <small class="wa-muted" data-char-count>0 / 1000</small>
                        </span>
                    </label>
                    <div class="wa-reseller-form-row">
                        <label><?=$t('reseller_site')?>
                            <input name="site" type="text" inputmode="url" maxlength="190" placeholder="https://example.com">
                        </label>
                        <button class="wls-btn wls-btn-primary" type="submit" value="reseller-apply"><?=$t('reseller-apply')?></button>
                    </div>
                    <div class="wa-reseller-form-foot">
                        <small class="wa-muted"><?=$t('reseller_panel_fixed')?>: <strong>WISECP</strong></small>
                        <output aria-live="polite"></output>
                    </div>
                </form>
            <?php endif ?>
        <?php endif ?>
    </section>

    <?php if (!$resellerError && $summary && $summary['status']!=='unavailable'): ?>
        <?php if (!empty($data['plans_error'])): ?>
        <section class="wa-card">
            <h3><?=$t('reseller_plans_title')?></h3>
            <p class="wa-warning" role="alert"><?=$t('reseller_sub_error')?></p>
        </section>
        <?php elseif ($plansData && !empty($plansData['plans'])): ?>
        <section class="wa-card">
            <div class="wa-heading">
                <h3><?=$t('reseller_plans_title')?></h3>
                <small class="wa-muted"><?=$t('reseller_grace_days')?>: <strong><?=(int)$plansData['grace_days']?></strong></small>
            </div>
            <div class="wa-scroll" tabindex="0" role="region" aria-label="<?=$t('reseller_plans_title')?>">
                <table class="pricing-table wa-responsive">
                    <thead><tr>
                        <th scope="col"><?=$t('reseller_plan')?></th>
                        <th scope="col"><?=$t('reseller_discount')?></th>
                        <th scope="col"><?=$t('reseller_server_range')?></th>
                        <th scope="col"><?=$t('reseller_gold_topup')?></th>
                        <th scope="col"><?=$t('reseller_benefits')?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($plansData['plans'] as $row):
                        $range=$row['servers_to']!==null ? $row['servers_from'].'–'.$row['servers_to'] : $row['servers_from'].'+'; ?>
                        <tr>
                            <td data-label="<?=$t('reseller_plan')?>">
                                <strong><?=$e($row['name'])?></strong>
                                <?php if (!empty($row['current'])): ?><span class="wa-badge" data-tone="good"><?=$t('reseller_current')?></span><?php endif ?>
                            </td>
                            <td data-label="<?=$t('reseller_discount')?>"><?=$e($fmtPct((int)$row['discount_rate']))?></td>
                            <td data-label="<?=$t('reseller_server_range')?>"><?=$e($range)?></td>
                            <td data-label="<?=$t('reseller_gold_topup')?>"><?=$row['topup'] ? $fmtMoney($row['topup']['amount'],$row['topup']['currency']) : '—'?></td>
                            <td data-label="<?=$t('reseller_benefits')?>"><?=$e($row['benefits'] ? implode(' · ',$row['benefits']) : '—')?></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif ?>

        <section class="wa-card">
            <div class="wa-heading">
                <h3><?=$t('reseller_packages_title')?> <span class="wa-badge" data-tone="warn">#<?=Reseller::CATEGORY_ID?></span></h3>
                <?php if ($this->allowed('catalog') && !empty($data['has_cat77'])): ?>
                    <a class="wls-btn wls-btn-secondary" href="<?=$href(['tab'=>'catalog','category'=>Reseller::CATEGORY_ID])?>#wa-import">
                        <?=$icon('download')?><?=$t('reseller_open_cat77_import')?>
                    </a>
                <?php endif ?>
            </div>
            <div class="wo-caution" role="status"><?=$icon('info')?><span><strong><?=$t('reseller_exclusive_badge')?> (#<?=Reseller::CATEGORY_ID?>):</strong> <?=$t('reseller_cat77_notice')?></span></div>
            <?php if (!empty($data['packages_error'])): ?>
                <p class="wa-warning" role="alert"><?=$t('reseller_sub_error')?></p>
            <?php elseif (!$packagesData || empty($packagesData['packages'])): ?>
                <p class="wa-muted"><?=$t('reseller_packages_empty')?></p>
            <?php else: ?>
                <?php if (!empty($packagesData['incomplete'])): ?>
                    <p class="wa-warning" role="status"><?=$t('reseller_truncated')?></p>
                <?php endif ?>
                <div class="wa-scroll" tabindex="0" role="region" aria-label="<?=$t('reseller_packages_title')?>">
                    <table class="pricing-table wa-responsive">
                        <thead><tr>
                            <th scope="col"><?=$t('product')?></th>
                            <th scope="col"><?=$t('location')?></th>
                            <th scope="col"><?=$t('specs')?></th>
                            <th scope="col"><?=$t('reseller_term_m')?></th>
                            <th scope="col"><?=$t('reseller_term_q')?></th>
                            <th scope="col"><?=$t('reseller_term_s')?></th>
                            <th scope="col"><?=$t('reseller_term_a')?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($packagesData['packages'] as $pkg): ?>
                            <tr>
                                <td data-label="<?=$t('product')?>"><strong><?=$e($pkg['name'])?></strong><br><small class="wa-muted">#<?=(int)$pkg['product_id']?> · <?=$t('category')?> #<?=(int)$pkg['category_id']?></small></td>
                                <td data-label="<?=$t('location')?>"><?=$e(strtoupper($pkg['location']).($pkg['city']?' · '.$pkg['city']:''))?></td>
                                <td data-label="<?=$t('specs')?>"><?=(int)$pkg['cpu']?> vCPU · <?=(int)$pkg['ram_gb']?> GB · <?=(int)$pkg['disk_gb']?> GB · <?=(int)$pkg['traffic_tb']?> TB<?=$pkg['port']?' · '.$e($pkg['port']):''?></td>
                                <td data-label="<?=$t('reseller_term_m')?>"><?=$fmtPkgPrice($pkg['prices']['monthly']['price'] ?? null)?></td>
                                <td data-label="<?=$t('reseller_term_q')?>"><?=$fmtPkgPrice($pkg['prices']['quarterly']['price'] ?? null)?></td>
                                <td data-label="<?=$t('reseller_term_s')?>"><?=$fmtPkgPrice($pkg['prices']['semiannually']['price'] ?? null)?></td>
                                <td data-label="<?=$t('reseller_term_a')?>"><?=$fmtPkgPrice($pkg['prices']['annually']['price'] ?? null)?></td>
                            </tr>
                        <?php endforeach ?>
                        </tbody>
                    </table>
                </div>
            <?php endif ?>
        </section>

        <?php if (!empty($data['services_error'])): ?>
        <section class="wa-card">
            <h3><?=$t('reseller_services_title')?></h3>
            <p class="wa-warning" role="alert"><?=$t('reseller_sub_error')?></p>
        </section>
        <?php elseif ($servicesData): ?>
        <section class="wa-card">
            <div class="wa-heading">
                <h3><?=$t('reseller_services_title')?></h3>
                <small class="wa-muted"><?=$t('reseller_counted_servers')?>: <strong><?=(int)$servicesData['counted']?> / <?=(int)$servicesData['total']?></strong></small>
            </div>
            <?php if (!empty($servicesData['truncated'])): ?>
                <p class="wa-warning" role="status"><?=$t('reseller_truncated')?></p>
            <?php endif ?>
            <?php if (empty($servicesData['services'])): ?>
                <p class="wa-muted"><?=$t('empty')?></p>
            <?php else: ?>
                <div class="wa-scroll" tabindex="0" role="region" aria-label="<?=$t('reseller_services_title')?>">
                    <table class="pricing-table wa-responsive">
                        <thead><tr>
                            <th scope="col"><?=$t('service_id')?></th>
                            <th scope="col"><?=$t('product')?></th>
                            <th scope="col"><?=$t('hostname')?></th>
                            <th scope="col"><?=$t('status')?></th>
                            <th scope="col"><?=$t('reseller_cycle')?></th>
                            <th scope="col"><?=$t('amount')?></th>
                            <th scope="col"><?=$t('reseller_counts')?></th>
                            <th scope="col"><?=$t('reseller_discount')?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($servicesData['services'] as $svc): ?>
                            <tr>
                                <td data-label="<?=$t('service_id')?>">#<?=(int)$svc['id']?></td>
                                <td data-label="<?=$t('product')?>">
                                    <?=$e($svc['product'])?>
                                    <?php if (!empty($svc['reseller_exclusive'])): ?>
                                        <span class="wa-badge" data-tone="warn"><?=$t('reseller_exclusive_short')?></span>
                                    <?php endif ?>
                                </td>
                                <td data-label="<?=$t('hostname')?>"><?=$e($svc['hostname'])?></td>
                                <td data-label="<?=$t('status')?>"><?=$statusLabel($svc['status'])?></td>
                                <td data-label="<?=$t('reseller_cycle')?>"><?=$fmtCycle($svc['billing_cycle'])?></td>
                                <td data-label="<?=$t('amount')?>"><?=$fmtMoney($svc['amount'],$servicesData['currency'])?></td>
                                <td data-label="<?=$t('reseller_counts')?>"><?=$t($svc['counts_towards_plan']?'yes':'no')?></td>
                                <td data-label="<?=$t('reseller_discount')?>">
                                    <?php if (!empty($svc['reseller_exclusive'])): ?>
                                        <span class="wa-badge" data-tone="warn"><?=$t('reseller_no_discount_short')?></span>
                                    <?php else: ?>
                                        <?=$e($fmtPct((int)$svc['discount_rate']))?> (<?=$fmtMoney($svc['discount_amount'],$servicesData['currency'])?>)
                                    <?php endif ?>
                                </td>
                            </tr>
                        <?php endforeach ?>
                        </tbody>
                    </table>
                </div>
            <?php endif ?>
        </section>
        <?php endif ?>

        <?php if (!empty($data['history_error'])): ?>
        <section class="wa-card">
            <h3><?=$t('reseller_history_title')?></h3>
            <p class="wa-warning" role="alert"><?=$t('reseller_sub_error')?></p>
        </section>
        <?php elseif ($historyData): ?>
        <section class="wa-card">
            <h3><?=$t('reseller_history_title')?></h3>
            <div class="wa-scroll" tabindex="0" role="region" aria-label="<?=$t('reseller_history_title')?>">
                <table class="pricing-table wa-responsive">
                    <thead><tr>
                        <th scope="col"><?=$t('date')?></th>
                        <th scope="col"><?=$t('reseller_event')?></th>
                        <th scope="col"><?=$t('reseller_from_to')?></th>
                        <th scope="col"><?=$t('reseller_counted_servers')?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($historyData as $item): ?>
                        <tr>
                            <td data-label="<?=$t('date')?>"><?=$fmtDate($item['date'])?></td>
                            <td data-label="<?=$t('reseller_event')?>"><?=$t('reseller_event_'.$item['event'])?></td>
                            <td data-label="<?=$t('reseller_from_to')?>"><?=$e(($item['from']?ucfirst($item['from']):'—').' → '.($item['to']?ucfirst($item['to']):'—'))?></td>
                            <td data-label="<?=$t('reseller_counted_servers')?>"><?=$item['servers']!==null?(int)$item['servers']:'—'?></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif ?>
    <?php endif ?>
</div>
