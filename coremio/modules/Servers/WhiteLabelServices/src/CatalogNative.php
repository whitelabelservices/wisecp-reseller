<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined("CORE_FOLDER") or exit;

use DomainException;
use WISECP\Api\Kernel;

final class CatalogNative
{
    private Store $store, $index;
    private const MODULE = 'WhiteLabelServices';
    private const CYCLES = [
        'm'=>['monthly',1], 'q'=>['quarterly',3], 's'=>['semiannually',6],
        'a'=>['annually',12], 'b'=>['biennially',24], 't'=>['triennially',36],
    ];

    public function __construct(private ApiClient $api)
    {
        $this->store = new Store($api->accountKey());
        $this->index = new Store('catalog.'.$api->providerKey());
    }

    // A missing cached product is not proof of deletion. Only a successful,
    // explicit zero count authorizes reuse of a catalog or category mapping.
    private static function requireAbsent(string $table,string $column,int $id): void
    {
        $query = \WDB::select('COUNT(*) AS total')->from($table)->where($column,'=',$id);
        $row = $query->build() ? $query->getAssoc() : null;
        if (!in_array($row['total'] ?? null,[0,'0'],true)) {
            throw new DomainException('Cannot safely replace a linked catalog record.');
        }
    }

    public static function requireDeletedGroup(int $id): void
    {
        self::requireAbsent('categories','id',$id);
    }

    public function previous(int $id): ?array
    {
        $previous = $this->store->get("catalog.product.$id");
        $claim = $this->index->get("owner.$id");
        if ($claim !== null && (($claim['scope'] ?? null) !== $this->api->accountKey()
            || !isset($claim['local_id']) || $claim['local_id'] !== ($previous['local_id'] ?? null))) {
            throw new DomainException('This provider plan is already linked to a different product or server.');
        }
        if ($previous === null) return null;
        $local = Catalog::id($previous['local_id'] ?? null);
        $row = $this->row($local,true);
        if ($row) {
            $this->checkBinding($row,$id);
            return $previous;
        }
        if (!$claim) throw new DomainException('Missing ownership record for the deleted product.');
        self::requireAbsent('products','id',$local);
        self::requireAbsent('users_products','product_id',$local);
        return null;
    }

