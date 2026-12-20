<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** Link an existing subscription without placing an order, capturing a payment, or dispatching activation. */
final class FleetImport
{
    private Store $claims,$catalog;
    private string $provider;

    public function __construct(private ApiClient $api,private Store $store)
    {
        $this->provider=$api->providerKey();
        $this->claims=new Store('local-services');
        $this->catalog=new Store('catalog.'.$this->provider);
    }

    public function input(array $in): array
    {
        $amount=$in['amount'] ?? '';
        Fleet::require(is_string($amount) && preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D',$amount)===1
            && AdminGuard::cents($amount)>0,'price');
        $host=$in['hostname'] ?? '';
        Fleet::require(is_string($host) && ($host==='' || ClientView::host($host)!==''),'local');
        return ['hostname'=>ClientView::host($host),'service_id'=>(string)AdminGuard::id($in['service_id'] ?? null),
            'customer'=>AdminGuard::id($in['customer'] ?? null),'product_id'=>AdminGuard::id($in['product_id'] ?? null),
            'amount'=>bcadd($amount,'0',2)];
    }

    /** Check both the authoritative reverse indexes and older, unindexed service options. */
    public function available(string $sid): void
    {
        Fleet::require($this->store->get("owner.$sid")===null && $this->store->get("fleet.cancel.$sid")===null
            && $this->claims->get("orphan-cancel.$this->provider.$sid")===null
            && $this->claims->get("remote.$this->provider.$sid")===null,'duplicate');
        $bindings=$this->store->entries('binding.',5000);
        Fleet::require(count($bindings)<5000,'duplicate');
        foreach ($bindings as $binding) Fleet::require((string)($binding['service_id'] ?? '')!==$sid,'duplicate');
        $select=static fn($cols)=>\WDB::select($cols)->from('users_products')
            ->where('module','=','WhiteLabelServices','&&')->where('type','=','server');
        $q=$select('id,options');
        if (!$q->build()) {
            $count=$select('COUNT(*) AS verify_rows');
            Fleet::require((bool)$count->build() && (string)($count->fetch_assoc()[0]['verify_rows'] ?? '')==='0','duplicate');
            return;
        }
        foreach ($q->fetch_assoc() as $row) {
            $opts=\Services::decode_options($row['options'] ?? '');
            $config=$opts['config'] ?? [];
            if ((string)($config['wls_service_id'] ?? '')!==$sid) continue;
            $other=$config['wls_account'] ?? '';
            Fleet::require((int)($opts['server_id'] ?? 0)!==$this->api->serverId()
                && $other!==$this->api->accountKey() && preg_match('/^[a-f0-9]{64}$/D',$other)===1,'duplicate');
            // Two local server records can point to the same supplier account.
            $pin=(new Store($other))->get('provider');
            Fleet::require(is_string($pin) && $pin!=='' && $pin!==$this->provider,'duplicate');
        }
    }

    private function local(array $input): array
    {
        $customer=$input['customer'];
        $pid=$input['product_id'];
        $owner=\User::getData($customer,'id,type,status,full_name,company_name,email,lang','array',true);
        Fleet::require((int)($owner['id'] ?? 0)===$customer && ($owner['type'] ?? '')==='member'
            && ($owner['status'] ?? '')==='active','local');
        $query=\WDB::select()->from('products')->where('id','=',$pid);
        $row=$query->build() ? $query->getAssoc() : [];
        $info=json_decode($row['module_data'] ?? '{}',true,512,JSON_THROW_ON_ERROR);
        $options=json_decode($row['options'] ?? '{}',true,512,JSON_THROW_ON_ERROR);
        Fleet::require((int)($row['id'] ?? 0)===$pid && ($row['type'] ?? '')==='server' && ($row['status'] ?? '')==='active'
            && ($row['module'] ?? '')==='WhiteLabelServices' && empty($row['auto_terminate_enabled'])
            && (int)($options['server_id'] ?? 0)===$this->api->serverId() && empty($options['server_group_id'])
            && empty($info['wls_review']) && !empty($info['wls_product_id']),'local');
        $plan=AdminGuard::id($info['wls_product_id']);
        $mapping=$this->store->get("catalog.product.$plan");
        $index=$this->catalog->get("owner.$plan");
        Fleet::require(($mapping['local_id'] ?? null)===$pid && empty($mapping['review'])
            && ($index['scope'] ?? '')===$this->api->accountKey() && ($index['local_id'] ?? null)===$pid,'local');
        Fleet::require(!empty($mapping['category_id']),'catalog_missing');
        $category=AdminGuard::id($mapping['category_id']);
        $cid=AdminGuard::id($mapping['cid'] ?? null);
        $currency=array_column(\Money::getCurrencies(),'code','id')[$cid] ?? '';
        Fleet::require(preg_match('/^[A-Z]{3}$/D',$currency)===1 && $currency===($mapping['pricing']['currency'] ?? null),'price');
        $product=\Products::get($pid,$owner['lang'] ?? '');
        $name=CatalogPortal::name((string)($product['name'] ?? $product['title'] ?? ''),'',false);
        $customer_name=ClientView::text($owner['full_name'] ?? '',ClientView::text($owner['company_name'] ?? ''));
        $ownerRef=Fleet::digest([$customer,$owner['email'] ?? '',$owner['full_name'] ?? '',$owner['company_name'] ?? '']);
        $pool=CloudPool::matches($info);
        if (isset($mapping['options'])) {
            Fleet::require(CloudPool::matches(['wls_forms'=>$mapping['options']])===$pool,'local');
        }
        // A partial set of Flex fields is not evidence that a pool is a single server.
        foreach ($info['wls_forms'] ?? [] as $field) {
            if (!empty($field['quantity']['resource'])) Fleet::require($pool,'local');
        }
        $typeId=(int)($row['type_id'] ?? 0);
        return compact('plan','category','cid','currency','name','customer_name','ownerRef','pool','typeId','info');
    }

