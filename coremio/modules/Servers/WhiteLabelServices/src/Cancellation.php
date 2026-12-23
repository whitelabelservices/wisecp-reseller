<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

use DateManager, RuntimeException, Services;
defined('CORE_FOLDER') or exit;

final class Cancellation
{
    public static function requested(array $row): bool
    {
        return !empty($row['cancellation_request']) || !empty($row['cancel_requested']) || !empty($row['cancelled']);
    }

    public static function revoke(Store $store,int $id,?int $event=null): void
    {
        $key="cancellation.$id";
        $store->locked($key,static function() use($store,$key,$event,$id) {
            $row=$store->get($key);
            if (!$row || ($event!==null && $row['request_id']!==$event)) return;
            $store->put($key,['approved'=>false,'revoked'=>true,'status'=>'revoked']+$row);
            if (isset($row['sent_at']) || $store->get("op.terminate.$id")) {
                $store->put("review.cancel.$id",['local_id'=>$id,'invoice_id'=>'','message'=>'Service reopened after remote cancellation. Verify at provider.',
                    'created_at'=>time(),'status'=>'pending']);
            } else $store->delete("review.cancel.$id");
        });
    }

    public static function transition(Store $store,int $id,string $status,string $old,array $s): void
    {
        if ($old==='cancelled' && $status!=='cancelled') self::revoke($store,$id);
        if ($status!=='cancelled' || $old==='cancelled') return;
        $key="cancellation.$id";
        $store->locked($key,static function() use($store,$key,$s,$id){
            $row=$store->get($key,[]);
            if (($row['status']??null)!=='pending' || !empty($row['revoked']) || !empty($row['generation'])
                || !self::matchesEvent($row,$id)) {
                $row=['request_id'=>random_int(1000000000,PHP_INT_MAX),'approved'=>false,'status'=>'pending',
                    'revoked'=>false,'reason'=>'WISECP','created_at'=>time()];
            }
            $row['generation']=bin2hex(random_bytes(16));
            $row['due']=(string)$s['duedate'];
            $row['customer']=(int)$s['owner_id'];
            $row['cancelled']=(string)($s['cancel_date']??'');
            $store->put($key,$row);
        });
    }

    private static function matchesEvent(array $row,int $id): bool
    {
        if (empty($row['native'])) return true;
        $query=\WDB::PDO()->pdo->prepare('SELECT id,status FROM '.\WDB::getPrefix()."events
            WHERE type='operation' AND owner='users_products' AND owner_id=?
            AND name IN ('cancellation-request','cancelled-product-request') ORDER BY id DESC LIMIT 1");
        $query->execute([$id]);
        $event=$query->fetch(\PDO::FETCH_ASSOC);
        return (int)($event['id']??0)===$row['request_id'] && in_array($event['status'],['approved','completed'],true);
    }

    public static function eligible(ApiClient $api,array $service,array $row): bool
    {
        $current=ApiClient::fromId($api->serverId());
        $mode=(string)($current->fields()['cancel_mode']??'manual');
        $id=(int)$service['id'];
        if ($current->accountKey()!==$api->accountKey() || $mode!==($api->fields()['cancel_mode']??'manual')
            || !Lifecycle::allowed($mode,$row) || empty($row['generation']) || !in_array($row['status']??'', ['pending','sent'],true)
            || $service['status']!=='cancelled' || !empty($service['server_terminated']) || !empty($service['status_msg'])
            || (int)$service['owner_id']!==$row['customer'] || (string)$service['duedate']!==$row['due']
            || (string)($service['cancel_date']??'')!==$row['cancelled'] || !self::matchesEvent($row,$id)
            || ($service['period']??'none')==='none' || \CronRuntime::terminate_hold_reason()!=='' || Services::account_holders($service)) return false;
        $settings=\Config::get('cronjobs/tasks/service-server-terminate')?:[];
        $unit=$service['period']==='hour'?'hour':'day';
        $grace=max(0,(int)($settings[$unit]??0));
        $now=strtotime(DateManager::Now());
        $due=strtotime($row['due']);
        $exemptRaw=trim((string)($service['process_exemption_date']??''));
        $exemptOk=$exemptRaw==='' || str_starts_with($exemptRaw,'0000-00-00');
        if (!$exemptOk) {
            $exemptAt=strtotime($exemptRaw);
            $exemptOk=$exemptAt!==false && $exemptAt<$now;
        }
        return $due>0 && strtotime("+$grace $unit",$due)<=$now && $exemptOk;
    }

    /** Requeue only this service's failed native termination after explicit approval. */
    public static function resume(int $id,Store $store): void
    {
        if (!$store->get("review.cancel.$id") || $store->get("op.terminate.$id")) return;
        $s=Services::get($id,'',true);
        if (($s['status']??'')!=='cancelled' || ($s['module']??'')!=='WhiteLabelServices') return;
        $query=\WDB::PDO()->pdo->prepare('SELECT id,status FROM '.\WDB::getPrefix()."module_queue WHERE service_id=?
            AND module_name='WhiteLabelServices' AND action='terminate' ORDER BY id DESC LIMIT 1");
        $query->execute([$id]);
        $job=$query->fetch(\PDO::FETCH_ASSOC);
        if (($job['status']??'')==='failed') \ModuleQueue::reset_for_retry((int)$job['id']);
    }
}
