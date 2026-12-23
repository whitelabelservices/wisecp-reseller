<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** A batch is a set of individually verified transitions, never a blanket start or stop request. */
final class FleetPower
{
    private Store $claims;
    private FleetRemote $remote;
    private string $provider;

    public function __construct(private ApiClient $api,private Store $store)
    {
        $this->claims=new Store('local-services');
        $this->provider=$api->providerKey();
        $this->remote=new FleetRemote($api);
    }

    public function input(array $in): array
    {
        $ids=$in['ids'] ?? [];
        AdminGuard::ensure(is_array($ids) && array_is_list($ids) && count($ids)>0 && count($ids)<=25);
        $ids=array_map([AdminGuard::class,'id'],$ids);
        AdminGuard::ensure(count(array_unique($ids))===count($ids));
        return $ids;
    }

    private static function key(int $id,string $sid,string $vm): string
    {
        return "tools.$id.".hash('sha256',"/service/$sid/vms/$vm");
    }

    private function local(int $id): array
    {
        $s=\Services::get($id,'',true);
        $config=$s['options']['config'] ?? [];
        $binding=$this->store->get("binding.$id");
        $sid=(string)AdminGuard::id($binding['service_id'] ?? null);
        $vm=$binding['vm_id'] ?? null;
        $claim=$this->claims->get("service.$id");
        AdminGuard::ensure(($binding['local_id'] ?? null)===$id && is_string($vm)
            && $this->store->get("owner.$sid")===$id && ($claim['remote'] ?? null)===$sid
            && ($claim['scope'] ?? null)===$this->api->accountKey() && ($claim['provider'] ?? null)===$this->provider
            && $this->claims->get("remote.$this->provider.$sid")===$id
            && (int)($s['id'] ?? 0)===$id && ($s['module'] ?? '')==='WhiteLabelServices' && ($s['type'] ?? '')==='server'
            && (int)($s['options']['server_id'] ?? 0)===$this->api->serverId()
            && in_array($s['status'] ?? '',['active','suspended'],true)
            && ($config['wls_account'] ?? '')===$this->api->accountKey() && ($config['wls_service_id'] ?? '')===$sid
            && ($config['wls_vm_id'] ?? null)===$vm && ($config['wls_ready'] ?? null)===true
            && !$this->store->get("pending.$id") && !$this->store->get("terminated.$id")
            && !$this->store->get("op.terminate.$id") && !$this->store->get("suspended-pool.$id"));
        $pool=CloudPool::isPool($config);
        AdminGuard::ensure($pool===!empty($binding['pool'])
            && ($pool ? $vm==='' : (!CloudPool::matches($s['options']['creation_info'] ?? []) && $vm!=='0'
                && preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$vm)===1)));
        $state=$this->store->get(self::key($id,$sid,$vm),[]);
        AdminGuard::ensure(!isset($state['pending']));
        return ['local_id'=>$id,'service_id'=>$sid,'vm_id'=>$vm,'customer'=>AdminGuard::id($s['owner_id'] ?? null),
            'local_status'=>$s['status'],'pool'=>$pool,'revision'=>$state['revision'] ?? 0,
            'product_id'=>$s['product_id'] ?? null,'plan'=>$s['options']['creation_info']['wls_product_id'] ?? null];
    }

    private function inspect(int $id): array
    {
        $local=$this->local($id);
        $row=array_intersect_key($local,array_flip(['local_id','service_id','vm_id','customer','local_status']));
        // Pools have their own suspension ledger. A guest may be off by customer choice.
        if ($local['pool']) return [$row+['command'=>'pool'],[]];
        $sid=$local['service_id'];
        $service=$this->remote->service($sid);
        foreach (['product_id','package_id'] as $key) {
            if (isset($service[$key],$local['plan'])) AdminGuard::ensure((string)$service[$key]===(string)$local['plan']);
        }
        $vm=$this->remote->vm($sid,$local['vm_id']);
        $power=$vm['power'];
        $pending=$this->store->get("review.vm.fleet.$id");
        $desired=$local['local_status']==='active' ? 'running' : 'stopped';
        $command=$power===$desired ? 'none' : ($desired==='running' ? 'start' : 'stop');
        if ($pending!==null) {
            $command=($pending['service_id'] ?? null)===$sid && ($pending['vm_id'] ?? null)===$local['vm_id']
                && ($pending['customer'] ?? null)===$local['customer'] && ($pending['target'] ?? null)===$power ? 'verify' : 'review';
        }
        $row+=compact('command','power');
        return [$row,['hash'=>Fleet::digest([$row,$local,$pending]),'local'=>$local,
            'next_due'=>AdminReport::date($service['next_due'] ?? $service['expires'] ?? null)]];
    }

    public function preview(array $ids): array
    {
        $items=$targets=[];
        $stops=false;
        foreach ($ids as $id) {
            try {[$row,$snapshot]=$this->inspect($id);}
            catch (\Throwable) {$row=['local_id'=>$id,'command'=>'skip'];}
            $items[]=$row;
            if (!in_array($row['command'],['start','stop','verify'],true)) {
                $targets[$id]=['row'=>$row];
                continue;
            }
            if ($row['command']==='stop') $stops=true;
            $targets[$id]=['row'=>$row,'hash'=>$snapshot['hash']];
        }
        return [$items,compact('targets','stops')];
    }

    private function verified(array $row,array $snapshot): array
    {
        $id=$row['local_id'];
        $this->store->put("state.$id",['status'=>'active','next_due'=>$snapshot['next_due'] ?? '',
            'power'=>$row['power'],'time'=>time()]);
        $this->store->delete("review.vm.fleet.$id");
        return $row+['status'=>'verified'];
    }

    private function align(int $id,array $target,int $staff): array
    {
        $original=$target['row'];
        [$row,$snapshot]=$this->inspect($id);
        if (($snapshot['hash'] ?? '')!==$target['hash']) return $original+['status'=>'changed'];
        $sid=$row['service_id'];
        $vm=$row['vm_id'];
        $verb=$row['command'];
        $guard="review.vm.fleet.$id";
        if ($verb==='verify') return $this->verified($row,$snapshot);
        $desired=$verb==='start' ? 'running' : 'stopped';
        AdminGuard::ensure(($verb==='start' && $row['local_status']==='active')
            || ($verb==='stop' && $row['local_status']==='suspended'));
        // Write before sending. A process crash, a delayed VM state or a lost HTTP reply must never enable a blind retry.
        $this->store->put($guard,['status'=>'pending','target'=>$desired,'staff'=>$staff,'created_at'=>time(),
            'message'=>'Verify the last power command before taking further action. Do not repeat it.']+$row);
        $postSent=false;
        try {
            if ($this->local($id)!==$snapshot['local']) {
                $this->store->delete($guard);
                return $row+['status'=>'changed'];
            }
            $postSent=true;
            $result=$this->api->request('POST',"/service/$sid/vms/$vm/$verb",['vmid'=>$vm]);
            if (!$result || PlanChange::failed($result) || (string)($result['service_id'] ?? $sid)!==$sid
                || (string)($result['vmid'] ?? $vm)!==$vm || (string)($result['vm_id'] ?? $vm)!==$vm
                || $this->remote->vm($sid,$vm)['power']!==$desired || $this->local($id)!==$snapshot['local']) {
                return $row+['status'=>'review'];
            }
            return $this->verified(['power'=>$desired]+$row,$snapshot);
        } catch (\Throwable $error) {
            if (!$postSent && in_array((int)$error->getCode(),[400,401,403,404,422],true)) {
                $this->store->delete($guard);
                return $row+['status'=>'skipped'];
            }
            return $row+['status'=>'review'];
        }
    }

    public function apply(array $ids,array $expected,int $staff): array
    {
        $items=[];
        foreach ($ids as $id) {
            $target=$expected['targets'][$id];
            $row=$target['row'];
            if (!isset($target['hash'])) {
                $items[]=$row+['status'=>$row['command']==='review' ? 'review' : 'skipped'];
                continue;
            }
            $key=self::key($id,$row['service_id'],$row['vm_id']);
            try {
                $items[]=$this->store->locked("sync.$id",fn()=>$this->store->locked($key,fn()=>$this->align($id,$target,$staff)));
            } catch (\Throwable) {$items[]=$row+['status'=>'changed'];}
        }
        foreach ($items as $item) {
            try {
                $this->store->put('fleet.power.'.$item['local_id'],['staff'=>$staff,'time'=>time()]+$item);
            } catch (\Throwable) {error_log('WLS power history unavailable.');}
        }
        return $items;
    }
}
