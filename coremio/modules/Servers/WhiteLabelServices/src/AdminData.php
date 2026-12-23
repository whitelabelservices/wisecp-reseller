<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

final class AdminData
{
    private array $poolStates=[];

    public function __construct(private ApiClient $api, private Store $store) {}

    public function inventory(): array
    {
        return $this->collection('/service','services');
    }

    private function collection(string $path,string $key): array
    {
        // Only look ahead after the provider's page number, count and rows have passed validation.
        // Every page is still consumed and checked in order. No results persist across requests.
        return AdminReport::pages(fn($n)=>$this->api->request('GET',$path,['page'=>$n]),$key,
            function(int $page,int $last) use ($path): void {
                if (($page-1)%4 || $last===$page+1 || !method_exists($this->api,'primeAdminReads')) return;
                $batch=[];
                for ($n=$page+1;$n<=min($last,$page+4);++$n) $batch[]=[$path,['page'=>$n]];
                $this->api->primeAdminReads($batch);
            });
    }

    private function poolReviews(array $services): array
    {
        $out=[];
        foreach ($services as $s) {
            if (empty($s['pool']) || $s['local_status']!=='active' || strtolower($s['status']??'')!=='active') continue;
            $id=$s['local_id'];
            $state=$this->poolStates[$id] ?? [];
            $p=$state['pending']??null;
            if (!$p || $p['since']>time()-120 || !$this->store->get("review.pool.$id")) continue;
            $out[]=['local_id'=>$id,'service_id'=>$s['service_id'],'command'=>$p['type'],'label_ref'=>hash('sha256',$p['label']),
                'time'=>date('Y-m-d H:i:s',$p['since']),'revision'=>$state['version']];
        }
        return $out;
    }

