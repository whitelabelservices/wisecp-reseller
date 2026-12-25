<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** Read-only checks shared by imports and power previews. Never return provider credentials. */
final class FleetRemote
{
    public function __construct(private ApiClient $api) {}

    public function service(string $sid): array
    {
        $reply=$this->api->request('GET',"/service/$sid");
        $service=$reply['service'] ?? [];
        Fleet::require(!PlanChange::failed($reply) && (string)($service['id'] ?? '')===$sid
            && (string)($reply['service_id'] ?? $sid)===$sid && (string)($service['service_id'] ?? $sid)===$sid
            && strtolower($service['status'] ?? '')==='active' && empty($service['locked'])
            && !Cancellation::requested($service),'source');
        return $service;
    }

    /** Use both authenticated inventory and detail. A bare service ID never authorizes a change. */
    public function existing(string $sid): array
    {
        $client=AdminGuard::id($this->api->request('GET','/details')['client']['id'] ?? null);
        $inventory=AdminReport::pages(fn($n)=>$this->api->request('GET','/service',['page'=>$n]),'services');
        $row=$inventory[$sid] ?? [];
        $detail=$this->service($sid);
        $due=AdminReport::date($detail['next_due'] ?? $detail['expires'] ?? null);
        $plan=null;
        foreach ([$row,$detail] as $record) {
            Fleet::require(strtolower($record['status'] ?? '')==='active' && (string)($record['id'] ?? '')===$sid
                && (string)($record['service_id'] ?? $sid)===$sid && empty($record['locked']) && !Cancellation::requested($record),'source');
            foreach (['client_id','customer_id'] as $key) Fleet::require((string)($record[$key] ?? $client)===(string)$client,'source');
            foreach (['product_id','package_id'] as $key) if (isset($record[$key])) {
                $plan??=AdminGuard::id($record[$key]);
                Fleet::require((string)$record[$key]===(string)$plan,'source');
            }
            foreach (['next_due','expires'] as $key) if (isset($record[$key])) Fleet::require(AdminReport::date($record[$key])===$due,'source');
        }
        $name=$detail['name'] ?? $row['name'] ?? '';
        $identity=Fleet::digest([$client,$sid,$plan,$name,$detail['date_created'] ?? '',$detail['domain'] ?? '',
            $detail['billingcycle'] ?? '',$detail['total'] ?? '']);
        return compact('identity','due','plan')+['product'=>ClientView::text($name,'Cloud Server'),
            'pool'=>is_string($name) && preg_match('/\bFlex\b/i',$name)===1];
    }

    public function vm(string $sid,string $expected=''): array
    {
        $list=$this->api->request('GET',"/service/$sid/vms");
        $id=ToolContext::vmId($list,$sid);
        Fleet::require($id!=='' && ($expected==='' || $expected===$id) && !PlanChange::failed($list),'vm');
        $raw=$this->api->request('GET',"/service/$sid/vms/$id");
        $vm=ToolContext::vmDetail($raw,$sid,$id);
        $status=$vm['status'] ?? null;
        Fleet::require(!PlanChange::failed($raw) && in_array($status,['running','stopped'],true)
            && in_array($vm['built'] ?? null,[true,1,'1'],true)
            && in_array($vm['locked'] ?? null,[false,0,'0'],true),'vm');
        $rows=$list['vms'] ?? $list;
        $row=reset($rows);
        Fleet::require(($row['status'] ?? $status)===$status && empty($row['locked']),'vm');
        $out=['vm_id'=>$id,'power'=>$status];
        foreach (['ipv4'=>FILTER_FLAG_IPV4,'ipv6'=>FILTER_FLAG_IPV6] as $k=>$flag) {
            if (filter_var($vm[$k] ?? '',FILTER_VALIDATE_IP,$flag)) $out[$k]=$vm[$k];
        }
        return $out;
    }

    public function pool(string $sid): array
    {
        $raw=$this->api->request('GET',"/service/$sid/resources");
        Fleet::require(!PlanChange::failed($raw) && (string)($raw['service_id'] ?? $sid)===$sid,'vm');
        $capacity=CloudPool::capacity($raw);
        Fleet::require(min($capacity['total'])>0,'vm');
        $list=$this->api->request('GET',"/service/$sid/vms");
        Fleet::require(!PlanChange::failed($list),'vm');
        $vms=CloudPool::inventory($list,$sid);
        foreach ($vms as $vm) Fleet::require(empty($vm['locked'])
            && in_array($vm['status'] ?? null,['running','stopped'],true),'vm');
        ksort($vms,SORT_STRING);
        return ['pool'=>true,'vm_id'=>'','power'=>'pool','vm_count'=>count($vms),'resources'=>$capacity['total'],
            'members'=>Fleet::digest(array_keys($vms))];
    }