    public function apply(array $items,array $input,array $pricing): array
    {
        $cid = Catalog::id($input['currency_id'] ?? null);
        if ((array_column(\Money::getCurrencies(),'code','id')[$cid] ?? null) !== $pricing['currency']) {
            throw new DomainException('Unknown WISECP currency.');
        }
        $write = in_array($input['preview'] ?? 1,[0,'0',false],true);
        $apply = function () use ($items,$input,$pricing,$cid,$write) {
            foreach ($items as $id=>&$item) {
                // Recheck under the provider lock and transaction before replacing either pointer.
                $previous = $this->previous($id);
                if (($previous['local_id'] ?? null) !== $item['local_id']) {
                    throw new DomainException('Product mapping changed. Preview the selection again.');
                }
                if ($previous) {
                    if ($write && !$this->index->get("owner.$id")) $this->claim($id,$previous['local_id']);
                    $current = $this->prices($item['local_id'],$previous['cid']);
                    $item['current_prices'] = $current['prices'];
                    $item['status'] = 'existing';
                    if ($current != $previous['terms']) $item['warnings'][] = 'Local prices changed';
                    $oldSource = $previous['pricing']['source_currency'] ?? null;
                    if ($oldSource && CatalogPricing::code(['currency_code'=>$oldSource]) !== $pricing['source_currency']) {
                        $item['warnings'][] = 'Source currency changed';
                    }
                    if ($previous['cid'] !== $cid) $item['warnings'][] = 'Target currency changed';
                    if ($previous['options'] !== $item['options']) $item['warnings'][] = 'Options or option prices changed';
                    $addons = array_filter($item['options'],static fn($field)=>$field['kind'] === 'addon');
                    if ($addons && (empty($previous['cycle_options']) || array_diff_key($item['prices'],$previous['terms']['prices']))) {
                        $item['warnings'][] = 'Add-on billing periods require review';
                    }
                    if (array_diff_key($previous['terms']['prices'],$item['prices'])) $item['warnings'][] = 'Missing billing period';
                    if ($current['prices'] != $item['prices']) $item['drift'] = true;
                    if ($item['warnings']) $item['status'] = 'review';
                    if (!$write || $item['warnings'] || empty($input['update_prices'])) continue;
                } elseif (!$write) continue;
                if (!$previous) {
                    $group = $item['group_id'] ?? $this->category('Product',$item['group_key'],$item['group']);
                    $item['group_id'] = $group;
                    if (in_array($item['group_mode'],['single','by_location'],true)) {
                        $this->store->put('catalog.category.Product.'.$item['group_key'],$group);
                    }
                    $item['local_id'] = $this->create('CreateProduct',[
                        'type'=>'server','name'=>$item['name'],'module'=>'none',
                        'category'=>$group,'hidden'=>true,
                    ]);
                    $this->configure($item,$input,$pricing,$cid);
                    $item['status'] = $item['warnings'] ? 'review' : 'draft';
                } else {
                    $item['status'] = 'updated';
                }
                $this->writePrices($item,$cid,!$previous);
                $this->verify($item,!$previous);
                if (!$previous && !$item['hidden'] && !$item['warnings']) {
                    if (!\Products::set($item['local_id'],['status'=>'active','visibility'=>'visible'])) {
                        throw new DomainException('Unable to publish product.');
                    }
                    $published = $this->row($item['local_id']);
                    if ($published['status'] !== 'active' || $published['visibility'] !== 'visible'
                        || (int)$published['category'] !== $item['group_id']) {
                        throw new DomainException('Product publication could not be verified.');
                    }
                    $item['status'] = 'published';
                }
                $this->claim($id,$item['local_id']);
                $actual=$this->row($item['local_id']);
                $specs=$item['specs'] ?? ($previous['specs'] ?? []);
                $exclusive=Catalog::isResellerExclusive((int)$input['category_id']);
                $this->store->put("catalog.product.$id",[
                    'category_id'=>(int)$input['category_id'],'base_digest'=>$item['base_digest'],
                    'review'=>!empty($actual['module_data']['wls_review']),'resume_auto'=>$previous['resume_auto'] ?? 1,
                    'local_id'=>$item['local_id'],'options'=>$item['options'],'cid'=>$cid,'cycle_options'=>true,
                    'terms'=>['prices'=>$item['prices'],'setup'=>$item['setup']],
                    'option_pricing'=>$previous['option_pricing'] ?? $previous['pricing'] ?? $pricing,
                    'pricing'=>$pricing,'location_id'=>$item['location_id'],'series_id'=>$item['series_id'],
                    'specs'=>$specs,'specs_digest'=>CatalogPortal::specsDigest($specs),
                    'reseller_exclusive'=>$exclusive,'discount_eligible'=>!$exclusive,
                    'reseller_discount_rate'=>$exclusive ? 0 : (int)($item['reseller_discount_rate'] ?? 0),
                ]);
            }
            unset($item);
            if ($write) $this->linkUpgrades($items);
            return $items;
        };
        return $write ? $this->index->locked('catalog',fn()=>\WDB::transaction($apply)) : $apply();
    }

    private function claim(int $id,int $local): void
    {
        $this->index->put("owner.$id",['local_id'=>$local,'scope'=>$this->api->accountKey()]);
    }

    private function create(string $action,array $data): int
    {
        if (!in_array($action,['CreateProductCategory','CreateProduct','CreateRequirementCategory',
            'CreateAddonCategory','CreateProductRequirement','CreateProductAddon','UpdateProduct'],true)) {
            throw new DomainException('Unsupported catalog operation.');
        }
        $response = Kernel::internal('Products/'.$action,$data);
        if (isset($response['error'])) throw new DomainException('WISECP rejected '.$action);
        if ($action === 'CreateProductAddon') $this->verifyAddon($data,$response['data'] ?? []);
        return Catalog::id($response['data']['id'] ?? null);
    }

