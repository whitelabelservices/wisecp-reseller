<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use RuntimeException, Services, Throwable;
defined('CORE_FOLDER') or exit;

final class Lifecycle
{
    private Store $store;
    private Store $claims;
    public function __construct(private ApiClient $api,?Store $store=null,?Store $claims=null)
    {
        $this->store=$store??new Store($api->accountKey());
        $this->claims=$claims??$store??new Store('local-services');
    }

    /** A lost reply is not evidence that a charge failed. A human must reconcile it. */
    public function once(string $key,int $local,array $input,callable $send,?callable $validateLocal=null): array
    {
        $hash=hash('sha256',json_encode($input,JSON_THROW_ON_ERROR));
        $credit=str_starts_with($key,'credit.');
        $journal=$credit?$this->claims:$this->store;
        $op='op.'.($credit?$this->api->providerKey().'.':'').$key;
        $cached=$journal->locked($op,function() use ($op,$hash,$local,$journal,$validateLocal) {
            $row=$journal->get($op);
            if ($row) {
                if ($row['hash']!==$hash || $row['status']!=='done') throw new RuntimeException('WLS operation requires reconciliation.');
                return $row['receipt'];
            }
            if ($validateLocal) $validateLocal();
            $intent=['status'=>'sending','hash'=>$hash,'local_id'=>$local,'created_at'=>time()];
            $journal->put($op,$intent);
            // A local setting can change during persistence. Still under the same lock,
            // undo only our exact marker on a local rejection before dispatch is possible.
            if ($validateLocal) {
                try { $validateLocal(); }
                catch (Throwable $error) {
                    if ($journal->get($op)===$intent) $journal->delete($op);
                    throw $error;
                }
            }
            return null;
        });
        if ($cached!==null) return $cached;
        try {
            $receipt=$send();
            if (!is_array($receipt)) throw new RuntimeException('Missing WLS receipt.');
            $journal->put($op,['status'=>'done','hash'=>$hash,'local_id'=>$local,'receipt'=>$receipt,'created_at'=>time()]);
            return $receipt;
        } catch (Throwable $e) {
            $this->review($key,$local,'Check provider before retrying.');
            throw $e;
        }
    }

    public function review(string $key,int $local,string $message,string $invoice=''): void
    {
        if ($this->store->get('review.'.$key)) return;
        $this->store->put('review.'.$key,['local_id'=>$local,'invoice_id'=>$invoice,'message'=>$message,'created_at'=>time(),'status'=>'pending']);
    }

    public static function allowed(string $mode,array $request): bool
    {
        return empty($request['revoked']) && ($mode==='auto' || ($mode==='manual' && ($request['approved']??false)===true));
    }

    public static function item(array $response,int $product): string
    {
        $items=$response['items']??[];
        if (isset($items['id'])) $items=[$items];
        $matches=[];
        foreach ($items as $item) {
            if (isset($item['type']) && strtolower($item['type'])!=='hosting') continue;
            if (isset($item['product_id']) && (int)$item['product_id']!==$product) continue;
            if (ctype_digit((string)($item['id']??'')) && (int)$item['id']>0) $matches[]=(string)$item['id'];
        }
        if (count($matches)!==1) throw new RuntimeException('WLS order requires manual matching.');
        return $matches[0];
    }

    public static function ready(array $vm): bool
    {
        return filter_var($vm['built']??false,FILTER_VALIDATE_BOOL) && ($vm['status']??'')==='running'
            && filter_var($vm['locked']??true,FILTER_VALIDATE_BOOL,FILTER_NULL_ON_FAILURE)===false;
    }

    private function local(int $id): array
    {
        $s=Services::get($id,'',true);
        if (!$id || ($s['module']??'')!=='WhiteLabelServices' || ($s['type']??'')!=='server'
            || (int)($s['options']['server_id']??0)!==$this->api->serverId() || !$this->api->serverId()
            || ($s['options']['config']['wls_account']??$this->api->accountKey())!==$this->api->accountKey())
            throw new RuntimeException('WLS server or service mismatch.');
        return $s;
    }

