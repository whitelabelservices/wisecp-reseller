<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

defined('CORE_FOLDER') or exit;

trait Tools
{
    private ?ToolContext $wlsView = null;

    public function toolLabels(): array
    {
        $locale=class_exists(\Bootstrap::class) ? (\Bootstrap::$lang->clang ?? 'en') : 'en';
        if (!in_array($locale,['tr','en','de','fr','es','ru','ar','az'],true)) $locale='en';
        $labels=require __DIR__.'/../lang/tools/'.$locale.'.php';
        if (is_callable([\Hook::class,'runRefs'])) {
            $edits=$labels;
            $language=$locale;
            \Hook::runRefs('filter:wls.client.labels',$edits,$language);
            if (is_array($edits)) foreach (array_intersect_key($edits,$labels) as $key=>$value) {
                if (is_string($value) && $value!==$labels[$key]) $labels[$key]=ClientView::text($value,$labels[$key]);
            }
        }
        return ['locale'=>$locale]+$labels;
    }

    public function client_panel_name(): string
    {
        return (string)($this->toolLabels()['overview']??'Server');
    }

    public function configure_features(): void
    {
        $this->wlsView=null;
        $this->dashboard_cache=false;
        $this->support_cards(['gauges','server_info','resource_allocation']);
        $this->add_tool('cloud-pool',['name'=>$this->toolLabels()['pool'],'group'=>'management','order'=>1,
            'type'=>'page-loader','sidebar'=>false,'supported'=>$this->wlsIsPool(),'capabilities'=>['create','delete','credentials']]);
        $this->add_tool('disks',['name'=>$this->toolLabels()['disks'],'group'=>'system','order'=>25,'icon'=>'bi bi-hdd']);
        $this->add_tool('reset-server',['name'=>$this->toolLabels()['reset'],'group'=>'power','order'=>50,'icon'=>'bi bi-lightning']);
        foreach (ToolContext::ACTIONS+ToolContext::POWER as $tool=>$actions) {
            $this->set_tool($tool,['supported'=>true,'type'=>'page-loader','page'=>$tool,'sidebar'=>false,
                'capabilities'=>is_array($actions) ? array_merge(['list'],$actions) : ['execute']]);
        }
    }

    private function wlsIsPool(): bool
    {
        return !empty($this->options['config']['wls_pool']);
    }

    private function wlsPoolOwner(bool $write): bool
    {
        if (!$this->client_area || !empty($this->admin['id'])) return false;
        $owner=(int)$this->service['owner_id'];
        $account=\UserManager::activeAccount();
        if ($write && $this->tool_actor_id!==$owner) return false;
        return $account && !empty($account['is_self']) && (int)$account['login_id']===$owner;
    }

    private function wlsPoolManager(string $tool='cloud-pool'): bool
    {
        return $this->wlsAccess() && ToolContext::allowed($tool,$this->get_disabled_features()['tools'] ?? [],
            (new Store($this->api->accountKey()))->get('brand',[]),
            [$this->product['module_data'] ?? [],$this->options['creation_info'] ?? [],['local_product_id'=>(int)($this->service['product_id']??$this->product['id']??0)]]);
    }

    private function wlsGuests(): GuestReferences
    {
        return new GuestReferences(new Store($this->api->accountKey()),(int)$this->service['id'],(string)$this->options['config']['wls_service_id']);
    }

    private function wlsPoolPage(): string
    {
        $manage=$this->wlsPoolManager();
        $id=(int)$this->service['id'];
        $pool=ToolContext::pool($this->api,$id,$this->options['config']);
        $data=$pool->view($manage);
        $data['vms']=$this->wlsGuests()->listing($data['vms']);
        $data['target']=$id;
        $data['manage']=$manage;
        $data['can_credentials']=$manage && $this->wlsPoolOwner(false);
        $data['can_reset_password']=$data['can_credentials'] && !empty($data['can_reset_password'])
            && !empty($this->get_tool('reset-password')['supported']) && $this->wlsPoolManager('reset-password');
        return parent::get_page('tools/_pool',['data'=>$data]);
    }

