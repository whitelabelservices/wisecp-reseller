<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

defined('CORE_FOLDER') or exit;

final class ToolJournal
{
    public function __construct(private readonly ToolContext $c) {}

    private function load(): array
    {
        return $this->c->store->get($this->c->key,['revision'=>0,'history'=>[]]);
    }

    // Expiry is entirely local. Keep the operation blocked pending staff review.
    private static function expire(Store $store,string $key,array $state): array
    {
        $p=$state['pending'] ?? [];
        if (!isset($p['since']) || !empty($p['expired'])) return $state;
        $age=time()-(int)$p['since'];
        if ($age<=86400 && (!empty($p['task']) || $age<=120 || isset($p['credential']))) return $state;
        return $store->locked($key,static function() use ($store,$key,$state,$p) {
            $latest=$store->get($key,[]);
            if (($latest['revision'] ?? null)!==($state['revision'] ?? null) || ($latest['pending'] ?? null)!==$p) return $latest;
            unset($latest['pending']['credential']);
            $latest['pending']['expired']=time();
            $latest['history'][0]['status']='unknown';
            $store->put($key,$latest);
            return $latest;
        });
    }

    /** Called by the bounded tools.* batch. Only a previously issued receipt may be queried. */
    public static function pollReceipt(ApiClient $api,Store $store,string $key,array $state): void
    {
        if (empty($state['pending'])) return;
        ToolContext::check((bool)preg_match('/^tools\.([1-9][0-9]*)\.[a-f0-9]{64}$/D',$key,$match));
        if (self::expire($store,$key,$state)!==$state) return;
        $pending=$state['pending'];
        if (empty($pending['task']) || ($state['history'][0]['status'] ?? '')!=='pending') return;
        ToolContext::check(ToolContext::identifier($pending['task']) && is_bool($pending['pve'] ?? null));
        $id=(int)$match[1];
        $current=$store->get($key);
        if (($current['revision'] ?? null)!==$state['revision'] || ($current['pending'] ?? [])!==$pending) return;
        $service=\Services::get($id,'',true);
        ToolContext::check(($service['module'] ?? '')==='WhiteLabelServices' && ($service['type'] ?? '')==='server'
            && ($service['status'] ?? '')==='active' && (int)($service['id'] ?? 0)===$id
            && $api->serverId()>0 && (int)($service['options']['server_id'] ?? 0)===$api->serverId()
            && !$store->get('terminated.'.$id) && time()-(int)$pending['since']<=86400);
        $config=$service['options']['config'] ?? [];
        $vmId=$state['vm_id'] ?? '';
        ToolContext::check(is_string($vmId) && ($current['vm_id'] ?? '')===$vmId);
        $c=new ToolContext($api,$id,$config,[],[],false,$vmId);
        ToolContext::check($key===$c->key);
        $journal=new self($c);
        $fresh=$journal->load();
        if (($fresh['revision'] ?? null)!==$state['revision'] || ($fresh['pending'] ?? [])!==$pending) return;
        if (!$pending['pve']) $c->loadMethods();
        $journal->snapshot(true,$state['revision']);
    }

    public function snapshot(bool $strict=false,?int $expected=null): array
    {
        $c = $this->c;
        $state = self::expire($c->store,$c->key,$this->load());
        $pending = $state['pending'] ?? [];
        if ($expected!==null && $expected!==$state['revision']) return [];
        if (!empty($pending['task']) && ($state['history'][0]['status'] ?? '')==='pending') {
            $status = 'pending';
            try {
                ToolContext::check(ToolContext::identifier($pending['task']));
                if ($pending['pve']) $status = $c->pve->task($pending['task']);
                elseif ($c->has('GET /service/*/tasks/*')) {
                    $r = $c->api->request('GET',$c->base.'/tasks/'.$pending['task']);
                    $task = $r['task'] ?? $r;
                    ToolContext::check(is_array($task));
                    foreach ([$r,$task] as $row) {
                        ToolContext::check((string)($row['service_id'] ?? $c->sid)===$c->sid
                            && (string)($row['vmid'] ?? $c->vmid)===$c->vmid
                            && (string)($row['vm_id'] ?? $c->vmid)===$c->vmid);
                        foreach (['taskid','task_id','id'] as $field) {
                            ToolContext::check((string)($row[$field] ?? $pending['task'])===$pending['task']);
                        }
                    }
                    $status = match ($task['status'] ?? '') {
                        'completed','success','successful'=>'success', 'failed','error'=>'failed', default=>'pending',
                    };
                } elseif ($strict) throw new \RuntimeException('Missing receipt permission.');
            } catch (\Throwable $e) {
                if ($strict) throw new \RuntimeException('Unconfirmed service task.',(int)$e->getCode());
            }
            if (in_array($status,['success','failed'],true)) {
                if ($status==='success' && $state['history'][0]['tool']==='reset-password'
                    && ($task['password_changed'] ?? false)!==true) $status='unknown';
                $this->finish($state['revision'],$status);
                $state=$this->load();
            }
        }
        $review=isset($state['pending']) && (($state['history'][0]['status'] ?? '')==='unknown'
            || time()-(int)$state['pending']['since']>86400 || (empty($state['pending']['task']) && time()-(int)$state['pending']['since']>120));
        return ['review'=>$review,'revision'=>$this->revision($state),'history'=>$state['history'],'pending'=>isset($state['pending'])];
    }

