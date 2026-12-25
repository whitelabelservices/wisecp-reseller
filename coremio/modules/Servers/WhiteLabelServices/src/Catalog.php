<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined("CORE_FOLDER") or exit;

use DomainException;

require_once __DIR__.'/ClientView.php';
require_once __DIR__.'/CatalogPricing.php';
require_once __DIR__.'/CatalogPortal.php';
require_once __DIR__.'/CatalogForms.php';
require_once __DIR__.'/CatalogNative.php';

final class Catalog
{
    public const RESELLER_CATEGORY_ID = 77;
    public const EXCLUDED_CATEGORY_SLUGS = ['domains','hosting','email','dns','dedicated-servers'];
    public const TERMS = ['m'=>[1,'month'],'q'=>[3,'month'],'s'=>[6,'month'],
        'a'=>[1,'year'],'b'=>[2,'year'],'t'=>[3,'year']];

    public static function isResellerExclusive(?int $categoryId): bool
    {
        return $categoryId === self::RESELLER_CATEGORY_ID;
    }

    /** @return array{standard:list<array>,reseller:list<array>} */
    public static function splitCategories(array $categories): array
    {
        $standard=[];
        $reseller=[];
        foreach ($categories as $cat) {
            if (!is_array($cat)) continue;
            if (self::isResellerExclusive(isset($cat['id']) ? (int)$cat['id'] : null)) $reseller[]=$cat;
            else $standard[]=$cat;
        }
        return ['standard'=>$standard,'reseller'=>$reseller];
    }

    public function __construct(private ApiClient $api) {}

    public static function id(mixed $id): int
    {
        if ((!is_int($id) && !is_string($id)) || (string)(int)$id !== (string)$id || (int)$id <= 0) {
            throw new DomainException('Invalid catalog identifier or quantity.');
        }
        return (int)$id;
    }

    private function listing(string $path, string $key): array
    {
        $data = $this->api->request('GET', $path);
        $rows = $data[$key] ?? [];
        $meta = $data['pagination'] ?? $data['meta'] ?? $data;
        if (!is_array($rows) || !$rows || !empty($meta['next_page']) || !empty($meta['has_more'])
            || ($meta['total_pages'] ?? 1) > 1 || ($meta['total'] ?? 0) > count($rows)) {
            throw new DomainException('Empty or incomplete catalog.');
        }
        $seen = [];
        foreach ($rows as $row) {
            $id = self::id($row['id'] ?? null);
            if (isset($seen[$id])) throw new DomainException('Duplicate catalog identifier.');
            $seen[$id] = true;
        }
        return array_values($rows);
    }

    /**
     * Flatten nested category trees returned by GET /category (e.g. VPS.TC parent "sunucu-hizmetleri"
     * containing "vps" and "cloud" subcategories). Applies the excluded-slug filter to each node while
     * still traversing its subcategories, and guards against duplicate IDs or excessive nesting.
     * @return list<array>
     */
    public static function flattenCategories(array $rows, bool $filterExcluded = true, int $maxDepth = 5): array
    {
        $out = [];
        $seen = [];
        $walk = static function (array $items, string $prefix, ?int $parentId, int $depth) use (&$walk, &$out, &$seen, $filterExcluded, $maxDepth): void {
            if ($depth > $maxDepth) return;
            foreach ($items as $row) {
                if (!is_array($row)) continue;
                try {
                    $id = self::id($row['id'] ?? null);
                } catch (DomainException) {
                    continue;
                }
                $rawName = trim((string)($row['name'] ?? ''));
                $displayName = ($prefix !== '' && $rawName !== '') ? $prefix.' › '.$rawName : $rawName;
                $slug = strtolower(trim((string)($row['slug'] ?? '')));
                $excluded = $filterExcluded && in_array($slug, self::EXCLUDED_CATEGORY_SLUGS, true);
                if (!$excluded && !isset($seen[$id])) {
                    $seen[$id] = true;
                    $entry = $row;
                    unset($entry['subcategories']);
                    $entry['id'] = $id;
                    if ($displayName !== '') $entry['name'] = $displayName;
                    if ($parentId !== null) $entry['parent_id'] = $parentId;
                    $out[] = $entry;
                }
                if (!empty($row['subcategories']) && is_array($row['subcategories'])) {
                    $walk($row['subcategories'], $displayName !== '' ? $displayName : $prefix, $id, $depth + 1);
                }
            }
        };
        $walk($rows, '', null, 0);
        return $out;
    }