    private function wlsPoolAction(string $action,array $data): array
    {
        $id=(int)$this->service['id'];
        $actor=$this->client_area ? (int)$this->tool_actor_id : (int)($this->admin['id'] ?? 0);
        ToolContext::check($this->wlsIsPool() && $this->wlsPoolManager() && $actor>0
            && !empty($this->get_tool('cloud-pool')['supported'])
            && in_array($action,['create','delete','credentials'],true)
            && ($data['target'] ?? null)===(string)$id && ($data['confirm'] ?? '')==='yes'
            && ($action!=='credentials' || $this->wlsPoolOwner(true)));
        $fields=match ($action) {
            'create'=>['hostname','template','cpu','memory','disk'],
            'delete'=>['vm_id','delete_label'],
            'credentials'=>['vm_id'],
        };
        $fields=array_merge(['target','confirm','revision'],$fields);
        foreach ($fields as $key) ToolContext::check(is_string($data[$key] ?? null) && trim($data[$key])!=='');
        $pool=ToolContext::pool($this->api,$id,$this->options['config']);
        if ($action!=='create') $data['vm_id']=$this->wlsGuests()->internal($data['vm_id']);
        if ($action==='credentials' && !headers_sent()) header('Cache-Control: private, no-store, max-age=0');
        $result=$pool->action($action,array_intersect_key($data,array_flip($fields)),$actor);
        if ($action==='credentials') return $result;
        return $this->wlsReceipt('pending');
    }

    private function wlsDeniedPage(): string
    {
        return '<p class="alert alert-warning" role="status">'.htmlspecialchars($this->toolLabels()['denied'],ENT_QUOTES,'UTF-8').'</p>';
    }

    public function get_page($page_file='',$vars=[]): string
    {
        // A pool has no default VM. The native staff tab must start at the guest chooser too.
        $dashboard=$page_file==='dashboard' && (!empty($this->client_area)
            || ($this->wlsIsPool() && !empty($this->admin['id'])));
        $isTool=isset($vars['tool'],$vars['data']) && $page_file==='tools/'.$vars['tool'];
        $pool=$this->wlsIsPool() && ($dashboard || $isTool);
        if ($pool) {
            try {
                if ($page_file==='tools/cloud-pool' || ($dashboard && ($_GET['vm_id'] ?? '')==='')) return $this->wlsPoolPage();
                if (!empty($vars['error'])) return $this->wlsDeniedPage();
            } catch (\Throwable) { return $this->wlsDeniedPage(); }
        }
        if (($dashboard || ($this->client_area && str_starts_with($page_file,'tools/'))) && $this->wlsAwaitingVm()) {
            return $this->wlsProvisioningPage();
        }
        if ($this->client_area && ($dashboard || str_starts_with($page_file,'tools/')) && !empty($vars['error'])) return $this->wlsDeniedPage();
        if ((!$dashboard && !$isTool) || !empty($vars['error']) || empty($this->service['id'])) {
            return parent::get_page($page_file,$vars);
        }
        try {
            $context=$this->wlsContext();
            if ($pool && $isTool) ToolContext::check(($vars['data']['vm_id'] ?? null)===$this->wlsGuests()->visible($context->vmid));
            $visible=$this->get_effective_cards();
            $summary=[];
            foreach ($this->dashboard_data() as $group=>$items) {
                $summary[$group]=array_intersect_key($items,$visible[$group]['items'] ?? []);
            }
            $vars['summary']=$summary;
            $vars['tools']??=$this->get_effective_tools();
            if ($dashboard) {
                $vars['cards']=$visible;
                $vars['tool']='dashboard';
                $state=(new ToolJournal($context))->snapshot();
                $stats=$summary;
                if (!$context->policy('bandwidth-usage')) unset($stats['resource_allocation']['bandwidth']);
                $vars['data']=$this->wlsFollowUp($context,$state,'dashboard')+[
                    'telemetry'=>ClientView::telemetry($context->vm,$stats,$context->sampledAt),
                    'vm_id'=>$context->pool ? $this->wlsGuests()->visible($context->vmid) : '',
                    'actions'=>[], 'target'=>$context->local, 'revision'=>$state['revision'],
                    'pending'=>$state['pending'], 'review'=>$state['review'],
                    'hostname'=>$summary['server_info']['hostname']['value'] ?? '',
                    'connection'=>$this->wlsPoolOwner(false)?ClientView::connection(
                        $summary['server_info']['ip_address']['value']??'',$summary['server_info']['os']['value']??'',
                        $context->vm['username']??($pool?'root':($this->options['login']['username']??'root'))):[],
                    'brand'=>ClientView::brand($context->brand,(string)($context->vm['location']??'')),
                ];
                // Only the first management view may use a preference. A direct route, ongoing
                // operation or pool selection always keeps its own page and access controls.
                $preferred=$context->brand['default_tab']??'dashboard';
                if ($this->client_area && !$pool && !isset($_GET['page']) && !$_POST
                    && ($_GET['operation']??'')==='get_management_details'
                    && !$state['pending'] && !$state['review'] && !isset($vars['data']['power_watch'])
                    && empty($vars['data']['restore_stopped']) && self::wlsCanOpen($preferred,$context,$vars['tools'])) {
                    try {
                        $pageData=$this->tool_data($preferred);
                        if (empty($pageData['pending']) && empty($pageData['review'])) {
                            $vars['tool']=$preferred;
                            $vars['data']=$pageData;
                        }
                    } catch (\Throwable) { /* Keep the overview if a data source is unavailable. */ }
                }
                return parent::get_page('tools/_dashboard',$vars);
            }
        } catch (\Throwable) {
            if ($pool || $this->client_area) return $this->wlsDeniedPage();
        }
        return parent::get_page($page_file,$vars);
    }

