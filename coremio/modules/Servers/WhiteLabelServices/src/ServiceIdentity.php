<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** Short-lived, read-only staff view of the selected account's unbound inventory. */
final class ServiceIdentity
{
    private const TTL=90;

    public function __construct(private ApiClient $api,private Store $store) {}

    /** A service can be listed even when it does not have provisioning support. */
    public static function categoryName(array $service): string
    {
        $category=$service['category'] ?? '';
        if (is_array($category)) $category=$category['name'] ?? $category['title'] ?? '';
        foreach ([$category,$service['category_name'] ?? ''] as $name) {
            if (is_string($name) && ($label=ClientView::text($name))!=='' && mb_strlen($label)<=80
                && preg_match('~^[\p{L}\p{N}][\p{L}\p{N}\p{M} &+_.,()/-]*$~uD',$label)) return $label;
        }
        $slug=$service['category_url'] ?? '';
        if (!is_string($slug) || !preg_match('/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/iD',$slug) || strlen($slug)>64) return '';
        return ClientView::text(ucwords(str_replace(['-','_'],' ',$slug)));
    }

    /** New categories are visible by default. Only VM families use VM endpoints. */
    public static function supportsVm(array $service): bool
    {
        $category=self::categoryName($service);
        $slug=$service['category_url'] ?? '';
        if ($category==='' && empty($service['category']) && empty($service['category_name']) && empty($slug)) return true;
        $vm=['cloud','clouds','cloud-server','cloud-servers','cloud-flex','virtual-servers','virtual-server',
            'lxc','lxc-container','lxc-containers','container','containers','vds','vps','virtual-private-servers'];
        foreach ([$category,$slug] as $value) {
            if (is_string($value) && in_array(strtolower(str_replace([' ','_'],'-',trim($value,' /'))),$vm,true)) return true;
        }
        return false;
    }

    private function sessionKey(): string
    {
        AdminGuard::ensure($this->api->serverId()>0 && \Admin::isPrivilege(['USERS_OPERATION']) && \Admin::isPrivilege(['USERS_LOOK'])
            && AdminGuard::allows('services',fn($permission)=>\Admin::isPrivilege([$permission])));
        $staff=AdminGuard::id(\UserManager::LoginData('admin')['id'] ?? null);
        return 'wls_identity_'.hash('sha256',$this->api->accountKey().':'.$staff);
    }

    private static function location(mixed $value,bool $plan=false): array
    {
        if (!is_string($value)) return [];
        $city=ClientView::location($value);
        // Unprefixed VDS and LXC plans use the primary region in the WLS catalog.
        if (!$city && $plan && preg_match('/^(?:DC\s+)?(?:VDS|LXC)\b/iu',trim($value))) $city='İstanbul';
        $country=match ($city) {'İstanbul'=>'tr','Frankfurt'=>'de','New York'=>'us',default=>''};
        return $country ? ['location'=>$city,'country'=>$country] : [];
    }

    private static function fresh(mixed $item,array $grant): bool
    {
        return is_array($item) && ($item['tag'] ?? '')===$grant['tag'] && is_array($item['identity'] ?? null)
            && is_int($item['time'] ?? null) && $item['time']<=time() && $item['time']>time()-self::TTL;
    }

    /** Only the complete authenticated inventory grants access. No per-service API calls on page load. */
    public function prepare(array &$rows,array $inventory): void
    {
        $key=$this->sessionKey();
        $allowed=[];
        $cached=$inventory ? $this->store->entries('identity.vm.',5000) : [];
        $client=null;
        $provider=$inventory ? $this->api->providerKey() : '';
        $claims=new Store('local-services');
        $bound=$inventory ? $claims->entries("remote.$provider.",5000) : [];
        $cancelled=$inventory ? $claims->entries("orphan-cancel.$provider.",5000) : [];
        foreach ($rows as &$row) {
            if ($row['state']!=='unbound' || empty($row['can_bind']) || strtolower($row['status'])!=='active') continue;
            $sid=$row['service_id'];
            if (count($bound)>=5000 || count($cancelled)>=5000 || isset($bound["remote.$provider.$sid"])
                || isset($cancelled["orphan-cancel.$provider.$sid"])) continue;
            $service=$inventory[$sid] ?? [];
            if (!self::supportsVm($service)) continue;
            if (($service['id'] ?? null)!==$sid && ($service['id'] ?? null)!==(string)$sid) continue;
            if (isset($service['service_id']) && !in_array($service['service_id'],[$sid,(string)$sid],true)) continue;
            if (!empty($service['locked']) || !empty($service['cancelled']) || !empty($service['cancel_requested'])) continue;
            if (isset($service['client_id']) || isset($service['customer_id'])) {
                $client??=AdminGuard::id($this->api->request('GET','/details')['client']['id'] ?? null);
                foreach (['client_id','customer_id'] as $field) {
                    if (isset($service[$field]) && !in_array($service[$field],[$client,(string)$client],true)) continue 2;
                }
            }
            $name=$service['name'] ?? '';
            $location=self::location($name,true);
            $tag=Fleet::digest([$this->api->accountKey(),$provider,$sid,$name,$service['domain'] ?? '',$row['due']]);
            $allowed[$sid]=['tag'=>$tag,'location'=>$location,'provider'=>$provider];
            $item=$cached["identity.vm.$sid"] ?? null;
            $fresh=self::fresh($item,$allowed[$sid]);
            $row['identity']=$fresh ? $item['identity'] : $location;
            $row['identity_ttl']=$fresh ? max(0,$item['time']+self::TTL-time()) : 0;
        }
        unset($row);
        \Session::set($key,['expires'=>time()+600,'allowed'=>$allowed,'client'=>$client]);
    }