    public function categories(): array
    {
        // The public catalog also sells domains, mail, hosting and dedicated servers.
        return self::flattenCategories($this->listing('/category','categories'), true);
    }
    public function products(string $category): array
    {
        $rows = $this->listing('/category/'.self::id($category).'/product','products');
        return array_values(array_filter($rows,static function ($row) use ($category) {
            $type = strtolower((string)($row['type'] ?? ''));
            return in_array($type,['','3','vps','vds','cloud','lxc','container','virtual-server'],true)
                && (string)($row['category_id'] ?? $category) === $category && empty($row['out_of_stock']);
        }));
    }

    public function plan(string $id): array
    {
        $result = $this->api->request('GET','/order/'.self::id($id));
        if (self::id($result['product']['id'] ?? null) !== (int)$id) throw new DomainException('Wrong order form.');
        return $result;
    }

    private static function periods(array $product,array &$flex): array
    {
        if (!empty($product['out_of_stock'])) throw new DomainException('Plan is out of stock.');
        $items = $product['periods'] ?? [];
        foreach ($product['config']['product'] ?? [] as $field) {
            if (($field['id'] ?? '') === 'cycle') $items = $field['items'] ?? [];
        }
        $periods = [];
        $zeros = 0;
        foreach ($items as $row) {
            $cycle = $row['value'] ?? '';
            if (!isset(self::TERMS[$cycle]) || isset($periods[$cycle])) throw new DomainException('Invalid billing cycle.');
            if (!bccomp(CatalogPricing::decimal($row['price'] ?? ''),'0',8)) ++$zeros;
            $periods[$cycle] = $row;
        }
        if (!$periods) throw new DomainException('Missing billing periods.');
        if ($zeros) {
            if ($zeros !== count($periods) || !isset($periods['m']) || array_diff(array_keys($periods),['m','q','s','a'])
                || !preg_match('/\bFlex\b/i',(string)($product['name'] ?? ''))) {
                throw new DomainException('Missing plan price.');
            }
            [$base,$flex] = CatalogForms::flexMinimum($product);
            foreach ($periods as $symbol=>&$term) {
                if (bccomp(CatalogPricing::decimal($term['setup'] ?? 0),'0',8)) throw new DomainException('Unsupported Flex setup fee.');
                [$duration,$unit] = self::TERMS[$symbol];
                $months = $unit === 'year' ? $duration * 12 : $duration;
                $term['price'] = bcmul($base,(string)$months,8);
            }
            unset($term);
        }
        return $periods;
    }