    private static function wlsCanOpen(mixed $page,ToolContext $context,array $groups): bool
    {
        if (!in_array($page,['graphs','snapshots','server-backups','firewall-rules','network-config','disks','reinstall-os','hostname-change'],true)
            || !$context->policy($page)) return false;
        $hidden=$context->brand['components']??[];
        if (($page==='network-config' && in_array('network',$hidden,true))
            || ($page==='hostname-change' && in_array('identity',$hidden,true))) return false;
        foreach ($groups as $group) foreach ($group['tools']??[] as $item) {
            if (($item['_key']??'')===$page && !empty($item['supported'])) return true;
        }
        return false;
    }

    /** Only interpret the newest entry for this bound VM. Observations never change the receipt. */
    private function wlsFollowUp(ToolContext $c,array $state,string $page): array
    {
        if (!$c->manage || !empty($state['pending']) || !empty($state['review'])) return [];
        $last=$state['history'][0] ?? [];
        $tool=$last['tool'] ?? '';
        $age=time()-(int)($last['at'] ?? 0);
        if ($age<0 || $age>86400 || !$c->policy($tool)) return [];
        if ($page==='dashboard' && $age<=600 && isset(ToolContext::POWER[$tool])
            && ($last['action'] ?? '')==='execute' && ($last['status'] ?? '')==='accepted') {
            // A running VM alone tells us nothing about whether a restart or reset took place.
            $target=match ($tool) {
                'start-server'=>'running', 'stop-server','poweroff-server'=>'stopped', default=>null,
            };
            $observed=$target!==null && ($c->vm['status'] ?? '')===$target
                && in_array($c->vm['built'] ?? null,[true,1,'1'],true)
                && in_array($c->vm['locked'] ?? null,[false,0,'0',''],true);
            return ['power_watch'=>compact('tool','age','observed')+['sampled_at'=>$c->sampledAt]];
        }
        if (($page===$tool || $page==='dashboard') && in_array($tool,['server-backups','snapshots'],true)
            && ($last['action'] ?? '')==='restore' && ($last['status'] ?? '')==='success'
            && in_array('execute',$c->capabilities('start-server'),true)) {
            return ['restore_stopped'=>true];
        }
        return [];
    }

