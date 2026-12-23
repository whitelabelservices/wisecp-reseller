<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

use DomainException;

defined('CORE_FOLDER') or exit;

final class Reseller
{
    public const CATEGORY_ID = 77;
    public const CACHE_TTL = 600;
    public const STATUSES = ['none','applied','active','refused','closed','on_hold','unavailable'];
    public const PLANS = ['starter','silver','gold'];
    public const EARNED_BY = ['servers','topup','granted'];
    public const EVENTS = ['joined','upgrade','downgrade'];
    public const PANELS = ['whmcs','wisecp','own','none'];

    private const CACHE_KEYS = [
        'status'=>'reseller.status',
        'plans'=>'reseller.plans',
        'services'=>'reseller.services',
        'history'=>'reseller.history',
        'packages'=>'reseller.packages',
    ];
    private const GEN_KEY = 'reseller.gen';

    public function __construct(private ApiClient $api, private Store $store) {}

    public static function isExclusiveCategory(?int $categoryId): bool
    {
        return $categoryId === self::CATEGORY_ID;
    }

    /** Apply reseller plan discount percentage (0..99) to a positive decimal list cost using exact BCMath. */
    public static function discountedCost(string $listCost,int $discountRate): string
    {
        $cost=CatalogPricing::decimal($listCost);
        if ($discountRate<=0 || $discountRate>=100 || !function_exists('bcmul')) return $cost;
        $factor=bcdiv((string)(100-$discountRate),'100',8);
        return bcmul($cost,$factor,8);
    }

    /**
     * Return the active reseller tier discount for standard products (never category #77).
     * Fails closed to rate=0 on any API error, non-active status, or inactive discount flag.
     * @return array{rate:int,plan_key:?string,plan_name:?string}
     */
    public function activeDiscount(): array
    {
        $none=['rate'=>0,'plan_key'=>null,'plan_name'=>null];
        try {
            $summary=$this->summary(false);
        } catch (\Throwable) {
            return $none;
        }
        $plan=$summary['plan'] ?? null;
        if (($summary['status'] ?? '')!=='active' || !is_array($plan) || empty($plan['discount_active'])) {
            return $none;
        }
        $rate=(int)($plan['discount_rate'] ?? 0);
        if ($rate<=0 || $rate>=100) return $none;
        return ['rate'=>$rate,'plan_key'=>$plan['key'] ?? null,'plan_name'=>$plan['name'] ?? null];
    }

    private function generation(): int
    {
        $val=$this->store->get(self::GEN_KEY,0);
        return is_int($val) && $val>=0 ? $val : 0;
    }

    public function invalidate(): void
    {
        $this->store->locked('reseller.cache',function (): void {
            foreach (self::CACHE_KEYS as $key) {
                $this->store->delete($key);
            }
            $this->store->put(self::GEN_KEY,$this->generation()+1);
        });
    }

    private function cached(string $name,string $path,bool $refresh): array
    {
        $key=self::CACHE_KEYS[$name];
        if (!$refresh) {
            $entry=$this->store->get($key,[]);
            if (is_array($entry) && isset($entry['at'],$entry['data'])
                && is_int($entry['at']) && is_array($entry['data'])
                && $entry['at'] > time() - self::CACHE_TTL && $entry['at'] <= time() + 60) {
                return $entry['data'];
            }
        }
        $genBefore=$this->generation();
        $data=$this->api->callReseller('GET',$path);
        $this->store->locked('reseller.cache',function () use ($key,$data,$genBefore): void {
            // Do not overwrite a cache invalidated by an overlapping apply() or refresh().
            if ($this->generation()===$genBefore) {
                $this->store->put($key,['at'=>time(),'data'=>$data]);
            }
        });
        return $data;
    }

