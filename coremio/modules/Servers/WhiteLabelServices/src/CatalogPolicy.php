<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use Throwable;
defined('CORE_FOLDER') or exit;

final class CatalogPolicy
{
    private array $categoryProducts=[];
    public function __construct(private ApiClient $api,private Store $store) {}

    public function read(): array
    {
        $settings=$this->store->get('pricing_settings',[]);
        return ['round99'=>!empty($settings['round99']),'automatic'=>!empty($settings['automatic']),
            'threshold'=>$settings['threshold'] ?? '1','last'=>$this->store->get('pricing_run',[]),
            'allowed'=>\Admin::isPrivilege(['AUTOMATION_SETTINGS'])];
    }

    private static function enabled(mixed $flag): bool
    {
        AdminGuard::ensure(in_array($flag,[null,'0','1'],true));
        return $flag==='1';
    }

    public function run(string $action,array $in): array
    {
        AdminGuard::ensure(\Admin::isPrivilege(['PRODUCTS_OPERATION']));
        if ($action==='pricing-save') {
            AdminGuard::ensure(\Admin::isPrivilege(['AUTOMATION_SETTINGS']));
            $threshold=CatalogPricing::decimal($in['pricing_threshold'] ?? null);
            AdminGuard::ensure(bccomp($threshold,'0.1',8)>=0 && bccomp($threshold,'50',8)<=0);
            $settings=['automatic'=>self::enabled($in['pricing_automatic'] ?? null),
                'round99'=>self::enabled($in['pricing_round99'] ?? null),'threshold'=>$threshold];
            $this->store->locked('pricing',function() use ($settings) {
                $this->store->put('pricing_settings',$settings);
                $this->store->delete('pricing_run');
            });
            return [];
        }
        AdminGuard::ensure(in_array($action,['product-resync','product-revalidate','product-lock','product-publish','product-specs-sync'],true));
        $publish=$action==='product-publish';
        if ($publish) {
            AdminGuard::ensure(($in['confirm'] ?? '')==='1' && !isset($in['product_ref'])
                && is_string($in['publish_snapshot'] ?? null) && preg_match('/^[0-9a-f]{64}$/D',$in['publish_snapshot'])===1);
        }
        if (isset($in['product_ref'])) {
            AdminGuard::ensure(is_string($in['product_ref']) && preg_match('/^([1-9][0-9]*)-([1-9][0-9]*)$/D',$in['product_ref'],$match)===1);
            $in['product_id']=$match[1];
            $in['local_id']=$match[2];
        }
        $id=AdminGuard::id($in['product_id'] ?? null);
        $category=AdminGuard::id($in['category_id'] ?? null);
        $saved=$this->store->get("catalog.product.$id",[]);
        AdminGuard::ensure(($saved['local_id'] ?? null)===AdminGuard::id($in['local_id'] ?? null)
            && ($saved['category_id'] ?? $category)===$category);
        if ($action==='product-specs-sync') {
            $catalog=new Catalog($this->api);
            $plan=$catalog->plan((string)$id)['product'] ?? [];
            $description=CatalogPortal::text((string)($plan['description'] ?? ''));
            if ($description==='') {
                $items=array_column($catalog->products((string)$category),null,'id');
                $description=CatalogPortal::text((string)($items[$id]['description'] ?? ''));
            }
            $specs=CatalogPortal::specs($description);
            $updateFeatures=self::enabled($in['update_features'] ?? '1');
            $res=(new CatalogNative($this->api))->syncSpecs($id,$saved,$specs,$updateFeatures);
            return ['items'=>[['product_id'=>$id,'local_id'=>$saved['local_id'],'status'=>'ok','specs'=>$specs,'diff'=>$res['diff'],'updated_langs'=>$res['updated_langs']]]];
        }
        if ($publish) {
            AdminGuard::ensure(($saved['category_id'] ?? null)===$category && ($saved['review'] ?? true)===false
                && !empty($saved['base_digest']) && !empty($saved['terms']['prices']));
        }
        $offer=[];
        if ($action!=='product-lock') {
            $source=ShopPricing::source($this->api);
            $offer=$this->offer($saved,$id,$category,$source);
            if ($publish) {
                $shop=ShopPricing::resolve($source,0);
                AdminGuard::ensure($shop['currency_id']===$saved['cid'] && $shop['currency']===$saved['pricing']['currency']);
                $offer['publish_snapshot']=$in['publish_snapshot'];
            }
        }
        (new CatalogNative($this->api))->maintain($id,$saved,$action,$offer);
        return ['items'=>[['product_id'=>$id,'local_id'=>$saved['local_id'],'status'=>$publish?'published':'ok']]];
    }