    private function claim(int $id,string $remote=''): void
    {
        $scope=$this->api->accountKey();
        $provider=$this->api->providerKey();
        $this->claims->locked('claim',function() use ($id,$scope,$provider,$remote){
            $key="service.$id";
            $claim=$this->claims->get($key);
            $owner="remote.$provider.$remote";
            if (($claim && ($claim['scope']!==$scope || $claim['provider']!==$provider ||
                ($remote!=='' && $claim['remote']!=='' && $claim['remote']!==$remote)))
                || ($remote!=='' && $this->claims->get($owner,$id)!==$id)) throw new RuntimeException('WLS service already claimed.');
            if ($remote!=='' && $this->claims->get("orphan-cancel.$provider.$remote"))
                throw new RuntimeException('Cancellation requires reconciliation.');
            if ($remote==='' && !empty($claim['detached'])) throw new RuntimeException('Manual binding required.');
            if ($remote!=='') $this->claims->put($owner,$id);
            if (!$claim || $remote!=='') $this->claims->put($key,compact('scope','provider','remote'));
        });
    }

    private function record(int $id,string $remote,string $vm): array
    {
        $this->claim($id,$remote);
        return $this->store->locked('bindings',function() use ($id,$remote,$vm) {
            $current=$this->store->get("binding.$id");
            $owner=$this->store->get("owner.$remote");
            if (($owner && $owner!==$id) || ($current && ($current['service_id']!==$remote ||
                ($current['vm_id']!=='' && $vm!=='' && $current['vm_id']!==$vm)))) throw new RuntimeException('Conflicting WLS binding.');
            $binding=['local_id'=>$id,'service_id'=>$remote,'vm_id'=>$vm?:($current['vm_id']??'')];
            if (!empty($current['pool'])) {
                if ($binding['vm_id']!=='') throw new RuntimeException('A WLS pool cannot bind a single VM.');
                $binding['pool']=true;
            }
            $this->store->put("owner.$remote",$id);
            $this->store->put("binding.$id",$binding);
            return $binding;
        });
    }

    private function config(array $link): array
    {
        return ['wls_service_id'=>$link['service_id'],'wls_vm_id'=>$link['vm_id'],'wls_account'=>$this->api->accountKey()];
    }

    private function paidOrder(array $s,bool $fulfilling=false): void
    {
        $orderId=(int)($s['order_id']??0);
        $invoiceId=(int)($s['invoice_id']??0);
        if ((!in_array($s['status'],['waiting','inprocess'],true) && !($fulfilling && $s['status']==='active')) || !$orderId || !$invoiceId)
            throw new RuntimeException('A paid WISECP order is required.');
        $order=\Orders::get($orderId);
        $invoice=\Invoices::get($invoiceId);
        if (!in_array($order['status']??'',['waiting','inprocess','active'],true)
            || (int)($order['user_id']??0)!==(int)$s['owner_id'] || (int)($order['invoice_id']??0)!==$invoiceId
            || ($invoice['status']??'')!=='paid' || (int)($invoice['user_id']??0)!==(int)$s['owner_id'])
            throw new RuntimeException('Unpaid, cancelled or mismatched WISECP order.');
    }

    private function confirmOrder(array $input,array $initial,array $payload): void
    {
        $id=(int)$initial['id'];
        $current=$this->local($id);
        $this->paidOrder($current);
        $changed=PlanChange::cycle($current)!==$payload['cycle']
            || (int)($current['quantity']??1)!==1 || (int)($current['qty']??1)!==1
            || ($initial['options']['creation_info']??[])!==($current['options']['creation_info']??[]);
        foreach (['id','owner_id','order_id','invoice_id','product_id'] as $key) {
            $expected=(int)($initial[$key]??0);
            if ((int)($current[$key]??0)!==$expected || (int)($input[$key]??$expected)!==$expected) $changed=true;
        }
        $creation=$current['options']['creation_info']??[];
        if ($changed || !empty($creation['wls_review']) || !empty($current['options']['config']['wls_detached'])
            || (int)($creation['wls_product_id']??$payload['product_id'])!==$payload['product_id']) {
            $this->review("order.$id",$id,'Review changed WISECP order, product or period.');
            throw new RuntimeException('WISECP order changed. Review the current selection.');
        }
    }