    private function wlsAwaitingVm(): bool
    {
        $id=(int)($this->service['id'] ?? 0);
        if (!$id || ($this->service['status'] ?? '')!=='active') return false;
        $config=$this->options['config'] ?? [];
        if ($this->wlsIsPool()) return false;
        if (empty($config['wls_vm_id'])) return true;
        if (array_key_exists('wls_ready',$config) && !in_array($config['wls_ready'],[true,1,'1'],true)) return true;
        // A verified manual binding may predate the readiness flag.
        if (!$this->api) return true;
        try {
            $pending=(new Store($this->api->accountKey()))->get("pending.$id");
            return ($pending['local_id'] ?? null)===$id && !empty($pending['initial']);
        } catch (\Throwable) { return true; }
    }

    private function wlsProvisioningPage(): string
    {
        try {
            $this->wlsAccess();
            $id=(int)$this->service['id'];
            $config=$this->options['config'] ?? [];
            $sid=(string)($config['wls_service_id'] ?? '');
            ToolContext::check($id>0 && preg_match('/^[1-9][0-9]*$/D',$sid)
                && ($config['wls_account'] ?? '')===$this->api->accountKey()
                && empty($config['wls_ready']) && ($config['wls_vm_id'] ?? '')==='');
            $store=new Store($this->api->accountKey());
            $binding=$store->get("binding.$id");
            $pending=$store->get("pending.$id");
            $state=$store->get("state.$id");
            ToolContext::check(($binding['local_id'] ?? null)===$id && ($binding['vm_id'] ?? null)===''
                && (string)($binding['service_id'] ?? '')===$sid && $store->get("owner.$sid")===$id
                && ($pending['local_id'] ?? null)===$id && !empty($pending['initial'])
                && strtolower($state['status'] ?? '')==='active');
            $brand=ClientView::brand($store->get('brand',[]));
            return parent::get_page('tools/_provisioning',['data'=>['target'=>$id,'brand'=>$brand]]);
        } catch (\Throwable) {
            // Never render the native login card for incomplete or inconsistent bindings.
            return $this->wlsDeniedPage();
        }
    }

    private function wlsAccess(): bool
    {
        ToolContext::check($this->api !== null && ($this->service['status'] ?? '')==='active'
            && empty($this->restrict_access) && empty($this->options['block_access'])
            && $this->api->serverId()>0 && (int)($this->options['server_id'] ?? 0)===$this->api->serverId()
            && (int)($this->service['owner_id'] ?? 0)>0
            && (int)($this->user['id'] ?? 0)===(int)$this->service['owner_id']);
        // WISECP verifies CSRF, ownership and account scope in ClientServices.
        // Apply the same delegated rights to direct requests and visible controls.
        $manage=true;
        if ($this->client_area) {
            $account=\UserManager::activeAccount();
            if ($account) {
                ToolContext::check((int)$account['owner_id']===(int)$this->service['owner_id']
                    && ($account['is_self'] || in_array('view_services',$account['permissions'],true))
                    && (!$this->tool_actor_id || $this->tool_actor_id===(int)$account['login_id']));
                $manage=$account['is_self'] || in_array('manage_services',$account['permissions'],true);
            } else {
                // The authenticated client API supplies its scoped owner as actor for writes.
                ToolContext::check($this->tool_actor_id===(int)$this->service['owner_id']);
            }
        }
        return $manage;
    }

    private function wlsContext(bool $fresh=false,?string $vmId=null): ToolContext
    {
        $manage=$this->wlsAccess();
        ToolContext::check(!$this->wlsAwaitingVm());
        $vmId??=$_GET['vm_id'] ?? '';
        ToolContext::check(is_string($vmId) && ($this->wlsIsPool() ? $vmId!=='' : $vmId===''));
        if ($this->wlsIsPool()) $vmId=$this->wlsGuests()->internal($vmId);
        if (!$fresh && $this->wlsView && $this->wlsView->manage===$manage
            && ($this->wlsView->pool ? $this->wlsView->vmid : '')===$vmId) return $this->wlsView;
        $c = new ToolContext($this->api,(int)$this->service['id'],$this->options['config'] ?? [],
            [$this->product['module_data'] ?? [],$this->options['creation_info'] ?? [],['local_product_id'=>(int)($this->service['product_id']??$this->product['id']??0)]],
            $this->get_disabled_features()['tools'] ?? [],$manage,$vmId);
        try { $c->loadMethods(); } catch (\Throwable) {}
        return $this->wlsView=$c;
    }

