<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

use RuntimeException, Throwable;

/** A Flex subscription is a pool. VM identity is always scoped to the current request. */
final class CloudPool
{
    private Store $store;
    private string $sid;
    private string $base;
    private string $key;
    private int $owner;

    public function __construct(private ApiClient $api,private int $localId,private array $config)
    {
        $this->sid=(string)($config['wls_service_id']??'');
        self::guard($localId>0 && preg_match('/^[1-9][0-9]*$/D',$this->sid) && self::isPool($config));
        $this->store=new Store($api->accountKey());
        $this->base='/service/'.$this->sid;
        $this->key='pool.'.$localId;
        $this->owner=(int)($this->local()['owner_id']??0);
        self::guard($this->owner>0);
    }

    public static function isPool(array $config): bool
    {
        return ($config['wls_pool']??false)===true;
    }

    /** The six resource mappings are produced by the validated Flex pricing model. */
    public static function matches(array $info): bool
    {
        $resources=[];
        foreach ($info['wls_forms']??[] as $field) {
            $value=$field['quantity']['resource']??null;
            if ($value) $resources[]=$value;
        }
        sort($resources);
        return $resources===['backuplimit','cpu_cores','disk_size','ipamlimit','memory','snapshot_limit'];
    }

    private static function guard(bool $ok): void
    {
        if (!$ok) throw new RuntimeException('WLS pool request cannot be verified.');
    }

    private static function number(mixed $v): int
    {
        self::guard((is_int($v)||is_string($v)) && preg_match('/^(0|[1-9]\d{0,9})$/D',(string)$v) && (int)$v<=2147483647);
        return (int)$v;
    }

    private function local(): array
    {
        $id=$this->localId;
        $s=\Services::get($id,'',true);
        $opts=$s['options']??[];
        $c=$opts['config']??[];
        $b=$this->store->get("binding.$id");
        self::guard(($s['module']??null)==='WhiteLabelServices' && ($s['type']??null)==='server'
            && ($s['status']??null)==='active' && (int)($s['id']??0)===$id
            && (!isset($this->owner) || (int)$s['owner_id']===$this->owner)
            && $this->api->serverId()>0 && (int)($opts['server_id']??0)===$this->api->serverId()
            && self::isPool($c) && ($c['wls_ready']??null)===true && ($c['wls_vm_id']??null)===''
            && $this->config===$c && ($c['wls_account']??'')===$this->api->accountKey()
            && ($b['pool']??null)===true && ($b['vm_id']??null)==='' && ($b['local_id']??null)===$id
            && ($b['service_id']??null)===$this->sid && $this->store->get('owner.'.$this->sid)===$id
            && !$this->store->get("pending.$id") && !$this->store->get("terminated.$id")
            && !$this->store->get("op.terminate.$id") && !$this->store->get("suspended-pool.$id"));
        return $s;
    }

    private function live(): void
    {
        $this->local();
        $s=$this->api->request('GET',$this->base)['service']??[];
        self::guard((string)($s['id']??'')===$this->sid && strtolower($s['status']??'')==='active');
    }

    /** No partial page, mixed service, conflicting ID, duplicate or first-row fallback. */
    public static function inventory(array $response,string $sid): array
    {
        $rows=$response['vms']??null;
        self::guard(is_array($rows) && empty($response['next']) && empty($response['has_more'])
            && empty($response['error']) && empty($response['errors'])
            && self::number($response['total']??count($rows))===count($rows)
            && (string)($response['service_id']??$sid)===$sid);
        $list=array_is_list($rows);
        $result=[];
        foreach ($rows as $key=>$vm) {
            self::guard(is_array($vm));
            $id=ToolContext::vmId(['vms'=>$list?[$vm]:[$key=>$vm]],$sid);
            self::guard($id!=='' && !isset($result[$id]));
            $result[$id]=$vm;
        }
        return $result;
    }

    private function rows(): array
    {
        $rows=self::inventory($this->api->request('GET',$this->base.'/vms'),$this->sid);
        $this->store->put('pool-size.'.$this->localId,['service_id'=>$this->sid,'count'=>count($rows),'time'=>time()]);
        return $rows;
    }

    public function vmIds(): array
    {
        $this->live();
        return array_map('strval',array_keys($this->rows()));
    }