    /** Read-only selection. Approval always checks the live price, customer and VM again. */
    public function matchProduct(mixed $value): array
    {
        AdminGuard::ensure(\Admin::isPrivilege(['USERS_OPERATION']) && \Admin::isPrivilege(['INVOICES_OPERATION'])
            && \Admin::isPrivilege(['USERS_LOOK']) && AdminGuard::allows('services',fn($p)=>\Admin::isPrivilege([$p])));
        $sid=(string)AdminGuard::id($value);
        $this->available($sid);
        $source=(new FleetRemote($this->api))->resolve($sid);
        $plan=$source['plan'];
        $result=array_intersect_key($source,array_flip(['plan','category','cycle','due']));
        $mapping=$this->store->get("catalog.product.$plan");
        $id=(int)($mapping['local_id'] ?? 0);
        if (!$id) return $result+['status'=>'missing'];
        $category=(int)($mapping['category_id'] ?? 0);
        if (!$category || ($result['category'] ?? $category)!==$category) return $result+['status'=>'review'];
        $result['category']=$category;
        $index=$this->catalog->get("owner.$plan");
        $product=\Products::get($id);
        $options=$product['options'] ?? [];
        $config=$product['module_data'] ?? [];
        if (($mapping['local_id'] ?? null)!==$id || !empty($mapping['review'])
            || ($index['scope'] ?? '')!==$this->api->accountKey() || ($index['local_id'] ?? null)!==$id
            || (int)($product['id'] ?? 0)!==$id || ($product['type'] ?? '')!=='server'
            || ($product['module'] ?? '')!=='WhiteLabelServices' || !empty($product['auto_terminate_enabled'])
            || (int)($options['server_id'] ?? 0)!==$this->api->serverId() || !empty($options['server_group_id'])
            || !empty($config['wls_review']) || (string)($config['wls_product_id'] ?? '')!==(string)$plan)
            return $result+['status'=>'review'];
        if (($product['status'] ?? '')!=='active') return $result+['status'=>'inactive'];
        $cid=AdminGuard::id($mapping['cid'] ?? null);
        $currency=array_column(\Money::getCurrencies(),'code','id')[$cid] ?? '';
        if (!preg_match('/^[A-Z]{3}$/D',$currency) || $currency!==($mapping['pricing']['currency'] ?? null))
            return $result+['status'=>'price'];
        try { $base=self::basePrice($id,$cid,$source['cycle']); }
        catch (\DomainException) { return $result+['status'=>'price']; }
        $name=CatalogPortal::name((string)($product['name'] ?? $product['title'] ?? ''),'',false);
        return $result+['status'=>'ready']+compact('id','name','currency','base');
    }

    private static function basePrice(int $pid,int $cid,string $cycle): string
    {
        $prices=[];
        foreach (\Products::get_prices('periodicals','products',$pid) as $price) {
            if ((int)($price['cid'] ?? 0)===$cid && PlanChange::cycle($price)===$cycle) $prices[]=$price['amount'];
        }
        Fleet::require(count($prices)===1 && AdminGuard::cents($prices[0])>0,'price');
        return bcadd((string)$prices[0],'0',2);
    }

    private function price(array $input,array $local,string $cycle): string
    {
        $base=self::basePrice($input['product_id'],$local['cid'],$cycle);
        Fleet::require(AdminGuard::cents($input['amount'])>=AdminGuard::cents($base),'price');
        return $base;
    }

    private function inspect(array $input): array
    {
        $this->available($input['service_id']);
        $local=$this->local($input);
        $source=(new FleetRemote($this->api))->subscription($input['service_id'],$local['plan'],$local['category'],$local['pool']);
        $base=$this->price($input,$local,$source['cycle']);
        $summary=$input+['product'=>$local['name'],'customer_name'=>$local['customer_name'],'currency'=>$local['currency'],
            'base_price'=>$base,'status'=>'active','pool'=>$local['pool']]+array_intersect_key($source,
                array_flip(['cycle','due','vm_id','power','vm_count','resources','ipv4','ipv6']));
        return compact('local','source','summary');
    }

    public function preview(array $input): array
    {
        $snapshot=$this->inspect($input);
        return [[$snapshot['summary']],['hash'=>Fleet::digest($snapshot)]];
    }

