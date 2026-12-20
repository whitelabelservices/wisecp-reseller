<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** Staff records contain identifiers only. Acknowledgement never releases an operation claim. */
final class AdminHistory
{
    private static function allowed(string $tab): bool
    {
        return AdminGuard::allows($tab,static fn($p)=>\Admin::isPrivilege([$p]));
    }

    public static function record(Store $store,string $action,array $in,string $status,array $result=[]): void
    {
        if (in_array($action,['overview-activity','finance-forecast','customer-lookup','service-identity','import-match','preview','bind-preview','fleet-import-preview','fleet-power-preview','fleet-unbind-preview','fleet-cancel-preview','csv','quote','ticket-file','pdf','release-check'],true)) return;
        try {
            $staff=AdminGuard::id(\UserManager::LoginData('admin')['id'] ?? null);
            $tab=AdminActions::tab($action);
            $ids=[];
            if ($action==='review-ack') {
                $in=$result['review'] ?? [];
                $tab=$in['tab'] ?? $tab;
            }
            foreach (['local_id','service_id','group','invoice_id','product_id'] as $key) {
                if (isset($in[$key]) && is_scalar($in[$key]) && preg_match('/^[1-9]\d{0,17}$/D',(string)$in[$key])) $ids[$key]=(int)$in[$key];
            }
            if ($action==='fleet-import' && !empty($result['items'][0]['local_id'])) $ids['local_id']=(int)$result['items'][0]['local_id'];
            if ($action==='pay' && is_string($in['invoice_ref'] ?? null) && preg_match('/^(\d+)-[A-Z]{3}$/D',$in['invoice_ref'],$m)) $ids['invoice_id']=(int)$m[1];
            if ($action==='deposit' && isset($result['items'][0]['invoice_id'])) $ids['invoice_id']=(int)$result['items'][0]['invoice_id'];
            if ($status==='success' && in_array('review',array_column($result['items'] ?? [],'status'),true)) $status='review';
            if ($action==='notification-ack-all' && !empty($result['unconfirmed'])) $status='review';
            $item=['time'=>time()]+compact('staff','tab','action','status')+$ids;
            if ($action==='notification-ack-all' && isset($result['marked'])) $item['count']=$result['marked'];
            if (isset($result['items']) && is_array($result['items'])) $item['count']=count($result['items']);
            if (in_array($action,['sync','fleet-power'],true)) {
                foreach (array_slice($result['items'] ?? [],0,25) as $target) {
                    $state=$target['status'] ?? '';
                    if (!in_array($state,['ok','verified','review','skipped','changed'],true) || empty($target['local_id'])) continue;
                    $item['targets'][]=['local_id'=>(int)$target['local_id'],'service_id'=>(int)($target['service_id'] ?? 0),'status'=>$state];
                }
            }
            $store->locked('admin.history',static function() use($store,$item) {
                $entries=$store->get('admin.history',[]);
                array_unshift($entries,$item);
                $store->put('admin.history',array_slice($entries,0,250));
            });
        } catch (\Throwable) {
            // Returning a failure after a confirmed external action could prompt a duplicate payment.
            error_log('WLS admin history unavailable.');
        }
    }

    public static function entries(Store $store): array
    {
        $allowed=[];
        $entries=[];
        foreach ($store->get('admin.history',[]) as $row) {
            $tab=$row['tab'] ?? '';
            if ($allowed[$tab] ??= self::allowed($tab)) $entries[]=$row;
        }
        return $entries;
    }

    /** Index the permission-filtered journal once. Never attach another binding's activity to a service. */
    public static function attach(Store $store,array &$rows): void
    {
        $local=$remote=[];
        foreach ($rows as $key=>$row) {
            $rows[$key]['history']=[];
            if ($row['state']==='conflict') continue;
            if ($row['local_id']) $local[$row['local_id']]=$key;
            if ($row['service_id']) $remote[$row['service_id']]=$key;
        }
        foreach (self::entries($store) as $event) {
            foreach ($event['targets'] ?? [$event] as $target) {
                $id=(int)($target['local_id'] ?? 0);
                $sid=(int)($target['service_id'] ?? 0);
                $key=$id ? ($local[$id] ?? null) : ($remote[$sid] ?? null);
                if ($key===null || ($sid && $rows[$key]['service_id'] && $rows[$key]['service_id']!==$sid)) continue;
                $rows[$key]['history'][]=['time'=>(int)$event['time'],'staff'=>(int)$event['staff'],
                    'action'=>$event['action'],'status'=>$target['status'] ?? $event['status']];
            }
        }
    }

    public static function reviews(Store $store,?string $tab=null): array
    {
        $ack=$store->get('admin.ack',[]);
        $out=[];
        foreach ($store->entries('review.',5000) as $key=>$row) {
            if (($row['status'] ?? '')!=='pending') continue;
            $kind=explode('.',$key,3)[1] ?? '';
            if ($kind==='forward' || $kind==='support') $kind='ticket';
            $scope=match ($kind) {
                'invoice','payment','credit','period','renew','order'=>'finance',
                'cycle','upgrade','resource'=>'upgrades',
                'ticket'=>'support',
                'cancel','terminate'=>'renewals',
                default=>'services',
            };
            if (($tab!==null && $scope!==$tab) || !self::allowed($scope)) continue;
            if ($scope==='support') {
                $ticket=explode('.',$key)[2] ?? '';
                if (!ctype_digit($ticket) || !($local=\Tickets::get_request((int)$ticket)) || !\Tickets::staff_can_access($local)) continue;
            }
            $ref=hash('sha256',serialize([$key,$row]));
            if (isset($ack[$ref])) continue;
            $invoice=(int)($row['invoice_id'] ?? 0);
            if (!$invoice && $kind==='credit') $invoice=(int)(explode('.',$key)[2] ?? 0);
            $orderLimit=$kind==='order' && ($row['message'] ?? '')==='Review the tax-inclusive WLS order quote before placing the order.';
            $out[$ref]=['ref'=>$ref,'local_id'=>(int)($row['local_id'] ?? 0) ?: null,'invoice_id'=>$invoice ?: null,
                'type'=>in_array($kind,['pool','vm','payment','credit','period','cycle','renew','upgrade','resource','cancel','terminate','notice','order','ticket','invoice'],true)
                    ? ($orderLimit?'check_order_limit':'check_'.$kind) : 'check_job',
                'tab'=>$scope,'time'=>!empty($row['created_at']) ? date('Y-m-d H:i',(int)$row['created_at']) : null];
        }
        return $out;
    }

    public static function destination(array $review): string
    {
        return empty($review['invoice_id']) && in_array($review['type'],['check_renew','check_period'],true)
            && self::allowed('renewals') ? 'renewals' : $review['tab'];
    }

    public static function acknowledge(Store $store,array $in): array
    {
        $ref=$in['ref'] ?? '';
        AdminGuard::ensure(self::allowed('system') && is_string($ref) && preg_match('/^[0-9a-f]{64}$/D',$ref)===1);
        return $store->locked('admin.ack',static function() use($ref,$store) {
            $active=self::reviews($store);
            AdminGuard::ensure(isset($active[$ref]));
            $ack=$store->get('admin.ack',[]);
            $ack[$ref]=['staff'=>AdminGuard::id(\UserManager::LoginData('admin')['id'] ?? null),'time'=>time()];
            $store->put('admin.ack',array_slice($ack,-5000,null,true));
            return array_intersect_key($active[$ref],array_flip(['local_id','invoice_id','tab']));
        });
    }
}