    public function vm(string $vmId): array
    {
        self::guard(ToolContext::identifier($vmId) && in_array($vmId,$this->vmIds(),true));
        $pending=$this->store->get($this->key,[])['pending']??[];
        self::guard(($pending['vm_id']??'')!==$vmId || ($pending['type']??'')!=='delete');
        $vm=ToolContext::vmDetail($this->api->request('GET',$this->base.'/vms/'.$vmId),$this->sid,$vmId);
        $this->local();
        return $vm;
    }

    public static function capacity(array $res): array
    {
        $out=[];
        foreach (['cpu','mem','disk','ips'] as $key) {
            foreach (['limit','total'] as $group) $out[$group][$key]=self::number($res[$group][$key]??null);
            self::guard($out['limit'][$key]<=$out['total'][$key]);
        }
        return $out;
    }

    private function routes(): array
    {
        $routes=[];
        foreach ($this->api->request('GET',$this->base.'/methods')['methods']??[] as $r) {
            if (!is_string($r['route']??null) || !is_string($r['method']??null)
                || !filter_var($r['allowed']??true,FILTER_VALIDATE_BOOL) || !filter_var($r['enabled']??true,FILTER_VALIDATE_BOOL)) continue;
            $path=preg_replace('~@[a-z0-9_]+|\{[a-z0-9_]+\}~i','*','/'.ltrim($r['route'],'/'));
            $routes[strtoupper($r['method']).' '.preg_replace('~^/api/~','/',$path)]=true;
        }
        return $routes;
    }

    private function templates(): array
    {
        $network=$this->api->request('GET',$this->base.'/networks')['network']??[];
        $zones=[];
        foreach ($network['limits']??[] as $entry) {
            if (($entry['type']??'')!=='ipv4') continue;
            foreach ($entry['options']??[] as $option) {
                if (($option['value']??'')!=='public' || ($option['type']??'')!=='ipv4' || (int)($option['max']??0)<1) continue;
                foreach ($option['zones']??[] as $zone) if (is_string($zone)) $zones[]=$zone;
            }
        }
        $choices=array_column($network['zones']??[],'value');
        // In the single-network response WLS omits the selector. Require a matching public pool and template.
        if (!$choices && count($network['ip_required']??[])===1) $choices=$network['ip_required'];
        $zones=array_intersect($zones,$choices);
        $response=$this->api->request('GET',$this->base.'/templates');
        $out=[];
        foreach ($response['templates']??$response as $t) {
            $id=$t['id']??'';
            $ports=$t['interfaces']??[];
            $zone=$ports[0]['zone']??'';
            if (!is_string($id) || !ToolContext::identifier($id) || !is_string($t['name']??null)
                || ($t['type']??'')!=='template' || !is_numeric($t['price']??null) || (float)$t['price']!==0.0
                || !is_array($ports) || count($ports)!==1 || ($ports[0]['name']??'')!=='net0'
                || !is_string($zone) || !in_array($zone,$zones,true) || !ToolContext::identifier($zone)) continue;
            $ref=ClientView::reference($id);
            self::guard(!isset($out[$ref]));
            $image=ClientView::image($t['name']);
            if ($image==='') continue;
            $out[$ref]=['id'=>$ref,'source'=>$id,'name'=>$image,'size_gb'=>self::number($t['size_gb']??null),'zone'=>$zone];
        }
        return $out;
    }

    private static function passwordAvailable(array $vm): bool
    {
        $raw=$vm['password']??null;
        return is_string($raw) && trim($raw)!=='' && !preg_match('/^\*+$/D',trim($raw));
    }

    private function machineLabel(string $id,mixed $raw,array $state): string
    {
        $key='name.tools.'.$this->localId.'.'.hash('sha256',$this->base.'/vms/'.$id);
        $name=ClientView::identity($raw,[$state['names'][$id]??'',$this->store->get($key,'')]);
        return $name!==''?$name:'VM-'.strtoupper(substr(hash('sha256',$this->sid.'|'.$id.'|'.(string)$raw),0,8));
    }