    private function verifyAddon(array $sent,array $saved): void
    {
        $langs = $saved['langs'] ?? [];
        $actual = array_column(reset($langs)['options'] ?? [],null,'id');
        if ((bool)($saved['properties']['show_by_pp'] ?? false) !== $sent['show_by_product_period']
            || count($actual) !== count($sent['options'])) {
            throw new DomainException('WISECP add-on billing options did not persist.');
        }
        foreach ($sent['options'] as $id=>$option) {
            $row = $actual[$id] ?? [];
            $cid = array_key_first($option['pricing']);
            $price = $row['pricing'][$cid] ?? [];
            $symbol = PlanChange::cycle(['period_time'=>$row['period_time'] ?? 0,'period'=>$row['period'] ?? '']);
            $cycle = ($row['period'] ?? '') === 'none' ? 'onetime' : (self::CYCLES[$symbol][0] ?? '');
            if ($cycle !== $option['cycle'] || !empty($row['hidden']) || empty($price['enabled'])
                || bccomp(CatalogPricing::decimal($price['amount'] ?? ''),$option['pricing'][$cid]['amount'],8)) {
                throw new DomainException('Stored add-on period or amount differs from the preview.');
            }
        }
    }

    private static function labels(string $name): array
    {
        return array_fill_keys(array_column(\Language::$init->rank_list(),'key'),$name);
    }

    private function category(string $type,int|string $id,string $title): int
    {
        $key = "catalog.category.$type.$id";
        $local = $this->store->get($key);
        if ($type === 'Product' && $local && !isset(CatalogPortal::groups()[$local])) {
            self::requireDeletedGroup(Catalog::id($local));
            $local = null;
        }
        if (!$local) {
            $data = ['title'=>$title];
            if ($type === 'Product') {
                $labels = CatalogPortal::groupLabels((string)$id);
                $titles = self::labels($labels['en']);
                foreach (array_keys($titles) as $lang) $titles[$lang] = CatalogPortal::groupLabel($labels,(string)$lang);
                $data = ['group'=>'server','title'=>$titles,'status'=>'active'];
            }
            $local = $this->create('Create'.$type.'Category',$data);
            $this->store->put($key,$local);
        }
        return Catalog::id($local);
    }

