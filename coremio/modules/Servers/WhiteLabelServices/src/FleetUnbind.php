<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** Correct a manual match only. Never undo a purchase, delivery, payment, queue entry or provider action. */
final class FleetUnbind
{
    private Store $claims;
    private string $provider;

    public function __construct(private ApiClient $api,private Store $store)
    {
        $this->provider=$api->providerKey();
        $this->claims=new Store('local-services');
    }

    public function input(array $in): array
    {
        return ['local_id'=>AdminGuard::id($in['local_id'] ?? null),'service_id'=>(string)AdminGuard::id($in['service_id'] ?? null)];
    }

    private function eligible(int $id): void
    {
        // WISECP also returns false for an empty SELECT. A successful zero count is required.
        foreach (['invoices_items'=>'user_pid','users_products_addons'=>'owner_id',
            'users_products_updowngrades'=>'owner_id','module_queue'=>'service_id'] as $table=>$column) {
            $q=\WDB::select('COUNT(*) AS verify_rows')->from($table)->where($column,'=',$id);
            Fleet::require((bool)$q->build() && (string)($q->fetch_assoc()[0]['verify_rows'] ?? '')==='0','unsafe');
        }
        foreach (['op.order','op.terminate','pending','cancellation','terminated','fleet.import','suspended-pool','pool',
            'review.vm.fleet','review.vm','review.payment','review.notice','review.cancel'] as $prefix) {
            Fleet::require($this->store->get("$prefix.$id")===null,'busy');
        }
        foreach (['line.','resource.','upgrade.',"cycle.$id.",'support.'] as $prefix) {
            $jobs=$this->store->entries($prefix,5000);
            Fleet::require(count($jobs)<5000,'busy');
            foreach ($jobs as $job) Fleet::require((int)($job['local_id'] ?? 0)!==$id,'busy');
        }
        // A tool history can include delivery receipts and encrypted access data. Do not reuse it with another VM.
        Fleet::require(!$this->store->entries("tools.$id.",1),'unsafe');
    }

