<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
require_once __DIR__.'/bootstrap.php';

\Hook::add('register:cronjobs',1,static function() {
    require_once __DIR__.'/cronjobs/Discover.php';
    require_once __DIR__.'/cronjobs/Execute.php';
    foreach ([CronJobs\Discover::class,CronJobs\Execute::class] as $class) \CronJobQueue::register($class::TYPE,$class);
});

\Hook::add('action:module.updated',10,static function($source,$type,$key) {
    if ($type==='Servers' && $key==='WhiteLabelServices') Store::install();
});
foreach (['created','updated'] as $verb) {
    \Hook::add('action:product.server_'.$verb,10,static function($id,$data,$type) {
        if ($type==='WhiteLabelServices') Store::install();
    });
}
\Hook::add('gate:notification.dispatch',10,static function($group,$name,$context) {
    if ($group!=='service') return null;
    $s=$context['service']??$context['entity']??null;
    if (is_int($s) || (is_string($s) && ctype_digit($s))) $s=\Services::get((int)$s,'',true);
    if (!is_array($s) || ($s['module']??'')!=='WhiteLabelServices') return null;
    $template=\Products::get((int)($s['product_id']??0))['options']['activation_notification']??'service-activation';
    if ($name!==$template && $name!=='service-activation') return null;
    $config=$s['options']['config']??[];
    if ($name===$template && $template!=='none' && ($s['status']??'')==='active'
        && (!empty($config['wls_vm_id']) || CloudPool::isPool($config)) && !empty($config['wls_ready']) && !\Services::activation_notice_sent($s)) return null;
    return 'Service setup is in progress.';
});
// WISECP otherwise appends the reseller connection hostname to its native server card.
\Hook::add('filter:client.service_detail.data',90,static function(&$data,$service) {
    if (($service['module']??'')!=='WhiteLabelServices' || !is_array($data)) return;
    $opts=$service['options']??[];
    $known=[$opts['hostname']??'',$opts['domain']??'',$service['domain']??''];
    $data['host']=ClientView::identity($data['host']??'',$known);
    $data['visit_link']=$data['host']!==''?'https://'.$data['host']:'';
    $data['icon']=['kind'=>'icon','class'=>'bi bi-hdd-stack'];
    $data['panel_name']='';
    $info=$data['info']??[];
    $data['info']=[];
    if (!is_array($opts) || !empty($opts['config']['wls_pool']) || empty($opts['config']['wls_ready'])) return;
    foreach ($info as $row) {
        if (!is_array($row) || !is_string($row['value']??null)) continue;
        $v=$row['value'];
        if (($row['kind']??'')==='password' && ($row['key']??'')==='password') $data['info'][]=$row;
        elseif (($v===($opts['ip']??'') && filter_var($v,FILTER_VALIDATE_IP))
            || ($v===($opts['login']['username']??'') && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$v))
            || ClientView::identity($v,$known)!=='') $data['info'][]=$row;
        elseif (($row['key']??'')==='assigned_ips') {
            $ips=array_filter(array_map('trim',explode(',',$v)),static fn($ip)=>filter_var($ip,FILTER_VALIDATE_IP));
            if ($ips) $data['info'][]=['value'=>implode(', ',$ips)]+$row;
        }
    }
});
\Hook::add('filter:notification.render_variables',90,static function(&$vars,$group,$name,$recipient) {
    if (!is_array($vars) || ($vars['service_module']??'')!=='WhiteLabelServices') return;
    foreach (['service_module','service_server_ip','service_server_hostname','service_server_port','service_ns1','service_ns2','service_ns3','service_ns4'] as $field)
        $vars[$field]='';
    $vars['service_domain']=ClientView::host($vars['service_domain']??'');
    // Password delivery stays in the authenticated WISECP account.
    $vars['service_password']='';
});
\Hook::add('filter:service.upgrade_products',10,static function(&$products,$context=[]) {
    $s=$context['service']??[];
    if (($s['module']??'')!=='WhiteLabelServices') return;
    try {$products=($context['grade']??'')==='up'?PlanChange::options($s,$products):[];}
    catch (\Throwable) {$products=[];}
});
\Hook::add('gate:service.upgrade',10,static function($s,$old,$target,$price,$up) {
    if (($s['module']??'')!=='WhiteLabelServices') return null;
    try {
        if ($up && is_array($price) && PlanChange::options($s,[['id'=>$target,'prices'=>[$price]]])) return null;
    } catch (\Throwable) {}
    return 'This plan change is unavailable.';
});

