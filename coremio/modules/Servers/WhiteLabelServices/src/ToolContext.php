<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

defined('CORE_FOLDER') or exit;

/** Raised only after a dispatch whose outcome could not be verified. */
final class ToolOutcomeUnknown extends \RuntimeException {}

final class ToolContext
{
    public const POWER = [
        'start-server'=>'start', 'stop-server'=>'shutdown', 'restart-server'=>'reboot',
        'poweroff-server'=>'stop', 'reset-server'=>'reset',
    ];
    public const ACTIONS = [
        'graphs'=>[], 'bandwidth-usage'=>[], 'activity-log'=>[], 'disks'=>[],
        'reinstall-os'=>['create'], 'reset-password'=>['reset'], 'hostname-change'=>['edit'],
        'server-backups'=>['create','restore','delete'], 'snapshots'=>['create','restore','delete'],
        'backup-schedules'=>['edit'], 'reverse-dns'=>['edit'], 'network-config'=>['assign','unassign','attach-interface','remove-interface'],
        'additional-ips'=>[], 'ipv6-management'=>[], 'vnc-console'=>['create'],
        'firewall-rules'=>['create','delete','enable','disable','reapply'],
    ];
    public readonly string $base, $path, $sid, $vmid, $key;
    public readonly int $sampledAt;
    public readonly array $vm, $brand;
    public readonly Store $store;
    public readonly Proxmox $pve;
    public readonly ?CloudPool $pool;
    private array $routes = [];
    private ?array $permissions = null;
    private ?array $purchased = null;