    private function local(array $input): array
    {
        $id=$input['local_id'];
        $sid=$input['service_id'];
        $s=\Services::get($id,'',true);
        $options=$s['options'] ?? [];
        $config=$options['config'] ?? [];
        $binding=$this->store->get("binding.$id");
        $vm=$binding['vm_id'] ?? '';
        $claim=$this->claims->get("service.$id");
        Fleet::require(($binding['local_id'] ?? null)===$id && ($binding['service_id'] ?? null)===$sid
            && is_string($vm) && $vm!=='0' && preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$vm)===1
            && $this->store->get("owner.$sid")===$id && $this->claims->get("remote.$this->provider.$sid")===$id
            && ($claim['scope'] ?? '')===$this->api->accountKey() && ($claim['provider'] ?? '')===$this->provider
            && ($claim['remote'] ?? null)===$sid && !$this->claims->get("orphan-cancel.$this->provider.$sid")
            && (int)($s['id'] ?? 0)===$id && ($s['module'] ?? '')==='WhiteLabelServices' && ($s['type'] ?? '')==='server'
            && (int)($options['server_id'] ?? 0)===$this->api->serverId() && ($config['wls_account'] ?? '')===$this->api->accountKey()
            && ($config['wls_service_id'] ?? null)===$sid && ($config['wls_vm_id'] ?? null)===$vm
            && empty($binding['pool']) && empty($config['wls_pool']) && !CloudPool::matches($options['creation_info'] ?? [])
            && !\Services::account_holders($s),'unbind_error');
        $free=($s['status'] ?? '')==='active' && AdminGuard::cents($s['amount'] ?? '')===0
            && AdminGuard::cents($s['total_amount'] ?? '')===0;
        Fleet::require(($free || in_array($s['status'] ?? '',['waiting','inprocess'],true))
            && (string)($s['order_id'] ?? '')==='0' && (string)($s['invoice_id'] ?? '')==='0' && empty($s['auto_pay'])
            && empty($s['server_terminated']) && empty($options['established']) && empty($config['wls_ready'])
            && !\Services::activation_notice_sent($s),'unsafe');
        $this->eligible($id);
        return [$s,$binding];
    }

    private function inspect(array $input): array
    {
        [$s,$binding]=$this->local($input);
        $remote=new FleetRemote($this->api);
        $sid=$input['service_id'];
        $live=$remote->existing($sid);
        Fleet::require(!$live['pool'],'unsafe');
        $vm=$remote->vm($sid,$binding['vm_id']);
        $item=$input+['customer'=>AdminGuard::id($s['owner_id'] ?? null),'product_id'=>AdminGuard::id($s['product_id'] ?? null),
            'local_status'=>$s['status'],'product'=>$live['product'],'due'=>$live['due'],'vm_id'=>$vm['vm_id'],'status'=>'active'];
        return [$item,['local'=>Fleet::digest([$s,$binding]),'live'=>Fleet::digest([$live,$vm])]];
    }

    public function preview(array $input): array
    {
        [$item,$snapshot]=$this->inspect($input);
        return [[$item],$snapshot];
    }

    public function apply(array $input,array $expected,int $staff): array
    {
        [$item,$snapshot]=$this->inspect($input);
        Fleet::require($snapshot===$expected,'changed');
        $id=$input['local_id'];
        $sid=$input['service_id'];
        $vm=$item['vm_id'];
        $tool="tools.$id.".hash('sha256',"/service/$sid/vms/$vm");
        $commit=function() use ($input,$snapshot,$item,$id,$sid,$staff) {
            $q=\WDB::PDO()->pdo->prepare('SELECT id FROM '.\WDB::getPrefix().'users_products WHERE id=? FOR UPDATE');
            Fleet::require($q->execute([$id]) && (int)$q->fetchColumn()===$id,'changed');
            [$s,$binding]=$this->local($input);
            Fleet::require(Fleet::digest([$s,$binding])===$snapshot['local'],'changed');
            $options=$s['options'];
            foreach (['ip','ipv4','ipv6','assigned_ips','ips','hostname','domain','password','username','access_hash','login'] as $key) unset($options[$key]);
            $options['config']=['wls_account'=>$this->api->accountKey(),'wls_detached'=>true,'wls_ready'=>false];
            $options['established']=false;
            $options['login']=['username'=>'','password'=>''];
            // Services::set is local-only. Never invoke a status-transition hook that might call suspend or cancel.
            Fleet::require(\Services::set($id,['status'=>'waiting','auto_pay'=>0,'options'=>$options]),'changed');
            $saved=\Services::get($id,'',true);
            Fleet::require(($saved['options'] ?? null)===$options && ($saved['status'] ?? '')==='waiting'
                && (int)$saved['owner_id']===$item['customer'] && (int)$saved['product_id']===$item['product_id'],'changed');
            $ref=$binding+['staff'=>$staff,'time'=>time(),'customer'=>$item['customer'],'product_id'=>$item['product_id'],
                'previous_status'=>$item['local_status'],'fingerprint'=>$snapshot['local']];
            $this->store->put("fleet.detached.$id",$ref);
            $this->store->put("fleet.detach-log.$id.".bin2hex(random_bytes(10)),$ref);
            $this->claims->put("service.$id",['scope'=>$this->api->accountKey(),'provider'=>$this->provider,'remote'=>'','detached'=>true]);
            $this->claims->delete("remote.$this->provider.$sid");
            foreach (["owner.$sid","binding.$id","state.$id","pool-size.$id"] as $key) {
                $this->store->delete($key);
                Fleet::require($this->store->get($key)===null,'changed');
            }
            Fleet::require($this->claims->get("remote.$this->provider.$sid")===null
                && $this->store->get("fleet.detached.$id")===$ref,'changed');
            return [['status'=>'detached','local_status'=>'waiting']+$item];
        };
        return $this->store->locked("sync.$id",fn()=>$this->store->locked($tool,fn()=>
            $this->claims->locked('claim',fn()=>$this->store->locked('bindings',fn()=>\WDB::transaction($commit)))));
    }
}