    private function buildOptions(array $item,int $cid,array $reuse=[]): array
    {
        $mapping = $item['options'];
        $links = ['addon_ids'=>[],'requirement_ids'=>[]];
        $limits = [];
        foreach ($mapping as $fid=>&$field) {
            $kind = $field['kind'];
            $data = ['group'=>'server','type'=>'select','status'=>'active',
                'compulsory'=>true,'name'=>self::labels($field['name']),'options'=>[]];
            if ($kind === 'requirement') $data['module_co_names'] = [self::MODULE=>'wls_'.$fid];
            else {
                $once = (bool)array_filter($field['choices'],static fn($choice)=>$choice['setup'] !== '0.00');
                $data['show_by_product_period'] = !$once;
            }
            if (isset($field['quantity'])) {
                $q = $field['quantity'];
                $data['type'] = 'quantity';
                $data['compulsory'] = false;
                $data['min_quantity'] = 0;
                $data['max_quantity'] = intdiv($q['max'] - $q['included'],$q['step']);
                $data['step'] = 1;
            }
            if (isset($field['quota'])) {
                $limits[$field['quota']] = $field['quantity']['max'] ?? max(array_column($field['choices'],'qty'));
            }
            // WISECP filters show_by_pp options by exact cycle before calculating the cart.
            // Store a separate native option ID per term, sharing the remote choice.
            $index = 0;
            $selection = [];
            foreach ($field['choices'] as $key=>$choice) {
                $option = ['name'=>self::labels($choice['label'])];
                if ($kind === 'requirement') {
                    $data['options'][++$index] = $option + ['mkey'=>(string)$key];
                    $selection[$key] = $choice + ['key'=>$key];
                } else {
                    $selection[++$index] = $choice + ['key'=>$key];
                }
            }
            if ($kind === 'addon') {
                $native = 0;
                foreach ($once ? ['onetime'] : array_keys($item['prices']) as $symbol) {
                    [$cycle,$months] = $once ? ['onetime',1] : self::CYCLES[$symbol];
                    foreach ($selection as $optionId=>$choice) {
                        $amount = $once ? $choice['setup'] : bcmul($choice['amount'],(string)$months,2);
                        $data['options'][++$native] = ['name'=>self::labels($choice['label']),'cycle'=>$cycle,
                            'pricing'=>[$cid=>['enabled'=>true,'amount'=>$amount]]];
                        $field['variants'][$native] = ['choice'=>$optionId,'cycle'=>$symbol];
                    }
                }
            }
            $field['choices'] = $selection;
            if (array_key_exists($fid,$reuse)) {
                $local=Catalog::id($reuse[$fid]['local_id'] ?? null);
                $field['local_id']=$local;
                AdminGuard::ensure($field===$reuse[$fid]);
                if ($kind==='addon') {
                    $native=\Products::addon($local);
                    AdminGuard::ensure(($native['status'] ?? 'active')==='active');
                    $this->verifyAddon($data,['properties'=>$native['properties'] ?? [],'langs'=>[['options'=>$native['options'] ?? []]]]);
                } else {
                    $native=\Products::requirement($local);
                    $names=$native['module_co_names'] ?? [];
                    if (is_string($names)) $names=json_decode($names,true,512,JSON_THROW_ON_ERROR);
                    AdminGuard::ensure(($native['status'] ?? 'active')==='active' && ($names[self::MODULE] ?? null)==='wls_'.$fid
                        && array_map('strval',array_column($native['options'] ?? [],'mkey'))===array_column($data['options'],'mkey'));
                }
            } else {
                $data['category']=$this->category(ucfirst($kind),'servers','Server options');
                $field['local_id']=$this->create('CreateProduct'.ucfirst($kind),$data);
            }
            $links[$kind.'_ids'][] = $field['local_id'];
        }
        unset($field);
        return [$mapping,$links,$limits];
    }

    private function configure(array $item,array $input,array $pricing,int $cid): void
    {
        [$mapping,$links,$limits]=$this->buildOptions($item,$cid);
        $id = $item['local_id'];
        // Save native links before binding. UpdateProduct runs the module save hook
        // with empty configuration when a module is already attached.
        $options = ['domain_requirement'=>$item['hostnameRequired'] ? 'required' : 'optional'];
        $this->create('UpdateProduct',$links + ['id'=>$id,'hidden'=>true,'status'=>'inactive',
            'allow_qty'=>false,'options'=>$options]);
        // WISECP queues create for paid orders only when this native option
        // is enabled. A hidden draft may still be ordered by staff.
        $options += ['server_group_id'=>0,'server_id'=>$this->api->serverId(),
            'auto_install'=>$item['warnings'] ? 0 : 1];
        $row = $this->row($id);

        $catId = (int)($input['category_id'] ?? 0);
        $module = [
            'wls_product_id'=>$item['id'],
            'wls_category_id'=>$catId,
            'wls_reseller_exclusive'=>Catalog::isResellerExclusive($catId),
            'wls_promo_code'=>trim((string)($input['promo_code'] ?? '')),'wls_forms'=>$mapping,
            'wls_source_currency'=>$pricing['source_currency'],'wls_review'=>(bool)$item['warnings'],
        ] + $limits + $row['module_data'];
        if (!\Products::set($id,['module'=>self::MODULE,'module_data'=>json_encode($module,JSON_THROW_ON_ERROR),
            'options'=>json_encode($options + $row['options'],JSON_THROW_ON_ERROR),'status'=>'inactive','visibility'=>'invisible'])) {
            throw new DomainException('Unable to bind product.');
        }
    }