// Keep hook execution local. Calls to providers belong to the worker.
$localEvent=static function(array $service,callable $callback):void {
    if (($service['module']??'')!=='WhiteLabelServices' || empty($service['id'])) return;
    try {
        $api=ApiClient::fromId((int)($service['options']['server_id']??0));
        if (($service['options']['config']['wls_account']??'')!==$api->accountKey()) return;
        $callback(new Store($api->accountKey()),(int)$service['id'],$api);
    } catch (\Throwable) {
        \Logger::warning('WLS event requires review.',['service_id'=>(int)$service['id']]);
    }
};
\Hook::add('action:service.cancellation_requested',10,static function($s,$urgency,$reasonKey,$reason,$event) use ($localEvent) {
    $localEvent($s,static function($store,$id) use ($event,$reason) {
        $store->locked("cancellation.$id",static function() use ($store,$id,$event,$reason) {
            $current=$store->get("cancellation.$id",[]);
            if (isset($current['sent_at']) || in_array($current['status']??'',['sent','completed'],true)
                || $store->get("op.terminate.$id") || $store->get("terminated.$id")) return;
            $store->put("cancellation.$id",['request_id'=>(int)$event,'native'=>true,'approved'=>false,'status'=>'pending',
                'revoked'=>false,'reason'=>mb_substr(strip_tags((string)$reason),0,250),'created_at'=>time()]);
        });
    });
});
\Hook::add('action:service.cancellation_revoked',10,static function($s,$event) use ($localEvent) {
    $localEvent($s,static function($store,$id) use ($event) {
        Cancellation::revoke($store,$id,(int)$event['id']);
    });
});
\Hook::add('action:service.status_changed',10,static function($id,$new,$old,$s) use ($localEvent) {
    $localEvent($s,static function($store,$local) use ($new,$old) {
        Cancellation::transition($store,$local,$new,$old,\Services::get($local,'',true));
    });
});
\Hook::add('action:service.renewed',10,static function($id,$s,$new,$old) use ($localEvent) {
    if (strtotime((string)$new)<=strtotime((string)$old)) return;
        $localEvent($s,static function($store,$local) use ($old,$new) {
            Cancellation::revoke($store,$local);
            $day=AdminReport::date($new);
            if ($day) $store->put('extended.'.$local.'.'.$day,['old'=>$old,'new'=>$new]);
            $store->put('extended.'.$local.'.'.strtotime($new),['old'=>$old,'new'=>$new]);
        });
});
\Hook::add('action:service.updowngrade.applied',10,static function($change) use ($localEvent) {
    $old=$change['old_service']??[];
    if (($old['module']??'')!=='WhiteLabelServices') return;
    $s=\Services::get((int)$old['id'],'',true);
    if (!$s || PlanChange::cycle($old)===PlanChange::cycle($s)) return;
    $localEvent($s,static function($store,$id) use($change,$s) {
        $key=(int)($change['params']['updowngrade_id']??0);
        $store->put("cycle.$id.$key",['local_id'=>$id,'change'=>$key,'cycle'=>PlanChange::cycle($s),'created_at'=>time()]);
    });
});
foreach (['service.renewal','ExtendOrderPeriod','AddonUpgrade','AddonOrder'] as $event) {
    \Hook::add("action:invoice.paid_item.$event",10,static function($item,$invoice) use ($localEvent,$event) {
        if (empty($item['id']) || empty($item['user_pid']) || empty($invoice['id'])) return;
        $resource=in_array($event,['AddonUpgrade','AddonOrder'],true);
        $opts=$item['options']??[];
        if (is_string($opts)) $opts=json_decode($opts,true);
        if ($resource && (int)($opts['event_data']['service_id']??0)!==(int)$item['user_pid']) return;
        $s=\Services::get((int)$item['user_pid'],'',true)?:[];
        $localEvent($s,static function($store,$id) use($item,$invoice,$resource,$s) {
            if ($resource) {
                $link=$store->get("binding.$id");
                if (!$link || ($link['local_id']??0)!==$id || !$link['service_id'] || $store->get('owner.'.$link['service_id'])!==$id
                    || ($s['options']['config']['wls_service_id']??'')!==$link['service_id']) return;
            }
            $store->put(($resource?'resource.':'line.').(int)$item['id'],[
                'local_id'=>$id,'invoice'=>(int)$invoice['id'],'item'=>(int)$item['id'],'created_at'=>time()]);
        });
    });
}
\Hook::add('action:ticket.created',10,static function($ticket) use ($localEvent) {
    if (empty($ticket['service']) || empty($ticket['id'])) return;
    $localEvent(\Services::get((int)$ticket['service'])?:[],static function($store,$id,$api) use ($ticket) {
        if (empty($api->fields()['auto_forward_tickets'])) return;
        $link=$store->get("binding.$id");
        if (($link['local_id']??null)!==$id || empty($link['service_id'])) return;
        $store->put('forward.'.(int)$ticket['id'],['ticket'=>(int)$ticket['id'],'local_id'=>$id,
            'client'=>(int)($ticket['user_id']??0),'remote'=>$link['service_id'],
            'department'=>(int)($api->fields()['ticket_department']??0)]);
    });
});
