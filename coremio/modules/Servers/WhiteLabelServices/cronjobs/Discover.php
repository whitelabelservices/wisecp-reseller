<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices\CronJobs;
use WISECP\CronJobs\CronJobHandler;
defined('CORE_FOLDER') or exit;
final class Discover implements CronJobHandler
{
    public const TYPE='module.wls.discover';
    public const FREQUENCY='minute';
    public static function describe(): array {return ['name'=>'WhiteLabelServices','description'=>'WLS • Service and billing reconciliation'];}
    public function handle(array $payload,array $job): bool|array
    {
        $q=\WDB::select('id')->from('servers')->where('type','=','WhiteLabelServices','&&')->where('status','=','active')->build();
        $servers=$q?\WDB::fetch_assoc():[];
        $n=0;
        foreach ($servers as $row) {
            $id=(int)$row['id'];
            $n+=(int)(\CronJobQueue::dispatch(Execute::TYPE,['server'=>$id],[
                'idempotency_key'=>'module.wls:'.$id.':'.intdiv(time(),60),'parent_id'=>$job['id']??null,
            ])>0);
        }
        // Expire dormant credentials even after the last reseller account is disabled.
        if ((int)date('i')===0) {
            try { \WISECP\Modules\Servers\WhiteLabelServices\Store::purgeReceipts(); }
            catch (\Throwable) { \Logger::warning('Service receipt maintenance delayed.'); }
        }
        if ($servers) \WISECP\Modules\Servers\WhiteLabelServices\ReleaseCenter::tick();
        return ['success'=>true,'result'=>['dispatched'=>$n]];
    }
}