    public function create(array $service,array $product): array
    {
        $id=(int)$service['id'];
        $fresh=$this->local($id);
        if (!in_array($fresh['status'],['waiting','inprocess','active'],true)) throw new RuntimeException('WLS order is not eligible.');
        $existing=$this->store->get("binding.$id");
        if ($existing) {
            if ($this->store->get("terminated.$id") || $this->store->get("op.terminate.$id"))
                throw new RuntimeException('Resolve WLS termination before reactivation.');
            if ($this->store->get('owner.'.$existing['service_id'])!==$id) throw new RuntimeException('WLS binding conflict.');
            $current=$fresh['options']['config']??[];
            foreach ($this->config($existing) as $key=>$value) {
                if (isset($current[$key]) && (string)$current[$key]!==$value) throw new RuntimeException('WLS binding conflict.');
            }
            if (!empty($existing['pool']) && $fresh['status']==='active' && !empty($current['wls_ready'])
                && CloudPool::isPool($current) && !$this->store->get("pending.$id")) {
                return ['status'=>'active','config'=>$current,'established'=>true];
            }
            if (($fresh['status']!=='active' || $existing['vm_id']==='') && !$this->store->get("pending.$id")) {
                $this->store->put("pending.$id",['started'=>time(),'next'=>time(),'attempt'=>0,
                    'local_id'=>$id,'initial'=>$existing['vm_id']==='' && (bool)$this->store->get("op.order.$id"),
                    'reactivate'=>$existing['vm_id']!=='','generation'=>bin2hex(random_bytes(12))]);
            }
            if ($existing['vm_id']==='' && !empty($this->store->get("pending.$id")['initial'])) {
                return $this->provisioningResult($id,$existing);
            }
            return ['status'=>$fresh['status']==='active'?'active':'inprocess','config'=>$this->config($existing)];
        }
        if (!empty($fresh['options']['config']['wls_detached']) || $this->store->get("fleet.detached.$id"))
            throw new RuntimeException('Manual binding required.');
        $this->paidOrder($fresh);
        if (!empty($fresh['options']['config']['wls_service_id'])) throw new RuntimeException('Existing WLS service must be matched.');
        $options=$service['options'];
        $creation=$options['creation_info']??[];
        $creation+=($product['module_data']['creation_info']??$product['module_data']??[]);
        $options['creation_info']=$creation;
        $pid=(string)($creation['wls_product_id']??'');
        if (!ctype_digit($pid) || !(int)$pid || !empty($creation['wls_review'])) throw new RuntimeException('Review WLS plan settings.');
        $plan=(new Catalog($this->api))->plan($pid);
        $payload=Catalog::orderPayload($options,$service,$product,$plan);
        $confirm=fn()=>$this->confirmOrder($service,$fresh,$payload);
        $confirm();
        $quote=$this->checkOrderCost($id,$payload,$creation['wls_source_currency']??null);
        $confirm();
        if (!$this->store->get("op.order.$id")) $this->confirmOrderPolicy($id);
        $this->claim($id);
        $receipt=$this->once("order.$id",$id,$payload,function() use ($payload,$pid,$quote) {
            $r=$this->api->request('POST',"/order/$pid",$payload);
            $receipt=['remote'=>self::item($r,(int)$pid),'order'=>$r['order_num']??''];
            if ($quote===null) return $receipt+['invoice'=>(string)($r['invoice_id']??'')];
            // A confirmed service survives an absent or ambiguous billing reference.
            try { $invoice=self::renewalInvoiceId($r); }
            catch (Throwable) { $invoice=''; }
            return $receipt+compact('invoice','quote');
        },function() use ($confirm,$id) {
            $confirm();
            $this->confirmOrderPolicy($id);
        });
        $link=$this->record($id,$receipt['remote'],'');
        if (CloudPool::matches($creation)) $link=$this->poolBinding($id,$link);
        $this->store->put("pending.$id",['local_id'=>$id,'initial'=>true,'started'=>time(),'next'=>time(),'attempt'=>0]);
        $this->settle($id,$receipt['remote'],$receipt['invoice'],$confirm,
            $receipt['quote']??null);
        return $this->provisioningResult($id,$link);
    }

    private function provisioningResult(int $id,array $link): array
    {
        // A confirmed service may be active for several minutes before it has a VM.
        // WISECP pre-fills login fields at checkout. Never deliver those placeholders.
        $local=$this->local($id);
        $active=$local['status']==='active';
        try {
            $remote=$this->remoteService($link['service_id']);
            $this->saveState($id,$remote,'creating');
            $this->paidOrder($this->local($id),true);
            $active=$active || strtolower((string)($remote['status']??''))==='active';
        } catch (RuntimeException) {
            // Keep the binding and receipt. The worker can confirm the status later.
        }
        $config=$this->config($link)+['wls_ready'=>false];
        if (!empty($link['pool'])) $config['wls_pool']=true;
        return ['status'=>$active?'active':'inprocess','config'=>$config,
            'login'=>['username'=>'','password'=>''],'established'=>false];
    }