    public function __construct(
        public readonly ApiClient $api, public readonly int $local, private readonly array $config,
        private readonly array $policies, private readonly array $disabled, public readonly bool $manage, string $selectedVm=''
    ) {
        $this->store = new Store($api->accountKey());
        $binding = $this->store->get('binding.'.$local);
        $this->sid = (string) ($binding['service_id'] ?? '');
        $this->pool = !empty($config['wls_pool']) ? self::pool($api,$local,$config) : null;
        $this->vmid = $this->pool ? $selectedVm : (string) ($binding['vm_id'] ?? '');
        self::check($this->pool ? (bool)preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$selectedVm)
            : ($selectedVm==='' && empty($binding['pool'])));
        self::check($local > 0 && ($binding['local_id'] ?? null) === $local
            && $this->store->get('owner.'.$this->sid)===$local
            && ($config['wls_account'] ?? '') === $api->accountKey()
            && preg_match('/^[1-9]\d*$/D',$this->sid) && self::identifier($this->vmid)
            && (string) ($config['wls_service_id'] ?? '') === $this->sid
            && ($this->pool || (string) ($config['wls_vm_id'] ?? '') === $this->vmid));
        $this->base = '/service/'.$this->sid;
        $this->path = $this->base.'/vms/'.$this->vmid;
        $this->key = 'tools.'.$local.'.'.hash('sha256',$this->path);
        $this->brand = $this->store->get('brand',[]);
        if ($this->pool) {
            $this->vm=$this->pool->vm($this->vmid);
        } else {
            self::check(self::vmId($api->request('GET',$this->base.'/vms'),$this->sid)===$this->vmid);
            $this->vm = self::vmDetail($api->request('GET',$this->path),$this->sid,$this->vmid);
        }
        $this->sampledAt=time();
        $this->pve = new Proxmox($api,$this->sid,$this->vmid);
    }

    public function member(string $vmId): self
    {
        self::check($this->pool!==null);
        if ($vmId===$this->vmid) return $this;
        $member=new self($this->api,$this->local,$this->config,$this->policies,$this->disabled,false,$vmId);
        $member->routes=$this->routes;
        return $member;
    }

    public static function pool(ApiClient $api,int $local,array $config): CloudPool
    {
        $store=new Store($api->accountKey());
        $binding=$store->get("binding.$local");
        $sid=(string)($config['wls_service_id'] ?? '');
        self::check($local>0 && CloudPool::isPool($config) && ($config['wls_pool'] ?? null)===true
            && ($config['wls_ready'] ?? null)===true && ($config['wls_vm_id'] ?? null)===''
            && ($config['wls_account'] ?? '')===$api->accountKey() && preg_match('/^[1-9][0-9]*$/D',$sid)
            && ($binding['local_id'] ?? null)===$local && ($binding['pool'] ?? null)===true
            && ($binding['vm_id'] ?? null)==='' && (string)($binding['service_id'] ?? '')===$sid
            && $store->get("owner.$sid")===$local && !$store->get("terminated.$local")
            && empty($store->get("pending.$local")['initial']));
        return new CloudPool($api,$local,$config);
    }

    /** WLS returns either a keyed VM map or a list under vms. Never select the first of several. */
    public static function vmId(array $raw,string $sid): string
    {
        self::check((string)($raw['service_id'] ?? $sid)===$sid && empty($raw['error']) && empty($raw['errors']));
        $rows = array_key_exists('vms',$raw) ? $raw['vms'] : $raw;
        self::check(is_array($rows) && count($rows)<=1 && empty($raw['has_more']) && empty($raw['next'])
            && (int)($raw['total'] ?? count($rows))===count($rows));
        if (!$rows) return '';
        $row = reset($rows);
        self::check(is_array($row) && (string)($row['service_id'] ?? $sid)===$sid);
        $key = array_is_list($rows) ? '' : (string)array_key_first($rows);
        if (!isset($raw['vms']) && !isset($row['vmid']) && !isset($row['vm_id']) && !isset($row['id'])) {
            self::check((bool)preg_match('/^(?:vm-)?[1-9][0-9]*$/D',$key));
        }
        $id = (string)($row['vmid'] ?? $row['vm_id'] ?? $row['id'] ?? $key);
        self::check((bool)preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$id) && $id!=='0' && ($key==='' || $key===$id));
        foreach (['id','vmid','vm_id'] as $field) self::check((string)($row[$field] ?? $id)===$id);
        return $id;
    }

    public static function vmDetail(array $raw,string $sid,string $vmid): array
    {
        self::check(empty($raw['error']) && empty($raw['errors']));
        if (isset($raw['vms'])) {
            self::check(!isset($raw['vm']) && self::vmId($raw,$sid)===$vmid);
            $vm=reset($raw['vms']);
        } else {
            $vm=$raw['vm'] ?? $raw['data'] ?? $raw;
            // A bare API envelope must not be accepted as a VM response.
            if (!isset($raw['vm'])) self::check(isset($vm['id']) || isset($vm['vm_id']) || isset($vm['vmid']));
        }
        self::check(is_array($vm) && $vm!==[] && (string)($vm['id'] ?? $vmid)===$vmid);
        foreach ([$raw,$vm] as $row) {
            self::check((string)($row['service_id'] ?? $sid)===$sid);
            foreach (['vmid','vm_id'] as $field) self::check((string)($row[$field] ?? $vmid)===$vmid);
        }
        if (!isset($vm['cores']) && isset($vm['cpus'])) $vm['cores']=$vm['cpus'];
        if (!isset($vm['memory_used']) && is_numeric($vm['memory_usage'] ?? null) && $vm['memory_usage']>=0) {
            $vm['memory_used']=round($vm['memory_usage']/1048576,2);
        }
        $transfer=$vm['bandwidth'] ?? null;
        if (!isset($vm['bandwidth_used']) && is_array($transfer)
            && is_numeric($transfer['data_received'] ?? null) && $transfer['data_received']>=0
            && is_numeric($transfer['data_sent'] ?? null) && $transfer['data_sent']>=0) {
            $vm['bandwidth_used']=round(($transfer['data_received']+$transfer['data_sent'])/1073741824,3);
        }
        if (empty($vm['ipv4'])) {
            foreach ((array)($vm['ip'] ?? []) as $entry) {
                $address=is_array($entry) ? ($entry['ipaddress'] ?? '') : $entry;
                if (!filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) continue;
                if (empty($vm['ipv4']) || !empty($entry['main'])) $vm['ipv4']=$address;
                if (!empty($entry['main'])) break;
            }
        }
        return $vm;
    }

    public static function check(bool $condition): void
    {
        if (!$condition) throw new \RuntimeException();
    }

    public static function identifier(mixed $s): bool
    {
        return is_scalar($s) && (bool) preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]{0,127}$/D',(string)$s);
    }

    public function policy(string $tool): bool
    {
        if ($this->pool && in_array($tool,['firewall-rules','backup-schedules'],true)) return false;
        return self::allowed($tool,$this->disabled,$this->brand,$this->policies);
    }

    public static function allowed(string $tool,array $disabled,array $brand,array $policies): bool
    {
        $disabled = array_merge($disabled,$brand['hidden'] ?? []);
        foreach ($policies as $policy) {
            $pid=(int)($policy['local_product_id']??0);
            if ($pid && in_array($tool,$brand['products'][$pid]??[],true)) return false;
            $list = $policy['wls_disabled_tools'] ?? [];
            $disabled = array_merge($disabled,is_array($list) ? $list : array_map('trim',explode(',',$list)));
        }
        return !in_array($tool,$disabled,true);
    }

    public function quota(string $tool): int
    {
        $key = $tool === 'snapshots' ? 'wls_snapshot_limit' : 'wls_backup_limit';
        $values = array_column($this->policies,$key);
        $forms = array_column($this->policies,'wls_forms');
        $mapping = end($forms) ?: [];
        if (in_array($key,array_column($mapping,'quota'),true)) {
            // The imported plan carries a ceiling. Only activated selections confer purchased capacity.
            if ($this->purchased===null) {
                try {
                    $addons=array_filter(\Services::addons($this->local) ?: [],fn($row)=>($row['status'] ?? '')==='active');
                    $this->purchased=CatalogForms::quotas($mapping,$addons);
                } catch (\Throwable) { $this->purchased=[]; }
            }
            $values[]=$this->purchased[$key] ?? 0;
        }
        return $values ? max(0,min(array_map(fn($v)=>(int)filter_var($v,FILTER_VALIDATE_INT),$values))) : 0;
    }

    /** Return only the local WISECP offer ID. Native service-detail markup decides whether it can be bought. */
    public function quotaUpgrade(string $tool): ?int
    {
        if (!$this->manage || !$this->storageEndpoint($tool,'create')) return null;
        $key=$tool==='snapshots' ? 'wls_snapshot_limit' : 'wls_backup_limit';
        $maps=array_column($this->policies,'wls_forms');
        $fields=array_filter(end($maps) ?: [],static fn($field)=>($field['quota']??'')===$key);
        if (count($fields)!==1) return null;
        $field=reset($fields);
        $id=filter_var($field['local_id']??null,FILTER_VALIDATE_INT);
        if (($field['kind']??'')!=='addon' || !$id || $id<1) return null;
        $current=$this->quota($tool);
        if (($this->purchased[$key]??null)!==$current) return null;
        $limits=array_column($this->policies,$key);
        $ceiling=$limits ? min(array_map('intval',$limits)) : PHP_INT_MAX;
        if (isset($field['quantity'])) {
            $step=(int)($field['quantity']['step']??0);
            $next=$current+$step;
            return $step>0 && $next<=min($ceiling,(int)($field['quantity']['max']??0)) ? $id : null;
        }
        foreach ($field['choices'] ?? [] as $choice) {
            $qty=(int)($choice['qty']??0);
            if ($qty>$current && $qty<=$ceiling) return $id;
        }
        return null;
    }

    public function loadMethods(): void
    {
        $response = $this->api->request('GET',$this->base.'/methods');
        foreach ($response['methods'] ?? [] as $entry) {
            if (!isset($entry['route'],$entry['method']) || !is_string($entry['route']) || !is_string($entry['method'])) continue;
            if ((array_key_exists('enabled',$entry) && !filter_var($entry['enabled'],FILTER_VALIDATE_BOOL))
                || (array_key_exists('allowed',$entry) && !filter_var($entry['allowed'],FILTER_VALIDATE_BOOL))) continue;
            $route = preg_replace('~@[a-z0-9_]+|\{[a-z0-9_]+\}~i','*','/'.ltrim($entry['route'],'/'));
            $this->routes[strtoupper($entry['method']).' '.preg_replace('~^/api/~','/',$route)] = true;
        }
    }

    public function has(string $route): bool
    {
        return isset($this->routes[$route]);
    }

    public function bridge(string $tool): bool
    {
        if ($this->permissions === null) {
            try { $this->permissions = $this->pve->permissions(); }
            catch (\Throwable) { $this->permissions = []; }
        }
        return ($this->permissions[$tool] ?? false) === true;
    }

    /**
     * Only menu rendering uses a short-lived hint about the service's bridge.
     * A clone keeps it out of every tool read, authorization check and action.
     * Local policy, current guest membership, state and routes are always live.
     */
    public function navigation(): array
    {
        $key='menu.'.$this->local.'.'.hash('sha256',$this->path);
        $fields=method_exists($this->api,'fields')?$this->api->fields():[];
        $stamp=hash('sha256',serialize([$this->routes,$fields['console_enabled']??false,$fields['console_domain']??'']));
        $prior=$this->store->get($key,[]);
        $now=time();
        $view=$this;
        if ($this->permissions===null && ($prior['stamp']??null)===$stamp && is_int($prior['created']??null)
            && $prior['created']<=$now && $prior['created']>$now-60 && is_array($prior['visible']??null)) {
            $view=clone $this;
            $view->permissions=$prior['visible'];
        }
        $menu=[];
        foreach (self::ACTIONS+self::POWER as $tool=>$_) $menu[$tool]=$view->capabilities($tool);
        if ($view===$this && $this->permissions) {
            $visible=[];
            foreach ($this->permissions as $name=>$yes) {
                if (preg_match('/^(graphs|server-backups|snapshots|vnc-console)(\.(create|delete|restore))?$/D',$name) && is_bool($yes))
                    $visible[$name]=$yes;
            }
            if ($visible && (($prior['visible']??null)!==$visible || ($prior['stamp']??null)!==$stamp
                || ($prior['created']??0)<=$now-60 || ($prior['created']??0)>$now)) {
                $this->store->put($key,['created'=>$now,'visible'=>$visible,'stamp'=>$stamp]);
            }
        }
        return $menu;
    }

    public function capabilities(string $tool): array
    {
        if (!$this->policy($tool)) return [];
        if ($tool === 'activity-log') return ['list'];
        if ($tool === 'disks') return ToolResources::disks($this->vm) ? ['list'] : [];
        if (!$this->routes) return [];
        $ready=in_array($this->vm['built']??null,[true,1,'1'],true) && in_array($this->vm['locked']??null,[false,0,'0',''],true);
        if (!$ready && (isset(self::POWER[$tool]) || in_array($tool,['vnc-console','reinstall-os','reset-password','hostname-change'],true))) return [];
        if ($tool==='vnc-console' && ($this->vm['status']??'')!=='running') return [];
        if (!$this->manage && (isset(self::POWER[$tool]) || in_array($tool,['vnc-console','reset-password','reinstall-os','hostname-change'],true))) return [];
        $vm = '/service/*/vms/*';
        $power = self::POWER[$tool] ?? null;
        if ($power) {
            $status = $power === 'start' ? 'stopped' : 'running';
            return ($this->vm['status'] ?? '') === $status && $this->has("POST $vm/$power")
                && !($power === 'reset' && strtolower($this->vm['type'] ?? '') === 'lxc') ? ['execute'] : [];
        }
        $list = ['list'];
        $read = match ($tool) {
            'graphs','bandwidth-usage' => $this->has("GET $vm/usage") || $this->bridge('graphs'),
            'vnc-console' => $this->bridge($tool),
            'server-backups','snapshots' => $this->has("GET $vm/".$this->collection($tool)) || $this->bridge($tool),
            'backup-schedules' => $this->policy('server-backups') && $this->has("GET $vm/backups/schedule"),
            'firewall-rules' => $this->has('GET /cloudfirewall/servers') && $this->has('GET /cloudfirewall/groups/*'),
            'network-config' => $this->has("GET $vm/interfaces") && $this->has("GET $vm/ips"),
            'additional-ips','ipv6-management' => $this->has("GET $vm/ips"),
            'reverse-dns' => $this->has('GET /service/*/rdns'),
            'reinstall-os' => $this->has('GET /service/*/templates') && $this->has("POST $vm/rebuild"),
            'hostname-change' => $this->has("POST $vm/hostname"),
            'reset-password' => $this->has("POST $vm/password"),
            default => false,
        };
        if (!$read) return [];
        if (!$this->manage || !$ready) return $list;
        foreach (self::ACTIONS[$tool] as $action) {
            $allowed = match ($tool) {
                'server-backups','snapshots' => $this->storageAllowed($tool,$action),
                'backup-schedules' => $this->has("PUT $vm/backups/schedule"),
                'firewall-rules' => $this->has(match ($action) {
                    'create'=>'POST /cloudfirewall/groups/*/rules',
                    'delete'=>'DELETE /cloudfirewall/groups/*/rules/*',
                    'enable'=>'POST /cloudfirewall/servers/*/create-attach',
                    'disable'=>'DELETE /cloudfirewall/groups/*/servers/*',
                    'reapply'=>'POST /cloudfirewall/groups/*/servers/*/reapply',
                }),
                'network-config' => $this->has(match($action) {
                    'attach-interface'=>"POST $vm/interfaces",
                    'remove-interface'=>"DELETE $vm/interfaces/*",
                    default=>($action==='assign'?'POST':'DELETE')." $vm/interfaces/*/ips",
                }),
                'reverse-dns' => $this->has('POST /service/*/rdns'),
                default => true,
            };
            if ($allowed) $list[]=$action;
        }
        return $list;
    }

    public function collection(string $tool): string
    {
        return $tool === 'snapshots' ? 'snapshots' : 'backups';
    }

    public function native(string $tool): bool
    {
        return $this->has('GET /service/*/vms/*/'.$this->collection($tool));
    }

    public function restoreRequiresStop(): bool
    {
        return $this->manage && ($this->vm['status']??'')==='running'
            && in_array($this->vm['built']??null,[true,1,'1'],true)
            && in_array($this->vm['locked']??null,[false,0,'0',''],true)
            && $this->storageEndpoint('server-backups','restore');
    }

    private function storageAllowed(string $tool,string $action): bool
    {
        if ($action === 'create' && $this->quota($tool) < 1) return false;
        if ($tool==='server-backups' && $action==='restore' && ($this->vm['status']??'')!=='stopped') return false;
        return $this->storageEndpoint($tool,$action);
    }

    private function storageEndpoint(string $tool,string $action): bool
    {
        if (!$this->native($tool)) return $this->bridge($tool) && ($this->permissions[$tool.'.'.$action] ?? true)===true;
        $path = '/service/*/vms/*/'.$this->collection($tool);
        return $this->has(match ($action) {
            'create'=>"POST $path", 'delete'=>"DELETE $path/*", 'restore'=>"POST $path/*/restore",
        });
    }
}