    private static function verifyLinks(array $row,array $links): void
    {
        foreach (['addons'=>'addon_ids','requirements'=>'requirement_ids'] as $field=>$ids) {
            $actual=array_map([Catalog::class,'id'],array_filter(explode(',',(string)($row[$field] ?? '')),'strlen'));
            $expected=$links[$ids];
            sort($actual);
            sort($expected);
            AdminGuard::ensure($actual===$expected);
        }
    }

    /** A product can only be sold if every category on its path is visible. */
    private static function storefrontPath(int $category): array
    {
        $path=[];
        do {
            AdminGuard::ensure(!isset($path[$category]) && count($path)<32);
            $query=\WDB::select('id,parent,type,kind,status,visibility')->from('categories')->where('id','=',$category);
            $row=$query->build() ? $query->getAssoc() : null;
            AdminGuard::ensure((int)($row['id'] ?? 0)===$category && ($row['type'] ?? '')==='products'
                && ($row['kind'] ?? '')==='server' && ($row['status'] ?? '')==='active'
                && ($row['visibility'] ?? '')==='visible' && isset($row['parent']));
            $path[$category]=true;
            $category=in_array($row['parent'],[0,'0'],true) ? 0 : AdminGuard::id($row['parent']);
        } while ($category);
        return array_keys($path);
    }

    /** Build the same review from native data at listing time and under the write lock.
     * Never use the editable markup, estimated sales price or a posted setup preference. */
    public function publication(int $id,array $saved,int $category,array $groups,array $row,array $terms): array
    {
        $this->checkBinding($row,$id);
        $local=AdminGuard::id($saved['local_id'] ?? null);
        $group=AdminGuard::id($row['category'] ?? null);
        $auto=$row['options']['auto_install'] ?? null;
        $module=$row['module_data'];
        $owner=$this->index->get("owner.$id");
        AdminGuard::ensure(($owner['scope'] ?? '')===$this->api->accountKey() && ($owner['local_id'] ?? null)===$local
            && (int)($row['id'] ?? 0)===$local && ($row['type'] ?? '')==='server'
            && ($row['visibility'] ?? '')==='invisible' && in_array($row['status'] ?? '',['inactive','active'],true)
            && in_array($auto,[0,1,'0','1',true,false],true) && !empty($groups[$group])
            && ($saved['category_id'] ?? null)===$category && !empty($saved['base_digest'])
            && ($saved['review'] ?? true)===false && in_array($module['wls_review'] ?? null,[false,0,'0'],true)
            && !empty($saved['pricing']['currency']) && !empty($saved['pricing']['source_currency'])
            && ($module['wls_source_currency'] ?? '')===$saved['pricing']['source_currency']
            && !empty($terms['prices']) && $terms==($saved['terms'] ?? null));
        foreach ($terms['prices'] as $amount) AdminGuard::ensure(bccomp($amount,'0',2)>0);
        $path=self::storefrontPath($group);
        // The translated storefront name is stored separately from the native product flags.
        $product=\Products::get($local);
        $name=$product['name'] ?? $product['title'] ?? null;
        AdminGuard::ensure(is_string($name) && trim($name)!=='');
        $snapshot=hash('sha256',serialize([$owner,$this->api->serverId(),$id,$saved,$path,$groups[$group],$name,
            $row['status'],(bool)$auto,$module['wls_promo_code'] ?? '',$module['wls_forms'] ?? null]));
        return ['snapshot'=>$snapshot,'category'=>$groups[$group],'auto_install'=>(bool)$auto,
            'currency'=>$saved['pricing']['currency'],'terms'=>$terms];
    }