    private function listing(array $rows,array $state): array
    {
        $out=[];
        foreach ($rows as $id=>$r) {
            $ip=$r['ipv4']??'';
            $out[]=['id'=>(string)$id,'label'=>$this->machineLabel((string)$id,$r['label']??$r['hostname']??'',$state),
                'status'=>in_array($r['status']??'',['creating','running','stopped','paused','suspended','pending','rebooting'],true)?$r['status']:'unknown',
                'has_password'=>self::passwordAvailable($r),
                'built'=>in_array($r['built']??null,[true,1,'1'],true),
                'locked'=>!in_array($r['locked']??null,[false,0,'0',''],true),'ready'=>Lifecycle::ready($r),
                'ip'=>filter_var($ip,FILTER_VALIDATE_IP)?$ip:'','cpu'=>(int)($r['cpus']??$r['cores']??0),
                'memory'=>(int)($r['memory']??0),'disk'=>(int)($r['disk']??0)];
        }
        return $out;
    }

    private function reconcile(array $state,array $rows): array
    {
        $pending=$state['pending']??null;
        if (!$pending) return $state;
        $done=$pending['type']==='delete' && !isset($rows[$pending['vm_id']]);
        if ($pending['type']==='create') {
            $matching=[];
            foreach ($rows as $id=>$row) {
                if (strcasecmp($row['label']??'',$pending['label'])===0 && !in_array((string)$id,$pending['before'],true))
                    $matching[]=(string)$id;
            }
            $done=count($matching)===1 && (!$pending['vm_id'] || $pending['vm_id']===$matching[0]);
        }
        if ($done) {
            if ($pending['type']==='create') $state['names'][$matching[0]]=$pending['label'];
            else unset($state['names'][$pending['vm_id']]);
            $state['last']=['result'=>'confirmed','at'=>time()]+$pending;
            unset($state['pending']);
            ++$state['version'];
            $this->store->put($this->key,$state);
            $this->store->delete('review.'.$this->key);
        } elseif (time()-$pending['since']>900) $this->review();
        return $state;
    }

    private function review(): void
    {
        $key='review.'.$this->key;
        if (!$this->store->get($key)) $this->store->put($key,['local_id'=>$this->localId,'status'=>'pending',
            'message'=>'Check the pending Cloud Flex VM operation with WLS. Do not repeat it.','created_at'=>time()]);
    }

    private function snapshot(bool $manage,bool $reading=false): array
    {
        $this->live();
        $state=$this->store->get($this->key,['version'=>0]);
        $rows=$this->rows();
        // Network reads may take longer than the advisory lock timeout. Only journal
        // reconciliation needs a short compare-and-write section on a dashboard GET.
        if (!empty($state['pending'])) {
            $state=$this->store->locked($this->key,function() use ($state,$rows) {
                $this->local();
                self::guard($this->store->get($this->key,['version'=>0])===$state);
                return $this->reconcile($state,$rows);
            });
        }
        $available=self::capacity($this->api->request('GET',$this->base.'/resources'));
        $routes=$manage?$this->routes():[];
        $limit=$available['limit'];
        $canCreate=isset($routes['POST /service/*/vms']) && empty($state['pending'])
            && $limit['cpu']>0 && $limit['mem']>=1024 && $limit['disk']>=10 && $limit['ips']>0;
        $templates=$canCreate?$this->templates():[];
        $vms=$this->listing($rows,$state);
        $revision=hash('sha256',json_encode([$this->sid,$this->localId,$state['version'],$available,$vms],JSON_THROW_ON_ERROR));
        $view=$available+['target'=>$this->localId,'manage'=>$manage,'revision'=>$revision,'pending'=>!empty($state['pending']),
            'brand'=>ClientView::brand($this->store->get('brand',[]),(string)($this->config['location']??'')),
            'review'=>!empty($state['pending']) && (bool)$this->store->get('review.'.$this->key),
            'can_create'=>$canCreate && !empty($templates),
            'create_restricted'=>$manage && !isset($routes['POST /service/*/vms']),
            'can_reset_password'=>isset($routes['POST /service/*/vms/*/password']) && empty($state['pending']),
            'can_delete'=>isset($routes['DELETE /service/*/vms/*']) && empty($state['pending']),'can_credentials'=>false,
            'templates'=>array_values(array_map(static fn($t)=>array_diff_key($t,['zone'=>1,'source'=>1]),$templates)),'vms'=>$vms];
        // A recorded target is either the user's own verified name or its display alias.
        // Never relay the raw supplier label, internal guest ID or staff identifier.
        $view['activity']=[];
        foreach (['pending','last'] as $key) {
            $entry=$state[$key]??[];
            if (!$manage || !in_array($entry['type']??'',['create','delete'],true)) continue;
            $status=$key==='pending' ? ($view['review']?'unknown':'pending') : match ($entry['result']??'') {
                'confirmed'=>'success','rejected'=>'failed','reviewed'=>'reviewed',default=>'unknown',
            };
            $target=$entry['target']??'';
            if (!is_string($target) || (!preg_match('/^VM-[A-F0-9]{8}$/D',$target) && ClientView::host($target)!==$target)) $target='';
            $view['activity'][]=['action'=>$entry['type'],'status'=>$status,'target'=>$target,'at'=>(int)($entry['at']??$entry['since']??0)];
        }
        if ($reading) {
            $this->local();
            self::guard($this->store->get($this->key,['version'=>0])===$state);
        }
        return [$view,$state,$templates,$rows];
    }

