<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** Request a cancellation at the supplier's billing date. No termination or automatic retry path. */
final class FleetCancel
{
    private Store $claims;
    private string $provider;
    private FleetImport $ownership;

    public function __construct(private ApiClient $api,private Store $store)
    {
        $this->provider=$api->providerKey();
        $this->claims=new Store('local-services');
        $this->ownership=new FleetImport($api,$store);
    }

    public function input(array $in): array
    {
        Fleet::require(!array_intersect(['immediate','force','terminate','local_id','reason','due'],array_keys($in)),'cancel_error');
        return ['service_id'=>(string)AdminGuard::id($in['service_id'] ?? null)];
    }

    private function policy(): string
    {
        $fresh=ApiClient::fromId($this->api->serverId());
        $mode=$fresh->fields()['cancel_mode'] ?? 'manual';
        Fleet::require($fresh->accountKey()===$this->api->accountKey() && $fresh->serverId()===$this->api->serverId()
            && in_array($mode,['manual','auto'],true) && $mode===($this->api->fields()['cancel_mode'] ?? 'manual'),'disabled');
        return $mode;
    }

    private function orphan(string $sid): void
    {
        Fleet::require(!$this->store->get("fleet.cancel.$sid")
            && !$this->claims->get("orphan-cancel.$this->provider.$sid"),'unconfirmed');
        $this->ownership->available($sid);
        // A lost order response can leave a brand new paid service looking like an orphan.
        $orders=$this->store->entries('op.order.',5000);
        $claims=$this->claims->entries('service.',5000);
        Fleet::require(count($orders)<5000 && count($claims)<5000,'busy');
        foreach ($orders as $order) {
            $remote=$order['receipt']['remote'] ?? '';
            Fleet::require(($order['status'] ?? null)==='done' && $remote!=='' && (string)$remote!==$sid,'busy');
        }
        foreach ($claims as $claim) {
            if (($claim['provider'] ?? '')!==$this->provider) continue;
            $remote=(string)($claim['remote'] ?? '');
            Fleet::require($remote!==$sid && ($remote!=='' || !empty($claim['detached'])),'busy');
        }
    }

    private function supported(string $sid): void
    {
        // The published contract defines immediate=false as end-of-period. Require the
        // advertised per-service POST method as well. A generic account permission is insufficient.
        $reply=$this->api->request('GET',"/service/$sid/methods");
        Fleet::require(!PlanChange::failed($reply) && (string)($reply['service_id'] ?? $sid)===$sid
            && is_array($reply['methods'] ?? null),'cancel_error');
        $found=0;
        foreach ($reply['methods'] as $entry) {
            if (!is_string($entry['method'] ?? null) || strtoupper($entry['method'])!=='POST' || !is_string($entry['route'] ?? null)) continue;
            $route=preg_replace('~^/api/~','/','/'.ltrim($entry['route'],'/'));
            if (!in_array($route,['/service/@id/cancel','/service/{id}/cancel',"/service/$sid/cancel"],true)) continue;
            ++$found;
            foreach (['allowed','enabled','end_of_period'] as $flag) {
                Fleet::require(!array_key_exists($flag,$entry) || filter_var($entry[$flag],FILTER_VALIDATE_BOOL),'cancel_error');
            }
            Fleet::require(empty($entry['immediate_only']) && (string)($entry['service_id'] ?? $sid)===$sid,'cancel_error');
        }
        Fleet::require($found===1,'cancel_error');
    }

    private function inspect(string $sid): array
    {
        $mode=$this->policy();
        $this->orphan($sid);
        $this->supported($sid);
        $remote=new FleetRemote($this->api);
        $live=$remote->existing($sid);
        Fleet::require($live['due']!==null && $live['due']>substr(\DateManager::Now(),0,10),'cancel_error');
        $raw=$this->api->request('GET',"/service/$sid/vms");
        Fleet::require(!PlanChange::failed($raw),'vm');
        $members=CloudPool::inventory($raw,$sid);
        $mapping=$live['plan'] ? $this->store->get('catalog.product.'.$live['plan'],[]) : [];
        $pool=$live['pool'] || CloudPool::matches(['wls_forms'=>$mapping['options'] ?? []]);
        Fleet::require(count($members)<=1 && (!$pool || !$members),'unsafe');
        $vm=$members ? $remote->vm($sid,(string)array_key_first($members)) : [];
        $item=['service_id'=>$sid,'product'=>$live['product'],'due'=>$live['due'],'vm_count'=>count($members),
            'vm_id'=>$vm['vm_id'] ?? '','status'=>'active'];
        return [$item,['hash'=>Fleet::digest([$mode,$live,$vm,$pool])]];
    }

    public function preview(array $input): array
    {
        [$item,$snapshot]=$this->inspect($input['service_id']);
        return [[$item],$snapshot];
    }

    public function apply(array $input,array $expected,int $staff): array
    {
        $sid=$input['service_id'];
        [$item,$snapshot]=$this->inspect($sid);
        Fleet::require($snapshot===$expected,'changed');
        $key="fleet.cancel.$sid";
        $receipt="orphan-cancel.$this->provider.$sid";
        $review="review.cancel.orphan.$sid";
        $record=['staff'=>$staff,'time'=>time(),'service_id'=>$sid,'due'=>$item['due'],'status'=>'review'];
        // Serialize against manual matching, imports and provisioning. Persist the hold before any I/O.
        $reserve=function() use ($sid,$key,$receipt,$review,$record) {
            $this->policy();
            $this->orphan($sid);
            $this->claims->put($receipt,['scope'=>$this->api->accountKey()]+$record);
            $this->store->put($key,$record);
            $this->store->put($review,['local_id'=>0,'service_id'=>$sid,'created_at'=>time(),'status'=>'pending',
                'message'=>"Check the end-of-period cancellation request for supplier service #$sid. Do not repeat it."]);
        };
        $this->claims->locked('claim',fn()=>$this->store->locked('bindings',fn()=>\WDB::transaction($reserve)));
        try {
            $reply=$this->api->request('POST',"/service/$sid/cancel",['id'=>(int)$sid,'immediate'=>false,
                'reason'=>'Reseller approved cancellation at the end of the current billing period.']);
            // This receipt proves submission, not completion. Never treat a generic 2xx or success flag as confirmation.
            if (!PlanChange::failed($reply) && ($reply['info'] ?? null)===['cancell_sent']
                && (string)($reply['service_id'] ?? $sid)===$sid && (string)($reply['id'] ?? $sid)===$sid
                && in_array($reply['immediate'] ?? false,[false,0,'0','false'],true)) {
                $accepted=['status'=>'requested']+$record;
                \WDB::transaction(function() use ($key,$receipt,$review,$accepted) {
                    $this->claims->put($receipt,['scope'=>$this->api->accountKey()]+$accepted);
                    $this->store->put($key,$accepted);
                    $this->store->delete($review);
                });
                return [['status'=>'requested']+$item];
            }
        } catch (\Throwable) {
            // The supplier may already have recorded the request. Keep the provider-wide reservation.
        }
        return [['status'=>'review']+$item];
    }
}