    /**
     * Derive the USD -> account currency factor when /order/{id} returns unlabeled or USD prices
     * for a non-USD reseller account. Returns '1' for USD accounts or when /order already matches
     * the account-currency listing prices (prevents double conversion). Fails closed on mismatches
     * or Flex zero-price listings.
     */
    public static function portalRate(array $listing,array $p,string $accountCurrency): string
    {
        $accountCurrency=strtoupper(trim($accountCurrency));
        if ($accountCurrency==='USD' || $accountCurrency==='XXX') return '1';
        $declared=CatalogPricing::code($p);
        $listItems=[];
        foreach ($listing['periods'] ?? [] as $row) {
            $cycle=$row['value'] ?? '';
            if (!isset(self::TERMS[$cycle]) || isset($listItems[$cycle])) throw new DomainException('Invalid listing billing cycle.');
            $price=CatalogPricing::decimal($row['price'] ?? '');
            if (bccomp($price,'0',8)<=0) throw new DomainException('Cannot verify portal currency ratio.');
            $listItems[$cycle]=$price;
        }
        $orderFlex=[];
        $orderItems=[];
        foreach (self::periods($p,$orderFlex) as $cycle=>$row) {
            if ($orderFlex) throw new DomainException('Cannot verify portal currency ratio for Flex plan.');
            $price=CatalogPricing::decimal($row['price'] ?? '');
            if (bccomp($price,'0',8)<=0) throw new DomainException('Cannot verify portal currency ratio.');
            $orderItems[$cycle]=$price;
        }
        if (!$listItems || !$orderItems || array_diff_key($orderItems,$listItems)) {
            throw new DomainException('Cannot verify portal currency ratio.');
        }
        $bestCycle='';
        $bestOrder='0';
        foreach ($orderItems as $cycle=>$price) {
            if (bccomp($price,$bestOrder,8)>0) {
                $bestOrder=$price;
                $bestCycle=$cycle;
            }
        }
        $ratio=bcdiv($listItems[$bestCycle],$bestOrder,8);
        if (bccomp($ratio,'0',8)<=0) throw new DomainException('Invalid portal currency ratio.');
        foreach ($orderItems as $cycle=>$orderPrice) {
            $expected=bcmul($orderPrice,$ratio,8);
            $actual=$listItems[$cycle];
            $diff=ltrim(bcsub($expected,$actual,8),'-');
            $tol=bcmul($actual,'0.005',8);
            if (bccomp($tol,'0.05',8)<0) $tol='0.05';
            if (bccomp($diff,$tol,8)>0) throw new DomainException('Portal currency ratio mismatch.');
        }
        $nearOne=bccomp(ltrim(bcsub($ratio,'1',8),'-'),'0.005',8)<=0;
        if ($declared!==null && $declared===$accountCurrency) {
            if (!$nearOne) throw new DomainException('Conflicting portal currency.');
            return '1';
        }
        if ($declared!==null && $declared!=='USD') {
            throw new DomainException('Unsupported portal currency.');
        }
        return $nearOne ? '1' : $ratio;
    }

    /** @return array{rate:string,converted:bool,category_id:int} */
    public static function portalFactor(ApiClient $api,int $productId,string $accountCurrency,?int $categoryId=null): array
    {
        $accountCurrency=strtoupper(trim($accountCurrency));
        if ($accountCurrency==='USD' || $accountCurrency==='XXX') {
            return ['rate'=>'1','converted'=>false,'category_id'=>$categoryId ?? 0];
        }
        $catalog=new self($api);
        $plan=$catalog->plan((string)$productId)['product'];
        $category=$categoryId ?: self::id($plan['category_id'] ?? null);
        $products=array_column($catalog->products((string)$category),null,'id');
        if (!isset($products[$productId])) throw new DomainException('Unavailable plan for currency check.');
        $rate=self::portalRate($products[$productId],$plan,$accountCurrency);
        return ['rate'=>$rate,'converted'=>bccomp($rate,'1',8)!==0,'category_id'=>$category];
    }

