<?php
defined('CORE_FOLDER') or exit;
$field=static fn(string $key,string $type='text',string $value='',array $options=[])=>[
    'type'=>$type,'name'=>'{lang.'.$key.'}','value'=>$value,'options'=>$options,'col_class'=>'col-md-6',
];
return [
    'name'=>'WhiteLabelServices','version'=>'1.0.6','type'=>'server','category'=>'virtualization',
    'use-access-hash'=>false,'use-test-connection'=>true,'use-port'=>false,
    'service-relationship'=>'config.wls_service_id','help'=>'https://whitelabelservices.us/userapi/',
    'fields'=>[
        'cancel_mode'=>$field('cancel_mode','dropdown','manual',['manual'=>'{lang.manual}','auto'=>'{lang.auto}','disabled'=>'{lang.disabled}']),
        'auto_renew'=>$field('auto_renew','checkbox','1'),
        'auto_credit'=>$field('auto_credit','checkbox','1'),
        'credit_cap'=>$field('credit_cap','text','0'),
        'order_cap'=>$field('order_cap','text','0'),
        'console_enabled'=>$field('console_enabled','checkbox','1'),
        'ticket_department'=>$field('ticket_department'),
        'auto_forward_tickets'=>$field('auto_forward_tickets','checkbox','1'),
        'console_domain'=>$field('console_domain'),
    ],
    'supported'=>[
        'cards'=>['gauges'=>['cpu','ram','disk','bandwidth'],'server_info'=>['hostname','ip_address','os','virtualization','location','status'],
            'resource_allocation'=>['cpu_cores','ram','disk_space','bandwidth','ipv4','ipv6'],'quick_access'=>['vnc-console']],
        'tools'=>['start-server','stop-server','restart-server','poweroff-server','hostname-change','reinstall-os','reset-password',
            'snapshots','server-backups','backup-schedules','vnc-console','graphs','activity-log','bandwidth-usage','reverse-dns',
            'firewall-rules','additional-ips','network-config','disks','ipv6-management'],
    ],
];