    public function refresh(): void
    {
        $this->store->locked($this->key,function() {
            $state=$this->store->get($this->key,[]);
            if (empty($state['pending'])) return;
            $this->live();
            $this->reconcile($state,$this->rows());
        });
    }

    /** A staff review does not retry a request. Check the exact journal entry and inventory under the command lock. */
    public function reviewOperation(int $version,string $type,string $label,int $staff): void
    {
        $this->store->locked($this->key,function() use ($version,$type,$label,$staff) {
            $state=$this->store->get($this->key,[]);
            $p=$state['pending']??null;
            self::guard($staff>0 && $p && ($state['version']??null)===$version
                && $type===$p['type'] && $label===$p['label'] && $p['since']<=time()-120
                && $this->store->get('review.'.$this->key) && in_array($type,['create','delete'],true));
            $this->live();
            $rows=$this->rows();
            $ids=array_map('strval',array_keys($rows));
            $before=$p['before'];sort($ids);sort($before);
            self::guard($ids===$before);
            $cap=self::capacity($this->api->request('GET',$this->base.'/resources'));
            self::guard(isset($p['capacity']) ? $cap['limit']===$p['capacity'] : (!$ids && $cap['total']===$cap['limit']));
            if ($type==='delete') {
                $row=$rows[$p['vm_id']]??null;
                self::guard($row && $row['label']===$label && $row['status']==='stopped'
                    && in_array($row['locked']??null,[false,0,'0',''],true));
            } else {
                self::guard($p['vm_id']==='' || !isset($rows[$p['vm_id']]));
                foreach ($rows as $row) self::guard(strcasecmp($row['label']??'',$label)!==0);
            }
            $this->local();
            $state['last']=['result'=>'reviewed','at'=>time(),'reviewed_by'=>$staff]+$p;
            unset($state['pending']);
            ++$state['version'];
            $this->store->put($this->key,$state);
            $this->store->delete('review.'.$this->key);
        });
    }

    public function view(bool $manage): array
    {
        return $this->snapshot($manage,true)[0];
    }

