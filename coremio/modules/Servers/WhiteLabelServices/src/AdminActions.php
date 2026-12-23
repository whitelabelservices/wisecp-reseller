<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

use DomainException;

final class AdminActions
{
    public const TOOLS = ['start-server','stop-server','restart-server','poweroff-server','reset-server',
        'graphs','disks','bandwidth-usage','hostname-change','reinstall-os','reset-password','reverse-dns',
        'network-config','additional-ips','ipv6-management','snapshots','server-backups','backup-schedules',
        'firewall-rules','vnc-console','activity-log','cloud-pool'];
    public const APPEARANCE = ['theme'=>'auto','color'=>'#4f46e5','layout'=>'cards','header'=>'gradient',
        'density'=>'comfortable','radius'=>'rounded','default_tab'=>'dashboard'];
    public const OPENING_TABS = ['dashboard','graphs','snapshots','server-backups','firewall-rules','network-config','disks','reinstall-os','hostname-change'];
    public const COMPONENTS = ['specs','addresses','os','usage','access','location','identity','power','appearance','history','network'];
    public const EVENTS = ['balance','overdue','cancellation','upgrade','exchange','renewal','support','version'];
    public const CHANNELS = ['native','slack','discord','telegram','webhook'];
    public const PRESETS = ['ssh','http','https','mysql','postgresql','rdp','dns_udp','dns_tcp','icmp','tcp','udp','gre','esp','ah'];

    public function __construct(private ApiClient $api, private Store $store) {}

    public static function tab(string $action): string
    {
        return match($action) {
            'preview','import','pricing-save','product-revalidate','product-resync','product-lock','product-publish','product-specs-sync'=>'catalog',
            'overview-activity'=>'overview',
            'release-check','release-apply','release-rollback','release-backup','release-delete','release-policy'=>'updates',
            'review-ack'=>'system',
            'settings-helpdesk'=>'support','settings-renewal'=>'renewals','settings-billing'=>'finance',
            'fleet-import-preview','fleet-import','fleet-power-preview','fleet-power',
            'fleet-unbind-preview','fleet-unbind','fleet-cancel-preview','fleet-cancel'=>'services',
            'customer-lookup','service-identity','import-match','bind','bind-preview','sync','review-power','review-task','review-pool'=>'services',
            'approve','renew'=>'renewals','change-check'=>'upgrades',
            'pay','link','revoke','pdf','deposit','csv','quote','finance-forecast'=>'finance',
            'protect','create','rename','delete','addrule','delrule','attach','detach','reapply'=>'firewall',
            'forward','ticket-create','ticket-reply','ticket-open','ticket-close','ticket-sync','ticket-file','notification-ack','notification-ack-all'=>'support','alerts','test'=>'alerts','brand'=>'brand',
            'reseller-apply','reseller-refresh'=>'reseller',
            default=>throw new DomainException('action')
        };
    }

    private static function selected(mixed $items,array $allowed): array
    {
        AdminGuard::ensure(is_array($items) && array_is_list($items));
        foreach ($items as $item) AdminGuard::ensure(is_string($item) && in_array($item,$allowed,true));
        return array_values(array_unique($items));
    }