    // WISECP decides whether to mount the management tab before any VM is selected.
    public function has_client_management(): bool
    {
        if (!$this->client_area || empty($this->service['id'])) return parent::has_client_management();
        try {
            $this->wlsAccess();
            $id=(int)$this->service['id'];
            $cfg=$this->options['config']??[];
            if ($this->wlsIsPool()) {
                ToolContext::pool($this->api,$id,$cfg);
                return true;
            }
            $store=new Store($this->api->accountKey());
            $binding=$store->get("binding.$id",[]);
            $sid=(string)($cfg['wls_service_id']??'');
            ToolContext::check($sid!=='' && ($cfg['wls_account']??'')===$this->api->accountKey()
                && ($binding['service_id']??null)===$sid && ($binding['local_id']??0)===$id && $store->get("owner.$sid")===$id
                && empty($binding['pool']) && !$store->get("terminated.$id"));
            if ($this->wlsAwaitingVm()) {
                $pending=$store->get("pending.$id",[]);
                return !empty($pending['initial']) && ($pending['local_id']??0)===$id
                    && ($binding['vm_id']??null)==='' && ($cfg['wls_vm_id']??'')===''
                    && strtolower($store->get("state.$id",[])['status']??'')==='active';
            }
            return ($binding['vm_id']??'')!=='' && ($binding['vm_id']??null)===($cfg['wls_vm_id']??'')
                && parent::has_client_management();
        } catch (\Throwable) { return false; }
    }

    public function get_effective_tools(): array
    {
        if (empty($this->service['id'])) return parent::get_effective_tools();
        $original = $this->tools;
        try {
            $c=$this->wlsContext();
            if ($c->pool) $this->set_tool('cloud-pool',['supported'=>false]);
            foreach ($c->navigation() as $tool=>$caps) {
                $this->set_tool($tool,['supported'=>!empty($caps),'capabilities'=>$caps]);
            }
            return parent::get_effective_tools();
        } catch (\Throwable) {
            return [];
        } finally { $this->tools=$original; }
    }

    private function wlsVisibleCards(array $cards): array
    {
        if ($this->wlsAwaitingVm()) return [];
        if ($this->wlsIsPool()) {
            try { $this->wlsContext(); } catch (\Throwable) { return []; }
        }
        if (empty($this->service['id']) || empty($cards['quick_access']['items']['vnc-console'])) return $cards;
        try { $visible=!empty($this->wlsContext()->navigation()['vnc-console']); }
        catch (\Throwable) { $visible=false; }
        if (!$visible) {
            unset($cards['quick_access']['items']['vnc-console']);
            if (empty(array_filter($cards['quick_access']['items'],fn($item)=>!empty($item['supported'])))) {
                unset($cards['quick_access']);
            }
        }
        return $cards;
    }

    public function get_effective_cards(): array
    {
        return $this->wlsVisibleCards(parent::get_effective_cards());
    }

    public function get_cards(): array
    {
        return $this->wlsVisibleCards(parent::get_cards());
    }

    public function configure_dashboard_tools(array $data): void
    {
        // get_effective_tools also runs for direct tool pages and the API.
        if (($data['server_info']['status']['raw'] ?? 'unknown')==='unknown') $this->wlsView=null;
    }

    private function clientMachineName(ToolContext $c): string
    {
        $name=$c->vm['hostname']??$c->vm['label']??'';
        $known=[$this->options['domain']??'', $this->options['hostname']??'', $this->service['domain']??'',
            $c->store->get('name.'.$c->key,'')];
        if ($c->pool) $known[]=$c->store->get('pool.'.$c->local,[])['names'][$c->vmid]??'';
        return ClientView::identity($name,$known);
    }