    public static function offer(array $listing,array $p,int $category,CatalogPricing $pricing,?CatalogPricing $optionPricing=null,int $resellerDiscountRate=0): array
    {
        $id = self::id($listing['id'] ?? null);
        if (self::id($p['id'] ?? null) !== $id || !empty($listing['out_of_stock'])) {
            throw new DomainException('Unavailable plan.');
        }
        $name = trim(strip_tags((string)($p['name'] ?? $listing['name'] ?? '')));
        if ($name === '') throw new DomainException('Missing product name.');
        if ((int)($p['category_id'] ?? $category) !== $category) throw new DomainException('Plan changed category.');
        $pricing->currency($listing);
        foreach ($listing['periods'] ?? [] as $term) $pricing->currency($term);
        $portalRate = self::portalRate($listing,$p,$pricing->details['source_currency']);
        $converted = bccomp($portalRate,'1',8) !== 0;
        $orderCurrency = $converted ? 'USD' : $pricing->details['source_currency'];
        CatalogPricing::resolve($orderCurrency,$p);
        foreach ($p['config']['product'] ?? [] as $field) {
            if (($field['id'] ?? '') === 'cycle') CatalogPricing::resolve($orderCurrency,$field);
        }
        $exclusive = self::isResellerExclusive($category);
        $effectiveDiscount = (!$exclusive && $resellerDiscountRate > 0 && $resellerDiscountRate < 100) ? $resellerDiscountRate : 0;
        $prices = $setup = $warnings = $costs = $listCosts = $base = [];
        $flex = [];
        foreach (self::periods($p,$flex) as $key=>$row) {
            CatalogPricing::resolve($orderCurrency,$row);
            $rawPrice = CatalogPricing::decimal($row['price']);
            $rawSetup = CatalogPricing::decimal($row['setup'] ?? 0);
            $scaledPrice = $converted ? bcmul($rawPrice,$portalRate,8) : $rawPrice;
            $scaledSetup = $converted ? bcmul($rawSetup,$portalRate,8) : $rawSetup;
            $listCost = $converted ? bcadd($scaledPrice,'0',8) : $row['price'];
            $netCost = $effectiveDiscount > 0 ? Reseller::discountedCost($scaledPrice,$effectiveDiscount) : $listCost;
            $listCosts[$key] = $listCost;
            $costs[$key] = $netCost;
            $base[$key]=[bcadd($rawPrice,'0',8),bcadd($rawSetup,'0',8)];
            $prices[$key] = $pricing->sale($effectiveDiscount > 0 ? $netCost : $scaledPrice,true);
            $setup[$key] = $pricing->sale($scaledSetup);
        }
        ksort($base);
        $options = CatalogForms::parse($p,$optionPricing ?? $pricing,$warnings,$flex,false,$portalRate);
        $hostnameRequired = in_array('domain',array_column($p['config']['product'] ?? [],'id'),true);
        return compact('id','name','costs','prices','setup','options','warnings','hostnameRequired') + [
            'list_costs'=>$listCosts,'reseller_discount_rate'=>$effectiveDiscount,
            'base_digest'=>hash('sha256',serialize($base)),'status'=>'preview','local_id'=>null,'location_id'=>$p['location_id'] ?? null,
            'series_id'=>$p['series_id'] ?? null,'upgrade_ids'=>$p['upgrade_ids'] ?? [],
            'reseller_exclusive'=>$exclusive,'discount_eligible'=>!$exclusive,
        ];
    }

    public function import(array $input): array
    {
        if (!\Admin::isPrivilege(['PRODUCTS_OPERATION'])) throw new DomainException('Access denied.');
        $pricing = new CatalogPricing($input);
        $category = self::id($input['category_id'] ?? null);
        $categories = array_column($this->categories(),null,'id');
        if (!isset($categories[$category])) throw new DomainException('Missing category.');
        $products = array_column($this->products((string)$category),null,'id');
        $ids = $input['product_ids'] ?? [$input['product_id'] ?? null];
        if (!is_array($ids) || !$ids) throw new DomainException('Select a plan.');
        $items = [];
        $groups = CatalogPortal::groups();
        $slug = (string)($categories[$category]['slug'] ?? '');
        $store = new Store($this->api->accountKey());
        $native = new CatalogNative($this->api);
        $resellerDiscount = self::isResellerExclusive($category) ? 0 : (new Reseller($this->api,$store))->activeDiscount()['rate'];
        foreach ($ids as $id) {
            $id = self::id($id);
            if (!isset($products[$id]) || isset($items[$id])) throw new DomainException('Missing or duplicate plan.');
            $p = $this->plan((string)$id)['product'];
            $previous = $native->previous($id);
            if (!$previous && !empty($input['update_prices'])) throw new DomainException('Cannot reprice an unlinked plan.');
            // A new margin applies to the base periods only. Check existing add-ons
            // with their original policy, including in a normal import preview.
            $original = $previous['option_pricing'] ?? $previous['pricing'] ?? null;
            $optionPricing = ($original['source_currency'] ?? null) === $pricing->details['source_currency']
                ? new CatalogPricing($original) : $pricing;
            $offer = self::offer($products[$id],$p,$category,$pricing,$optionPricing,$resellerDiscount);
            $offer['local_id'] = $previous['local_id'] ?? null;
            $listing = $products[$id] + ['description'=>$p['description'] ?? ''];
            $items[$id] = CatalogPortal::placement($offer,$listing,$slug,$input,$groups,$store);
        }
        // Compare the same normalized offer that will be written, without a second API read.
        $digest = hash('sha256',serialize([
            $category,$slug,$items,array_diff_key($pricing->details,['date'=>true]),$input['currency_id'] ?? null,
            $input['brand_prefix'] ?? '',$input['strip_location'] ?? false,$input['hidden'] ?? true,
            $input['update_prices'] ?? false,$input['promo_code'] ?? '',$resellerDiscount,
        ]));
        if (isset($input['expected_digest']) && !hash_equals($digest,$input['expected_digest'])) {
            throw new DomainException('Provider offer changed. Preview the selection again.');
        }
        $items = $native->apply($items,$input,$pricing->details);
        foreach ($items as &$item) unset($item['base_digest']);
        unset($item);
        return ['items'=>array_values($items),'pricing'=>$pricing->details,'digest'=>$digest];
    }