    private function creation(array $data,array $view,array $templates,array $rows): array
    {
        $host=$data['hostname']??null;
        $tpl=$data['template']??null;
        self::guard($view['can_create'] && is_string($host) && str_contains($host,'.') && strlen($host)<=128
            && filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) && !filter_var($host,FILTER_VALIDATE_IP)
            && is_string($tpl) && isset($templates[$tpl]));
        foreach ($rows as $vm) self::guard(strcasecmp((string)($vm['label']??$vm['hostname']??''),$host)!==0);
        $template=$templates[$tpl];
        $cpu=self::number($data['cpu']??null);
        $mem=self::number($data['memory']??null);
        $disk=self::number($data['disk']??null);
        $limit=$view['limit'];
        self::guard($cpu>=1 && $cpu<=$limit['cpu'] && $mem>=1024 && $mem%1024===0 && $mem<=$limit['mem']
            && $disk>=max(10,$template['size_gb']) && $disk<=$limit['disk'] && $limit['ips']>0);
        // The WLS Flex create action accepts whole GB. Resource and VM reads use MB.
        // The template's verified default network allocates the public IP.
        return ['label'=>strtolower($host),'template'=>$template['source'],'cpu'=>(string)$cpu,
            'memory'=>(string)intdiv($mem,1024),'disk'=>(string)$disk];
    }

    /** A missing HTTP reply cannot authorize a second create/delete. Reconcile with the scoped list. */
    public function action(string $action,array $data,int $actor): array
    {
        self::guard($actor>0 && ($data['target']??null)===(string)$this->localId && ($data['confirm']??null)==='yes'
            && in_array($action,['create','delete','credentials'],true));
        // Perform read-only remote checks outside the advisory lock so dashboards and polls never stall on 105s calls.
        [$view,$state,$templates,$rows]=$this->snapshot(true);
        self::guard(!$view['pending'] && ($data['revision']??null)===$view['revision']);
        $path=$this->base.'/vms';
        $id='';
        if ($action==='create') {
            $body=$this->creation($data,$view,$templates,$rows);
            $label=$body['label'];
            $method='POST';
        } else {
            $id=$data['vm_id']??'';
            self::guard(is_string($id) && ToolContext::identifier($id) && isset($rows[$id]));
            $path.='/'.$id;
            $key='tools.'.$this->localId.'.'.hash('sha256',$path);
            self::guard(empty($this->store->get($key,[])['pending']));
            $vm=ToolContext::vmDetail($this->api->request('GET',$path),$this->sid,$id);
            $this->local();
            if ($action==='credentials') {
                $pass=$vm['password']??'';
                self::guard($actor===$this->owner && Lifecycle::ready($vm) && self::passwordAvailable($vm)
                    && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',(string)($vm['username']??'root')));
                return ['status'=>'successful','username'=>(string)($vm['username']??'root'),'password'=>$pass];
            }
            $label=$vm['label']??'';
            self::guard($view['can_delete'] && is_string($label) && $label!=='' && ($data['delete_label']??null)===$this->machineLabel($id,$label,$state)
                && ($rows[$id]['label']??null)===$label && ($vm['status']??null)==='stopped'
                && ($rows[$id]['status']??null)==='stopped' && in_array($vm['locked']??null,[false,0,'0',''],true)
                && in_array($vm['built']??null,[true,1,'1'],true));
            $method='DELETE';
            $body=['vmid'=>$id];
        }
        $claimed=$this->store->locked($this->key,function() use ($action,$state,$label,$id,$rows,$view,$actor,$path) {
            $this->local();
            if ($action==='delete') {
                $toolKey='tools.'.$this->localId.'.'.hash('sha256',$path);
                self::guard(empty($this->store->get($toolKey,[])['pending']));
            }
            $current=$this->store->get($this->key,['version'=>0]);
            self::guard(empty($current['pending']) && ($current['version']??0)===$state['version']);
            ++$current['version'];
            $target=$action==='create' ? ClientView::host($label) : $this->machineLabel($id,$label,$current);
            $current['pending']=['type'=>$action,'vm_id'=>$id,'label'=>$label,'target'=>$target,'since'=>time(),'actor'=>$actor,
                'before'=>array_map('strval',array_keys($rows)),'capacity'=>$view['limit']];
            $this->store->put($this->key,$current);
            return $current['pending'];
        });
        try {
            $reply=$this->api->request($method,$path,$body);
            self::guard(!PlanChange::failed($reply) && !empty($reply));
            $candidate=$reply['vmid']??$reply['vm_id']??$reply['vm']['id']??null;
            if ($action==='create' && $candidate!==null && ToolContext::identifier($candidate)) {
                $this->store->locked($this->key,function() use ($claimed,$candidate) {
                    $current=$this->store->get($this->key,[]);
                    if (($current['pending']??null)===$claimed) {
                        $current['pending']['vm_id']=(string)$candidate;
                        $this->store->put($this->key,$current);
                    }
                });
            }
        } catch (Throwable $e) {
            if (in_array($e->getCode(),[400,401,403,404,422],true)) {
                $this->store->locked($this->key,function() use ($claimed) {
                    $current=$this->store->get($this->key,[]);
                    if (($current['pending']??null)===$claimed) {
                        $current['last']=['result'=>'rejected','at'=>time()]+$claimed;
                        unset($current['pending']);
                        ++$current['version'];
                        $this->store->put($this->key,$current);
                    }
                });
                throw new RuntimeException('Check WLS VM operation.',(int)$e->getCode());
            }
            try { $this->review(); } finally { throw new ToolOutcomeUnknown(); }
        }
        return ['status'=>'successful','outcome'=>'pending','pending'=>true];
    }
}
