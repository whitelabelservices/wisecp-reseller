<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

defined('CORE_FOLDER') or exit;

final class ToolResources
{
    public const FIREWALL_PRESETS=['ssh','http','https','mysql','postgresql','rdp','dns_udp','dns_tcp','icmp','tcp','udp','gre','esp','ah'];

    public function __construct(private readonly ToolContext $c) {}

    public function read(string $tool,array $params): array
    {
        $c = $this->c;
        return match ($tool) {
            'snapshots','server-backups' => $this->storageView($tool),
            'reinstall-os' => ['templates'=>$this->templates()],
            'disks' => ['disks'=>self::disks($c->vm)],
            'reverse-dns' => ['items'=>$this->dns()],
            'network-config','additional-ips','ipv6-management' => $this->network($tool),
            'firewall-rules' => array_diff_key($this->firewall(),['group'=>true]),
            'graphs','bandwidth-usage' => $this->metrics($params,$tool),
            'backup-schedules' => ['schedule'=>$this->schedule(),'quota'=>$c->quota($tool)],
            'activity-log' => ['news'=>$this->announcements()],
            default => [],
        };
    }

    private function announcements(): array
    {
        // Provider news is for staff. Only locally published messages reach the customer.
        return array_column(ClientView::brand($this->c->brand,(string)($this->c->vm['location']??''))['banners'],'text');
    }

    /** WISECP 5.1 can pass an absent filtered query parameter as false or an empty string. */
    public static function graphParams(array $params,array $query=[]): array
    {
        foreach (['period'=>'hour','cf'=>'AVERAGE'] as $key=>$default) {
            $value=$params[$key] ?? null;
            if (in_array($value,[null,'',false],true)) $value=$query[$key] ?? null;
            $params[$key]=in_array($value,[null,'',false],true) ? $default : $value;
        }
        return $params;
    }

    private function metrics(array $params,string $tool): array
    {
        ['period'=>$period,'cf'=>$cf]=self::graphParams($params);
        ToolContext::check(in_array($period,['hour','day','week','month','year'],true)
            && in_array($cf,['AVERAGE','MAX'],true));
        $c = $this->c;
        if ($c->has('GET /service/*/vms/*/usage')) {
            $raw = $c->api->request('GET',$c->path.'/usage')['usage'] ?? [];
            $rows = $raw[$period][$cf] ?? (($period==='hour' && $cf==='AVERAGE') ? $raw : []);
        } else {
            $rows = $c->pve->metrics($period,$cf);
        }
        $series = [];
        $keys = $tool==='graphs' ? ['cpu','mem','disk','diskread','diskwrite','netin','netout'] : ['netin','netout'];
        foreach (array_slice($rows,-2000) as $row) {
            if (!is_numeric($row['time'] ?? null)) continue;
            foreach ($keys as $key) {
                if (!is_numeric($row[$key] ?? null) || $row[$key]<0 || !is_finite((float)$row[$key])) continue;
                $series[$key][] = [(int)$row['time'],(float)$row[$key]];
            }
        }
        return compact('series','period','cf');
    }

    private function templates(array &$refs=[]): array
    {
        $out = [];
        foreach ($this->c->api->request('GET',$this->c->base.'/templates')['templates'] ?? [] as $row) {
            $image=ClientView::image($row['name']??'');
            if ($image!=='' && ToolContext::identifier($row['id'] ?? null) && empty($row['disabled'])
                && preg_match('/^0(?:[.]0+)?$/D',(string)($row['price']??0)) && empty($row['paid'])) {
                $id=(string)$row['id'];
                $ref=ClientView::reference($id);
                ToolContext::check(!isset($refs[$ref]));
                $refs[$ref]=$id;
                $out[$ref]=$image;
            }
        }
        return $out;
    }

    private function dns(): array
    {
        $c = $this->c;
        $items = [];
        foreach ($c->api->request('GET',$c->base.'/rdns')['rdns'] ?? [] as $ip=>$row) {
            if ((string)($row['service_id'] ?? $c->sid)!==$c->sid || (string)($row['vmid'] ?? $c->vmid)!==$c->vmid) continue;
            if ($c->pool && !in_array($ip,[$c->vm['ipv4'] ?? '',$c->vm['ipv6'] ?? ''],true)) continue;
            if (filter_var($ip,FILTER_VALIDATE_IP)) $items[$ip]=ClientView::ptr($row['ptrcontent']??'',
                [$c->store->get('ptr.'.hash('sha256',$c->key.'|'.$ip),''),$c->store->get('name.'.$c->key,'')]);
        }
        return $items;
    }

