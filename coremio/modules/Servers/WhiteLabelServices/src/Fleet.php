<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** Staff-only previews. The session holds the proposed changes and the account store holds a single-use receipt. */
final class Fleet
{
    public function __construct(private ApiClient $api,private Store $store) {}

    private static function canImport(): bool
    {
        return \Admin::isPrivilege(['USERS_OPERATION']) && \Admin::isPrivilege(['INVOICES_OPERATION']);
    }

    /** Query WISECP in-process. Only render the fields needed to distinguish active clients. */
    public static function clients(array $in): array
    {
        AdminGuard::ensure(self::canImport() && \Admin::isPrivilege(['USERS_LOOK'])
            && AdminGuard::allows('services',fn($p)=>\Admin::isPrivilege([$p])));
        $q=$in['q'] ?? '';
        AdminGuard::ensure(is_string($q) && mb_strlen($q)<=120 && !preg_match('/[\x00-\x1f]/',$q));
        $q=trim($q);
        $page=AdminGuard::id($in['page'] ?? 1);
        AdminGuard::ensure($page<=100000);
        $more=false;
        if (preg_match('/^#?([1-9][0-9]{0,15})$/D',$q,$match)) {
            $id=AdminGuard::id($match[1]);
            $exact=\User::getData($id,'id,type,status,full_name,company_name','array',true);
            $rows=$page===1 && ($exact['type']??'')==='member' && (int)($exact['id']??0)===$id?[$exact]:[];
        } else {
            $result=\Api::Clients()->GetClients([],['status'=>'active','search'=>$q,'page'=>$page,'limit'=>12]);
            AdminGuard::ensure(!isset($result['error']) && is_array($result['data']??null));
            $rows=array_slice($result['data'],0,12);
            $meta=$result['meta']??[];
            $more=!empty($meta['next_page']) || (int)($meta['total']??0)>$page*12;
        }
        $items=[];
        foreach ($rows as $row) {
            if (($row['status']??'')!=='active' || ($row['type']??'member')!=='member') continue;
            $id=AdminGuard::id($row['id']??null);
            $name=ClientView::text($row['full_name']??'');
            $company=ClientView::text($row['company_name']??'');
            $items[]=compact('id','name','company');
        }
        return compact('items','page','more');
    }

    public function read(array $rows): array
    {
        $sources=$sourceDetails=[];
        if (self::canImport()) {
            foreach ($rows as $row) {
                if (($row['virtual'] ?? true) && !empty($row['can_bind']) && $row['state']==='unbound' && strtolower($row['status'])==='active') {
                    $sources[$row['service_id']]='#'.$row['service_id'].' · '.$row['product'];
                    $sourceDetails[$row['service_id']]=['due'=>$row['due']??null,
                        'cycle'=>$row['cycle']??$row['billingcycle']??''];
                }
            }
        }
        $canLookup=self::canImport() && \Admin::isPrivilege(['USERS_LOOK']);
        $unbind=$cancel=$requests=[];
        $policy=$this->api->fields()['cancel_mode'] ?? 'manual';
        $canCancel=\Admin::isPrivilege(['MODULES_SERVERS_SETTINGS']);
        $enabled=$canCancel && in_array($policy,['manual','auto'],true);
        $canUnbind=self::canImport();
        foreach ($rows as $row) {
            $sid=(int)($row['service_id'] ?? 0);
            $id=(int)($row['local_id'] ?? 0);
            if (!$sid || strtolower($row['status'] ?? '')!=='active') continue;
            if ($canUnbind && $id && !empty($row['can_sync']) && empty($row['pool']) && !empty($row['vm_id'])
                && in_array($row['local_status'] ?? '',['waiting','inprocess','active'],true)
                && !$this->store->get("fleet.import.$id") && !$this->store->get("op.order.$id")) {
                $unbind[$id]=['service_id'=>$sid,'label'=>"#$id → #$sid · ".$row['product']];
            }
            if ($enabled && !$id && !empty($row['can_bind']) && $row['state']==='unbound'
                && !$this->store->get("fleet.cancel.$sid")) $cancel[$sid]="#$sid · ".$row['product'];
        }
        if ($canCancel) foreach ($this->store->entries('fleet.cancel.',100) as $record) {
            $requests[]=array_intersect_key($record,array_flip(['service_id','due','staff','status','time']));
        }
        return compact('sources','sourceDetails','canLookup','unbind','cancel','requests','enabled');
    }