    public static function orderPayload(array $options,array $service,array $product,array $plan): array
    {
        $info = $options['creation_info'] ?? [];
        $id = self::id($info['wls_product_id'] ?? null);
        $p = $plan['product'] ?? [];
        if (self::id($p['id'] ?? null) !== $id || self::id($service['quantity'] ?? 1) !== 1 || self::id($service['qty'] ?? 1) !== 1) {
            throw new DomainException('Invalid product or quantity.');
        }
        $duration = self::id($service['period_time'] ?? null);
        $period = $service['period'] ?? '';
        if ($period === 'month' && in_array($duration,[12,24,36],true)) {
            $duration = intdiv($duration,12);
            $period = 'year';
        }
        $cycle = array_search([$duration,$period],self::TERMS,true);
        $flex = [];
        $periods = self::periods($p,$flex);
        if (!$cycle || !isset($periods[$cycle])) throw new DomainException('Unsupported billing period.');
        $orderRows = [$plan,$p,$periods[$cycle]];
        foreach ($p['config']['product'] ?? [] as $field) {
            if (($field['id'] ?? '') === 'cycle') $orderRows[] = $field;
        }
        foreach ($p['config']['forms'] ?? [] as $field) {
            $orderRows[] = $field;
            foreach ($field['items'] ?? [] as $item) $orderRows[] = $item;
        }
        $expectedSource = CatalogPricing::code(['currency_code'=>$info['wls_source_currency'] ?? $product['module_data']['wls_source_currency'] ?? null]);
        // Non-USD reseller accounts may receive explicitly USD-labeled /order/{id} payloads (consistent with Catalog::offer/portalRate).
        // Verify all /order rows agree on one currency before accepting USD as the order form currency.
        $orderCurrency = CatalogPricing::resolve(null,...$orderRows);
        if ($orderCurrency === 'USD' && $expectedSource !== null && $expectedSource !== 'USD') {
            $currency = 'USD';
        } else {
            // ISO XXX denotes no currency. Legacy unlabeled orders only compare raw values at par.
            $currency = CatalogPricing::resolve($expectedSource,...$orderRows) ?? 'XXX';
        }
        $pricing = new CatalogPricing(['currency'=>$currency,'source_currency'=>$currency,'rate'=>1]);
        $warnings = [];
        $live = CatalogForms::parse($p,$pricing,$warnings,$flex,true);
        if ($warnings || !empty($info['wls_review'])) throw new DomainException('Review order form.');
        $custom = CatalogForms::selected($service,$info['wls_forms'] ?? [],$live,$cycle);
        $body = ['product_id'=>$id,'cycle'=>$cycle,'pay_method'=>120,'custom'=>$custom];
        $hostname = trim((string)($options['domain'] ?? $service['domain'] ?? $options['hostname'] ?? ''));
        if (!$hostname) $hostname = trim((string)($service['hostname'] ?? $options['hostname'] ?? ''));
        if ($hostname === '' && in_array('domain',array_column($p['config']['product'] ?? [],'id'),true)) {
            throw new DomainException('A hostname is required for this plan.');
        }
        if ($hostname !== '') $body['domain'] = $body['hostname'] = $hostname;
        $promo = trim((string)($info['wls_promo_code'] ?? ''));
        if ($promo === '') $promo = trim((string)($options['wls_promo_code'] ?? ''));
        if (!in_array(strtoupper($promo),['','OFF','NONE','-','DISABLED'],true)) $body['promocode'] = $promo;
        return $body;
    }
}