    private function powerReviews(array $services): array
    {
        $out=[];
        foreach ($services as $s) {
            if (!$s['local_id'] || empty($s['service_id']) || $s['local_status']!=='active' || strtolower($s['status']??'')!=='active') continue;
            $id=$s['local_id'];
            $prefix="tools.$id.";
            $path='/service/'.$s['service_id'].'/vms/';
            if ($s['pool']) {
                $states=$this->store->entries($prefix,5000);
            } else {
                if (!$s['vm_id']) continue;
                $key=$prefix.hash('sha256',$path.$s['vm_id']);
                $states=[$key=>$this->store->get($key,[])];
            }
            foreach ($states as $key=>$state) {
                $vm=$s['pool'] ? ($state['vm_id'] ?? null) : $s['vm_id'];
                if ($s['pool'] && (!is_string($vm) || $vm==='0' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$vm)
                    || $key!==$prefix.hash('sha256',$path.$vm))) continue;
                $row=$state['history'][0] ?? [];
                $task=ToolJournal::reviewable($state);
                if (($state['local_id'] ?? null)!==$id || ($row['status'] ?? '')!=='unknown'
                    || !is_int($state['revision'] ?? null) || $state['revision']<=0) continue;
                if ($task) {
                    if (!\Admin::isPrivilege(['MODULES_SERVERS_SETTINGS'])) continue;
                } elseif (($row['action'] ?? '')!=='execute' || !is_string($row['tool'] ?? null) || !isset(ToolContext::POWER[$row['tool']])
                    || ($state['pending']['task'] ?? null)!=='' || ($state['pending']['pve'] ?? null)!==false) continue;
                $out[]=['local_id'=>$id,'service_id'=>$s['service_id'],'vm_id'=>$vm,'task_review'=>$task,
                    'tool'=>$row['tool'],'revision'=>$state['revision'],'time'=>date('Y-m-d H:i:s',(int)$row['at'])];
            }
        }
        return $out;
    }

    /** Load only local services assigned to this module and the selected server. */
    private function localInventory(): array
    {
        $q=\WDB::select('id,owner_id,type,module,status,product_id,duedate,options')->from('users_products')
            ->where('module','=','WhiteLabelServices','&&')->where('type','=','server');
        if (!$q->build()) {
            // WISECP also returns false for an empty selection. Confirm that it really is empty.
            $count=\WDB::select('COUNT(*) AS verify_rows')->from('users_products')
                ->where('module','=','WhiteLabelServices','&&')->where('type','=','server');
            AdminGuard::ensure((bool)$count->build() && (string)($count->fetch_assoc()[0]['verify_rows'] ?? '')==='0');
            return [];
        }
        $out=[];
        foreach ($q->fetch_assoc() ?: [] as $local) {
            $local['options']=\Services::decode_options($local['options'] ?? '');
            if (!$this->sameAccount($local)) continue;
            $id=AdminGuard::id($local['id']);
            $out[$id]=$local;
        }
        return $out;
    }

    private function sameAccount(mixed $local): bool
    {
        return is_array($local) && ($local['module'] ?? '')==='WhiteLabelServices' && ($local['type'] ?? '')==='server'
            && (int)($local['options']['server_id'] ?? 0)===$this->api->serverId()
            && ($local['options']['config']['wls_account'] ?? $this->api->accountKey())===$this->api->accountKey();
    }

    private function product(int $id): ?array
    {
        $row=\Products::get($id);
        return ($row['module'] ?? '')==='WhiteLabelServices'
            && (int)($row['options']['server_id'] ?? 0)===$this->api->serverId() ? $row : null;
    }

    private static function planName(mixed $raw): string
    {
        return is_string($raw) && $raw!=='' ? ClientView::text(CatalogPortal::name($raw,'',false)) : '';
    }

    public function products(): array
    {
        $out=[];
        foreach ($this->store->entries('catalog.product.',5000) as $key=>$mapping) {
            $id=(int)($mapping['local_id'] ?? 0);
            if ($id<=0) continue;
            $row=$this->product($id);
            if (!$row || (int)($row['module_data']['wls_product_id'] ?? 0)!==(int)substr($key,16)) continue;
            $out[$id]=self::planName($row['name'] ?? $row['title'] ?? '') ?: 'Cloud Server';
        }
        foreach ($this->localInventory() as $row) {
            $id=(int)($row['product_id'] ?? 0);
            if ($id>0 && !isset($out[$id])) {
                $product=$this->product($id);
                if ($product) $out[$id]=self::planName($product['name'] ?? $product['title'] ?? '') ?: 'Cloud Server';
            }
        }
        ksort($out,SORT_NUMERIC);
        return $out;
    }

    public static function candidate(array $local): bool
    {
        $options=$local['options'] ?? [];
        $config=$options['config'] ?? [];
        return !empty($local['owner_id']) && in_array($local['status'] ?? '',['active','suspended','waiting','inprocess'],true)
            && !isset($config['wls_service_id']) && empty($config['wls_vm_id'])
            && !CloudPool::isPool($config) && !CloudPool::matches($options['creation_info'] ?? []);
    }

    /** Never fetch the directory for a service-only role or use supplier domains for customer lookup. */
    private static function attachCustomers(array &$rows,array $domains): void
    {
        $ids=$names=[];
        foreach ($rows as $row) {
            if (!isset($domains[$row['local_id']]) || $row['customer']<=0 || $row['state']==='conflict') continue;
            $ids[$row['customer']]=true;
        }
        if (!$ids) return;
        $query=\WDB::select('id,full_name,company_name,type')->from('users')
            ->where('id','IN',array_keys($ids),'&&')->where('type','=','member');
        foreach (($query->build()?$query->fetch_assoc():[]) ?: [] as $user) {
            $id=(int)($user['id'] ?? 0);
            if (!isset($ids[$id]) || ($user['type'] ?? '')!=='member') continue;
            $names[$id]=ClientView::text($user['full_name'] ?? '',ClientView::text($user['company_name'] ?? ''));
        }
        foreach ($rows as $index=>$row) {
            if (!isset($names[$row['customer']],$domains[$row['local_id']]) || $row['state']==='conflict') continue;
            $rows[$index]['customer_name']=$names[$row['customer']];
            $rows[$index]['customer_domain']=$domains[$row['local_id']];
        }
    }

    /** Store::entries caps reads at 5,000. A full page cannot prove the inventory is complete. */
    private function completeBindings(string $limitError): array
    {
        $bindings=$this->store->entries('binding.',5000);
        if (count($bindings)>=5000) throw new \DomainException($limitError);
        return $bindings;
    }

    public function services(): array
    {
        $bindings=$this->completeBindings('services_limit');
        $inventory=$this->inventory();
        $locals=$this->localInventory();
        $identities=\Admin::isPrivilege(['USERS_OPERATION']) && \Admin::isPrivilege(['USERS_LOOK']) && AdminGuard::allows('services',fn($p)=>\Admin::isPrivilege([$p]));
        $rows=$domains=$products=[];
        $brand=$bindings ? $this->store->get('brand',[]) : [];
        $pending=$bindings || $locals ? $this->store->entries('pending.',5000) : [];
        $sizes=array_filter(array_column($bindings,'pool')) ? $this->store->entries('pool-size.',5000) : [];
        $this->poolStates=[];
        $today=date('Y-m-d');
        foreach ($bindings as $key=>$binding) {
            $id=AdminGuard::id($binding['local_id']);
            $remote=AdminGuard::id($binding['service_id']);
            $local=$locals[$id] ?? \Services::get($id,'',true);
            $config=$local['options']['config'] ?? [];
            $matches=$key==="binding.$id" && $this->sameAccount($local)
                && ($config['wls_account'] ?? '')===$this->api->accountKey()
                && (string)($config['wls_service_id'] ?? '')===(string)$remote
                && (string)($config['wls_vm_id'] ?? '')===(string)($binding['vm_id'] ?? '')
                && !empty($binding['pool'])===!empty($config['wls_pool'])
                && $this->store->get("owner.$remote")===$id;
            $row=$inventory[$remote] ?? [];
            unset($inventory[$remote],$locals[$id]);
            $state=$matches ? $this->store->get("state.$id",[]) : [];
            $entry=['local_id'=>$id,'service_id'=>$remote,'vm_id'=>$binding['vm_id'] ?? null,'power'=>$state['power'] ?? null,
                'pool'=>$matches && ($binding['pool'] ?? null)===true && $binding['vm_id']===''
                    && ($config['wls_ready'] ?? null)===true && ($config['wls_vm_id'] ?? null)==='',
                'customer'=>$matches ? (int)$local['owner_id'] : null,'product'=>self::planName($row['name'] ?? ''),'category'=>ServiceIdentity::categoryName($row),
                'status'=>ClientView::text($row['status'] ?? ''),'local_status'=>$matches ? $local['status'] : null,
                'due'=>AdminReport::date($row['next_due'] ?? $row['expires'] ?? null),
                'local_due'=>$matches ? AdminReport::date($local['duedate'] ?? null) : null,
                'state'=>!$matches ? 'conflict' : (!$row ? 'missing' : AdminReport::compare($local,$row)),
                'last_sync'=>!empty($state['time']) ? date('Y-m-d H:i',(int)$state['time']) : null,
                'can_sync'=>$matches && $row && !in_array($local['status'],['cancelled','expired'],true)];
            $members=null;
            if ($entry['pool']) {
                $pool=$this->poolStates[$id]=$this->store->get("pool.$id",[]);
                $snapshot=$sizes["pool-size.$id"] ?? [];
                if (empty($pool['pending']) && ($snapshot['service_id'] ?? null)===(string)$remote
                    && is_int($snapshot['count'] ?? null) && $snapshot['count']>=0
                    && is_int($snapshot['time'] ?? null) && $snapshot['time']>0 && $snapshot['time']<=time()) {
                    $members=$snapshot['count'];
                    $entry['pool_time']=date('Y-m-d H:i',$snapshot['time']);
                    $entry['members']=$members;
                }
            }
            $waiting=$pending["pending.$id"] ?? (count($pending)===5000 ? $this->store->get("pending.$id") : null);
            $entry['delivery']=AdminReport::delivery($entry,$config['wls_ready'] ?? null,!empty($waiting),$members);
            // Read-only navigation. WISECP rechecks the native service and tool permissions on open.
            if ($identities && $entry['state']==='ok' && $entry['delivery']==='delivery_ready'
                && ServiceIdentity::supportsVm($row) && empty($local['options']['block_access'])) {
                $pid=(int)($local['product_id'] ?? 0);
                if ($pid>0 && !isset($products[$pid])) $products[$pid]=$this->product($pid) ?: [];
                if (!empty($products[$pid])) {
                    $policies=[$products[$pid]['module_data'] ?? [],$local['options']['creation_info'] ?? [],['local_product_id'=>$pid]];
                    foreach (['graphs','snapshots','server-backups','activity-log'] as $tool) {
                        if (ToolContext::allowed($tool,[],$brand,$policies)) $entry['quick_views'][]=$tool;
                    }
                }
            }
            $entry['risk']=AdminReport::renewalRisk($entry,$today);
            if ($identities && $matches) $domains[$id]=ClientView::host($local['options']['domain'] ?? '');
            $rows[]=$entry;
        }
        $cancels=$inventory ? $this->store->entries('fleet.cancel.',5000) : [];
        foreach ($inventory as $row) {
            $id=(int)$row['id'];
            $available=!$this->store->get("owner.$id");
            $cancelling=$cancels["fleet.cancel.$id"] ?? (count($cancels)===5000 ? $this->store->get("fleet.cancel.$id") : null);
            $virtual=ServiceIdentity::supportsVm($row);
            $rows[]=['local_id'=>null,'service_id'=>$id,'vm_id'=>null,'customer'=>null,'product'=>self::planName($row['name'] ?? ''),'category'=>ServiceIdentity::categoryName($row),
                'status'=>ClientView::text($row['status'] ?? ''),'local_status'=>null,
                'due'=>AdminReport::date($row['next_due'] ?? $row['expires'] ?? null),'local_due'=>null,
                'cycle'=>FleetRemote::cycle($row['billingcycle']??$row['cycle']??'',false),
                'delivery'=>$virtual?'delivery_unknown':'delivery_na','risk'=>false,
                'virtual'=>$virtual,
                'can_bind'=>$available && !$cancelling && empty($row['cancellation_request'])
                    && in_array(strtolower($row['status'] ?? ''),['active','suspended'],true),
                'state'=>$available?'unbound':'conflict'];
        }
        foreach ($locals as $id=>$local) {
            if (in_array($local['status'] ?? '',['cancelled','expired'],true)) continue;
            $config=$local['options']['config'] ?? [];
            $waiting=$pending["pending.$id"] ?? (count($pending)===5000 ? $this->store->get("pending.$id") : null);
            $eligible=self::candidate($local) && !$this->store->get("op.order.$id") && !$waiting;
            if ($identities && empty($config['wls_service_id'])) $domains[$id]=ClientView::host($local['options']['domain'] ?? '');
            $pid=(int)($local['product_id'] ?? 0);
            if ($pid>0 && !isset($products[$pid])) $products[$pid]=$this->product($pid) ?: [];
            $plan=self::planName($products[$pid]['name'] ?? $products[$pid]['title'] ?? '');
            $rows[]=['local_id'=>$id,'customer'=>(int)$local['owner_id'],'local_status'=>$local['status'],
                'product'=>$plan.($pid>0 ? ($plan!==''?' · ':'').'#'.$pid : ''),
                'local_due'=>AdminReport::date($local['duedate'] ?? null),'service_id'=>null,'status'=>null,'due'=>null,
                'delivery'=>'delivery_unknown','held'=>!empty($config['wls_detached']),'risk'=>false,
                'vm_id'=>null,'state'=>empty($config['wls_service_id'])?'orphan':'conflict','can_match'=>$eligible];
        }
        if ($identities) (new ServiceIdentity($this->api,$this->store))->prepare($rows,$inventory);
        if ($domains) self::attachCustomers($rows,$domains);
        if ($rows) AdminHistory::attach($this->store,$rows);
        return $rows;
    }

    public function firewallMap(): array
    {
        $data=$this->api->request('GET','/cloudfirewall/servers');
        $meta=$data['pagination'] ?? $data['meta'] ?? $data;
        $list=$data['servers'] ?? null;
        AdminGuard::ensure(is_array($list) && empty($meta['has_more']) && empty($meta['next_page'])
            && (int)($meta['total_pages'] ?? $meta['pages'] ?? 1)===1 && (int)($meta['total'] ?? count($list))===count($list));
        $out=[];
        foreach ($list as $row) {
            $id=AdminGuard::id($row['service_id'] ?? null);
            AdminGuard::ensure(!isset($out[$id]) && array_key_exists('linked_group_id',$row));
            $group=$row['linked_group_id'];
            $group=in_array($group,['',0,'0',null],true) ? null : AdminGuard::id($group);
            $owner=$this->store->get("owner.$id");
            if ($owner && (int)($this->store->get("binding.$owner")['service_id'] ?? 0)!==$id) $owner=null;
            $out[$id]=['service_id'=>$id,'local_id'=>$owner,'group'=>$group,'state'=>$group?'protected':'unprotected',
                'product'=>self::planName($row['product'] ?? ''),'can_reapply'=>filter_var($row['can_reapply'] ?? true,FILTER_VALIDATE_BOOL)];
        }
        return $out;
    }

    private function invoice(int $id): array
    {
        $reply=$this->api->request('GET',"/invoice/$id");
        $row=$reply['invoice'] ?? [];
        AdminGuard::ensure(!PlanChange::failed($reply) && AdminGuard::id($row['id'] ?? null)===$id);
        $row['currency']=Lifecycle::billingCurrency($row);
        return $row;
    }

    /** Use local catalog mappings and the forecast inventory. Never retrieve a full supplier catalog here. */
    private function quoteProducts(array $inventory): array
    {
        $products=[];
        $cycles=array_keys(Catalog::TERMS);
        foreach ($this->store->entries('catalog.product.',5000) as $key=>$mapping) {
            if (!preg_match('/^catalog\.product\.([1-9]\d{0,17})$/D',$key,$match) || empty($mapping['local_id'])) continue;
            $terms=array_values(array_intersect($cycles,array_keys($mapping['terms']['prices'] ?? [])));
            $local=(int)$mapping['local_id'];
            $product=$this->product($local);
            if (!$product || (int)($product['module_data']['wls_product_id'] ?? 0)!==(int)$match[1]) continue;
            $products[(int)$match[1]]=['local_id'=>$local,'terms'=>$terms ?: $cycles,
                'name'=>self::planName($product['name'] ?? $product['title'] ?? '')];
        }
        foreach ($inventory as $row) {
            $id=$row['product_id'] ?? null;
            if (!is_scalar($id) || !preg_match('/^[1-9]\d{0,17}$/D',(string)$id)) continue;
            $products[$id] ??= ['local_id'=>null,'terms'=>$cycles,'name'=>''];
            if ($products[$id]['name']==='') $products[$id]['name']=self::planName($row['name'] ?? '');
        }
        ksort($products,SORT_NUMERIC);
        return $products;
    }

    public function forecast(array $in): array
    {
        return (new AdminForecast($this->api))->verify($in,fn($id)=>$this->invoice($id));
    }

    private function finances(array $query): array
    {
        $fields=$this->api->fields();
        $invoices=$this->collection('/invoice','invoices');
        krsort($invoices,SORT_NUMERIC);
        $balance=$this->api->request('GET','/balance')['details'] ?? [];
        $credit_hold=false;
        $fields['credit_currency']=null;
        $currency='';
        try {
            $currency=$balance['currency']=Lifecycle::billingCurrency($balance);
            $limit=(new Lifecycle($this->api))->creditLimitCurrency();
            $fields['credit_currency']=$limit ?? $balance['currency'];
            $credit_hold=$limit!==null && $limit!==$balance['currency'];
        } catch (\RuntimeException) { $credit_hold=true; }
        $cap=$fields['order_cap'] ?? '0';
        try { $fields['order_cap']=number_format(AdminGuard::cents($cap===''?'0':$cap)/100,2,'.',''); }
        catch (\DomainException) { $fields['order_cap']=null; }
        $summaries=$invoices;
        $detail=null;
        if (isset($query['invoice'])) {
            $id=AdminGuard::id($query['invoice']);
            AdminGuard::ensure(isset($invoices[$id]));
            $detail=$this->invoice($id);
            $invoices[$id]=$detail;
        }
        // Only an explicitly opened invoice may delay first paint. Resolve missing line items after render.
        $today=date('Y-m-d');
        $credit=$balance['acc_credit'] ?? null;
        $forecast=AdminReport::forecast($invoices,$currency,$credit,$today);
        $runway=[];
        $forecast_revision='';
        $forecast_limited=count(AdminForecast::missing($summaries))>AdminForecast::LIMIT;
        try {
            $inventory=$this->inventory();
            if (AdminForecast::missing($invoices)) {
                $forecast_revision=(new AdminForecast($this->api))->revision($summaries,$inventory,$currency,$credit,$today);
            } else $runway=AdminReport::runway($invoices,$inventory,$currency,$credit,$today);
        } catch (\Throwable) {}
        try { $deposit=$this->api->request('GET','/addfunds'); } catch (\Throwable) { $deposit=[]; }
        $analytics=null;
        $analytics_limited=false;
        try {
            if (isset($inventory)) $analytics=$this->analytics($balance,$inventory);
        } catch (\Throwable $error) {
            $analytics_limited=$error instanceof \DomainException && $error->getMessage()==='analytics_limit';
        }
        $reviews=AdminHistory::reviews($this->store,'finance');
        $products=$this->quoteProducts($inventory ?? []);
        return compact('invoices','balance','forecast','forecast_revision','forecast_limited','deposit','analytics','analytics_limited','reviews','fields','credit_hold','runway','detail','currency','products');
    }

    public function analytics(?array $balance=null,?array $inventory=null): array
    {
        $bindings=$this->completeBindings('analytics_limit');
        $balance ??= $this->api->request('GET','/balance')['details'] ?? [];
        $policy=$this->store->get('policy',[]);
        $inventory ??= $this->inventory();
        // Share one native rate per currency pair within this report only.
        $targets=$rates=$rows=[];
        $states=$bindings ? $this->store->entries('state.',5000) : [];
        $checked=gmdate('Y-m-d H:i:s').' UTC';
        foreach ($bindings as $binding) {
            $id=AdminGuard::id($binding['local_id']);
            $local=\Services::get($id,'',true);
            $config=$local['options']['config'] ?? [];
            if (!$this->sameAccount($local) || $this->store->get('owner.'.$binding['service_id'])!==$id
                || ($config['wls_account'] ?? '')!==$this->api->accountKey()
                || (string)($config['wls_vm_id'] ?? '')!==(string)($binding['vm_id'] ?? '')
                || (string)($config['wls_service_id'] ?? '')!==(string)$binding['service_id']
                || strtolower($local['status'] ?? '')!=='active') continue;
            $remote=$inventory[$binding['service_id']] ?? [];
            $cid=(int)($local['amount_cid'] ?? 0);
            if (!array_key_exists($cid,$targets)) {
                try { $targets[$cid]=ShopPricing::target($cid); }
                catch (\Throwable) { $targets[$cid]=null; }
            }
            $currency=$targets[$cid]['code'] ?? '';
            $cycle=\Products::equivalent_cycle($local['period_time'] ?? 0,$local['period'] ?? '');
            $revenue=AdminReport::monthly($local['amount'] ?? null,is_string($cycle)?$cycle:'');
            $cost=AdminReport::monthly($remote['total'] ?? null,is_string($remote['billingcycle'] ?? null)?$remote['billingcycle']:'');
            $source=$rate=null;
            try {
                $source=Lifecycle::billingCurrency(isset($remote['currency']) || isset($remote['currency_code']) ? $remote : $balance);
                $pair=$source.'-'.$cid;
                if (!array_key_exists($pair,$rates)) {
                    $rates[$pair]=null;
                    if ($currency!=='') $rates[$pair]=ShopPricing::exchangeRate($source,$targets[$cid]);
                }
                $rate=$rates[$pair];
                $cost=AdminReport::convert($cost,$source,$currency,['source_currency'=>$source,'currency'=>$currency,'rate'=>$rate]);
            } catch (\Throwable) { $cost=null; }
            $profit=$revenue!==null && $cost!==null ? round($revenue-$cost,2) : null;
            $last=\Invoices::service_invoices($id,1);
            [$location,$sourceType]=ServiceRegion::report($remote,$local['options'],$states["state.$id"] ?? []);
            $rows[]=['local_id'=>$id,'local_invoice'=>$last[0]['id'] ?? null,'product'=>self::planName($remote['name'] ?? ''),'location'=>$location,
                'currency'=>$currency,'mrr'=>$revenue,'cost'=>$cost,'profit'=>$profit,
                'cost_currency'=>$currency!=='' ? $currency : $source,'source_currency'=>$source,'fx_rate'=>$rate,'fx_checked'=>$source && $source!==$currency ? $checked : null,
                'margin'=>$revenue!==null ? AdminReport::margin($revenue,$cost) : null,
                'commission'=>$revenue!==null && isset($policy['commission']) ? round($revenue*$policy['commission']/100,2) : null,'location_source'=>$sourceType];
        }
        return $rows;
    }

    private function dashboard(bool $deferActivity): array
    {
        $summary=[];
        $permitted=static fn($key)=>AdminGuard::allows($key,fn($p)=>\Admin::isPrivilege([$p]));
        if ($permitted('services')) {
            $summary['active_count']=null;
            try {
                $inventory=$this->inventory();
                $summary['active_count']=count(array_filter($inventory,
                    static fn($row)=>strtolower((string)($row['status'] ?? ''))==='active'));
                $summary['service_total']=count($inventory);
            } catch (\Throwable) {}
        }
        if ($permitted('finance')) {
            $summary['balance']=null;
            $summary['latest']=null;
            try {
                $balance=$this->api->request('GET','/balance')['details'] ?? [];
                $code=Lifecycle::billingCurrency($balance);
                $summary['balance']=['currency'=>$code]+$balance;
            } catch (\Throwable) {}
            try {
                $bills=$this->collection('/invoice','invoices');
                krsort($bills,SORT_NUMERIC);
                $summary['latest']=array_slice($bills,0,5);
                $summary['forecast']=AdminReport::forecast($bills,$summary['balance']['currency'] ?? '',
                    $summary['balance']['acc_credit'] ?? null,date('Y-m-d'));
            } catch (\Throwable) {}
        }
        if (!$deferActivity && $permitted('support')) $summary+=$this->ticketSummary();
        return $summary;
    }

    private function news(): ?array
    {
        try {
            $news=[];
            foreach ($this->api->request('GET','/news')['news'] ?? [] as $row) {
                $title=ClientView::text($row['title'] ?? '');
                if ($title==='') continue;
                $newsId=$row['id'] ?? $row['news_id'] ?? '';
                $news[]=['title'=>$title,'date'=>AdminReport::date($row['date'] ?? null),
                    'id'=>is_scalar($newsId) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D',(string)$newsId) && !preg_match('/^0+$/D',(string)$newsId)?(string)$newsId:''];
            }
        } catch (\Throwable) { $news=null; }
        return $news;
    }

    private function ticketSummary(): array
    {
        try {
            $tickets=(new SupportDesk($this->api,$this->store))->tickets();
            $open=count(array_filter($tickets,
                static fn($row)=>isset($row['status']) && strtolower((string)$row['status'])!=='closed'));
            $recent=[];
            foreach (array_slice($tickets,0,4) as $ticket) {
                $number=(string)$ticket['ticket_number'];
                $recent[]=['ticket_number'=>$number,'subject'=>ClientView::text($ticket['subject']??'','#'.$number),
                    'status'=>ClientView::text($ticket['status']??'','—')];
            }
            return ['ticket_count'=>$open,'recent_tickets'=>$recent];
        } catch (\Throwable) { return ['ticket_count'=>null,'recent_tickets'=>null]; }
    }

    /** Permission checks run again when the user opens a deferred feed. Never return raw account records. */
    public function activity(): array
    {
        $support=AdminGuard::allows('support',fn($p)=>\Admin::isPrivilege([$p]));
        if (method_exists($this->api,'primeAdminReads'))
            $this->api->primeAdminReads($support ? [['/news',[]],['/tickets',[]]] : [['/news',[]]]);
        $news=$this->news();
        $summary=['news'=>$news===null ? null : array_slice($news,0,5)];
        if ($support) $summary+=$this->ticketSummary();
        return $summary;
    }

    /** Keep the view permissions and scope identical to the individual reads below. */
    private function primeView(string $tab,array $query): void
    {
        if (!method_exists($this->api,'primeAdminReads')) return;
        $firstPage=['page'=>1];
        $batch=match($tab) {
            'overview'=>($query['activity']??'')==='full' ? [['/details',[]],['/news',[]]] : [['/details',[]]],
            'system'=>[['/details',[]],['/news',[]]],
            'catalog'=>[['/category',[]],['/balance',[]]],
            'finance'=>[['/invoice',$firstPage],['/service',$firstPage],['/balance',[]],['/addfunds',[]]],
            'support'=>[['/tickets',[]],['/ticket/departments',[]],['/news',[]]],
            'firewall'=>[['/cloudfirewall/groups',[]],['/cloudfirewall/servers',[]]],
            default=>[],
        };
        if ($tab==='overview') {
            $permitted=static fn($key)=>AdminGuard::allows($key,fn($p)=>\Admin::isPrivilege([$p]));
            if ($permitted('services')) $batch[]=['/service',$firstPage];
            if ($permitted('finance')) {
                $batch[]=['/balance',[]];
                $batch[]=['/invoice',$firstPage];
            }
            if (($query['activity']??'')==='full' && $permitted('support')) $batch[]=['/tickets',[]];
        } elseif ($tab==='support' && \Admin::isPrivilege(['MODULES_SERVERS_SETTINGS'])) {
            $batch[]=[($query['unread']??'')==='1'?'/notifications/new':'/notifications',[]];
        }
        if ($batch) $this->api->primeAdminReads($batch);
    }

    public function read(string $tab, array $query): array
    {
        $fields=$this->api->fields();
        $start=hrtime(true);
        $this->primeView($tab,$query);
        switch ($tab) {
            case 'overview':
            case 'system':
                try { $ok=$this->api->verify(); } catch (\Throwable) { $ok=false; }
                $latency=round((hrtime(true)-$start)/1e6).' ms';
                $heartbeat=(int)$this->store->get('heartbeat',0);
                $reviews=AdminHistory::reviews($this->store);
                $times=array_filter(array_column($reviews,'time'));
                $sync=$this->store->entries('state.',1);
                $health=['connection'=>$ok?'ok':'review','latency'=>$latency,'schema'=>'ok',
                    'cron'=>$heartbeat ? date('Y-m-d H:i',$heartbeat) : null,
                    'queue'=>count($reviews),'oldest'=>$times ? min($times) : null,
                    'last_sync'=>$sync ? date('Y-m-d H:i',reset($sync)['time']) : null,
                    'currencies'=>implode(', ',array_column(\Money::getCurrencies(),'code')),'version'=>(require dirname(__DIR__).'/config.php')['version']];
                $deferActivity=$tab==='overview' && ($query['activity']??'')!=='full';
                $news=$deferActivity?null:$this->news();
                $response=compact('health','news','heartbeat');
                if ($tab==='overview') {
                    $response['defer_activity']=$deferActivity;
                    $response+=$this->dashboard($deferActivity);
                    $counts=[];
                    foreach ($reviews as $review) {
                        $section=AdminHistory::destination($review);
                        $counts[$section]=($counts[$section] ?? 0)+1;
                    }
                    $response['review_counts']=$counts;
                }
                if ($tab==='system') {
                    $response['monitor']=$this->store->get('monitor',[]);
                    $response['reviews']=$reviews;
                    $response['audit']=AdminHistory::entries($this->store);
                    $response['inbox']=$this->store->get('inbox',[]);
                }
                return $response;
            case 'catalog':
                $catalog=new Catalog($this->api);
                $categories=$catalog->categories();
                $categoryIds=array_map('intval',array_column($categories,'id'));
                $requestedCat=$query['category'] ?? null;
                $cat77_unavailable=false;
                if ($requestedCat!==null && (string)$requestedCat===(string)Catalog::RESELLER_CATEGORY_ID
                    && !in_array(Catalog::RESELLER_CATEGORY_ID,$categoryIds,true)) {
                    $cat77_unavailable=true;
                    $category=AdminGuard::id($categories[0]['id']);
                } else {
                    $category=AdminGuard::id($requestedCat ?? $categories[0]['id']);
                    AdminGuard::ensure(in_array($category,$categoryIds,true));
                }
                $products=$catalog->products((string)$category);
                $slug=(string)(array_column($categories,null,'id')[$category]['slug'] ?? '');
                $groups=CatalogPortal::groups();
                $source=null;
                $policy=null;
                try {
                    $source=ShopPricing::source($this->api);
                    $policy=ShopPricing::resolve($source,$this->store->get('policy',[])['markup'] ?? '20');
                    $policy['round99']=!empty($this->store->get('pricing_settings',[])['round99']);
                } catch (\Throwable) {
                    // Keep the catalog readable, but never guess a currency or exchange rate.
                }
                $listing=CatalogPortal::listing($products,$slug,$this->store,$source,$this->api,$category,$groups);
                if ($policy && $source) {
                    $plans=[];
                    foreach ($listing as $id=>$meta) {
                        if ($meta['series']==='flex' && $meta['cost']===null && $meta['cycle']) $plans[]=['/order/'.$id,[]];
                    }
                    if (count($plans)>1 && method_exists($this->api,'primeAdminReads'))
                        $this->api->primeAdminReads(array_slice($plans,0,10));
                    $atCost=new CatalogPricing(['currency'=>$source,'source_currency'=>$source,'rate'=>'1']);
                    foreach ($products as $row) {
                        $id=(int)$row['id'];
                        $meta=$listing[$id];
                        if ($meta['series']!=='flex' || $meta['cost']!==null || !$meta['cycle']) continue;
                        try {
                            $plan=$catalog->plan((string)$id)['product'];
                            $offer=Catalog::offer($row,$plan,$category,$atCost);
                            $listing[$id]['cost']=$offer['costs'][$meta['cycle']] ?? null;
                        } catch (\Throwable) {
                            // Keep failed plans visible, but never sell a missing or zero price.
                        }
                    }
                }
                $planNames=array_column($products,'name','id');
                foreach ($listing as $providerId=>&$meta) {
                    if (empty($meta['local_id'])) continue;
                    $map=$this->store->get('catalog.product.'.$providerId,[]);
                    if (!$policy || (int)($map['cid'] ?? 0)!==(int)$policy['currency_id']) $meta['local_price']=null;
                    $product=\Products::get((int)$meta['local_id']);
                    $meta['local_name']=self::planName(($meta['local_name'] ?? '') ?: ($planNames[$providerId] ?? '')) ?: 'Cloud Server';
                    $meta['outcome']=!empty($product['module_data']['wls_review']) ? 'review'
                        : (($product['status'] ?? '')==='active' && ($product['visibility'] ?? '')==='visible' ? 'published':'draft');
                    $meta['specs_baseline']=isset($map['specs']) && is_array($map['specs']);
                    $meta['spec_diff']=$meta['specs_baseline'] ? CatalogPortal::specDiff($map['specs'],$meta['specs']) : [];
                }
                unset($meta);
                $pricing_policy=(new CatalogPolicy($this->api,$this->store))->read();
                $category_groups=Catalog::splitCategories($categories);
                $is_reseller_exclusive=Catalog::isResellerExclusive($category);
                $account_discount=(new Reseller($this->api,$this->store))->activeDiscount();
                $effective_discount=$is_reseller_exclusive ? 0 : (int)$account_discount['rate'];
                $reseller_discount=$account_discount + ['effective_rate'=>$effective_discount];
                foreach ($listing as &$meta) {
                    $meta['list_cost']=$meta['cost'];
                    if ($effective_discount>0 && $meta['cost']!==null) {
                        $meta['cost']=Reseller::discountedCost($meta['cost'],$effective_discount);
                    }
                }
                unset($meta);
                return compact('categories','category','category_groups','is_reseller_exclusive','cat77_unavailable','products','policy','groups','listing','source','pricing_policy','reseller_discount');
            case 'services':
                $rows=AdminReport::orderInventory($this->services());
                return ['rows'=>$rows,'fleet'=>(new Fleet($this->api,$this->store))->read($rows),'power_reviews'=>$this->powerReviews($rows),'pool_reviews'=>$this->poolReviews($rows)];
            case 'renewals':
                $billing=\Admin::isPrivilege(['INVOICES_OPERATION'])
                    ? (new AdminBilling($this->api,$this->store))->renewals($query) : ['renewals'=>[]];
                return $billing+['requests'=>$this->store->entries('cancellation.',5000),'fields'=>$fields];
            case 'upgrades':
                return (new AdminChanges($this->api,$this->store))->read($query);
            case 'finance':
                return $this->finances($query);
            case 'support':
                return (new SupportDesk($this->api,$this->store))->read($query);
            case 'updates':
                return ReleaseCenter::view();
            case 'firewall':
                $groups=$this->api->request('GET','/cloudfirewall/groups')['groups'] ?? [];
                $group=null;
                $groupError=false;
                $valid=[];
                foreach (array_column($groups,'id') as $raw) {
                    try { $valid[]=AdminGuard::id($raw); } catch (\DomainException) {}
                }
                $selectedGroup=empty($query['group']) ? ($valid[0] ?? 0) : AdminGuard::id($query['group']);
                if ($selectedGroup) {
                    $id=$selectedGroup;
                    AdminGuard::ensure(in_array($id,$valid,true));
                    try {
                        $details=$this->api->request('GET',"/cloudfirewall/groups/$id");
                        $group=AdminReport::firewallGroup($details,$id);
                    } catch (\Throwable) { $groupError=true; }
                }
                try { $map=$this->firewallMap(); } catch (\Throwable) { $map=null; }
                return compact('groups','group','map','groupError','selectedGroup');
            case 'brand':
                return ['brand'=>$this->store->get('brand',[]),'products'=>$this->products()];
            case 'alerts': return AdminAlerts::settings($this->store);
            case 'reseller':
                $catIds=[];
                try { $catIds=array_map('intval',array_column((new Catalog($this->api))->categories(),'id')); }
                catch (\Throwable) {}
                return (new Reseller($this->api,$this->store))->overview(!empty($query['refresh']),$catIds);
            default: throw new \DomainException('tab');
        }
    }
}