    /** Sync parsed hardware/traffic specs without touching prices, options, visibility, or custom copy. */
    public function syncSpecs(int $id,array $saved,array $specs,bool $updateFeatures=true): array
    {
        return $this->index->locked('catalog',fn()=>\WDB::transaction(function() use ($id,$saved,$specs,$updateFeatures) {
            $local=Catalog::id($saved['local_id'] ?? null);
            AdminGuard::ensure($this->previous($id)===$saved && ($this->index->get("owner.$id")['local_id'] ?? null)===$local);
            $diff=CatalogPortal::specDiff($saved['specs'] ?? [],$specs);
            $updatedLangs=0;
            if ($updateFeatures && $specs) {
                $pdo=\WDB::PDO()->pdo;
                $table=\WDB::getPrefix().'products_lang';
                $q=$pdo->prepare("SELECT id,lang,features FROM $table WHERE owner_id=?");
                AdminGuard::ensure($q->execute([$local]));
                $upd=$pdo->prepare("UPDATE $table SET features=? WHERE id=? AND owner_id=?");
                foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $langRow) {
                    $before=(string)($langRow['features'] ?? '');
                    $after=CatalogPortal::mergeFeatures($before,$specs,(string)($langRow['lang'] ?? 'en'));
                    if ($after!==$before) {
                        AdminGuard::ensure($upd->execute([$after,(int)$langRow['id'],$local]));
                        ++$updatedLangs;
                    }
                }
            }
            $saved['specs']=$specs;
            $saved['specs_digest']=CatalogPortal::specsDigest($specs);
            $saved['specs_updated_at']=gmdate('c');
            $this->store->put("catalog.product.$id",$saved);
            $this->store->delete("spec-drift.$id");
            return ['diff'=>$diff,'updated_langs'=>$updatedLangs];
        }));
    }

    /** All supplier reads happen before taking the provider lock. Verify both native
     * links and original prices again inside the transaction that changes the catalog. */
    public function maintain(int $id,array $saved,string $mode,array $offer=[],?CatalogPricing $pricing=null,?array $settings=null): void
    {
        $this->index->locked('catalog',fn()=>\WDB::transaction(function() use ($id,$saved,$mode,$offer,$pricing,$settings) {
            $local=$saved['local_id'];
            AdminGuard::ensure($this->previous($id)===$saved && ($this->index->get("owner.$id")['local_id'] ?? null)===$local);
            $row=$this->row($local);
            $module=$row['module_data'];
            $options=$row['options'];
            $fields=$module['wls_forms'] ?? null;
            $locked=!empty($module['wls_review']);
            $write=[];
            if ($mode==='product-lock') {
                if ($locked) return;
                $saved['resume_auto']=(int)!empty($options['auto_install']);
                $module['wls_review']=true;
                $options['auto_install']=0;
            } else {
                AdminGuard::ensure($offer && !$offer['warnings'] && $offer['id']===$id && is_array($fields)
                    && ($module['wls_source_currency'] ?? '')===$saved['pricing']['source_currency']
                    && ($options['domain_requirement'] ?? '')===($offer['hostnameRequired']?'required':'optional')
                    && $this->prices($local,$saved['cid'])==$saved['terms']
                    && $offer['prices']==$saved['terms']['prices'] && $offer['setup']==$saved['terms']['setup']
                    && ($saved['base_digest'] ?? $offer['base_digest'])===$offer['base_digest']
                    && !array_diff_key($saved['options'],$fields) && !array_diff_key($fields,$saved['options']));
                [$original,$links,$limits]=$this->buildOptions(['options'=>$saved['options'],'prices'=>$saved['terms']['prices']],$saved['cid'],$fields);
                self::verifyLinks($row,$links);
                if ($mode==='product-resync') {
                    // Existing order snapshots retain the old definitions. Replace only
                    // changed fields on the product and never edit or delete the old rows.
                    $reuse=[];
                    foreach ($offer['options'] as $fid=>$field) {
                        if (($saved['options'][$fid] ?? null)===$field) $reuse[$fid]=$original[$fid];
                    }
                    [$mapping,$links,$newLimits]=$this->buildOptions($offer,$saved['cid'],$reuse);
                    foreach ($limits as $key=>$limit) {
                        if ((int)($module[$key] ?? -1)===$limit && !isset($newLimits[$key])) $module[$key]=0;
                    }
                    foreach ($newLimits as $key=>$limit) {
                        if (!isset($module[$key]) || (int)$module[$key]===($limits[$key] ?? null)) $module[$key]=$limit;
                    }
                    $module['wls_forms']=$mapping;
                    $write=['addons'=>implode(',',$links['addon_ids']),'requirements'=>implode(',',$links['requirement_ids'])];
                    $saved['options']=$offer['options'];
                } else {
                    AdminGuard::ensure($offer['options']===$saved['options']);
                    if ($mode==='product-publish') {
                        $review=$this->publication($id,$saved,$offer['category_id'],CatalogPortal::groups(),$row,$saved['terms']);
                        AdminGuard::ensure(hash_equals($review['snapshot'],$offer['publish_snapshot'] ?? ''));
                        // UpdateProduct would run the module save hook with an empty configuration.
                        // Only change the two storefront flags, leaving paid provisioning untouched.
                        $flags=['status'=>'active','visibility'=>'visible'];
                        AdminGuard::ensure(\Products::set($local,$flags));
                        $after=$this->row($local);
                        $this->checkBinding($after,$id);
                        foreach (['module_data','options','category','addons','requirements','type'] as $key) {
                            AdminGuard::ensure(($after[$key] ?? null)===($row[$key] ?? null));
                        }
                        AdminGuard::ensure($after['status']==='active' && $after['visibility']==='visible'
                            && $this->prices($local,$saved['cid'])==$saved['terms']);
                        return;
                    }
                    if ($mode==='identify') {
                        AdminGuard::ensure(empty($saved['base_digest']) || empty($saved['category_id']));
                        $saved['review']=$locked;
                    } elseif ($mode==='product-revalidate') {
                        AdminGuard::ensure($locked && empty($options['auto_install']));
                        $module['wls_review']=false;
                        $options['auto_install']=$saved['resume_auto'] ?? 1;
                    } else {
                        AdminGuard::ensure($mode==='reprice' && !$locked && $pricing && !empty($settings['automatic'])
                            && $this->store->get('pricing_settings')===$settings && !empty($saved['base_digest']));
                        $prices=$offer['new_terms'];
                        $this->writePrices(['local_id'=>$local]+$prices,$saved['cid'],false);
                        $saved['terms']=$prices;
                        $saved['pricing']=$pricing->details;
                    }
                }
                $saved['category_id']=$offer['category_id'];
                $saved['reseller_exclusive']=Catalog::isResellerExclusive((int)$offer['category_id']);
                $saved['discount_eligible']=!$saved['reseller_exclusive'];
                if ($mode==='reprice' && !$saved['reseller_exclusive']) {
                    $saved['reseller_discount_rate']=(int)($offer['reseller_discount_rate'] ?? 0);
                }
                $saved['base_digest']=$offer['base_digest'];
            }
            if (!in_array($mode,['reprice','identify'],true)) {
                $write+=['module_data'=>json_encode($module,JSON_THROW_ON_ERROR),'options'=>json_encode($options,JSON_THROW_ON_ERROR)];
                AdminGuard::ensure(\Products::set($local,$write));
                $after=$this->row($local);
                $this->checkBinding($after,$id);
                AdminGuard::ensure($after['module_data']===$module && $after['options']===$options);
                if (isset($links)) self::verifyLinks($after,$links);
                $saved['review']=$module['wls_review'];
            }
            $this->store->put("catalog.product.$id",$saved);
        }));
    }

    // Products::get caches the first result for this request. Verify against the actual stored row.
    private function row(int $id,bool $allowMissing=false): array
    {
        $query = \WDB::select()->from('products')->where('id','=',$id);
        // WISECP returns false for an empty SELECT. Only previous() can
        // accept that result, after a separate aggregate confirms absence.
        $row = $query->build() ? $query->getAssoc() : [];
        if (!$row && $allowMissing) return [];
        if (!$row) throw new DomainException('Missing local product.');
        foreach (['module_data','options'] as $key) {
            $row[$key] = !empty($row[$key]) ? json_decode($row[$key],true,512,JSON_THROW_ON_ERROR) : [];
        }
        return $row;
    }

    private function verify(array $item,bool $new): void
    {
        $row = $this->row($item['local_id']);
        $this->checkBinding($row,$item['id']);
        if ($new && ($row['options']['auto_install'] ?? null) !== ($item['warnings'] ? 0 : 1)) {
            throw new DomainException('Automatic setup setting was not saved.');
        }
    }

    private function checkBinding(array $row,int $id): void
    {
        if (($row['module'] ?? null) !== self::MODULE || (int)($row['options']['server_id'] ?? 0) !== $this->api->serverId()
            || (int)($row['module_data']['wls_product_id'] ?? 0) !== $id) {
            throw new DomainException('Product binding changed.');
        }
    }

    private function prices(int $local,int $cid): array
    {
        return self::priceTerms(\Products::get_prices('periodicals','products',$local),$cid);
    }

    public static function priceTerms(array $rows,int $cid): array
    {
        $prices = $setup = [];
        foreach ($rows as $row) {
            if ((int)$row['cid'] !== $cid) continue;
            $cycle = PlanChange::cycle($row);
            if (!$cycle || isset($prices[$cycle])) throw new DomainException('Ambiguous local prices.');
            $amount=CatalogPricing::decimal($row['amount']);
            $fee=CatalogPricing::decimal($row['setup'] ?? 0);
            $prices[$cycle]=bcadd($amount,'0',2);
            $setup[$cycle]=bcadd($fee,'0',2);
            // Do not truncate local edits below one cent to an apparently matching amount.
            if (bccomp($amount,$prices[$cycle],8) || bccomp($fee,$setup[$cycle],8)) {
                throw new DomainException('A local price has additional precision.');
            }
        }
        ksort($prices);
        ksort($setup);
        return compact('prices','setup');
    }

    private function writePrices(array $item,int $cid,bool $new): void
    {
        $local = $item['local_id'];
        $existing = [];
        foreach (\Products::get_prices('periodicals','products',$local) as $row) {
            $cycle = PlanChange::cycle($row);
            if ($cycle && isset($item['prices'][$cycle]) && (int)$row['cid'] === $cid) {
                $existing[$cycle] = (int)$row['id'];
            } elseif ($new && !\Products::set_price($row['id'],['status'=>0])) {
                throw new DomainException('Unable to disable default period.');
            }
        }
        foreach ($item['prices'] as $cycle=>$amount) {
            [$time,$period] = Catalog::TERMS[$cycle];
            if (!\Products::price_given($amount)) throw new DomainException('Invalid sale price.');
            $data = compact('cid','amount','time','period') + ['owner'=>'products','owner_id'=>$local,
                'type'=>'periodicals','status'=>1,'setup'=>$item['setup'][$cycle]];
            $ok = isset($existing[$cycle]) ? \Products::set_price($existing[$cycle],$data) : \Products::insert_price($data);
            if (!$ok) throw new DomainException('Unable to save price.');
        }
        \Products::align_price_terms(array_filter(\Products::get_prices('periodicals','products',$local),
            static fn($row)=>(int)$row['cid']===$cid));
        if ($this->prices($local,$cid) != ['prices'=>$item['prices'],'setup'=>$item['setup']]) {
            throw new DomainException('Stored pricing mismatch.');
        }
    }

    private function linkUpgrades(array $items): void
    {
        foreach ($items as $item) {
            if (!in_array($item['status'],['draft','published'],true) || !$item['location_id'] || !$item['series_id']) continue;
            $targets = [];
            foreach ($item['upgrade_ids'] as $id) {
                $target = $this->store->get('catalog.product.'.Catalog::id($id));
                if (!$target || $target['location_id'] !== $item['location_id'] || $target['series_id'] !== $item['series_id']
                    || $target['local_id'] === $item['local_id']) continue;
                if (!$this->previous((int)$id)) continue;
                $targets[] = $target['local_id'];
            }
            if ($targets && !\Products::set($item['local_id'],['upgrade'=>1,'upgradeable_products'=>implode(',',array_unique($targets))])) {
                throw new DomainException('Unable to link upgrade targets.');
            }
        }
    }
}