    public function dashboard_data(): array
    {
        if ($this->wlsAwaitingVm()) return [];
        try { $ctx=$this->wlsContext(); $v=$ctx->vm; } catch (\Throwable) { if ($this->wlsIsPool()) return []; $v=[]; }
        $status = in_array($v['status'] ?? '',['running','stopped','suspended'],true) ? $v['status'] : 'unknown';
        $number=static fn($value)=>is_numeric($value) && $value>=0 ? (float)$value : null;
        $ip=($v['ipv4'] ?? '') ?: ($v['ipv6'] ?? '');
        return [
            'server_info'=>[
                'status'=>$this->vm_status_item($status,['badge_color'=>match($status) {
                    'running'=>'success','stopped'=>'danger','suspended'=>'warning',default=>'secondary',
                }]),
                'hostname'=>['value'=>isset($ctx)?$this->clientMachineName($ctx):''],
                'ip_address'=>['value'=>filter_var($ip,FILTER_VALIDATE_IP) ?: '','copyable'=>true],
                'os'=>['value'=>ClientView::image($v['template_name'] ?? '')],
                'virtualization'=>['value'=>match (strtolower((string)($v['type']??$v['virt']??''))) {'qemu','kvm'=>'KVM','lxc'=>'LXC',default=>''}],
                'location'=>['value'=>ClientView::location($v['location'] ?? '')],
            ],
            'gauges'=>[
                'cpu'=>['used'=>$number($v['cpu_percent'] ?? null),'total'=>100,'unit'=>'%'],
                'ram'=>['used'=>$number($v['memory_used'] ?? null),'total'=>$number($v['memory'] ?? null),'unit'=>'MB'],
                'disk'=>['used'=>$number($v['disk_used'] ?? null),'total'=>$number($v['disk'] ?? null),'unit'=>'GB'],
                'bandwidth'=>['used'=>$number($v['bandwidth_used'] ?? null),'total'=>$number($v['bandwidth'] ?? null),'unit'=>'GB'],
            ],
            'resource_allocation'=>[
                'cpu_cores'=>['value'=>$number($v['cores'] ?? null)],
                'ram'=>['value'=>isset($v['memory']) && is_numeric($v['memory']) ? $v['memory'].' MB' : null],
                'disk_space'=>['used'=>$number($v['disk_used'] ?? null),'total'=>$number($v['disk'] ?? null)],
                'bandwidth'=>['used'=>$number($v['bandwidth_used'] ?? null),'total'=>$number($v['bandwidth'] ?? null)],
                'ipv4'=>['value'=>filter_var($v['ipv4'] ?? '',FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ?: null],
                'ipv6'=>['value'=>filter_var($v['ipv6'] ?? '',FILTER_VALIDATE_IP,FILTER_FLAG_IPV6) ?: null,'used'=>null,'total'=>null],
            ],
        ];
    }

    public function get_tool_data(string $tool,string $action='index',array $params=[]): array
    {
        // WISECP caches by tool/action/params. Keep selected pool guests in separate entries.
        if ($this->wlsIsPool()) $params['vm_id']??=$_GET['vm_id'] ?? '';
        if (in_array($tool,['graphs','bandwidth-usage'],true)) {
            $params=ToolResources::graphParams($params,$_GET);
        }
        return parent::get_tool_data($tool,$action,$params);
    }

    public function tool_data(string $tool,string $action='index',array $params=[]): array
    {
        try {
            $c=$this->wlsContext(true,$params['vm_id'] ?? null);
            $caps=$c->capabilities($tool);
            ToolContext::check(!empty($caps) && !empty($this->get_tool($tool)['supported']));
            $journal=(new ToolJournal($c))->snapshot();
            $view=(new ToolResources($c))->read($tool,$params);
            if ($c->pool && in_array($tool,['server-backups','snapshots'],true)
                && (!isset($view['pool_used']) || $view['pool_used']>=$view['quota'])) {
                $caps=array_values(array_diff($caps,['create']));
            }
            if ($tool==='activity-log') {
                $view['items']=array_map(fn($row)=>array_intersect_key($row,array_flip(['at','tool','action','status'])),$journal['history']);
            }
            if (in_array($tool,['server-backups','snapshots'],true)) $view+=$this->wlsFollowUp($c,$journal,$tool);
            unset($journal['history']);
            return $view+$journal+['actions'=>$caps,'target'=>$c->local,'vm_id'=>$c->pool ? $this->wlsGuests()->visible($c->vmid) : '',
                'hostname'=>$this->clientMachineName($c),
                'brand'=>ClientView::brand($c->brand,(string)($c->vm['location']??''))];
        } catch (\Throwable) { throw new \RuntimeException($this->toolLabels()['denied']); }
    }

    protected function get_tool_action_data_filters(): array
    {
        $filters=parent::get_tool_action_data_filters();
        foreach (['graphs','bandwidth-usage'] as $tool) $filters[$tool]['cf']='route';
        $filters['reset-password']['password']=null;
        $filters['snapshots']['description']=null;
        $filters['snapshots']['memory']=null;
        $filters['server-backups']['mode']=null;
        $filters['network-config']['network']=null;
        // Validate the exact submitted value. Stripping arbitrary characters could change the port or scope.
        $filters['firewall-rules']=array_fill_keys(['preset','source_type','family','source','port','note'],null)
            + ($filters['firewall-rules']??[]);
        $filters['cloud-pool']=array_fill_keys(['target','confirm','revision','vm_id','delete_label','hostname','template','cpu','memory','disk'],null);
        return $filters;
    }

    protected function get_tool_action_rules(): array
    {
        $rules=parent::get_tool_action_rules();
        foreach (['server-backups','snapshots'] as $tool) {
            $rules[$tool]=['create'=>['name'],'restore'=>['artifact'],'delete'=>['artifact']];
        }
        $rules['cloud-pool']=['create'=>['hostname','template','cpu','memory','disk'],'delete'=>['vm_id','delete_label'],'credentials'=>['vm_id']];
        $rules['firewall-rules']=['enable'=>['preset'],'create'=>['preset'],'delete'=>['id'],'disable'=>[],'reapply'=>[]];
        $rules['network-config']['attach-interface']=['network'];
        $rules['network-config']['remove-interface']=['interface'];
        return $rules;
    }

    protected function tool_history_params(array $data): array
    {
        unset($data['note']);
        return parent::tool_history_params($data);
    }

    protected function tool_reset_password(string $password): array
    {
        $data=$this->sanitize_tool_action_data('reset-password',$_POST);
        $data['password']=$password;
        return $this->tool_action('reset-password','reset',$data);
    }

    protected function after_tool_action(string $tool,string $action,array $data): void
    {
        // Persist a new hostname only after provider verification, never on a queued request.
        if ($tool!=='hostname-change') parent::after_tool_action($tool,$action,$data);
    }

    private function wlsReceipt(string $outcome): array
    {
        return ['status'=>$outcome==='unknown'?'error':'successful','outcome'=>$outcome,'message'=>$this->toolLabels()[$outcome]];
    }

    public function handle_tool_action(): array
    {
        try {
            return parent::handle_tool_action();
        } catch (ToolOutcomeUnknown) {
            // Keep the native action guard and avoid recording an unconfirmed change as completed.
            return $this->wlsReceipt('unknown');
        }
    }

    public function tool_action(string $tool,string $action,array $data=[]): array
    {
        $l=$this->toolLabels();
        $claim=null;
        try {
            ToolContext::check(!(defined('DEMO_MODE') && DEMO_MODE) && ($_SERVER['REQUEST_METHOD'] ?? '')==='POST'
                && (!empty($this->tool_actor_id) || !empty($this->admin['id'])));
            if ($tool==='cloud-pool') return $this->wlsPoolAction($action,$data);
            if ($this->wlsIsPool() && $this->client_area) ToolContext::check($this->tool_actor_id>0);
            $c=$this->wlsContext(true,$data['vm_id'] ?? '');
            $config=$this->get_tool($tool);
            ToolContext::check(!empty($config['supported']) && $action!=='list'
                && in_array($action,$config['capabilities'] ?? [],true) && in_array($action,$c->capabilities($tool),true)
                && ($data['target'] ?? '')===(string)$c->local && ($data['confirm'] ?? '')==='yes'
                && in_array($c->vm['built'] ?? null,[true,1,'1'],true)
                && in_array($c->vm['locked'] ?? null,[false,0,'0',''],true));
            $journal=new ToolJournal($c);
            $state=$journal->snapshot();
            ToolContext::check(!$state['pending'] && ($data['revision'] ?? null)===$state['revision']);
            if ($tool==='vnc-console') {
                $session=$c->pve->console();
                $url=$session['url'] ?? '';
                $parts=parse_url($url);
                ToolContext::check(($parts['scheme'] ?? '')==='wss' && !empty($parts['host'])
                    && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment'])
                    && !preg_match('/[\s\\\\]/',$url) && !empty($session['password']));
                $consoleHost=strtolower(rtrim(trim($parts['host']),'.'));
                ToolContext::check(strlen($consoleHost)<=253 && str_contains($consoleHost,'.')
                    && filter_var($consoleHost,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
                    && !filter_var($consoleHost,FILTER_VALIDATE_IP)
                    && !preg_match('/(?:whitelabelservices|whitelabel|dchost|proxmox|hostbill)/i',$consoleHost)
                    && !preg_match('/\.(?:local|internal|lan|localhost|arpa)$/D',$consoleHost));
                if (!headers_sent()) header('Cache-Control: private, no-store, max-age=0');
                return ['status'=>'successful','url'=>$url,'password'=>$session['password']];
            }
            [$method,$path,$body]=(new ToolResources($c))->prepare($tool,$action,$data);
            $noteProof=$tool==='snapshots' && $action==='create' && $method==='pve'
                ? ClientView::snapshotProof($body['name'],$body['description']??null) : '';
            $claim=$journal->claim($state['revision'],$tool,$action,(int)($this->tool_actor_id ?: $this->admin['id']),$noteProof);
            $pve=$method==='pve';
            $r=$pve ? $c->pve->mutate($path,$action,$body) : $c->api->request($method,$path,$body);
            $task=$r['task_id'] ?? $r['taskid'] ?? $r['task']['id'] ?? $r['task'] ?? '';
            if ($task!=='' || !empty($r['queued']) || in_array($r['status'] ?? '',['pending','queued','running'],true)) {
                ToolContext::check(ToolContext::identifier($task));
                $sealed='';
                if ($tool==='reset-password' && !$c->pool) {
                    $sealed=\Crypt::encode($body['new_password'],\Config::get('crypt/user'));
                    ToolContext::check(is_string($sealed) && $sealed!=='');
                }
                $journal->finish($claim,'pending',(string)$task,$pve,$sealed);
                return $this->wlsReceipt('pending');
            }
            // WLS acknowledges power requests without guaranteeing a completed state transition.
            if (isset(ToolContext::POWER[$tool]) && ($r['status'] ?? null)===true) {
                $journal->finish($claim,'accepted');
                return $this->wlsReceipt('accepted');
            }
            ToolContext::check(($r['success'] ?? false)===true || in_array($r['status'] ?? '',['successful','success','completed'],true));
            if ($tool==='reset-password') {
                ToolContext::check(($r['password_changed'] ?? false)===true);
                if (!$c->pool) ToolContext::check($this->save_login_password($body['new_password']));
            }
            $journal->finish($claim,'success');
            if ($tool==='hostname-change' && ($savedHost=ClientView::host($data['hostname']??''))!=='') $c->store->put('name.'.$c->key,$savedHost);
            if ($tool==='reverse-dns' && ($savedPtr=ClientView::host($data['hostname']??''))!=='') $c->store->put('ptr.'.hash('sha256',$c->key.'|'.$data['ip']),$savedPtr);
            if (!$c->pool && $tool==='hostname-change') parent::after_tool_action($tool,$action,$data);
            return $this->wlsReceipt('success');
        } catch (ToolOutcomeUnknown) {
            throw new ToolOutcomeUnknown($l['unknown']);
        } catch (\Throwable $e) {
            if ($claim!==null) {
                $rejected=in_array($e->getCode(),[400,401,403,404,422,429],true);
                try { $journal->finish($claim,$rejected?'failed':'unknown'); } catch (\Throwable) {}
                if (!$rejected) throw new ToolOutcomeUnknown($l['unknown']);
            }
            throw new \RuntimeException($l['denied']);
        } finally { $this->wlsView=null; }
    }
}