    private function networkRows(string $kind): array
    {
        $c=$this->c;
        $raw=$c->api->request('GET',$c->path.'/'.$kind);
        $rows=$raw[$kind] ?? $raw;
        ToolContext::check(is_array($rows));
        $matches=static fn($row)=>is_array($row)
            && (string)($row['service_id'] ?? $c->sid)===$c->sid
            && (string)($row['vm_id'] ?? $c->vmid)===$c->vmid
            && (string)($row['vmid'] ?? $c->vmid)===$c->vmid;
        ToolContext::check($matches($raw));
        return array_filter($rows,$matches);
    }

    private function network(string $tool): array
    {
        $c = $this->c;
        $interfaces = $items = $adapters = [];
        $networks=['default'=>'Default'];
        if ($tool==='network-config') {
            foreach ($this->networkRows('interfaces') as $row) {
                $id = $row['iface'] ?? $row['id'] ?? null;
                $id=ClientView::interface($id);
                if ($id==='' || in_array($id,$interfaces,true)) continue;
                $interfaces[]=$id;
                $model=strtolower((string)($row['model']??''));
                $adapters[]=['id'=>$id,'model'=>in_array($model,['virtio','e1000','rtl8139','vmxnet3','veth'],true)?$model:'',
                    'mac'=>filter_var($row['mac']??'',FILTER_VALIDATE_MAC)?:'','ip'=>'','gateway'=>'','mask'=>'',
                    'removable'=>!in_array($id,['0','net0','eth0'],true) && in_array($row['can_remove']??null,[true,1,'1'],true)
                        && empty($row['ip']) && empty($row['ips']) && empty($row['reserved']) && empty($row['main'])];
            }
        }
        foreach ($this->networkRows('ips') as $row) {
            $ip = $row['ipaddress'] ?? $row['ip'] ?? '';
            if (!filter_var($ip,FILTER_VALIDATE_IP) || ($tool==='ipv6-management' && !str_contains($ip,':'))) continue;
            $interface=ClientView::interface($row['iface']??$row['interface']??'');
            foreach ($adapters as $i=>$nic) if ($interface!=='' && $nic['id']===$interface) {
                $adapters[$i]['removable']=false;
                if (!$nic['ip'] || !empty($row['main'])) {
                    $mask=(string)($row['mask']??'');
                    $adapters[$i]['ip']=$ip;
                    $adapters[$i]['gateway']=filter_var($row['gateway']??'',FILTER_VALIDATE_IP)?:'';
                    $adapters[$i]['mask']=filter_var($mask,FILTER_VALIDATE_IP)?:((ctype_digit($mask) && (int)$mask<=128)?$mask:'');
                }
            }
            $items[]=['ip'=>$ip,'iface'=>ClientView::interface($row['iface'] ?? $row['interface'] ?? ''),'id'=>ctype_digit((string)($row['ipam_id']??''))?(string)$row['ipam_id']:'',
                'managed'=>empty($row['main']) && empty($row['primary']) && !array_key_exists('interface',$row) && empty($row['reserved']) && empty($row['paid'])
                    && !in_array($ip,[$c->vm['ipv4'] ?? '',$c->vm['ipv6'] ?? ''],true)
                    && array_key_exists('iface',$row) && ToolContext::identifier($row['ipam_id'] ?? null)];
        }
        if (count($adapters)<2 && isset($adapters[0])) $adapters[0]['removable']=false;
        $disks=$tool==='network-config' && $c->policy('disks') ? self::disks($c->vm) : [];
        return compact('interfaces','items','adapters','networks','disks');
    }

    /** Physical storage names, paths and image identifiers never reach the portal. */
    public static function disks(array $vm): array
    {
        $disks=[];
        if (!is_array($vm['storage']??null)) return [];
        foreach ($vm['storage'] as $dev=>$row) {
            if (!is_array($row) || empty($row['is_disk']) || !empty($row['cdrom']) || !empty($row['cloudinit'])) continue;
            $device=(string)($row['name']??$dev);
            if (!preg_match('/^(?:(?:scsi|virtio|nvme|sata|ide|mp|sd|vd)[0-9a-z]{1,4}|rootfs)$/iD',$device))
                $device='Disk '.(count($disks)+1);
            $format=strtolower((string)($row['format']??''));
            $disks[]=['device'=>$device,'format'=>in_array($format,['raw','qcow2','vmdk','subvol','lvm'],true)?$format:'',
                'size'=>max(0.0,(float)($row['size_gb']??0)),'boot'=>!empty($row['bootable'])];
        }
        return $disks;
    }