    /** Admin-only text sanitizer: strips HTML/control chars without white-label redaction of hostnames/words. */
    private static function str(mixed $value,int $max=190): ?string
    {
        if (!is_scalar($value) || is_bool($value)) return null;
        $clean=strip_tags(html_entity_decode((string)$value,ENT_QUOTES|ENT_HTML5,'UTF-8'));
        $clean=(string)preg_replace('/[\x00-\x1f\x7f]+/u',' ',$clean);
        $clean=trim((string)preg_replace('/\s+/u',' ',$clean));
        if ($clean==='') return null;
        return mb_strlen($clean,'UTF-8')>$max ? mb_substr($clean,0,$max,'UTF-8') : $clean;
    }

    private static function date(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        return AdminReport::date($value);
    }

    private static function money(mixed $value): ?string
    {
        if (is_bool($value) || (!is_int($value) && !is_float($value) && !is_string($value))) return null;
        if (is_string($value) && preg_match('/^\d{1,12}(?:\.\d{1,8})?$/D',trim($value))===1) {
            return trim($value);
        }
        if (!is_numeric($value)) return null;
        $num=(float)$value;
        if (!is_finite($num) || $num < 0 || $num > 100000000) return null;
        return number_format($num,2,'.','');
    }

    private static function intOrZero(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) return 0;
        $n=(int)$value;
        return $n >= 0 ? $n : 0;
    }

    private static function currency(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $code=strtoupper(trim($value));
        return preg_match('/^[A-Z]{3}$/D',$code)===1 ? $code : null;
    }

    public static function normalizeSummary(array $raw): array
    {
        $status=is_string($raw['status'] ?? null) ? strtolower(trim($raw['status'])) : '';
        if (!in_array($status,self::STATUSES,true)) $status='unavailable';
        $app=is_array($raw['application'] ?? null) ? $raw['application'] : [];
        $application=[
            'applied_at'=>self::date($app['applied_at'] ?? null),
            'decided_at'=>self::date($app['decided_at'] ?? null),
            'can_apply'=>!empty($app['can_apply']),
            'can_apply_from'=>self::date($app['can_apply_from'] ?? null),
        ];
        $plan=null;
        if ($status==='active' && is_array($raw['plan'] ?? null)) {
            $p=$raw['plan'];
            $pKey=is_string($p['key'] ?? null) ? strtolower(trim($p['key'])) : '';
            if (in_array($pKey,self::PLANS,true)) {
                $earned=is_string($p['earned_by'] ?? null) ? strtolower(trim($p['earned_by'])) : '';
                $downgrade=null;
                if (is_array($p['downgrade'] ?? null)) {
                    $dg=$p['downgrade'];
                    $dgTo=is_string($dg['to'] ?? null) ? strtolower(trim($dg['to'])) : '';
                    if (in_array($dgTo,self::PLANS,true)) {
                        $downgrade=[
                            'date'=>self::date($dg['date'] ?? null),
                            'to'=>$dgTo,
                            'servers_needed_to_keep'=>self::intOrZero($dg['servers_needed_to_keep'] ?? 0),
                        ];
                    }
                }
                $plan=[
                    'key'=>$pKey,
                    'name'=>self::str($p['name'] ?? ucfirst($pKey),60) ?? ucfirst($pKey),
                    'discount_rate'=>min(100,self::intOrZero($p['discount_rate'] ?? 0)),
                    'earned_by'=>in_array($earned,self::EARNED_BY,true) ? $earned : 'servers',
                    'permanent'=>!empty($p['permanent']),
                    'valid_until'=>self::date($p['valid_until'] ?? null),
                    'discount_active'=>!empty($p['discount_active']),
                    'downgrade'=>$downgrade,
                ];
            }
        }
        $next=null;
        if (is_array($raw['next_plan'] ?? null)) {
            $np=$raw['next_plan'];
            $npKey=is_string($np['key'] ?? null) ? strtolower(trim($np['key'])) : '';
            if (in_array($npKey,self::PLANS,true)) {
                $next=[
                    'key'=>$npKey,
                    'name'=>self::str($np['name'] ?? ucfirst($npKey),60) ?? ucfirst($npKey),
                    'discount_rate'=>min(100,self::intOrZero($np['discount_rate'] ?? 0)),
                    'servers_from'=>self::intOrZero($np['servers_from'] ?? 0),
                    'servers_needed'=>self::intOrZero($np['servers_needed'] ?? 0),
                    'progress_percent'=>min(100,self::intOrZero($np['progress_percent'] ?? 0)),
                ];
            }
        }
        $savings=null;
        if (is_array($raw['savings'] ?? null)) {
            $sv=$raw['savings'];
            $svCur=self::currency($sv['currency'] ?? null);
            if ($svCur!==null) {
                $savings=[
                    'currency'=>$svCur,
                    'list_monthly'=>self::money($sv['list_monthly'] ?? null),
                    'current_monthly'=>self::money($sv['current_monthly'] ?? null),
                    'saving_monthly'=>self::money($sv['saving_monthly'] ?? null),
                    'saving_yearly'=>self::money($sv['saving_yearly'] ?? null),
                ];
            }
        }
        $goldTopup=null;
        if (is_array($raw['gold_topup'] ?? null)) {
            $gt=$raw['gold_topup'];
            $gtCur=self::currency($gt['currency'] ?? null);
            $gtAmt=self::money($gt['amount'] ?? null);
            if ($gtCur!==null && $gtAmt!==null) $goldTopup=['amount'=>$gtAmt,'currency'=>$gtCur];
        }
        return [
            'registered'=>!empty($raw['registered']),
            'status'=>$status,
            'is_reseller'=>!empty($raw['is_reseller']),
            'application'=>$application,
            'plan'=>$plan,
            'next_plan'=>$next,
            'servers'=>['counted'=>self::intOrZero($raw['servers']['counted'] ?? 0)],
            'savings'=>$savings,
            'gold_topup'=>$goldTopup,
            'reseller_packages'=>['can_order'=>!empty($raw['reseller_packages']['can_order'])],
        ];
    }

    public static function normalizePlans(array $raw): array
    {
        $plans=[];
        foreach (is_array($raw['plans'] ?? null) ? $raw['plans'] : [] as $row) {
            if (!is_array($row)) continue;
            $key=is_string($row['key'] ?? null) ? strtolower(trim($row['key'])) : '';
            if (!in_array($key,self::PLANS,true)) continue;
            $topup=null;
            if (is_array($row['topup'] ?? null)) {
                $tCur=self::currency($row['topup']['currency'] ?? null);
                $tAmt=self::money($row['topup']['amount'] ?? null);
                if ($tCur!==null && $tAmt!==null) $topup=['amount'=>$tAmt,'currency'=>$tCur];
            }
            $benefits=[];
            foreach (is_array($row['benefits'] ?? null) ? array_slice($row['benefits'],0,12) : [] as $b) {
                $label=self::str($b,120);
                if ($label!==null) $benefits[]=$label;
            }
            $plans[]=[
                'key'=>$key,
                'name'=>self::str($row['name'] ?? ucfirst($key),60) ?? ucfirst($key),
                'discount_rate'=>min(100,self::intOrZero($row['discount_rate'] ?? 0)),
                'servers_from'=>self::intOrZero($row['servers_from'] ?? 0),
                'servers_to'=>isset($row['servers_to']) && $row['servers_to']!==null ? self::intOrZero($row['servers_to']) : null,
                'topup'=>$topup,
                'benefits'=>$benefits,
                'current'=>!empty($row['current']),
            ];
        }
        return [
            'plans'=>$plans,
            'grace_days'=>self::intOrZero($raw['grace_days'] ?? 30),
            'discount_scope'=>self::str($raw['discount_scope'] ?? 'all_services',40) ?? 'all_services',
        ];
    }

    public static function normalizePackages(array $raw): array
    {
        $currency=self::currency($raw['currency'] ?? null) ?? 'USD';
        $packages=[];
        foreach (is_array($raw['packages'] ?? null) ? $raw['packages'] : [] as $row) {
            if (!is_array($row)) continue;
            $productId=self::intOrZero($row['product_id'] ?? 0);
            if ($productId<=0) continue;
            $categoryId=isset($row['category_id']) ? self::intOrZero($row['category_id']) : self::CATEGORY_ID;
            $exclusive=self::isExclusiveCategory($categoryId);
            $prices=[];
            foreach (['monthly','quarterly','semiannually','annually'] as $cycle) {
                $term=$row['prices'][$cycle] ?? null;
                if (!is_array($term)) continue;
                $price=self::money($term['price'] ?? null);
                if ($price===null) continue;
                $setup=self::money($term['setup'] ?? 0) ?? '0.00';
                $prices[$cycle]=['price'=>$price,'setup'=>$setup];
            }
            $packages[]=[
                'product_id'=>$productId,
                'category_id'=>$categoryId,
                'name'=>self::str($row['name'] ?? ('#'.$productId),80) ?? ('#'.$productId),
                'location'=>strtolower((string)(self::str($row['location'] ?? 'other',10) ?? 'other')),
                'city'=>self::str($row['city'] ?? '',60) ?? '',
                'cpu'=>self::intOrZero($row['cpu'] ?? 0),
                'ram_gb'=>self::intOrZero($row['ram_gb'] ?? 0),
                'disk_gb'=>self::intOrZero($row['disk_gb'] ?? 0),
                'traffic_tb'=>self::intOrZero($row['traffic_tb'] ?? 0),
                'port'=>self::str($row['port'] ?? '',40) ?? '',
                'prices'=>$prices,
                'reseller_exclusive'=>$exclusive,
                'discount_eligible'=>!$exclusive,
            ];
        }
        $meta=$raw['pagination'] ?? $raw['meta'] ?? $raw;
        $incomplete=!empty($meta['has_more']) || !empty($meta['next_page']) || (($meta['total_pages'] ?? 1) > 1);
        return [
            'can_order'=>!empty($raw['can_order']),
            'currency'=>$currency,
            'packages'=>$packages,
            'incomplete'=>$incomplete,
        ];
    }

    /** @param list<int> $exclusiveProductIds */
    public static function normalizeServices(array $raw,array $exclusiveProductIds=[]): array
    {
        $exclusiveMap=[];
        foreach ($exclusiveProductIds as $pid) {
            $n=(int)$pid;
            if ($n>0) $exclusiveMap[$n]=true;
        }
        $currency=self::currency($raw['currency'] ?? null);
        $rawList=is_array($raw['services'] ?? null) ? $raw['services'] : [];
        $services=[];
        foreach (array_slice($rawList,0,500) as $row) {
            if (!is_array($row)) continue;
            $id=self::intOrZero($row['id'] ?? 0);
            if ($id<=0) continue;
            $productId=self::intOrZero($row['product_id'] ?? 0);
            $categoryId=isset($row['category_id']) ? self::intOrZero($row['category_id']) : null;
            $exclusive=self::isExclusiveCategory($categoryId) || ($productId>0 && isset($exclusiveMap[$productId]));
            $services[]=[
                'id'=>$id,
                'product_id'=>$productId,
                'category_id'=>$categoryId,
                'product'=>self::str($row['product'] ?? '',120) ?? '—',
                'hostname'=>self::str($row['hostname'] ?? '',190) ?? '—',
                'status'=>self::str($row['status'] ?? '',40) ?? '—',
                'billing_cycle'=>self::str($row['billing_cycle'] ?? '',40) ?? '—',
                'amount'=>self::money($row['amount'] ?? null),
                'next_due'=>self::date($row['next_due'] ?? null),
                'counts_towards_plan'=>!empty($row['counts_towards_plan']),
                // Category 77 / reseller-exclusive packages carry base pricing and never receive plan discounts.
                'discount_rate'=>$exclusive ? 0 : min(100,self::intOrZero($row['discount_rate'] ?? 0)),
                'discount_amount'=>$exclusive ? '0.00' : (self::money($row['discount_amount'] ?? 0) ?? '0.00'),
                'reseller_exclusive'=>$exclusive,
                'discount_eligible'=>!$exclusive,
            ];
        }
        $total=self::intOrZero($raw['total'] ?? count($rawList));
        return [
            'currency'=>$currency,
            'total'=>$total,
            'counted'=>self::intOrZero($raw['counted'] ?? 0),
            'services'=>$services,
            'truncated'=>$total>count($services) || count($rawList)>500,
        ];
    }

    public static function normalizeHistory(array $raw): array
    {
        $items=[];
        foreach (is_array($raw['history'] ?? null) ? array_slice($raw['history'],0,200) : [] as $row) {
            if (!is_array($row)) continue;
            $event=is_string($row['event'] ?? null) ? strtolower(trim($row['event'])) : '';
            if (!in_array($event,self::EVENTS,true)) continue;
            $from=is_string($row['from'] ?? null) && in_array(strtolower(trim($row['from'])),self::PLANS,true)
                ? strtolower(trim($row['from'])) : null;
            $to=is_string($row['to'] ?? null) && in_array(strtolower(trim($row['to'])),self::PLANS,true)
                ? strtolower(trim($row['to'])) : null;
            $items[]=[
                'date'=>self::date($row['date'] ?? null),
                'event'=>$event,
                'from'=>$from,
                'to'=>$to,
                'servers'=>isset($row['servers']) && $row['servers']!==null ? self::intOrZero($row['servers']) : null,
            ];
        }
        return $items;
    }

    private function localExclusiveIds(): array
    {
        $ids=[];
        foreach ($this->store->entries('catalog.product.',5000) as $key=>$saved) {
            if (!is_array($saved)) continue;
            $catId=isset($saved['category_id']) ? (int)$saved['category_id'] : null;
            if (!empty($saved['reseller_exclusive']) || self::isExclusiveCategory($catId)) {
                $pid=(int)substr($key,strlen('catalog.product.'));
                if ($pid>0) $ids[]=$pid;
            }
        }
        return $ids;
    }

    public function summary(bool $refresh=false): array
    {
        return self::normalizeSummary($this->cached('status','/reseller',$refresh));
    }

    public function plans(bool $refresh=false): array
    {
        return self::normalizePlans($this->cached('plans','/reseller/plans',$refresh));
    }

    public function packages(bool $refresh=false): array
    {
        return self::normalizePackages($this->cached('packages','/reseller/packages',$refresh));
    }

    /** @param list<int> $exclusiveProductIds */
    public function services(bool $refresh=false,array $exclusiveProductIds=[]): array
    {
        return self::normalizeServices($this->cached('services','/reseller/services',$refresh),$exclusiveProductIds);
    }

    public function history(bool $refresh=false): array
    {
        return self::normalizeHistory($this->cached('history','/reseller/history',$refresh));
    }

    /** @param list<int> $availableCategoryIds */
    public function overview(bool $refresh=false,array $availableCategoryIds=[]): array
    {
        $out=[
            'error'=>null,
            'summary'=>null,
            'plans'=>null,
            'plans_error'=>false,
            'packages'=>null,
            'packages_error'=>false,
            'services'=>null,
            'services_error'=>false,
            'history'=>[],
            'history_error'=>false,
            'cache_at'=>null,
            'has_cat77'=>false,
            'store_currency'=>null,
            'usd_rate'=>null,
        ];
        try {
            $out['summary']=$this->summary($refresh);
            $meta=$this->store->get(self::CACHE_KEYS['status'],[]);
            $out['cache_at']=is_int($meta['at'] ?? null) ? $meta['at'] : null;
        } catch (DomainException $error) {
            $code=$error->getMessage();
            $out['error']=in_array($code,ApiClient::RESELLER_ERRORS,true) ? $code : 'reseller_error';
            return $out;
        } catch (\Throwable) {
            $out['error']='reseller_error';
            return $out;
        }
        if ($out['summary']['status']==='unavailable') return $out;
        $surfaceOwner=static function (\Throwable $e) use (&$out): void {
            if ($e instanceof DomainException && $e->getMessage()==='owner_only') $out['error']='owner_only';
        };
        try {
            $out['plans']=$this->plans($refresh);
        } catch (\Throwable $e) {
            $surfaceOwner($e);
            $out['plans_error']=true;
        }
        $exclusiveIds=$this->localExclusiveIds();
        try {
            $out['packages']=$this->packages($refresh);
            $cat77Pkgs=array_filter($out['packages']['packages'],static fn($p)=>(int)($p['category_id'] ?? 0)===self::CATEGORY_ID);
            foreach ($cat77Pkgs as $p) $exclusiveIds[]=(int)$p['product_id'];
            $catInPortal=!$availableCategoryIds || in_array(self::CATEGORY_ID,$availableCategoryIds,true);
            $out['has_cat77']=!empty($out['packages']['can_order']) && $catInPortal && !empty($cat77Pkgs);
        } catch (\Throwable $e) {
            $surfaceOwner($e);
            $out['packages_error']=true;
        }
        if ($out['error']==='owner_only') return $out;
        $exclusiveIds=array_values(array_unique($exclusiveIds));
        try {
            $out['services']=$this->services($refresh,$exclusiveIds);
        } catch (\Throwable $e) {
            $surfaceOwner($e);
            $out['services_error']=true;
        }
        try {
            $out['history']=$this->history($refresh);
        } catch (\Throwable $e) {
            $surfaceOwner($e);
            $out['history_error']=true;
        }
        if ($out['packages'] && ($out['packages']['currency'] ?? '')==='USD') {
            try {
                $policy=ShopPricing::resolve('USD',0);
                $out['store_currency']=$policy['currency'];
                $out['usd_rate']=$policy['rate'];
            } catch (\Throwable) {}
        }
        return $out;
    }

    public static function validateSite(string $site): bool
    {
        if ($site==='') return true;
        if (mb_strlen($site,'UTF-8')>190 || preg_match('/[\x00-\x20\x7f<>]/',$site)===1) return false;
        if (str_contains($site,'://')) {
            $scheme=strtolower((string)parse_url($site,PHP_URL_SCHEME));
            $host=parse_url($site,PHP_URL_HOST);
            return in_array($scheme,['http','https'],true) && is_string($host) && $host!==''
                && (bool)filter_var($site,FILTER_VALIDATE_URL);
        }
        return preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD',$site)===1;
    }

    public function apply(array $in): array
    {
        $about=trim(is_string($in['about'] ?? null) ? $in['about'] : '');
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$about)===1) throw new DomainException('invalid_form');
        $len=mb_strlen($about,'UTF-8');
        if ($len<10) throw new DomainException('about_too_short');
        if ($len>1000) throw new DomainException('text_too_long');
        $site=trim(is_string($in['site'] ?? null) ? $in['site'] : '');
        if (mb_strlen($site,'UTF-8')>190) throw new DomainException('text_too_long');
        if (!self::validateSite($site)) throw new DomainException('invalid_form');
        $payload=['about'=>$about,'panel'=>'wisecp'];
        if ($site!=='') $payload['site']=$site;
        return $this->store->locked('reseller.apply',function () use ($payload): array {
            $raw=$this->api->callReseller('POST','/reseller/apply',$payload);
            $this->invalidate();
            $complete=is_string($raw['status'] ?? null)
                && in_array(strtolower(trim($raw['status'])),self::STATUSES,true)
                && is_array($raw['application'] ?? null)
                && is_array($raw['servers'] ?? null);
            if ($complete) {
                $this->store->put(self::CACHE_KEYS['status'],['at'=>time(),'data'=>$raw]);
            }
            return self::normalizeSummary($raw);
        });
    }
}