    private function saveState(int $id,array $service,string $power): void
    {
        $state=['status'=>$service['status']??'','next_due'=>$service['next_due']??'','power'=>$power,'time'=>time()];
        if (($city=ServiceRegion::selected($service))!=='' && !empty($service['id'])) {
            $state+=['service_id'=>(string)$service['id'],'location'=>$city];
        }
        $this->store->put("state.$id",$state);
    }

    private function remoteService(string $remote): array
    {
        if (!ctype_digit($remote) || !(int)$remote) throw new RuntimeException('Invalid WLS service.');
        $svc=$this->api->request('GET',"/service/$remote")['service']??[];
        if ((string)($svc['id']??'')!==$remote) throw new RuntimeException('Unconfirmed WLS ownership.');
        return $svc;
    }

    private function inspect(string $remote,string $vm='',?array $svc=null): array
    {
        $svc??=$this->remoteService($remote);
        $found=ToolContext::vmId($this->api->request('GET',"/service/$remote/vms"),$remote);
        if ($found==='' && $vm==='') return [$svc,'',[]];
        if (!$found || ($vm!=='' && $found!==$vm)) throw new RuntimeException('Unconfirmed WLS VM.');
        return [$svc,$found,ToolContext::vmDetail($this->api->request('GET',"/service/$remote/vms/$found"),$remote,$found)];
    }

    public function bind(int $localId,string $remoteId,string $vmId): void
    {
        $s=$this->local($localId);
        if (CloudPool::isPool($s['options']['config']??[]) || CloudPool::matches($s['options']['creation_info']??[])
            || !empty($this->store->get("binding.$localId")['pool']))
            throw new RuntimeException('A WLS pool cannot bind a single VM.');
        if (($s['options']['config']['wls_service_id']??$remoteId)!==$remoteId || $s['status']==='cancelled')
            throw new RuntimeException('Check current WLS binding.');
        [$svc,$vm]=$this->inspect($remoteId,$vmId);
        if (!$vm || !in_array(strtolower($svc['status']??''),['active','suspended'],true)) throw new RuntimeException('WLS VM unavailable.');
        $link=$this->record($localId,$remoteId,$vm);
        $options=$s['options'];
        $options['config']=array_replace($options['config']??[],$this->config($link));
        if (!empty($options['config']['wls_detached']) || $this->store->get("fleet.detached.$localId")) {
            unset($options['config']['wls_detached']);
            $options['config']['wls_ready']=false;
        }
        if (!Services::set($localId,['options'=>$options])) throw new RuntimeException('Local binding requires reconciliation.');
    }

    private function link(int $id): array
    {
        $s=$this->local($id);
        $link=$this->store->get("binding.$id");
        if (!$link || $this->store->get('owner.'.$link['service_id'])!==$id ||
            array_diff_assoc($this->config($link),array_intersect_key($s['options']['config']??[],$this->config($link)))) throw new RuntimeException('WLS service is not linked.');
        return $link;
    }

    private function retryVm(int $id,array $pending): void
    {
        $age=time()-$pending['started'];
        $pending['attempt']++;
        // Match the WHMCS polling windows. During the first half hour every
        // WISECP cron pass may check, even if the previous job ran a few seconds late.
        $delay=match (true) {
            $age<1800=>0, $age<21600=>300, $age<86400=>900, default=>3600,
        };
        $pending['next']=time()+$delay;
        if ($age>=86400) $this->review("vm.$id",$id,'Provisioning overdue.');
        $this->store->put("pending.$id",$pending);
    }

    private function poolBinding(int $id,array $link): array
    {
        return $this->store->locked('bindings',function() use ($id,$link) {
            if ($link['vm_id']!=='' || $link!==$this->store->get("binding.$id")
                || $this->store->get('owner.'.$link['service_id'])!==$id)
                throw new RuntimeException('Check WLS pool ownership.');
            $link['pool']=true;
            $this->store->put("binding.$id",$link);
            return $link;
        });
    }