    public function apply(array $input,array $expected,int $staff): array
    {
        // This read is independent of the preview. Never hold a database transaction over a supplier request.
        $verified=$this->inspect($input);
        Fleet::require(Fleet::digest($verified)===($expected['hash'] ?? null),'changed');
        $create=function() use ($input,$verified,$staff) {
            $this->available($input['service_id']);
            $local=$this->local($input);
            $source=$verified['source'];
            Fleet::require($local===$verified['local']
                && $this->price($input,$local,$source['cycle'])===$verified['summary']['base_price'],'changed');
            $id=$this->save($input,$local,$source,$staff);
            return [['local_id'=>$id]+$verified['summary']];
        };
        return $this->catalog->locked('catalog',fn()=>$this->claims->locked('claim',fn()=>
            $this->store->locked('bindings',fn()=>\WDB::transaction($create))));
    }

    private static function verify(int $id,array $expected): void
    {
        $saved=\Services::get($id,'',true);
        Fleet::require((int)($saved['id'] ?? 0)===$id,'changed');
        foreach (['owner_id','product_id','module','type','type_id','period','period_time','amount_cid','name','qty',
            'status','order_id','invoice_id','auto_pay','pmethod'] as $key) {
            Fleet::require((string)($saved[$key] ?? '')===(string)$expected[$key],'changed');
        }
        foreach (['amount','total_amount'] as $key) Fleet::require(AdminGuard::cents($saved[$key] ?? null)===AdminGuard::cents($expected[$key]),'changed');
        Fleet::require(AdminReport::date($saved['duedate'] ?? '')===$expected['duedate']
            && ($saved['options'] ?? null)===$expected['options'],'changed');
    }

    private function save(array $input,array $local,array $source,int $staff): int
    {
        $sid=$input['service_id'];
        $scope=$this->api->accountKey();
        $config=['wls_service_id'=>$sid,'wls_vm_id'=>$source['vm_id'],'wls_account'=>$scope,'wls_ready'=>true];
        if ($local['pool']) $config['wls_pool']=true;
        else $config+=array_intersect_key($source,array_flip(['ipv4','ipv6']));
        $options=['server_id'=>$this->api->serverId(),'server_group_id'=>0,'creation_info'=>$local['info'],
            'config'=>$config,'login'=>['username'=>'','password'=>''],'established'=>true,
            'pricing_type'=>2,'currency_lock'=>$local['cid']]+\Services::catalog_labels_for_product($input['product_id'],$input['customer']);
        foreach (['group_name','local_group_name','category_name','local_category_name'] as $label) {
            if (isset($options[$label])) $options[$label]=ClientView::text($options[$label],'Cloud');
        }
        if ($input['hostname']!=='') $options['domain']=$input['hostname'];
        if (isset($config['ipv4'])) $options['ip']=$config['ipv4'];
        [$period_time,$period]=Catalog::TERMS[$source['cycle']];
        $now=\DateManager::Now();
        $service=['owner_id'=>$input['customer'],'order_id'=>0,'invoice_id'=>0,'type'=>'server','type_id'=>$local['typeId'],
            'product_id'=>$input['product_id'],'name'=>$local['name'],'period'=>$period,'period_time'=>$period_time,
            'amount'=>$input['amount'],'total_amount'=>$input['amount'],'amount_cid'=>$local['cid'],'qty'=>1,'auto_pay'=>0,
            'status'=>'waiting','pmethod'=>'none','cdate'=>$now,'duedate'=>$source['due'],'renewaldate'=>$now,
            'module'=>'WhiteLabelServices','options'=>$options,'unread'=>0];
        // WIPAM allocates local IPs for active/inprocess creation events. Insert waiting, then publish
        // the completed binding using Services::set (no activation queue, provisioning, billing or delivery).
        $id=AdminGuard::id(\Services::add($service));
        self::verify($id,$service);
        Fleet::require(!$this->claims->get("service.$id") && !$this->store->get("binding.$id")
            && !$this->store->get("op.order.$id") && !$this->store->get("pending.$id"),'duplicate');
        $binding=['local_id'=>$id,'service_id'=>$sid,'vm_id'=>$source['vm_id']];
        if ($local['pool']) $binding['pool']=true;
        $this->claims->put("remote.$this->provider.$sid",$id);
        $this->claims->put("service.$id",['scope'=>$scope,'provider'=>$this->provider,'remote'=>$sid]);
        $this->store->put("owner.$sid",$id);
        $this->store->put("binding.$id",$binding);
        if ($local['pool']) $this->store->put("pool-size.$id",['service_id'=>$sid,'count'=>$source['vm_count'],'time'=>time()]);
        $this->store->put("state.$id",['status'=>'active','next_due'=>$source['due'],'power'=>$source['power'],'time'=>time()]);
        $this->store->put("fleet.import.$id",['staff'=>$staff,'time'=>time(),'service_id'=>$sid,'customer'=>$input['customer']]);
        Fleet::require($this->store->get("binding.$id")===$binding && $this->store->get("owner.$sid")===$id
            && $this->claims->get("remote.$this->provider.$sid")===$id && \Services::set($id,['status'=>'active']),'changed');
        self::verify($id,['status'=>'active']+$service);
        return $id;
    }
}