    public static function require(bool $condition,string $reason): void
    {
        if (!$condition) throw new \DomainException('fleet_'.$reason);
    }

    public static function digest(mixed $value): string
    {
        return hash('sha256',serialize($value));
    }

    public function run(string $action,array $in): array
    {
        $staff=AdminGuard::id(\UserManager::LoginData('admin')['id'] ?? null);
        $kind=match($action) {
            'fleet-import-preview','fleet-import'=>'import',
            'fleet-power-preview','fleet-power'=>'power',
            'fleet-unbind-preview','fleet-unbind'=>'unbind',
            'fleet-cancel-preview','fleet-cancel'=>'cancel',
            default=>throw new \DomainException('invalid'),
        };
        AdminGuard::ensure($this->api->serverId()>0 && AdminGuard::allows('services',fn($p)=>\Admin::isPrivilege([$p]))
            && (!in_array($kind,['import','unbind'],true) || self::canImport())
            && ($kind!=='import' || \Admin::isPrivilege(['USERS_LOOK']))
            && ($kind!=='cancel' || \Admin::isPrivilege(['MODULES_SERVERS_SETTINGS'])));
        $preview=str_ends_with($action,'-preview');
        $key="fleet.receipt.$staff.$kind";
        $session='wls_fleet_'.self::digest([$this->api->accountKey(),$key]);
        $previous=\Session::get($session);
        \Session::set($session,[]);
        $flow=match($kind) {
            'import'=>new FleetImport($this->api,$this->store),
            'power'=>new FleetPower($this->api,$this->store),
            'unbind'=>new FleetUnbind($this->api,$this->store),
            'cancel'=>new FleetCancel($this->api,$this->store),
        };
        $input=$flow->input($in);
        $context=self::digest([$kind,$staff,$this->api->accountKey(),$this->api->providerKey(),$input]);
        if ($preview) {
            [$items,$expected]=$flow->preview($input);
            $receipt=bin2hex(random_bytes(24));
            $expires=time()+300;
            $guard=self::digest([$context,$receipt,$expected,$expires]);
            $this->store->locked($key,fn()=>$this->store->put($key,$guard));
            \Session::set($session,compact('expected','guard','expires'));
            return compact('items','receipt','expires');
        }
        if (in_array($kind,['unbind','cancel'],true)) {
            $id=$kind==='unbind' ? $input['local_id'] : $input['service_id'];
            self::require(($in['verify_id'] ?? null)===(string)$id,'changed');
        }
        $receipt=$in['receipt'] ?? '';
        $expected=$previous['expected'] ?? [];
        $expires=$previous['expires'] ?? 0;
        $guard=$previous['guard'] ?? '';
        self::require(($in['confirm'] ?? '')==='1' && ($in["confirm_$kind"] ?? '')==='1'
            && (empty($expected['stops']) || ($in['confirm_stop'] ?? '')==='1')
            && $expires>=time() && is_string($receipt) && strlen($receipt)===48
            && hash_equals($guard,self::digest([$context,$receipt,$expected,$expires])),'changed');
        $this->store->locked($key,function() use ($key,$guard) {
            self::require($this->store->get($key)===$guard,'changed');
            $this->store->delete($key);
            self::require($this->store->get($key)===null,'changed');
        });
        return ['items'=>$flow->apply($input,$expected,$staff)];
    }
}