    /** Called by an authorized administrator after checking a receiptless power command. Never retries it. */
    public static function reviewPower(ApiClient $api,int $localId,int $expectedRevision,string $expectedTool,int $adminId,string $vmId=''): void
    {
        ToolContext::check(isset(ToolContext::POWER[$expectedTool]));
        self::review($api,$localId,$expectedRevision,$expectedTool,$adminId,$vmId,false);
    }

    public static function reviewable(array $state): bool
    {
        $p=$state['pending'] ?? [];
        $row=$state['history'][0] ?? [];
        $tool=$row['tool'] ?? '';
        $action=$row['action'] ?? '';
        if (!is_string($tool) || ($row['status'] ?? '')!=='unknown' || empty($p['expired'])
            || isset($p['credential']) || !is_int($p['since'] ?? null)) return false;
        if (empty($p['terminal_review']) && time()-$p['since']<=(empty($p['task'])?120:86400)) return false;
        if (isset(ToolContext::POWER[$tool])) {
            return $action==='execute' && (($p['task'] ?? null)!=='' || ($p['pve'] ?? null)!==false);
        }
        return in_array($action,ToolContext::ACTIONS[$tool] ?? [],true);
    }

    /** Only local acknowledgement. Never send a second command or infer its outcome. */
    public static function reviewTask(ApiClient $api,int $localId,int $expectedRevision,string $expectedTool,int $adminId,string $vmId=''): void
    {
        self::review($api,$localId,$expectedRevision,$expectedTool,$adminId,$vmId,true);
    }

    private static function review(ApiClient $api,int $localId,int $expectedRevision,string $expectedTool,int $adminId,string $vmId,bool $task): void
    {
        ToolContext::check($adminId>0 && $localId>0 && $expectedRevision>0);
        $store=new Store($api->accountKey());
        $local=static function() use ($api,$store,$localId): array {
            $s=\Services::get($localId,'',true);
            ToolContext::check(($s['module'] ?? '')==='WhiteLabelServices' && ($s['type'] ?? '')==='server'
                && ($s['status'] ?? '')==='active' && (int)($s['id'] ?? 0)===$localId
                && $api->serverId()>0 && (int)($s['options']['server_id'] ?? 0)===$api->serverId()
                && !$store->get('terminated.'.$localId) && !$store->get('pending.'.$localId));
            $config=$s['options']['config'] ?? [];
            ToolContext::check(!array_key_exists('wls_ready',$config) || in_array($config['wls_ready'],[true,1,'1'],true));
            return $config;
        };
        $config=$local();
        $c=new ToolContext($api,$localId,$config,[],[],false,$vmId);
        $service=$api->request('GET',$c->base)['service'] ?? [];
        ToolContext::check((string)($service['id'] ?? $service['service_id'] ?? '')===$c->sid
            && strtolower($service['status'] ?? '')==='active'
            && in_array($c->vm['status'] ?? '',['running','stopped'],true)
            && in_array($c->vm['built'] ?? null,[true,1,'1'],true)
            && in_array($c->vm['locked'] ?? null,[false,0,'0',''],true));
        $store->locked($c->key,static function() use ($store,$c,$local,$config,$localId,$expectedRevision,$expectedTool,$adminId,$task) {
            $binding=$store->get('binding.'.$localId);
            $state=$store->get($c->key);
            $row=$state['history'][0] ?? [];
            ToolContext::check($local()===$config && ($binding['local_id'] ?? null)===$localId
                && (string)($binding['service_id'] ?? '')===$c->sid && ($c->pool
                    ? (($binding['pool'] ?? null)===true && ($binding['vm_id'] ?? null)==='' && ($state['vm_id'] ?? null)===$c->vmid)
                    : (string)($binding['vm_id'] ?? '')===$c->vmid)
                && $store->get('owner.'.$c->sid)===$localId && ($state['local_id'] ?? null)===$localId
                && ($state['revision'] ?? null)===$expectedRevision && ($row['tool'] ?? '')===$expectedTool
                && ($row['status'] ?? '')==='unknown'
                && ($task ? self::reviewable($state) : (($row['action'] ?? '')==='execute'
                    && ($state['pending']['task'] ?? null)==='' && ($state['pending']['pve'] ?? null)===false)));
            $state['history'][0]=['status'=>'reviewed','previous_status'=>'unknown','reviewed_by'=>$adminId,'reviewed_at'=>time()]+$row;
            unset($state['pending']);
            ++$state['revision'];
            $store->put($c->key,$state);
        });
    }