    private function firewall(): array
    {
        $c = $this->c;
        $servers = $c->api->request('GET','/cloudfirewall/servers')['servers'] ?? [];
        $mine = array_values(array_filter($servers,fn($s)=>(string)($s['service_id'] ?? '')===$c->sid));
        ToolContext::check(count($mine)===1 && array_key_exists('linked_group_id',$mine[0]));
        $group = (int)$mine[0]['linked_group_id'];
        $extra=['presets'=>self::FIREWALL_PRESETS,
            'client_ip'=>filter_var($_SERVER['REMOTE_ADDR']??'',FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)?:'',
            'smtp_locked'=>!empty($mine[0]['smtp_locked']) || !empty($mine[0]['locked_smtp'])];
        if (!$group) return ['group'=>0,'unlinked'=>true,'items'=>[]]+$extra;
        $row = $c->api->request('GET','/cloudfirewall/groups/'.$group)['group'] ?? [];
        ToolContext::check((int)($row['id'] ?? $group)===$group);
        $links = $row['links'] ?? $row['servers'] ?? [];
        ToolContext::check(in_array($c->sid,array_map('strval',array_column($links,'service_id')),true));
        $isolated = count($links)===1 && empty($row['shared']) && (int)($row['servers_count'] ?? 1)===1
            && count(array_filter($servers,fn($s)=>(int)($s['linked_group_id'] ?? 0)===$group))===1;
        $items = [];
        foreach (['ipv4','ipv6'] as $family) {
            foreach ($row['rules'][$family] ?? [] as $rule) {
                $id=(int)($rule['id'] ?? 0);
                $source=(string)($rule['source']??'');
                [$ip,$mask]=array_pad(explode('/',$source,2),2,null);
                if (!filter_var($ip,FILTER_VALIDATE_IP,$family==='ipv6'?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)
                    || ($mask!==null && (!ctype_digit($mask) || (int)$mask>($family==='ipv6'?128:32)))) $source='';
                $preset=strtolower((string)($rule['preset']??$rule['protocol']??''));
                $port=(string)($rule['port']??'');
                $items[]=['family'=>$family,'id'=>$id,'preset'=>in_array($preset,[...self::FIREWALL_PRESETS,'smtp','all'],true)?$preset:'',
                    'any'=>($rule['source_type']??'')==='any',
                    'note'=>$isolated?mb_substr(ClientView::text($rule['note']??''),0,64):'',
                    'port'=>preg_match('/^\d{1,5}(?:-\d{1,5})?$/D',$port)?$port:'','source'=>$source,
                    'editable'=>$isolated && $id>0 && empty($rule['locked']) && ($rule['direction'] ?? 'in')==='in'
                        && !in_array($id,array_map('intval',array_column($row['locked_rules'] ?? [],'id')),true)];
            }
        }
        return compact('group','items','isolated')+$extra+['can_add'=>$isolated && !empty($row['can_add_rule'])];
    }

    private function storageView(string $tool): array
    {
        $c=$this->c;
        $view=['items'=>$this->artifacts($tool),'quota'=>$c->quota($tool),'extended'=>!$c->native($tool),
            'restore_requires_stop'=>$tool==='server-backups' && $c->restoreRequiresStop(),
            'upgrade_addon'=>$c->quotaUpgrade($tool),
            'memory_supported'=>!$c->native($tool) && in_array(strtolower((string)($c->vm['type']??$c->vm['virt']??'')),['qemu','kvm'],true) && ($c->vm['status']??'')==='running'];
        if ($c->pool) {
            // Keep the selected guest's inventory usable even when a sibling denies access.
            try { $view['pool_used']=$this->poolUsage($tool,$versions,$view['items']); }
            catch (\Throwable) { $view['pool_used']=null; }
        }
        return $view;
    }