    public static function cycle(mixed $name,bool $strict=true): string
    {
        return match (is_string($name) ? strtolower(trim($name)) : '') {
            'monthly','m'=>'m','quarterly','q'=>'q','semi-annually','semiannually','s'=>'s',
            'annual','annually','yearly','a'=>'a','biennially','b'=>'b','triennially','t'=>'t',
            default=>$strict ? throw new \DomainException('fleet_cycle') : '',
        };
    }

    // Older replies identify the package only by an exact name and the category slug.
    // Accept those only if the complete category contains a single matching product.
    private function namedPlan(array $row,array $service): array
    {
        $name=$row['name'] ?? '';
        $slug=$row['category_url'] ?? '';
        Fleet::require(is_string($name) && trim($name)!=='' && ($service['name'] ?? '')===$name
            && is_string($slug) && trim($slug)!=='' && ($service['category_url'] ?? $slug)===$slug,'source');
        $all=AdminReport::pages(fn($page)=>$this->api->request('GET','/category',['page'=>$page]),'categories');
        $flat=Catalog::flattenCategories(array_values($all),false);
        $matches=array_filter($flat,static fn($r)=>($r['slug'] ?? '')===$slug);
        Fleet::require(count($matches)===1,'product_match');
        $category=AdminGuard::id(reset($matches)['id'] ?? null);
        $all=AdminReport::pages(fn($page)=>$this->api->request('GET',"/category/$category/product",['page'=>$page]),'products');
        $matches=array_filter($all,static fn($r)=>($r['name'] ?? '')===$name);
        Fleet::require(count($matches)===1,'product_match');
        $plan=AdminGuard::id(array_key_first($matches));
        Fleet::require((string)($matches[$plan]['category_id'] ?? $category)===(string)$category,'product_match');
        return [$plan,$category];
    }

    /** Match the account's subscription before showing a price. Never accept a local product as evidence. */
    public function resolve(string $sid): array
    {
        $client=AdminGuard::id($this->api->request('GET','/details')['client']['id'] ?? null);
        $rows=AdminReport::pages(fn($page)=>$this->api->request('GET','/service',['page'=>$page]),'services');
        $row=$rows[$sid] ?? [];
        Fleet::require((string)($row['id'] ?? '')===$sid && (string)($row['service_id'] ?? $sid)===$sid
            && strtolower($row['status'] ?? '')==='active' && empty($row['cancellation_request']) && empty($row['cancel_requested'])
            && empty($row['cancelled']) && empty($row['locked']) && ServiceIdentity::supportsVm($row),'source');
        $service=$this->service($sid);
        $plan=$category=null;
        foreach ([$row,$service] as $record) {
            foreach (['product_id','package_id'] as $key) {
                if (!array_key_exists($key,$record)) continue;
                $plan??=AdminGuard::id($record[$key]);
                Fleet::require((string)$record[$key]===(string)$plan,'product_match');
            }
            foreach (['client_id','customer_id'] as $key) {
                Fleet::require((string)($record[$key] ?? $client)===(string)$client,'source');
            }
            if (isset($record['category_id'])) {
                $category??=AdminGuard::id($record['category_id']);
                Fleet::require((string)$record['category_id']===(string)$category,'product_match');
            }
        }
        if ($plan===null) {
            [$plan,$namedCategory]=$this->namedPlan($row,$service);
            Fleet::require($category===null || $category===$namedCategory,'product_match');
            $category=$namedCategory;
        }
        $due=AdminReport::date($service['next_due'] ?? $service['expires'] ?? null);
        $cycle=self::cycle($service['billingcycle'] ?? $service['cycle'] ?? null);
        $current=$this->api->request('GET',"/service/$sid/cycle");
        Fleet::require($due!==null && $due>substr(\DateManager::Now(),0,10),'due');
        Fleet::require(!PlanChange::failed($current) && (string)($current['service_id'] ?? $sid)===$sid
            && self::cycle($current['current'] ?? null)===$cycle,'cycle');
        foreach ([$service,$row] as $record) {
            foreach (['billingcycle','cycle'] as $key) if (isset($record[$key])) Fleet::require(self::cycle($record[$key])===$cycle,'cycle');
            foreach (['next_due','expires'] as $key) if (isset($record[$key])) Fleet::require(AdminReport::date($record[$key])===$due,'due');
        }
        $identity=Fleet::digest([$client,$plan,$service['name'] ?? '',$service['date_created'] ?? '',$service['domain'] ?? '']);
        return compact('plan','category','identity','due','cycle');
    }

    public function subscription(string $sid,int $plan,int $category,bool $pool): array
    {
        $source=$this->resolve($sid);
        Fleet::require($source['plan']===$plan && ($source['category'] ?? $category)===$category,'product_match');
        try {
            $target=$pool ? $this->pool($sid) : $this->vm($sid);
        } catch (\Throwable $error) {
            throw new \DomainException('fleet_vm',0,$error);
        }
        return $source+$target;
    }
}
