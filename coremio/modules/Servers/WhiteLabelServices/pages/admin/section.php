<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$heading=static fn($key)=>print '<h3>'.$t($key).'</h3>';
$note=static fn($key)=>print '<p>'.$t($key).'</p>';
$choices=static fn($keys)=>array_combine($keys,array_map(fn($key)=>$labels[$key] ?? ucfirst($key),$keys));
$pagination=static function($field) use ($data,$t,$href) {
    if (($data['pages'] ?? 0)<2) return;
    $page=(int)$data['page'];
    echo '<nav class="wa-paging" aria-label="'.$t('change_page').'">';
    if ($page>1) echo '<a href="'.$href([$field=>$page-1]+($data['filters'] ?? [])).'">← '.$t('change_previous').'</a>';
    echo '<span aria-current="page">'.$t('change_page').' '.$page.' / '.(int)$data['pages'].'</span>';
    if ($page<$data['pages']) echo '<a href="'.$href([$field=>$page+1]+($data['filters'] ?? [])).'">'.$t('change_next').' →</a>';
    echo '</nav>';
};
$term=static fn($code)=>$t(isset(Catalog::TERMS[$code])?'plan_'.$code:'renew_unknown');
switch ($tab) {
    case 'overview':
        require __DIR__.'/overview.php';
        break;
    case 'system':
        $healthIcons=['connection'=>'pulse','latency'=>'clock','schema'=>'server','cron'=>'refresh',
            'queue'=>'inbox','oldest'=>'calendar','last_sync'=>'link','currencies'=>'finance','version'=>'updates'];
        echo '<div class="wa-heading wc-health"><h3>'.$icon('pulse').$ui('Bağlantı ve otomasyon','Connection and automation').'</h3>';
        if ($settingsUrl) echo '<a class="wc-shortcut" href="'.$settingsUrl.'">'.$icon('system').$ui('Bağlantıyı düzenle','Edit connection').'</a>';
        echo '</div><dl class="ws-health">';
        foreach ($data['health'] as $key=>$value) {
            $tone=match ($key) {
                'connection','schema'=>$value==='ok'?'ok':'warn',
                'queue'=>$value>0?'warn':'',
                'cron'=>$data['heartbeat']<time()-600?'warn':'',
                default=>''
            };
            echo '<div data-level="'.$tone.'"><dt>'.$icon($healthIcons[$key]??'info').$t($key).'</dt>'
                .'<dd>'.$e($labels[$value]??$value??'—').'</dd></div>';
        }
        echo '</dl>';
        if ($data['health']['connection']!=='ok' || $data['heartbeat']<time()-600)
            echo '<div class="wo-caution" role="status">'.$icon('alert').'<span>'.$t('health').'</span></div>';
        if ($tab==='system') {
            if (!empty($staffPortal)) {
                echo '<section class="wa-panel ws-portal"><div class="wa-heading"><h3>'.$icon('link').$t('staff_portal').'</h3>'
                    .'<a href="'.$e($staffPortal).'" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">'
                    .$t('staff_portal_open').' ↗</a></div><p>'.$t('staff_portal_note').'</p></section>';
            }
            require __DIR__.'/reviews.php';
            $heading('audit');
            $entries=[];
            foreach ($data['audit'] as $entry) {
                $entries[]=['date'=>date('Y-m-d H:i:s',(int)$entry['time']),'action'=>$entry['action']]+$entry;
            }
            echo '<section class="wa-panel"><div class="wa-tools"><input type="search" data-filter aria-label="'.$t('search').'" placeholder="'.$ui('Kayıt ara','Find an entry').'"></div>';
            $table($entries,['date','staff','action','local_id','service_id','invoice_id','group','count','status']);
            echo '</section>';
            $monitor=$data['monitor'];
            $fx=$monitor['fx'] ?? [];
            if ($fx) {
                $heading('exchange');
                $cards(['fx_pair'=>$fx['pair'] ?? null,'rate'=>$fx['rate'] ?? null,'drift'=>$fx['drift'] ?? null,
                    'status'=>$fx['status'],'fx_checked'=>date('Y-m-d H:i',(int)$monitor['checked'])]);
            }
            echo '<div class="wa-heading wc-inbox" id="ws-inbox"><h3>'.$icon('inbox').$t('inbox').'</h3>'
                .'<a class="wc-shortcut" href="'.$href(['tab'=>'alerts']).'">'.$icon('alerts').$ui('Bildirimleri düzenle','Edit notifications').'</a></div>';
            $entries=[];
            foreach ($data['inbox'] as $entry) {
                $key=$entry['event']==='test' ? 'notice_test' : $entry['event'];
                $entries[]=['date'=>date('Y-m-d H:i:s',(int)$entry['time']),
                    'event'=>$labels[$key] ?? $key,'status'=>$entry['status'],
                    'delivery_channel'=>['native'=>'WISECP','slack'=>'Slack','telegram'=>'Telegram','discord'=>'Discord','webhook'=>'Webhook'][$entry['channel'] ?? 'native'] ?? '—'];
            }
            $table($entries,['date','event','delivery_channel','status']);
        }
        $heading('news');
        $table($data['news'],['date','title']);
        break;
    case 'catalog':
        require __DIR__.'/catalog.php';
        require __DIR__.'/pricing-policy.php';
        break;
    case 'reseller':
        require __DIR__.'/reseller.php';
        break;
    case 'services':
        require __DIR__.'/services.php';
        foreach ($data['pool_reviews'] ?? [] as $row) {
            $heading('pool_review');
            $note('pool_review_note');
            $table([$row],['local_id','service_id','command','time']);
            unset($row['time']);
            $start($row);
            $end('review-pool');
        }
        foreach ($data['power_reviews'] ?? [] as $row) {
            $task=!empty($row['task_review']);
            unset($row['task_review']);
            $heading($task?'task_review':'power_review');
            $note($task?'task_review_note':'power_review_note');
            $table([$row],['local_id','service_id','vm_id','tool','time']);
            unset($row['time']);
            $start($row);
            $end($task?'review-task':'review-power');
        }
        break;
    case 'renewals':
        $mode=$data['fields']['cancel_mode'] ?? 'manual';
        $autoRenew=!empty($data['fields']['auto_renew']);
        $policies=[
            'cancel_mode'=>[$t('cancel_mode'),$t($mode),match ($mode) {
                'auto'=>$ui('WISECP hizmeti sonlandırdığında iptal WLS’ye ayrıca onay alınmadan iletilebilir.', 'When WISECP terminates a service, cancellation can be sent to WLS without another approval.'),
                'disabled'=>$ui('Yerel iptal WLS’ye gönderilmez. WLS hizmeti açık kalabilir ve ücret işlemeye devam edebilir.', 'Local cancellations stay in WISECP. The WLS service may remain active and continue accruing charges.'),
                default=>$ui('WLS’ye iletmek için aşağıdaki iptal talebini inceleyip onaylayın. Onaya kadar hizmet ücretlendirilebilir.', 'Review and approve the request below to send it to WLS. Billing may continue while approval is pending.')
            }],
            'auto_renew'=>[$t('auto_renew'),$autoRenew?$ui('Açık','On'):$ui('Kapalı','Off'),$autoRenew
                ? $ui('Müşteri yenileme faturasını ödediğinde uygun hizmetler için WLS yenilemesi otomatik başlar.', 'When a customer pays a renewal invoice, eligible services are renewed automatically with WLS.')
                : $ui('Müşterinin ödemesi WLS hizmetini otomatik yenilemez. Aşağıdaki ödenmiş faturaları vade dolmadan kontrol edin.', 'A customer payment does not renew the WLS service automatically. Check paid invoices before the service expires.')]
        ]; ?>
        <div class="wc-policies">
            <?php foreach ($policies as $key=>[$name,$value,$help]): ?>
            <section data-setting="<?=$key?>">
                <div class="wa-heading"><h3><?=$icon($key==='cancel_mode'?'x-circle':'renewals')?><?=$name?></h3>
                    <strong><?=$value?></strong>
                </div>
                <p><?=$help?></p>
                <?php if ($prefsRevision): ?>
                    <button type="button" class="wc-shortcut" data-edit-settings="renewal" data-focus-setting="<?=$key?>" aria-controls="wp-renewal" aria-expanded="false" aria-label="<?=$name?> · <?=$ui('Düzenle','Edit')?>"><?=$icon('system')?><?=$ui('Ayarı düzenle','Edit setting')?></button>
                <?php elseif ($settingsUrl): ?><a class="wc-shortcut" href="<?=$settingsUrl?>" aria-label="<?=$name?> · <?=$ui('Düzenle','Edit')?>"><?=$icon('system')?><?=$ui('Ayarı düzenle','Edit setting')?><?=$icon('arrow-right')?></a><?php endif ?>
            </section>
            <?php endforeach ?>
        </div>
        <?php if ($prefsRevision) require __DIR__.'/preferences.php'; ?>
        <?php if (\Admin::isPrivilege(['INVOICES_OPERATION'])) require __DIR__.'/renewals.php'; ?>
        <section class="wa-panel wc-queue">
        <h3><?=$icon('x-circle')?><?=$ui('İptal talepleri','Cancellation requests')?></h3>
        <?php if (!$data['requests']): ?>
            <div class="wc-clear"><?=$icon('inbox')?><div>
                <strong><?=$ui('Bu hesapta henüz iptal talebi yok','No cancellation requests for this account yet')?></strong>
                <p><?=$ui('Bağlı hizmetler için WISECP’den gelen talepleri ve WLS’ye iletim durumunu burada takip edebilirsiniz.','Track requests from WISECP for linked services and check whether they reached WLS here.')?></p>
            </div><a class="wc-shortcut" href="<?=$href(['tab'=>'services'])?>"><?=$ui('Hizmetleri gör','View services')?><?=$icon('arrow-right')?></a></div>
        <?php endif;
        foreach ($data['requests'] as $key=>$row) {
            $id=(int)substr($key,13);
            $sid=$store->get("binding.$id",[])['service_id'] ?? null;
            $table([['local_id'=>$id,'service_id'=>$sid]+$row],['local_id','service_id','request_id','status','reason','approved','revoked']);
            if ($sid && $mode==='manual' && ($row['status'] ?? '')==='pending' && empty($row['approved']) && empty($row['revoked'])) {
                $start(['local_id'=>$id,'service_id'=>$sid,'request_id'=>$row['request_id']]);
                $end('approve');
            }
        }
        echo '</section>';
        break;
    case 'upgrades':
    case 'finance':
    case 'firewall':
    case 'support':
    case 'updates':
    case 'brand':
        require __DIR__.'/'.$tab.'.php';
        break;
    case 'alerts':
        require __DIR__.'/alerts.php';
        break;
}