    private function grant(int $sid): array
    {
        $session=\Session::get($this->sessionKey());
        AdminGuard::ensure(($session['expires'] ?? 0)>time() && isset($session['allowed'][$sid])
            && !$this->store->get("owner.$sid") && !$this->store->get("fleet.cancel.$sid"));
        $grant=$session['allowed'][$sid];
        $provider=$grant['provider'];
        $claims=new Store('local-services');
        AdminGuard::ensure($this->api->providerKey()===$provider && $claims->get("remote.$provider.$sid")===null
            && $claims->get("orphan-cancel.$provider.$sid")===null);
        return $grant;
    }

    private static function label(mixed $value): string
    {
        if (!is_string($value)) return '';
        $label=ClientView::text($value);
        if (mb_strlen($label)>96 || preg_match('/^[\p{L}\p{N}][\p{L}\p{N} _().-]*$/uD',$label)!==1
            || preg_match('/(?:password|token|secret|api[_ -]?key|parola|şifre|[a-f0-9]{32})/iu',$label)) return '';
        return $label;
    }

    private static function machine(array $vm): array
    {
        $out=[];
        if (($label=self::label($vm['label'] ?? ''))!=='') $out['label']=$label;
        foreach (['ipv4'=>FILTER_FLAG_IPV4,'ipv6'=>FILTER_FLAG_IPV6] as $key=>$family) {
            $ip=$vm[$key] ?? null;
            if (is_string($ip) && filter_var($ip,FILTER_VALIDATE_IP,$family)
                && !in_array($ip,['0.0.0.0','::','::1','127.0.0.1'],true)) $out[$key]=$ip;
        }
        $state=$vm['status'] ?? '';
        $switch=is_bool($vm['power'] ?? null) ? ($vm['power']?'running':'stopped') : '';
        if ($state==='') $state=$switch;
        if (in_array($state,['running','stopped'],true) && (!$switch || $state===$switch)) $out['power']=$state;
        return $out;
    }

    private function checkSource(array $record,int $sid): void
    {
        if (isset($record['service_id'])) AdminGuard::ensure(AdminGuard::id($record['service_id'])===$sid);
        if (!isset($record['client_id']) && !isset($record['customer_id'])) return;
        $key=$this->sessionKey();
        $session=\Session::get($key);
        if (!isset($session['client'])) {
            $session['client']=AdminGuard::id($this->api->request('GET','/details')['client']['id'] ?? null);
            \Session::set($key,$session);
        }
        foreach (['client_id','customer_id'] as $field) {
            if (isset($record[$field])) AdminGuard::ensure(AdminGuard::id($record[$field])===$session['client']);
        }
    }

    private function read(int $sid,array $grant): array
    {
        $raw=$this->api->request('GET',"/service/$sid/vms");
        AdminGuard::ensure(!PlanChange::failed($raw) && is_array($raw['vms'] ?? null)
            && empty($raw['next_page']) && (int)($raw['total_pages'] ?? 1)===1);
        $this->checkSource($raw,$sid);
        // Map keys can be arbitrary. Verify explicit VM IDs, membership and completeness before projection.
        $raw['vms']=array_values($raw['vms']);
        $members=[];
        foreach (CloudPool::inventory($raw,(string)$sid) as $vm) {
            $this->checkSource($vm,$sid);
            $members[]=self::machine($vm);
        }
        $out=$grant['location'];
        if (count($members)===1) $out+=$members[0];
        elseif (count($members)>1) $out['members']=$members;
        if (!isset($out['label']) || !$grant['location']) {
            $detail=$this->api->request('GET',"/service/$sid");
            $service=$detail['service'] ?? [];
            AdminGuard::ensure(!PlanChange::failed($detail) && AdminGuard::id($service['id'] ?? null)===$sid
                && strtolower($service['status'] ?? '')==='active' && empty($service['cancellation_request'])
                && empty($service['cancelled']) && empty($service['cancel_requested']) && empty($service['locked']));
            $this->checkSource($detail,$sid);
            $this->checkSource($service,$sid);
            if (($label=self::label($service['label'] ?? ''))!=='') $out['label']=$label;
            $out=self::location(ServiceRegion::selected($service))+$out;
        }
        return $out;
    }

    public function lookup(mixed $id): array
    {
        try {
            $sid=AdminGuard::id($id);
            $this->grant($sid);
            $key="identity.vm.$sid";
            return $this->store->locked($key,function() use ($sid,$key) {
                $grant=$this->grant($sid);
                $item=$this->store->get($key);
                if (!self::fresh($item,$grant)) {
                    $identity=$this->read($sid,$grant);
                    AdminGuard::ensure($this->grant($sid)===$grant);
                    $item=['tag'=>$grant['tag'],'time'=>time(),'identity'=>$identity];
                    $this->store->put($key,$item);
                }
                return ['service_id'=>$sid,'identity'=>$item['identity'],'ttl'=>max(0,$item['time']+self::TTL-time())];
            });
        } catch (\Throwable $error) {
            throw new \DomainException($error->getMessage()==='WLS operation in progress.'?'service_busy':'service_identity',0,$error);
        }
    }
}