    private function revision(array $state): string
    {
        return $this->c->pool ? hash('sha256',$this->c->key.'|'.$state['revision']) : (string)$state['revision'];
    }

    public function claim(string $revision,string $tool,string $action,int $actor,string $noteProof=''): int
    {
        $c=$this->c;
        $claim=fn()=>$c->store->locked($c->key,function() use ($revision,$tool,$action,$actor,$c,$noteProof) {
            $state=$this->load();
            ToolContext::check(!isset($state['pending']) && $this->revision($state)===$revision);
            $state['local_id']=$c->local;
            if ($c->pool) $state['vm_id']=$c->vmid;
            $state['revision']++;
            $state['pending']=['since'=>time()];
            if ($tool==='snapshots' && $action==='create' && $noteProof!=='') {
                $state['snapshot_proofs']=array_slice([$noteProof=>true]+($state['snapshot_proofs']??[]),0,128,true);
            }
            array_unshift($state['history'],['at'=>time(),'tool'=>$tool,'action'=>$action,'status'=>'pending','actor'=>$actor]);
            $state['history']=array_slice($state['history'],0,100);
            $c->store->put($c->key,$state);
            return $state['revision'];
        });
        if (!$c->pool) return $claim();
        $poolKey='pool.'.$c->local;
        // Fetch remote inventory before locking. A concurrent create/delete or guest
        // operation changes one of the compared records and invalidates this count.
        $versions=[];
        if ($action==='create' && in_array($tool,['server-backups','snapshots'],true)) {
            ToolContext::check((new ToolResources($c))->poolUsage($tool,$versions)<$c->quota($tool));
        }
        return $c->store->locked($poolKey,function() use ($c,$claim,$poolKey,$versions) {
            $pending=$c->store->get($poolKey)['pending'] ?? [];
            ToolContext::check(!$pending || (string)($pending['vm_id'] ?? '')!==$c->vmid);
            foreach ($versions as $key=>$version) ToolContext::check($c->store->get($key)===$version);
            return $claim();
        });
    }

    private function recordPassword(string $sealed): bool
    {
        $c=$this->c;
        if ($sealed==='' || $c->pool) return false;
        $s=\Services::get($c->local,'',true);
        $o=$s['options']??[];
        $config=$o['config']??[];
        if (($s['module']??'')!=='WhiteLabelServices' || ($s['status']??'')!=='active'
            || (int)($s['id']??0)!==$c->local || (int)($o['server_id']??0)!==$c->api->serverId()
            || ($config['wls_account']??'')!==$c->api->accountKey() || ($config['wls_service_id']??'')!==$c->sid
            || ($config['wls_vm_id']??'')!==$c->vmid || $c->store->get('owner.'.$c->sid)!==$c->local) return false;
        $o['login']['password']=$sealed;
        return (bool)\Services::set($c->local,['options'=>$o]);
    }

    public function finish(int $revision,string $status,string $task='',bool $pve=false,#[\SensitiveParameter] string $sealed=''): void
    {
        $c=$this->c;
        $c->store->locked($c->key,function() use ($revision,$status,$task,$pve,$c,$sealed) {
            $state=$this->load();
            if ($state['revision']!==$revision || !isset($state['pending']) || !empty($state['pending']['expired'])) return;
            if ($state['history'][0]['tool']==='reset-password') {
                if (!$c->pool) {
                    if ($status==='pending' && $sealed!=='') $state['pending']['credential']=$sealed;
                    if ($status==='success' && !empty($state['pending']['task'])
                        && !$this->recordPassword($state['pending']['credential']??'')) {
                        $status='unknown';
                        $state['pending']['expired']=time();
                        $state['pending']['terminal_review']=true;
                    }
                    if ($status!=='pending') unset($state['pending']['credential']);
                }
                if ($status==='unknown' && !empty($state['pending']['task'])) {
                    $state['pending']['expired']=time();
                    $state['pending']['terminal_review']=true;
                }
            }
            $state['history'][0]['status']=$status;
            if ($status==='pending' || $status==='unknown') $state['pending']+=compact('task','pve');
            else unset($state['pending']);
            $c->store->put($c->key,$state);
        });
    }
}