    /** Verify all members, retaining only counters and local versions for the claim lock. */
    public function poolUsage(string $tool,?array &$versions,?array $selected=null): int
    {
        $c=$this->c;
        ToolContext::check($c->pool!==null && in_array($tool,['snapshots','server-backups'],true));
        $poolKey='pool.'.$c->local;
        $state=$c->store->get($poolKey);
        ToolContext::check(empty($state['pending']));
        $versions=[$poolKey=>$state];
        $ids=$c->pool->vmIds();
        ToolContext::check(in_array($c->vmid,$ids,true) && count($ids)===count(array_unique($ids)));
        $used=0;
        foreach ($ids as $id) {
            $member=$c->member($id);
            $journal=$c->store->get($member->key);
            ToolContext::check(empty($journal['pending']));
            $versions[$member->key]=$journal;
            $rows=$member===$c && $selected!==null ? $selected : (new self($member))->artifacts($tool);
            ToolContext::check(!in_array(true,array_column($rows,'busy'),true));
            $used+=count($rows);
        }
        return $used;
    }

    private function artifacts(string $tool,array &$refs=[]): array
    {
        $c = $this->c;
        $kind = $c->collection($tool);
        if ($c->native($tool)) {
            $response = $c->api->request('GET',$c->path.'/'.$kind);
            $rows = $response[$kind] ?? null;
            ToolContext::check(is_array($rows) && empty($response['next']) && empty($response['has_more'])
                && (int)($response['total'] ?? count($rows))===count($rows));
        } else {
            $rows = $c->pve->$kind();
        }
        $proofs=$tool==='snapshots' && $rows ? ($c->store->get($c->key,[])['snapshot_proofs']??[]) : [];
        $items = [];
        foreach ($rows as $row) {
            $id = (string)($row['id'] ?? $row['artifact'] ?? '');
            ToolContext::check(ToolContext::identifier($id) && !isset($items[$id])
                && (string)($row['vmid'] ?? $c->vmid)===$c->vmid && (string)($row['service_id'] ?? $c->sid)===$c->sid);
            $name = (string)($row['name'] ?? '');
            $ref=ClientView::reference($id);
            ToolContext::check(!isset($refs[$ref]));
            $refs[$ref]=$id;
            $protected=!empty($row['protected']);
            $deletable=!$protected && (!array_key_exists('deletable',$row) || in_array($row['deletable'],[true,1,'1'],true));
            $size=$row['size']??null;
            $size=is_int($size)||is_string($size) ? filter_var($size,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]) : false;
            $items[$id] = ['id'=>$ref,'name'=>ClientView::text($name,'#'.(count($items)+1)),
                'protected'=>$protected,'deletable'=>$deletable,
                'size'=>$size===false ? null : $size,'time'=>max(0,(int)($row['time']??$row['snaptime']??$row['ctime']??0)),
                'busy'=>!empty($row['locked']) || in_array($row['status'] ?? '',['pending','running','creating','restoring'],true)];
            if ($tool==='snapshots') {
                $proof=ClientView::snapshotProof($name,$row['description']??null);
                $items[$id]+=[
                    'description'=>$proof!=='' && isset($proofs[$proof]) ? trim($row['description']) : '',
                    'vmstate'=>in_array($row['vmstate']??null,[1,'1',true],true),
                    'is_current_parent'=>in_array($row['is_current_parent']??null,[1,'1',true],true),
                ];
            }
        }
        return array_values($items);
    }

    private function schedule(): array
    {
        $raw = $this->c->api->request('GET',$this->c->path.'/backups/schedule')['schedule'] ?? [];
        return ['enabled'=>!empty($raw['enabled']),'days'=>array_values(array_intersect(['mon','tue','wed','thu','fri','sat','sun'],$raw['days'] ?? [])),
            'start'=>(int)($raw['start'] ?? 1),'end'=>(int)($raw['end'] ?? 2),'timezone'=>in_array($raw['timezone']??'',timezone_identifiers_list(),true)?$raw['timezone']:'UTC'];
    }

    /** Validate against live inventory before claiming an operation. Only this result may reach the provider. */
    public function prepare(string $tool,string $action,array $d): array
    {
        $c = $this->c;
        $token = ['request_token'=>bin2hex(random_bytes(16))];
        $vm = ['vmid'=>$c->vmid];
        if (isset(ToolContext::POWER[$tool])) return ['POST',$c->path.'/'.ToolContext::POWER[$tool],$vm];
        switch ($tool) {
            case 'hostname-change':
            case 'reverse-dns':
                $host = rtrim($d['hostname'] ?? '','.');
                ToolContext::check(str_contains($host,'.') && filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
                    && !filter_var($host,FILTER_VALIDATE_IP));
                if ($tool==='hostname-change') return ['POST',$c->path.'/hostname',['hostname'=>$host]];
                $ip=$d['ip'] ?? '';
                ToolContext::check(isset($this->dns()[$ip]));
                return ['POST',$c->base.'/rdns',['id'=>$c->sid,$ip=>$host]];
            case 'reinstall-os':
                $id = $d['os_template'] ?? '';
                $refs=[];
                ToolContext::check(isset($this->templates($refs)[$id]));
                return ['POST',$c->path.'/rebuild',['template'=>$refs[$id]]];
            case 'reset-password':
                $password = $d['password'] ?? '';
                ToolContext::check(is_string($password) && strlen($password)>=12 && strlen($password)<=128
                    && !preg_match('/[\x00-\x1f]/',$password));
                return ['POST',$c->path.'/password',$vm+$token+['new_password'=>$password]];
            case 'network-config':
                $inventory = $this->network($tool);
                if ($action==='attach-interface') {
                    ToolContext::check(($d['network']??'')==='default' && count($inventory['interfaces'])<32);
                    return ['POST',$c->path.'/interfaces',[]];
                }
                $iface = $d['interface'] ?? '';
                if ($action==='remove-interface') {
                    foreach ($inventory['adapters'] as $nic) {
                        if ($nic['id']===$iface && $nic['removable']) return ['DELETE',$c->path.'/interfaces/'.$iface,[]];
                    }
                    throw new \RuntimeException();
                }
                $id = $d['ipam_id'] ?? '';
                ToolContext::check(in_array($iface,$inventory['interfaces'],true));
                $rows=array_values(array_filter($inventory['items'],fn($row)=>$row['id']===$id));
                ToolContext::check(count($rows)===1 && $rows[0]['managed'] && $rows[0]['iface']===($action==='assign'?'':$iface));
                $path = $c->path.'/interfaces/'.$iface.'/ips';
                $body = $token+['ipam_id'=>$id];
                return $action==='assign' ? ['POST',$path,$body+$vm+['iface'=>$iface]] : ['DELETE',$path,$body];
            case 'firewall-rules':
                return $this->prepareFirewall($action,$d);
            case 'snapshots':
            case 'server-backups':
                $refs=[];
                $items = $this->artifacts($tool,$refs);
                ToolContext::check(!in_array(true,array_column($items,'busy'),true));
                $path = $c->path.'/'.$c->collection($tool);
                if ($action==='create') {
                    $name = $d['name'] ?? '';
                    ToolContext::check(count($items)<$c->quota($tool) && preg_match('/^[A-Za-z][A-Za-z0-9_-]{1,38}$/D',$name)
                        && $name!=='current' && !in_array($name,array_column($items,'name'),true));
                    if ($c->native($tool)) return ['POST',$path,$vm+$token+['name'=>$name]];
                    $mode=$d['mode']??'snapshot';
                    $memory=$d['memory']??'0';
                    $description=$d['description']??'';
                    ToolContext::check(in_array($mode,['snapshot','suspend','stop'],true) && in_array($memory,['0','1'],true)
                        && ($memory==='0' || (in_array(strtolower((string)($c->vm['type']??$c->vm['virt']??'')),['qemu','kvm'],true) && ($c->vm['status']??'')==='running'))
                        && is_string($description) && mb_strlen($description)<=200 && !preg_match('/[\p{C}]/u',$description));
                    return ['pve',$tool,compact('name','mode','memory','description')];
                }
                $id = $d['artifact'] ?? '';
                ToolContext::check(is_string($id) && isset($refs[$id]));
                if ($action==='delete') ToolContext::check(array_column($items,'deletable','id')[$id]===true);
                $id=$refs[$id];
                if (!$c->native($tool)) return ['pve',$tool,['id'=>$id]];
                if ($action==='delete') return ['DELETE',$path.'/'.$id,$token+['confirm_delete'=>'yes']];
                $hostname = $c->vm['hostname'] ?? $c->vm['label'] ?? '';
                ToolContext::check($hostname!=='');
                return ['POST',$path.'/'.$id.'/restore',$vm+$token+['artifact'=>$id,'confirm_restore'=>'yes','confirm_name'=>$hostname]];
            case 'backup-schedules':
                $enabled=$d['enabled'] ?? '0';
                $days=array_values(array_unique(array_filter(explode(',',$d['days'] ?? ''),static fn($v)=>$v!=='')));
                $start=$d['start'] ?? '';
                $end=$d['end'] ?? '';
                $timezone=$d['timezone'] ?? '';
                ToolContext::check(in_array($enabled,['0','1'],true)
                    && ($enabled==='0' || $days!==[])
                    && !array_diff($days,['mon','tue','wed','thu','fri','sat','sun'])
                    && ctype_digit($start) && ctype_digit($end) && $start<24 && $end<24 && (int)$start!==(int)$end
                    && in_array($timezone,timezone_identifiers_list(),true));
                if ($enabled==='1') {
                    ToolContext::check($c->native('server-backups') && count($this->artifacts('server-backups'))<$c->quota($tool));
                }
                return ['PUT',$c->path.'/backups/schedule',$token+$vm+compact('enabled','days','start','end','timezone')];
            default:
                throw new \RuntimeException();
        }
    }

    private function prepareFirewall(string $action,array $d): array
    {
        $fw = $this->firewall();
        if ($action==='enable') {
            $template=$d['preset'] ?? '';
            ToolContext::check(!empty($fw['unlinked']) && in_array($template,['basic','web','windows','empty'],true));
            return ['POST','/cloudfirewall/servers/'.$this->c->sid.'/create-attach',['template'=>$template,'name'=>'svc-'.$this->c->local]];
        }
        ToolContext::check(!empty($fw['isolated']));
        if (in_array($action,['disable','reapply'],true)) {
            $target='/cloudfirewall/groups/'.$fw['group'].'/servers/'.$this->c->sid;
            return $action==='disable'?['DELETE',$target,[]]:['POST',$target.'/reapply',['id'=>$fw['group'],'service_id'=>$this->c->sid]];
        }
        $path = '/cloudfirewall/groups/'.$fw['group'].'/rules';
        if ($action==='delete') {
            $id = $d['id'] ?? '';
            foreach ($fw['items'] as $row) {
                if ($row['editable'] && (string)$row['id']===$id) return ['DELETE',$path.'/'.$id,[]];
            }
            throw new \RuntimeException();
        }
        $preset=$d['preset']??'';
        $source=$d['source']??'';
        $type=$d['source_type']??'cidr';
        $port=$d['port']??'';
        $note=$d['note']??'';
        ToolContext::check($action==='create' && $fw['can_add'] && in_array($preset,self::FIREWALL_PRESETS,true)
            && is_string($source) && is_string($port) && in_array($type,['any','myip','cidr'],true)
            && is_string($note) && mb_strlen($note,'UTF-8')<=64 && preg_match('/[<>\p{C}]/u',$note)===0);
        $note=trim($note);
        // Legacy forms sent only a CIDR. An unrestricted rule always needs an explicit family.
        $version=$d['family']??($type==='cidr'?(str_contains($source,':')?'6':'4'):'');
        ToolContext::check(in_array($version,['4','6'],true));
        $family=(int)$version;
        $width=$family===6?128:32;
        if ($type!=='cidr') ToolContext::check($source==='');
        if ($type==='myip') {
            // The upstream request originates from the billing host, not from the browser.
            ToolContext::check($fw['client_ip']!=='');
            $source=$fw['client_ip'].'/'.$width;
            $type='cidr';
        }
        if ($type==='cidr') {
            [$ip,$bits]=array_pad(explode('/',$source,2),2,null);
            ToolContext::check(filter_var($ip,FILTER_VALIDATE_IP,$family===6?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)!==false
                && ($bits===null || (preg_match('/^(0|[1-9][0-9]{0,2})$/D',$bits) && (int)$bits<=$width)));
        }
        if (in_array($preset,['tcp','udp'],true)) {
            ToolContext::check((bool)preg_match('/^([1-9][0-9]{0,4})(?:-([1-9][0-9]{0,4}))?$/D',$port,$range));
            $start=(int)$range[1];
            $end=(int)($range[2]??$range[1]);
            ToolContext::check($start<=$end && $end<=65535 && ($end<25 || $start>25));
        } else ToolContext::check($port==='');
        $body=compact('family','preset','source','port')+['source_type'=>$type,'id'=>$fw['group']];
        if ($note!=='') $body['note']=$note;
        return ['POST',$path,$body];
    }
}