    private static function schedule(mixed $value): int
    {
        if (in_array($value,['',0,'0'],true)) return 0;
        if (is_string($value) && str_contains($value,'T')) {
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value);
            AdminGuard::ensure($date && $date->format('Y-m-d\TH:i')===$value);
            $value=$date->getTimestamp();
        }
        $stamp=AdminGuard::id($value);
        AdminGuard::ensure($stamp<=253402300799);
        return $stamp;
    }

    public static function brand(array $in): array
    {
        $title=trim(is_string($in['title'] ?? null) ? $in['title'] : '');
        $color=$in['color'] ?? '';
        $theme=$in['theme'] ?? '';
        $layout=$in['layout'] ?? '';
        $header=$in['header'] ?? self::APPEARANCE['header'];
        $density=$in['density'] ?? self::APPEARANCE['density'];
        $radius=$in['radius'] ?? self::APPEARANCE['radius'];
        $default_tab=$in['default_tab'] ?? self::APPEARANCE['default_tab'];
        AdminGuard::ensure(in_array($density,['comfortable','compact'],true) && in_array($radius,['sharp','rounded','pill'],true)
            && in_array($default_tab,self::OPENING_TABS,true));
        AdminGuard::ensure($title!=='' && mb_strlen($title)<=80 && ClientView::text($title)===$title && !preg_match('/[<>\x00-\x1f\x7f]/u',$title)
            && is_string($color) && preg_match('/^#[0-9a-f]{6}$/iD',$color)===1 && in_array($theme,['light','dark','auto'],true)
            && in_array($layout,['cards','topbar','compact'],true) && in_array($header,['gradient','solid','minimal','glass'],true));
        $hidden=self::selected($in['hidden'] ?? [],self::TOOLS);
        $components=self::selected($in['components'] ?? [],self::COMPONENTS);
        $products=$banners=[];
        if (isset($in['product_rules'])) {
            AdminGuard::ensure(!isset($in['products']) && is_string($in['product_rules']));
            $in['products']=json_decode($in['product_rules'],true,8,JSON_THROW_ON_ERROR);
            AdminGuard::ensure(is_array($in['products']));
        }
        AdminGuard::ensure(is_array($in['products'] ?? []) && is_array($in['banners'] ?? []) && count($in['banners'] ?? [])<=20);
        foreach ($in['products'] ?? [] as $id=>$tools) {
            $local=AdminGuard::id($id);
            $disabled=self::selected($tools,self::TOOLS);
            if ($disabled) $products[$local]=$disabled;
        }
        foreach ($in['banners'] ?? [] as $row) {
            AdminGuard::ensure(is_array($row) && is_string($row['text'] ?? null));
            $text=trim($row['text']);
            $level=$row['level'] ?? '';
            $location=$row['location'] ?? '';
            $starts=self::schedule($row['starts'] ?? 0);
            $ends=self::schedule($row['ends'] ?? 0);
            AdminGuard::ensure($text!=='' && mb_strlen($text)<=240 && ClientView::text($text)===$text && !preg_match('/[<>\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u',$text)
                && in_array($level,['info','warning','danger','success'],true) && in_array($location,['ALL','TR','DE','US'],true)
                && (!$starts || !$ends || $starts<$ends));
            $banners[]=compact('text','level','location','starts','ends');
        }
        return compact('title','color','theme','layout','header','density','radius','default_tab','hidden','components','products','banners');
    }

    public static function clientIp(): string
    {
        // Forwarded headers are not trusted. Never ask WLS to infer an address from a server-side API call.
        return filter_var($_SERVER['REMOTE_ADDR'] ?? '',FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE) ?: '';
    }

    public static function rule(array $in): array
    {
        $family=AdminGuard::id($in['family'] ?? '');
        $preset=$in['preset'] ?? '';
        $source=$in['source'] ?? '';
        $type=$in['source_type'] ?? 'cidr';
        $port=$in['port'] ?? '';
        $note=$in['note'] ?? '';
        AdminGuard::ensure(in_array($family,[4,6],true) && in_array($preset,self::PRESETS,true)
            && in_array($type,['cidr','myip','any'],true) && is_string($source) && is_string($port)
            && is_string($note) && mb_strlen($note,'UTF-8')<=64 && preg_match('/[<>\p{C}]/u',$note)===0);
        $width=$family===6 ? 128 : 32;
        if ($type!=='cidr') AdminGuard::ensure($source==='');
        if ($type==='myip') {
            $source=self::clientIp().'/'.$width;
            $type='cidr';
        }
        if ($type==='cidr') {
            [$ip,$bits]=array_pad(explode('/',$source,2),2,null);
            AdminGuard::ensure(filter_var($ip,FILTER_VALIDATE_IP,$family===6?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)!==false
                && ($bits===null || (preg_match('/^(0|[1-9][0-9]{0,2})$/D',$bits) && (int)$bits<=$width)));
        }
        $data=compact('source','family','preset')+['source_type'=>$type];
        if (in_array($preset,['tcp','udp'],true)) {
            AdminGuard::ensure(preg_match('/^([1-9][0-9]{0,4})(?:-([1-9][0-9]{0,4}))?$/D',$port,$range)===1);
            $start=(int)$range[1];
            $end=(int)($range[2] ?? $range[1]);
            AdminGuard::ensure($start<=$end && $end<=65535 && ($end<25 || $start>25));
            $data['port']=$port;
        } else AdminGuard::ensure($port==='');
        if (trim($note)!=='') $data['note']=trim($note);
        return $data;
    }

    private function owned(int $id): array
    {
        $local=\Services::get($id,'',true);
        $binding=$this->store->get("binding.$id",[]);
        $config=$local['options']['config'] ?? [];
        AdminGuard::ensure(($local['module'] ?? '')==='WhiteLabelServices' && ($local['type'] ?? '')==='server'
            && (int)($local['options']['server_id'] ?? 0)===$this->api->serverId()
            && ($config['wls_account'] ?? '')===$this->api->accountKey()
            && ($binding['local_id'] ?? null)===$id && !empty($binding['service_id'])
            && (string)($config['wls_service_id'] ?? '')===(string)$binding['service_id']
            && (string)($config['wls_vm_id'] ?? '')===(string)($binding['vm_id'] ?? '')
            && $this->store->get('owner.'.$binding['service_id'])===$id);
        return $binding;
    }

    public function run(string $action, array $in): array
    {
        $tab=self::tab($action);
        if ($action==='overview-activity') return (new AdminData($this->api,$this->store))->activity();
        if ($action==='customer-lookup') return Fleet::clients($in);
        if ($action==='finance-forecast') {
            AdminGuard::ensure(AdminGuard::allows('finance',fn($p)=>\Admin::isPrivilege([$p])));
            return (new AdminData($this->api,$this->store))->forecast($in);
        }
        if ($action==='import-match') return (new FleetImport($this->api,$this->store))->matchProduct($in['service_id']??null);
        if ($action==='service-identity') return (new ServiceIdentity($this->api,$this->store))->lookup($in['service_id']??null);
        AdminGuard::ensure(in_array($action,['preview','csv','pdf','quote','bind-preview','ticket-file','release-check','change-check','fleet-import-preview','fleet-power-preview','fleet-unbind-preview','fleet-cancel-preview','reseller-refresh'],true) || ($in['confirm'] ?? '')==='1');
        if ($tab==='reseller') {
            AdminGuard::ensure(AdminGuard::allows('reseller',fn($p)=>\Admin::isPrivilege([$p])));
            $reseller=new Reseller($this->api,$this->store);
            if ($action==='reseller-refresh') {
                $reseller->invalidate();
                return ['summary'=>$reseller->summary(true)];
            }
            return ['summary'=>$reseller->apply($in)];
        }
        if (str_starts_with($action,'fleet-')) return (new Fleet($this->api,$this->store))->run($action,$in);
        if ($action==='change-check') return (new AdminChanges($this->api,$this->store))->check($in);
        if ($tab==='updates') {
            AdminGuard::ensure(AdminGuard::allows('updates',fn($p)=>\Admin::isPrivilege([$p]))
                && ($action==='release-check' || AdminGuard::root()));
            return ReleaseCenter::action($action,$in);
        }
        if (str_starts_with($action,'settings-')) {
            AdminGuard::ensure(\Admin::isPrivilege(['MODULES_SERVERS_SETTINGS']));
            return (new AccountSettings($this->api,$this->store))->save(substr($action,9),$in);
        }
        if ($tab==='support' && $action!=='forward') return (new SupportDesk($this->api,$this->store))->run($action,$in);
        if (in_array($action,['pricing-save','product-revalidate','product-resync','product-lock','product-publish','product-specs-sync'],true)) {
            return (new CatalogPolicy($this->api,$this->store))->run($action,$in);
        }
        if ($tab==='catalog') return $this->catalog($action,$in);
        if ($tab==='finance') return $this->finance($action,$in);
        if ($tab==='firewall') return $this->firewall($action,$in);
        if ($action==='brand') {
            $brand=self::brand($in);
            if ($brand['products']) {
                $products=(new AdminData($this->api,$this->store))->products();
                AdminGuard::ensure(!array_diff_key($brand['products'],$products));
            }
            $this->store->put('brand',$brand);
        }
        if ($action==='review-ack') return ['review'=>AdminHistory::acknowledge($this->store,$in)];
        if ($action==='alerts') $this->alerts($in);
        if ($action==='test') {
            AdminGuard::ensure(\Admin::isPrivilege(['AUTOMATION_SETTINGS']));
            return ['deliveries'=>(new Automation($this->api,$this->store))->testAlert()];
        }
        if ($action==='forward') {
            $id=AdminGuard::id($in['ticket'] ?? null);
            $ticket=\Tickets::get_request($id);
            AdminGuard::ensure(!empty($ticket) && \Tickets::staff_can_access($ticket) && SupportDesk::canForward($ticket));
            $department=(new SupportDesk($this->api,$this->store))->forwardDepartment($in);
            (new Automation($this->api,$this->store))->forward($id,$department);
        }
        if ($action==='renew') {
            $row=(new AdminBilling($this->api,$this->store))->authorize($in);
            (new Automation($this->api))->manualRenew($row['local_id'],$row['target']);
        }
        if ($action==='approve') {
            $id=AdminGuard::id($in['local_id'] ?? null);
            $key="cancellation.$id";
            $this->store->locked($key,function () use ($in,$key,$id) {
                $binding=$this->owned($id);
                AdminGuard::ensure((int)($binding['local_id'] ?? 0)===$id
                    && (string)($binding['service_id'] ?? '')===(string)AdminGuard::id($in['service_id'] ?? null));
                $mode=$this->api->server()['fields']['cancel_mode'] ?? 'manual';
                $row=AdminGuard::approve($this->store->get($key,[]),AdminGuard::id($in['request_id'] ?? null),$mode);
                $this->store->put($key,$row);
            });
            Cancellation::resume($id,$this->store);
        }
        if ($action==='bind' || $action==='bind-preview') return $this->binding($action,$in);
        if ($action==='review-pool') {
            $id=AdminGuard::id($in['local_id']??null);
            $binding=$this->owned($id);
            AdminGuard::ensure(($binding['pool']??null)===true && $binding['vm_id']===''
                && (string)$binding['service_id']===(string)AdminGuard::id($in['service_id']??null)
                && is_string($in['label_ref']??null) && is_string($in['command']??null));
            $label=$this->store->get("pool.$id",[])['pending']['label'] ?? null;
            AdminGuard::ensure(is_string($label) && hash_equals(hash('sha256',$label),$in['label_ref']));
            $config=\Services::get($id,'',true)['options']['config']??[];
            $staff=AdminGuard::id(\UserManager::LoginData('admin')['id']??null);
            (new CloudPool($this->api,$id,$config))->reviewOperation(AdminGuard::id($in['revision']??null),$in['command'],$label,$staff);
            return ['items'=>[['local_id'=>$id,'status'=>'reviewed']]];
        }
        if ($action==='review-power' || $action==='review-task') {
            $task=$action==='review-task';
            if ($task) AdminGuard::ensure(\Admin::isPrivilege(['MODULES_SERVERS_SETTINGS']) && ($in['checked_remote'] ?? null)==='1');
            $id=AdminGuard::id($in['local_id'] ?? null);
            $binding=$this->owned($id);
            $pool=($binding['pool'] ?? null)===true && ($binding['vm_id'] ?? null)==='';
            $vm=$in['vm_id'] ?? null;
            AdminGuard::ensure((string)$binding['service_id']===(string)AdminGuard::id($in['service_id'] ?? null)
                && is_string($in['tool'] ?? null) && is_string($vm)
                && ($pool ? ($vm!=='0' && preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$vm)) : $binding['vm_id']===$vm));
            $admin=AdminGuard::id(\UserManager::LoginData('admin')['id'] ?? null);
            $rev=AdminGuard::id($in['revision'] ?? null);
            if ($task) ToolJournal::reviewTask($this->api,$id,$rev,$in['tool'],$admin,$pool?$vm:'');
            else ToolJournal::reviewPower($this->api,$id,$rev,$in['tool'],$admin,$pool?$vm:'');
            return ['items'=>[['local_id'=>$id,'status'=>'reviewed']]];
        }
        if ($action==='sync') {
            $ids=array_unique(array_map([AdminGuard::class,'id'],$in['ids'] ?? []));
            AdminGuard::ensure(count($ids)>0 && count($ids)<=25);
            $inventory=(new AdminData($this->api,$this->store))->inventory();
            foreach ($ids as $id) {
                $remote=$remotes[$id]=$this->owned($id)['service_id'];
                AdminGuard::ensure(isset($inventory[$remote]));
            }
            $lifecycle=new Lifecycle($this->api);
            foreach ($ids as $id) {
                try { $lifecycle->sync($id); $status='ok'; }
                catch (\Throwable) { $status='review'; }
                $result[]=['local_id'=>$id,'service_id'=>$remotes[$id],'status'=>$status];
                $this->store->put("sync.$id",['status'=>$status,'at'=>time()]);
            }
            return ['items'=>$result];
        }
        return [];
    }

    /** Preview and confirmation both re-read identity and VM membership. Changing any target invalidates the preview. */
    private function binding(string $action,array $in): array
    {
        $localId=AdminGuard::id($in['local_id'] ?? null);
        $remoteId=(string)AdminGuard::id($in['service_id'] ?? null);
        $customer=AdminGuard::id($in['customer'] ?? null);
        $staff=AdminGuard::id(\UserManager::LoginData('admin')['id'] ?? null);
        $key='wls_binding_'.$this->api->serverId().'_'.$staff;
        $previous=\Session::get($key);
        \Session::set($key,[]);
        if ($action==='bind') AdminGuard::ensure(!empty($previous['hash']) && ($previous['at'] ?? 0)>time()-600);
        $local=\Services::get($localId,'',true);
        $options=$local['options'] ?? [];
        AdminGuard::ensure(($local['module'] ?? '')==='WhiteLabelServices' && ($local['type'] ?? '')==='server'
            && (int)($options['server_id'] ?? 0)===$this->api->serverId()
            && ($options['config']['wls_account'] ?? $this->api->accountKey())===$this->api->accountKey()
            && (int)($local['owner_id'] ?? 0)===$customer && AdminData::candidate($local)
            && !$this->store->get("binding.$localId") && !$this->store->get("owner.$remoteId")
            && !$this->store->get("fleet.cancel.$remoteId")
            && !$this->store->get("op.order.$localId") && !$this->store->get("pending.$localId"));
        $service=$this->api->request('GET',"/service/$remoteId")['service'] ?? [];
        AdminGuard::ensure((string)($service['id'] ?? '')===$remoteId && empty($service['cancellation_request'])
            && in_array(strtolower($service['status'] ?? ''),['active','suspended'],true));
        $product=$options['creation_info']['wls_product_id'] ?? null;
        if ($product && isset($service['product_id'])) AdminGuard::ensure((int)$product===(int)$service['product_id']);
        $vm=ToolContext::vmId($this->api->request('GET',"/service/$remoteId/vms"),$remoteId);
        AdminGuard::ensure($vm!=='');
        ToolContext::vmDetail($this->api->request('GET',"/service/$remoteId/vms/$vm"),$remoteId,$vm);
        $row=['local_id'=>$localId,'customer'=>$customer,'service_id'=>$remoteId,'vm_id'=>$vm,'status'=>strtolower($service['status']),
            'local_status'=>$local['status'],'due'=>AdminReport::date($service['next_due'] ?? null),
            'local_due'=>AdminReport::date($local['duedate'] ?? null)];
        $hash=hash('sha256',serialize([$this->api->accountKey(),$row,$local['product_id'] ?? null,$product,$service['product_id'] ?? null]));
        if ($action==='bind-preview') {
            \Session::set($key,['hash'=>$hash,'at'=>time()]);
            return ['items'=>[$row]];
        }
        AdminGuard::ensure(hash_equals($previous['hash'],$hash) && ($in['vm_id'] ?? null)===$vm);
        $fresh=\Services::get($localId,'',true);
        AdminGuard::ensure($fresh===$local && !$this->store->get("op.order.$localId") && !$this->store->get("pending.$localId"));
        (new Lifecycle($this->api))->bind($localId,$remoteId,$vm);
        $this->owned($localId);
        return ['items'=>[$row]];
    }

    private function catalog(string $action,array $in): array
    {
        $input=ShopPricing::resolve(ShopPricing::source($this->api),$in['markup'] ?? '20');
        $input+=array_intersect_key($in,array_flip(['category_id','product_ids','group_mode','strip_location',
            'brand_prefix','hidden','update_prices']));
        $input['round99']=!empty($this->store->get('pricing_settings',[])['round99']);
        $input['preview']=(int)($action==='preview');
        $pricing=new CatalogPricing($input);
        $signature=hash('sha256',serialize([$this->api->accountKey(),array_diff_key($input,['preview'=>1])]));
        $key='wls_preview_'.$this->api->serverId();
        $catalog=new Catalog($this->api);
        if (!$input['preview']) {
            $last=\Session::get($key);
            AdminGuard::ensure(($last['hash'] ?? '')===$signature && ($last['at'] ?? 0)>time()-900);
            $input['expected_digest']=$last['digest'] ?? '';
        }
        // A new preview supersedes any earlier selection, including when every update is protected.
        \Session::set($key,[]);
        $result=$catalog->import($input);
        $items=array_map(fn($item)=>AdminReport::catalogItem($item,$result['pricing']),$result['items']);
        if ($input['preview']) {
            $writable=false;
            foreach ($result['items'] as $i=>$item) {
                $plan=AdminReport::catalogPlan($item,!empty($input['update_prices']));
                $items[$i]['planned']=$plan;
                if ($plan!=='skip') $writable=true;
            }
            if ($writable) \Session::set($key,['hash'=>$signature,'at'=>time(),'digest'=>$result['digest']]);
            $old=$this->store->get('policy',[]);
            if (($old['source_currency'] ?? '')===$pricing->details['source_currency']
                && ($old['currency'] ?? '')===$pricing->details['currency'] && ($old['rate'] ?? 0)>0) {
                $result['pricing']['drift']=round(($pricing->details['rate']/$old['rate']-1)*100,2).'%';
            }
        } else {
            $this->store->put('policy',$pricing->details+['currency_id'=>$input['currency_id']]);
        }
        return ['items'=>$items,'pricing'=>array_intersect_key($result['pricing'],array_flip(['currency','source_currency','markup','margin','drift']))];
    }

    private function alerts(array $in): void
    {
        $events=$in['events'] ?? [];
        $channels=array_values(array_unique($in['channels'] ?? []));
        $threshold=AdminGuard::cents($in['threshold'] ?? '0')/100;
        AdminGuard::ensure(!array_diff($channels,self::CHANNELS) && !array_diff($events,self::EVENTS));
        $secrets=$this->store->get('alertSecrets',[]);
        foreach (['slack','discord','telegram','chat_id','webhook','secret'] as $field) {
            $v=trim($in[$field] ?? '');
            if ($v!=='') {
                AdminGuard::ensure(strlen($v)<=2048 && !preg_match('/[\x00-\x20]/',$v));
                $secrets[$field]=$v;
            }
        }
        foreach ($channels as $name) {
            if ($name==='native') continue;
            $value=$secrets[$name] ?? '';
            if ($name==='telegram') {
                AdminGuard::ensure(preg_match('/^\d+:[\w-]+$/D',$value)===1
                    && preg_match('/^-?\d+$/D',$secrets['chat_id'] ?? '')===1);
                continue;
            }
            $host=strtolower(parse_url($value,PHP_URL_HOST) ?: '');
            AdminGuard::ensure((bool)filter_var($value,FILTER_VALIDATE_URL) && parse_url($value,PHP_URL_SCHEME)==='https'
                && (parse_url($value,PHP_URL_PORT) ?? 443)===443 && parse_url($value,PHP_URL_FRAGMENT)===null
                && !parse_url($value,PHP_URL_USER) && !parse_url($value,PHP_URL_PASS)
                && match($name) {
                    'slack'=>$host==='hooks.slack.com',
                    'discord'=>in_array($host,['discord.com','discordapp.com'],true),
                    'webhook'=>strlen($secrets['secret'] ?? '')>=32,
                });
        }
        $this->store->put('alertSecrets',$secrets);
        $this->store->put('alerts',compact('channels','events','threshold'));
    }

    private function finance(string $action,array $in): array
    {
        if ($action==='csv') return ['file'=>base64_encode(AdminReport::csv((new AdminData($this->api,$this->store))->analytics()))];
        if ($action==='quote') {
            $product=AdminGuard::id($in['product_id'] ?? null);
            $cycle=$in['cycle'] ?? '';
            AdminGuard::ensure(in_array($cycle,['m','q','s','a','b','t'],true));
            $method=120;
            $result=$this->api->request('POST','/quote',['pay_method'=>$method,'output'=>'short',
                'items'=>[['type'=>'product','product_id'=>$product,'domain'=>'quote-preview.example','cycle'=>$cycle]]]);
            Quote::checkProduct($result,$product,$cycle);
            $source=ShopPricing::source($this->api);
            $factor=Catalog::portalFactor($this->api,$product,$source);
            $summary=Quote::summary($result,$source,$factor['rate']);
            AdminGuard::ensure(AdminGuard::cents($summary['gross_total'])>0 && $summary['currency']===$source);
            unset($summary['tax_label']);
            $fx=null;
            // A missing WISECP exchange rate must not change the verified account-currency quote.
            try {
                $policy=ShopPricing::resolve($source,0);
                if ($policy['currency']!==$source) $fx=array_intersect_key($policy,array_flip(['currency','rate']));
            } catch (\Throwable) {}
            $fees=[];
            try {
                $fees=AdminReport::paymentFees($this->api->request('GET','/payment/fees'),$source);
            } catch (\Throwable) { /* Manual estimates remain available when the fee endpoint is unavailable. */ }
            return ['items'=>[['product_id'=>$product,'cycle'=>$cycle]+$summary],'fx'=>$fx,'fees'=>$fees];
        }
        if ($action==='deposit') {
            $config=$this->api->request('GET','/addfunds');
            $amount=AdminGuard::cents($in['amount'] ?? '');
            $gateway=AdminGuard::id($in['gateway'] ?? null);
            AdminGuard::ensure($amount>0 && $amount>=AdminGuard::cents($config['min_amount'] ?? '')
                && $amount<=AdminGuard::cents($config['max_amount'] ?? '')
                && in_array($gateway,array_map('intval',array_column($config['gateways'],'id')),true));
            $key='deposit.'.hash('sha256',"$amount:$gateway");
            $this->store->locked($key,function () use ($key) {
                $previous=$this->store->get($key,[]);
                AdminGuard::ensure(!$previous || (($previous['status'] ?? '')==='done' && $previous['at']<time()-300));
                $this->store->put($key,['status'=>'pending','at'=>time()]);
            });
            $result=$this->api->request('POST','/addfunds',['amount'=>$amount/100,'gateway'=>$gateway]);
            try { $id=AdminGuard::id($result['invoice_id'] ?? null); }
            catch (DomainException $e) { throw new \RuntimeException('Deposit confirmation missing.',0,$e); }
            $this->store->put($key,['status'=>'done','at'=>time(),'invoice_id'=>$id]);
            return ['items'=>[['invoice_id'=>$id]]];
        }
        if ($action==='pay') {
            AdminGuard::ensure(preg_match('/^([1-9][0-9]*)-([A-Z]{3})$/D',$in['invoice_ref'] ?? '',$reference)===1);
            $currency=$reference[2];
            $id=(string)AdminGuard::id($reference[1]);
        } else $id=(string)AdminGuard::id($in['invoice_id'] ?? null);
        if ($action==='pdf') return ['file'=>base64_encode($this->api->pdf($id))];
        $path="/invoice/$id";
        $bill=$this->api->request('GET',$path)['invoice'] ?? [];
        AdminGuard::ensure((string)($bill['id'] ?? '')===$id);
        if ($action==='pay') {
            $amount=$in['amount'] ?? '';
            // The operator authorizes exactly this amount. Automatic payments have a separate configured cap.
            $bill['currency']=Lifecycle::billingCurrency($bill);
            AdminGuard::invoice($bill,null,$id,$amount,$currency);
            (new Lifecycle($this->api))->payInvoice($id,$amount,$currency);
        } elseif ($action==='link') {
            AdminGuard::ensure(strtolower($bill['status'] ?? '')==='unpaid');
            $response=$this->api->request('POST',$path.'/pay-link',['scope'=>'share_link','ttl_minutes'=>1440,'return_to'=>'web']);
            $url=$response['pay_url'] ?? $response['url'] ?? $response['link'] ?? $response['data']['url'] ?? '';
            AdminGuard::ensure(is_string($url) && (bool)filter_var($url,FILTER_VALIDATE_URL) && parse_url($url,PHP_URL_SCHEME)==='https'
                && parse_url($url,PHP_URL_USER)===null && parse_url($url,PHP_URL_PASS)===null && !preg_match('/[\\\x00-\x20]/',$url));
            return ['url'=>$url];
        } else {
            $this->api->request('POST',$path.'/pay-link/revoke',['id'=>(int)$id]);
        }
        return [];
    }

    private function firewall(string $action,array $in): array
    {
        $path='/cloudfirewall/groups';
        $method='POST';
        $data=[];
        if ($action==='protect') {
            $sid=AdminGuard::id($in['service_id'] ?? null);
            $map=(new AdminData($this->api,$this->store))->firewallMap();
            AdminGuard::ensure(isset($map[$sid]) && $map[$sid]['group']===null
                && in_array($in['template'] ?? '',['basic','web','windows'],true));
            $path="/cloudfirewall/servers/$sid/create-attach";
        } elseif ($action!=='create') {
            $id=AdminGuard::id($in['group'] ?? null);
            $path.='/'.$id;
            $details=$this->api->request('GET',$path);
            $group=AdminReport::firewallGroup($details,$id);
        }
        if (in_array($action,['create','rename','protect'],true)) {
            $name=trim($in['name'] ?? '');
            AdminGuard::ensure($name!=='' && mb_strlen($name)<=64 && strip_tags($name)===$name);
            $data=['name'=>$name];
            if ($action==='rename') $method='PUT';
            else {
                AdminGuard::ensure(in_array($in['template'] ?? null,['basic','web','windows','empty'],true));
                $data['template']=$in['template'];
            }
        } elseif ($action==='delete') {
            AdminGuard::ensure($group['servers']===[] && (int)($group['links_count'] ?? 0)===0);
            $method='DELETE';
        } elseif ($action==='addrule') {
            $path.='/rules';
            AdminGuard::ensure($group['can_add']);
            $data=['id'=>$id]+self::rule($in);
        } elseif ($action==='delrule') {
            $rule=AdminGuard::id($in['rule_id'] ?? null);
            AdminGuard::ensure(in_array($rule,$group['deletable'],true));
            $path.='/rules/'.$rule;
            $method='DELETE';
        } else {
            $sid=AdminGuard::id($in['service_id'] ?? null);
            $map=(new AdminData($this->api,$this->store))->firewallMap();
            AdminGuard::ensure(isset($map[$sid]));
            $current=$map[$sid]['group'];
            if ($action==='attach') {
                AdminGuard::ensure($current!==$id && (string)($in['previous_group'] ?? '')===(string)($current ?? 0));
            } else {
                AdminGuard::ensure($current===$id && ($action!=='reapply' || $map[$sid]['can_reapply']));
            }
            $path.='/servers/'.$sid;
            if ($action==='reapply') $path.='/reapply';
            if ($action==='detach') $method='DELETE';
        }
        $result=$this->api->request($method,$path,$data);
        AdminGuard::ensure(!PlanChange::failed($result));
        return [];
    }
}