    private function syncPool(int $id,array $link,array $remote,?array $pending): void
    {
        $active=strtolower((string)($remote['status']??''))==='active';
        $this->saveState($id,$remote,$active?'pool':'pending');
        if (!$active || !$pending) return;
        $receipt=$this->store->get("op.order.$id");
        if (($receipt['status']??'')!=='done' || ($receipt['local_id']??null)!==$id
            || ($receipt['receipt']['remote']??null)!==$link['service_id'] || $link['vm_id']!=='')
            throw new RuntimeException('Unconfirmed WLS pool order.');
        // A paid pool is ready when WLS allocates the resources, even if the customer owns zero VMs.
        $base='/service/'.$link['service_id'];
        $resources=CloudPool::capacity($this->api->request('GET',$base.'/resources'));
        $members=CloudPool::inventory($this->api->request('GET',$base.'/vms'),$link['service_id']);
        if (min($resources['total'])<=0) throw new RuntimeException('Missing WLS resources.');
        $s=$this->local($id);
        $this->paidOrder($s,true);
        if ($s['status']!=='active' || $this->link($id)!==$link) throw new RuntimeException('Check local pool.');
        if (empty($link['pool'])) $link=$this->poolBinding($id,$link);
        $options=$s['options'];
        $options['config']=array_replace($options['config']??[],$this->config($link),['wls_pool'=>true,'wls_ready'=>true]);
        $options['established']=true;
        $options['login']=['username'=>'','password'=>''];
        unset($options['ip'],$options['config']['ipv4'],$options['config']['ipv6']);
        if (!Services::set($id,['options'=>$options])) throw new RuntimeException('Failed saving WLS pool.');
        $this->store->put("pool-size.$id",['service_id'=>$link['service_id'],'count'=>count($members),'time'=>time()]);
        $this->finishDelivery($id,$this->local($id));
    }