    private function offer(array $saved,int $id,int $category,string $source,?CatalogPricing $next=null): array
    {
        $pricing=new CatalogPricing($saved['pricing']);
        $options=new CatalogPricing($saved['option_pricing'] ?? $saved['pricing']);
        foreach ([$pricing,$options] as $policy) {
            AdminGuard::ensure($policy->details['source_currency']===$source
                && (array_column(\Money::getCurrencies(),'code','id')[$saved['cid']] ?? null)===$policy->details['currency']);
        }
        $catalog=new Catalog($this->api);
        if (!isset($this->categoryProducts[$category])) {
            $this->categoryProducts[$category]=array_column($catalog->products((string)$category),null,'id');
        }
        $items=$this->categoryProducts[$category];
        AdminGuard::ensure(isset($items[$id]));
        $plan=$catalog->plan((string)$id)['product'];
        $savedDiscount=Catalog::isResellerExclusive($category) ? 0 : (int)($saved['reseller_discount_rate'] ?? 0);
        $offer=Catalog::offer($items[$id],$plan,$category,$pricing,$options,$savedDiscount);
        if ($next) {
            $activeDiscount=Catalog::isResellerExclusive($category) ? 0 : (new Reseller($this->api,$this->store))->activeDiscount()['rate'];
            $updated=Catalog::offer($items[$id],$plan,$category,$next,$options,$activeDiscount);
            $offer['new_terms']=['prices'=>$updated['prices'],'setup'=>$updated['setup']];
            $offer['reseller_discount_rate']=$activeDiscount;
        }
        return ['category_id'=>$category]+$offer;
    }

    /** Versions before 0.3 stored no upstream category or cost digest. Never modify the local product here. */
    public function backfill(float $deadline=INF): void
    {
        $state=$this->store->get('catalog.backfill',[]);
        if (microtime(true)>=$deadline || ($state['next']??0)>time()) return;
        $cursor=(int)($state['cursor']??0);
        $rows=[];
        foreach ($this->store->entries('catalog.product.',5000) as $key=>$saved) {
            if (!empty($saved['category_id']) && !empty($saved['base_digest'])) continue;
            $id=Catalog::id(substr($key,16));
            if ($id>$cursor) $rows[$id]=$saved;
        }
        ksort($rows,SORT_NUMERIC);
        $count=0;
        $source=null;
        $next=0;
        $retry=false;
        foreach ($rows as $id=>$saved) {
            if (microtime(true)>=$deadline || $count>=5) { $next=$cursor; break; }
            $previousCursor=$cursor;
            $cursor=$id;
            ++$count;
            try {
                $native=new CatalogNative($this->api);
                if ($native->previous($id)!==$saved) continue;
                $source??=ShopPricing::source($this->api);
                $plan=(new Catalog($this->api))->plan((string)$id)['product']??[];
                $category=Catalog::id($plan['category_id']??null);
                AdminGuard::ensure(($saved['category_id']??$category)===$category);
                $offer=$this->offer($saved,$id,$category,$source);
                $native->maintain($id,$saved,'identify',$offer);
            } catch (Throwable $error) {
                if ((int)$error->getCode()===429) { $next=$previousCursor; $retry=true; break; }
                // A stale link or changed price remains unqualified for automatic repricing or import.
                continue;
            }
        }
        $this->store->put('catalog.backfill',['cursor'=>$next,'next'=>time()+($next || $retry?60:86400)]);
    }