    public function sync(int $localId): void
    {
        $this->store->locked("sync.$localId",function() use ($localId) {
            $id=$localId;
            $link=$this->link($id);
            $pending=$this->store->get("pending.$id");
            $s=$this->local($id);
            if ($s['status']==='cancelled') {
                if (!empty($pending['initial']) && !$link['vm_id']) $this->reviewEarlyCancel($id);
                $this->store->delete("pending.$id");
                return;
            }
            $remote=$this->remoteService($link['service_id']);
            $active=strtolower((string)($remote['status']??''))==='active';
            $initial=$pending && ($pending['initial'] ?? (!$link['vm_id'] && $this->store->get("op.order.$id")));
            if ($pending && !in_array($s['status'],['waiting','inprocess','active'],true)) return;
            if ($initial) {
                $this->saveState($id,$remote,$active?'creating':'pending');
                try {
                    $this->paidOrder($s,true);
                    $this->store->delete("review.payment.$id");
                } catch (RuntimeException) {
                    $this->review("payment.$id",$id,'Local payment changed. Activation and access are on hold.');
                    $this->store->put("pending.$id",['next'=>time()+300]+$pending);
                    return;
                }
                if (!$active) {
                    $this->retryVm($id,$pending);
                    return;
                }
                if ($s['status']!=='active') {
                    $options=$s['options'];
                    if (empty($options['config']['wls_ready'])) {
                        $options['login']=['username'=>'','password'=>''];
                        $options['config']['wls_ready']=false;
                        $options['established']=false;
                        if (!Services::set($id,['options'=>$options])) throw new RuntimeException('Unable to clear placeholder login.');
                    }
                    $this->paidOrder($this->local($id));
                    $this->activateService($id);
                }
            }
            if (!empty($link['pool']) || ($initial && $link['vm_id']==='' && CloudPool::matches($s['options']['creation_info']??[]))) {
                $this->syncPool($id,$link,$remote,$pending?:null);
                return;
            }
            [, $vm,$detail]=$this->inspect($link['service_id'],$link['vm_id'],$remote);
            $this->saveState($id,$remote,$detail['status']??($pending?'creating':''));
            if (!$pending) {
                // Older WLS installs kept IPv4 in module config alone. Never change a manually assigned address.
                if ($active && $vm!=='' && $vm===$link['vm_id'] && self::ready($detail)
                    && filter_var($detail['ipv4']??'',FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) {
                    $fresh=$this->local($id);
                    $options=$fresh['options'];
                    if ($fresh['status']==='active' && empty($options['ip']) && !empty($options['config']['wls_ready'])
                        && ($options['config']['ipv4']??null)===$detail['ipv4'] && $this->link($id)===$link) {
                        $options['ip']=$detail['ipv4'];
                        if (!Services::set($id,['options'=>$options])) throw new RuntimeException('Unable to update WISECP IP.');
                    }
                }
                return;
            }
            $s=$this->local($id);
            if (!in_array($s['status'],['waiting','inprocess','active'],true)) return;
            $reactivate=!empty($pending['reactivate']) && $vm!=='' && $link['vm_id']===$vm;
            if ($reactivate && $active && ($detail['status']??'')==='stopped') {
                $this->once('resume.'.$id.'.'.$pending['generation'],$id,$link,fn()=>['started'=>$this->power($id,true)]);
            }
            $savedLogin=$reactivate && !empty($s['options']['config']['wls_ready']) && !empty($s['options']['login']['password']);
            $hasPassword=is_string($detail['password']??null) && trim($detail['password'])!=='' && !preg_match('/^\*+$/D',$detail['password']);
            if (!$vm || !$active || !self::ready($detail)
                || !filter_var($detail['ipv4']??'',FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)
                || (!$hasPassword && !$savedLogin)) {
                $this->retryVm($id,$pending);
                return;
            }
            if ($initial) {
                if ($s['status']!=='active') return;
                $this->paidOrder($s,true);
            }
            if ($this->link($id)!==$link) throw new RuntimeException('WLS service binding changed.');
            $options=$s['options'];
            $options['config']=array_replace($options['config']??[],$this->config(['vm_id'=>$vm]+$link));
            $options['established']=true;
            $options['ip']=$detail['ipv4'];
            $options['login']['username']=$detail['username']??'root';
            $options['config']['wls_ready']=true;
            if ($hasPassword) $options['login']['password']=\Crypt::encode($detail['password'],\Config::get('crypt/user'));
            if (empty($options['login']['password'])) throw new RuntimeException('Cannot store WLS access details.');
            foreach (['ipv4','ipv6'] as $key) if (!empty($detail[$key])) $options['config'][$key]=$detail[$key];
            if (!Services::set($id,['options'=>$options])) throw new RuntimeException('Failed saving WLS service.');
            $this->record($id,$link['service_id'],$vm);
            if (!$initial && in_array($this->local($id)['status'],['waiting','inprocess'],true)) $this->activateService($id);
            $s=$this->local($id);
            if ($s['status']!=='active') return;
            if ($initial) $this->paidOrder($s,true);
            $this->finishDelivery($id,$s);
        });
    }

    private function finishDelivery(int $id,array $s): void
    {
        $this->store->delete("pending.$id");
        $this->store->delete("review.vm.$id");
        $this->store->delete('review.job.'.hash('sha256',"pending.$id"));
        $name=\Products::get((int)$s['product_id'])['options']['activation_notification']??'service-activation';
        if ($name!=='none' && !Services::activation_notice_sent($s)) {
            $r=\Notification::dispatch('service',$name,['service'=>$s]);
            if (\Notification::reached_client($r)) Services::mark_activation_notice_sent($id);
            elseif (($r['status']??'')!=='disabled') $this->review("notice.$id",$id,'Check delivery of the activation notification.');
        }
    }

    private function activateService(int $id): void
    {
        if (!Services::change_status($id,'active',['module_completed'=>true,'module_action'=>'create','apply_on_module'=>false])) {
            throw new RuntimeException('Activation failed.');
        }
    }

    private function poolPower(int $id,array $link,bool $start): bool
    {
        return $this->store->locked("pool.$id",function() use ($id,$link,$start) {
            $sid=$link['service_id'];
            $key="suspended-pool.$id";
            $record=$this->store->get($key);
            $service=$this->local($id);
            if ($this->link($id)!==$link || $link['vm_id']!=='' || !CloudPool::isPool($service['options']['config']??[])
                || ($start && $service['status']==='cancelled') || !empty($this->store->get("pool.$id",[])['pending']))
                throw new RuntimeException('Review WLS pool before changing power.');
            if ($start && !$record) return true;
            $remote=$this->remoteService($sid);
            if (strtolower($remote['status']??'')!=='active') throw new RuntimeException('Check WLS pool status.');
            $rows=CloudPool::inventory($this->api->request('GET',"/service/$sid/vms"),$sid);
            if (!$record) {
                $record=['service_id'=>$sid,'owner'=>(int)$service['owner_id'],'running'=>[],'generation'=>bin2hex(random_bytes(10))];
                foreach ($rows as $vm=>$row) {
                    if (!in_array($row['status']??null,['running','stopped'],true) || !in_array($row['locked']??null,[false,0,'0'],true))
                        throw new RuntimeException('Wait for the WLS pool tasks.');
                    if ($row['status']==='running') $record['running'][]=(string)$vm;
                }
                $this->store->put($key,$record);
            }
            if ($record['service_id']!==$sid || (int)$service['owner_id']!==$record['owner'])
                throw new RuntimeException('Pool owner changed.');
            // A VM already stopped by its customer must remain stopped after unsuspension.
            foreach ($record['running'] as $vm) {
                $row=$rows[$vm]??null;
                if (!$row || $row['status']===($start?'running':'stopped')) continue;
                $path="/service/$sid/vms/$vm";
                if (!in_array($row['locked']??null,[false,0,'0'],true) || $row['status']!==($start?'stopped':'running')
                    || !empty($this->store->get("tools.$id.".hash('sha256',$path),[])['pending']))
                    throw new RuntimeException('Wait for the WLS VM task.');
                $verb=$start?'start':'stop';
                $this->once("pool-power.$id.".$record['generation'].".$vm.$verb",$id,[$sid,$vm,$verb],
                    function() use ($path,$verb,$id,$link,$vm,$record,$start) {
                        $current=$this->local($id);
                        if ($this->link($id)!==$link || (int)$current['owner_id']!==$record['owner']
                            || ($start && $current['status']==='cancelled')) throw new RuntimeException('WLS pool changed.');
                        $result=$this->api->request('POST',"$path/$verb",['vmid'=>$vm]);
                        if (!$result || PlanChange::failed($result)) throw new RuntimeException('WLS power action failed.');
                        return ['accepted'=>true];
                    });
            }
            if ($start) $this->store->delete($key);
            return true;
        });
    }

    public function power(int $id,bool $start): bool
    {
        $link=$this->link($id);
        if (!empty($link['pool'])) return $this->poolPower($id,$link,$start);
        [$svc,$vm,$detail]=$this->inspect($link['service_id'],$link['vm_id']);
        if (!$vm || ($start && $this->local($id)['status']==='cancelled')) throw new RuntimeException('WLS power action blocked.');
        $desired=$start?'running':'stopped';
        if (($detail['status']??'')!==$desired) $this->api->request('POST','/service/'.$link['service_id'].'/vms/'.$vm.($start?'/start':'/stop'));
        return true;
    }

    private function reviewEarlyCancel(int $id): void
    {
        $this->review("cancel.$id",$id,'Cancelled during provisioning. Confirm the VM and ongoing billing with WLS.');
    }

    public function cancelLocal(int $id): bool
    {
        $link=$this->link($id);
        if ($link['vm_id'] || !empty($link['pool'])) return $this->power($id,false);
        // A local cancellation can precede VM allocation. Never guess which remote VM to stop.
        $order=$this->store->get("op.order.$id");
        if (($order['status']??'')!=='done' || ($order['receipt']['remote']??null)!==$link['service_id']
            || ($order['local_id']??null)!==$id) throw new RuntimeException('Review WLS service ownership.');
        $this->reviewEarlyCancel($id);
        return true;
    }

    /** Called only after the matching remote service reports a terminal state. */
    private function retireAccess(int $id,array $link,array $request): void
    {
        $fresh=$this->local($id);
        if (!Cancellation::eligible($this->api,$fresh,$request) || $this->link($id)!==$link)
            throw new RuntimeException('WLS cancellation changed.');
        $options=$fresh['options'];
        unset($options['password'],$options['access_hash']);
        $options['login']=['username'=>'','password'=>''];
        $options['config']['wls_ready']=false;
        if ($options!==$fresh['options'] && !Services::set($id,['options'=>$options]))
            throw new RuntimeException('Local service access cleanup pending.');
        $remote=$link['service_id'];
        foreach (["guest.refs.$id.$remote","pool-size.$id"] as $key) $this->store->delete($key);
        foreach ($this->store->entries("menu.$id.",5000) as $key=>$_) $this->store->delete($key);
        foreach ($this->store->entries("tools.$id.",5000) as $key=>$item) {
            $this->store->delete("name.$key");
            if (!isset($item['pending']['credential'])) continue;
            $this->store->locked($key,function() use ($key) {
                $state=$this->store->get($key,[]);
                if (!isset($state['pending']['credential'])) return;
                unset($state['pending']['credential']);
                $state['pending']['expired']=time();
                $state['history'][0]['status']='unknown';
                $this->store->put($key,$state);
            });
        }
    }

    public function terminate(int $id): bool
    {
        [$request,$link,$remote,$hasOp]=$this->store->locked("cancellation.$id",function() use ($id){
            $s=$this->local($id);
            $request=$this->store->get("cancellation.$id",[]);
            if (!Cancellation::eligible($this->api,$s,$request)) {
                $this->review("cancel.$id",$id,'Remote cancellation blocked. Provider billing may continue.');
                throw new RuntimeException('WLS termination requires approval or is disabled.');
            }
            $link=$this->link($id);
            $remote=$link['service_id'];
            if (!$link['vm_id'] && empty($link['pool'])) {
                $this->reviewEarlyCancel($id);
                throw new RuntimeException('Confirm WLS VM before termination.');
            }
            return [$request,$link,$remote,(bool)$this->store->get("op.terminate.$id")];
        });
        $validateTerminate=function() use ($id,$request,$link): void {
            $this->store->locked("cancellation.$id",function() use ($id,$request,$link) {
                $latest=$this->store->get("cancellation.$id",[]);
                if ($latest!==$request || !Cancellation::eligible($this->api,$this->local($id),$latest)
                    || $link!==$this->link($id)
                    || (!empty($link['pool']) && !empty($this->store->get("pool.$id",[])['pending']))) {
                    throw new RuntimeException('WLS cancellation changed.');
                }
            });
        };
        if (!$hasOp) {
            if (!empty($link['pool'])) {
                $this->remoteService($remote);
                $members=CloudPool::inventory($this->api->request('GET',"/service/$remote/vms"),$remote);
                if ($members || !empty($this->store->get("pool.$id",[])['pending'])) {
                    $this->review("cancel.$id",$id,'Resolve customer VMs in the WLS pool before termination.');
                    throw new RuntimeException('WLS pool still contains virtual machines.');
                }
            } else $this->inspect($remote,$link['vm_id']);
            $validateTerminate();
        }
        $this->once("terminate.$id",$id,$link+['generation'=>$request['generation']],function() use ($remote){
            $r=$this->api->request('POST',"/service/$remote/cancel",['id'=>(int)$remote,'immediate'=>true,'reason'=>'Approved WISECP termination']);
            if (empty($r['info']) && empty($r['success'])) throw new RuntimeException('Unconfirmed WLS cancellation.');
            return ['accepted'=>true];
        },$validateTerminate);
        $this->store->locked("cancellation.$id",function() use ($id,$request) {
            $current=$this->store->get("cancellation.$id",$request);
            if (($current['status']??'')==='completed') return;
            if (!empty($current['revoked']) || ($current['generation']??null)!==($request['generation']??null)) {
                $this->review("cancel.$id",$id,'Service reopened after remote cancellation. Verify at provider.');
                throw new RuntimeException('WLS cancellation changed.');
            }
            $current['status']='sent';
            $current['sent_at']??=time();
            $this->store->put("cancellation.$id",$current);
        });
        $svc=$this->api->request('GET',"/service/$remote")['service']??[];
        if ((string)($svc['id']??'')!==$remote || !in_array(strtolower($svc['status']??''),['cancelled','canceled','terminated'],true))
            throw new RuntimeException('WLS cancellation pending confirmation.');
        return $this->store->locked("cancellation.$id",function() use ($id,$link,$request) {
            $latest=$this->store->get("cancellation.$id",[]);
            if (($latest['status']??'')==='completed') return true;
            if (($latest['generation']??null)!==($request['generation']??null)
                || !empty($latest['revoked']) || ($latest['status']??'')!=='sent') {
                $this->review("cancel.$id",$id,'Remote cancellation requires manual reconciliation.');
                throw new RuntimeException('WLS cancellation changed.');
            }
            $this->retireAccess($id,$link,$latest);
            $this->store->put("cancellation.$id",['status'=>'completed']+$latest);
            $this->store->put("terminated.$id",time());
            $this->store->delete("review.cancel.$id");
            return true;
        });
    }

    use Billing;
}