    /** Resume a daily scan in product-id order. Writes can change Store::entries order. */
    public function tick(float $deadline=INF): void
    {
        $this->backfill($deadline);
        $settings=$this->store->get('pricing_settings',[]);
        if (($settings['automatic'] ?? false)!==true || microtime(true)>=$deadline) return;
        $state=$this->store->get('pricing_run',[]);
        $day=gmdate('Y-m-d');
        if (($state['day'] ?? '')!==$day) {
            $state=['day'=>$day,'last_id'=>0,'checked'=>0,'updated'=>0,'review'=>0,'review_ids'=>[],'finished'=>false];
        }
        if ($state['finished']) return;
        $policy=$this->store->get('policy',[]);
        $rows=[];
        foreach ($this->store->entries('catalog.product.',5000) as $key=>$saved) {
            $id=Catalog::id(substr($key,16));
            if ($id>$state['last_id']) $rows[$id]=$saved;
        }
        ksort($rows,SORT_NUMERIC);
        $this->categoryProducts=[];
        $batch=0;
        foreach ($rows as $id=>$saved) {
            if (microtime(true)>=$deadline || $batch>=10) break;
            ++$batch;
            try {
                $previous=$saved['pricing'];
                $source??=ShopPricing::source($this->api);
                $resolved=ShopPricing::resolve($source,$previous['markup']);
                AdminGuard::ensure($source===$previous['source_currency'] && $resolved['currency_id']===$saved['cid']
                    && $resolved['currency']===$previous['currency'] && bccomp($previous['rate'],'0',8)>0);
                $drift=bcdiv(bcmul(bcsub($resolved['rate'],$previous['rate'],8),'100',8),$previous['rate'],8);
                if (bccomp(ltrim($drift,'-'),$settings['threshold'],8)>=0) {
                    AdminGuard::ensure(empty($saved['review']) && !empty($saved['base_digest']));
                    $pricing=new CatalogPricing(['rate'=>$resolved['rate'],'round99'=>$settings['round99']]+$previous);
                    $offer=$this->offer($saved,$id,Catalog::id($saved['category_id'] ?? null),$source,$pricing);
                    (new CatalogNative($this->api))->maintain($id,$saved,'reprice',$offer,$pricing,$settings);
                    ++$state['updated'];
                } elseif (!empty($saved['category_id']) && isset($this->categoryProducts[(int)$saved['category_id']][$id])) {
                    $liveSpecs=CatalogPortal::specs(CatalogPortal::text((string)($this->categoryProducts[(int)$saved['category_id']][$id]['description'] ?? '')));
                    $diff=isset($saved['specs']) && is_array($saved['specs']) ? CatalogPortal::specDiff($saved['specs'],$liveSpecs) : [];
                    if ($diff) $this->store->put("spec-drift.$id",['product_id'=>$id,'local_id'=>$saved['local_id'],'diff'=>$diff,'at'=>time()]);
                    else $this->store->delete("spec-drift.$id");
                }
            } catch (Throwable $error) {
                if ((int)$error->getCode()===429) break;
                ++$state['review'];
                if (count($state['review_ids'])<50) $state['review_ids'][]=$id;
            }
            ++$state['checked'];
            $state['last_id']=$id;
            unset($rows[$id]);
        }
        $state['finished']=!$rows;
        $resolved??=[];
        $this->store->locked('pricing',function() use ($settings,$state,$policy,$resolved) {
            if ($this->store->get('pricing_settings')!==$settings) return;
            $this->store->put('pricing_run',$state);
            // Advance the alert baseline only after a complete, clean scan of the same currency pair.
            if ($state['finished'] && $state['updated'] && !$state['review'] && $resolved
                && ($policy['source_currency'] ?? null)===$resolved['source_currency']
                && ($policy['currency'] ?? null)===$resolved['currency'] && ($policy['currency_id'] ?? null)===$resolved['currency_id']
                && $this->store->get('policy')===$policy) {
                $this->store->put('policy',['rate'=>$resolved['rate'],'date'=>gmdate('c')]+$policy);
            }
        });
    }
}
