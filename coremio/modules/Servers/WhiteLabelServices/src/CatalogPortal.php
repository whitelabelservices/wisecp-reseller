<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

use DomainException;

defined('CORE_FOLDER') or exit;

final class CatalogPortal
{
    private const PREFIX = '(?:DE|US|USA|TR|NYC|Germany|Frankfurt|New\s*York|Türkiye|Turkey|İstanbul|Istanbul)\s*[-–—:|]\s*';

    public static function text(string $html): string
    {
        $text = preg_replace('~<(?:br\s*/?|/(?:p|li|div|tr|td))\s*>~i',' ',$html);
        $text = html_entity_decode(strip_tags($text),ENT_QUOTES | ENT_HTML5,'UTF-8');
        return trim((string)preg_replace('/\s+/u',' ',$text));
    }

    public static function name(string $raw,string $brand,bool $strip): string
    {
        $name = self::text($raw);
        $brand = trim($brand);
        if (mb_strlen($brand)>80 || ClientView::text($brand)!==$brand) throw new DomainException('Invalid brand prefix.');
        if ($strip) $name = preg_replace('~^'.self::PREFIX.'~iu','',$name);
        $name=preg_replace('~^('.self::PREFIX.')?(?:(?:DC|DCHost|WLS|WhiteLabelServices)\s*[-–—:|]?\s+)+~iu','$1',$name);
        $name=ClientView::text(trim($name),'Cloud Server');
        if ($brand!=='') {
            $name=preg_match('~^('.self::PREFIX.')(.+)$~iu',$name,$m)
                ? $m[1].$brand.' '.$m[2] : $brand.' '.$name;
        }
        if (ClientView::text($name)==='') throw new DomainException('Invalid product name.');
        return $name;
    }

    private static function location(string $name,string $description): string
    {
        $description = preg_replace('/(?:Test\s*IP|Looking\s*Glass)\s*:[^|;\r\n]*/iu','',$description);
        $explicit = preg_match('/(?:location|lokasyon)\s*:\s*([^|;]+)/iu',$description,$m);
        foreach ([$name,$explicit ? $m[1] : $description] as $text) {
            if (preg_match('/\b(?:DE|Frankfurt|Germany|Deutschland|Almanya)\b/iu',$text)) return 'de';
            if (preg_match('/\b(?:USA?|New\s*York|NYC|United States|America|ABD)\b/iu',$text)) return 'us';
            if (preg_match('/\b(?:TR|Turkey|Türkiye|İstanbul|Istanbul)\b/iu',$text)) return 'tr';
        }
        if ($explicit) return 'other';
        // The unprefixed DC server family uses the primary Istanbul cluster.
        return preg_match('/^(?:DC\s+|LXC\b)/i',$name) ? 'tr' : 'other';
    }

    private static function series(string $name,string $slug): string
    {
        return match (true) {
            strtolower($slug)==='containers', (bool)preg_match('/lxc/i',$name) => 'lxc',
            (bool)preg_match('/flex|wizard/i',$name) => 'flex',
            (bool)preg_match('/mgmt|managed/i',$name) => 'managed',
            (bool)preg_match('/cloud/i',$name) => 'cloud',
            (bool)preg_match('/vds|vps/i',$name) => 'vds',
            default => 'other',
        };
    }

    public static function specs(string $text): array
    {
        $out = [];
        $n = '(\d+(?:[.,]\d+)?(?:\s*[-–]\s*\d+(?:[.,]\d+)?)?)';
        if (preg_match('/(?:v?CPU|cores?)\s*:\s*'.$n.'/iu',$text,$m) ||
            preg_match('/'.$n.'\s*(?:v?CPU|cores?)/iu',$text,$m)) $out['cpu'] = $m[1].' vCPU';
        elseif (stripos($text,'Custom CPU') !== false) $out['cpu'] = 'Custom CPU';
        if (preg_match('/(?:RAM|memory)\s*:\s*'.$n.'\s*(GB|MB)/iu',$text,$m)
            || preg_match('/'.$n.'\s*(GB|MB)\s*(?:DDR\d\s*)?RAM/iu',$text,$m)) {
            $out['ram'] = $m[1].' '.strtoupper($m[2]).' RAM';
        } elseif (stripos($text,'Custom RAM') !== false) $out['ram'] = 'Custom RAM';
        if (preg_match('/(?:D[Iİ]SK|STORAGE)\s*:\s*'.$n.'\s*(GB|TB)\s*(NVMe|SSD|HDD)?/iu',$text,$m)
            || preg_match('/'.$n.'\s*(GB|TB)\s*(NVMe|SSD|HDD|STORAGE)/iu',$text,$m)) {
            $kind = strtoupper($m[3] ?? '');
            $out['disk'] = trim($m[1].' '.strtoupper($m[2]).' '.($kind==='NVME' ? 'NVMe' : $kind));
        } elseif (stripos($text,'Custom STORAGE') !== false) $out['disk'] = 'Custom Disk';
        if (preg_match('/(?:Traffic|Bandwidth|Trafik|Bant\s*Gen[ıiİI]şl[ıiİI]ğ[ıiİI]|Quota|Kota)\s*[:=-]?\s*(Unlimited|Unmetered|S[ıiİI]n[ıiİI]rs[ıiİI]z|L[ıiİI]m[ıiİI]ts[ıiİI]z)/iu',$text)
            || preg_match('/\b(Unlimited|Unmetered|S[ıiİI]n[ıiİI]rs[ıiİI]z|L[ıiİI]m[ıiİI]ts[ıiİI]z)\s*(?:Monthly\s+|Ayl[ıiİI]k\s+)?(?:Traffic|Bandwidth|Trafik)/iu',$text)) {
            $out['traffic'] = 'Unlimited';
        } elseif (preg_match('/(?:Traffic|Bandwidth|Trafik|Bant\s*Gen[ıiİI]şl[ıiİI]ğ[ıiİI]|Kota)\s*[:=-]\s*'.$n.'\s*(TB|GB|MB)/iu',$text,$m)
            || preg_match('/'.$n.'\s*(TB|GB|MB)\s*(?:Monthly\s+|Ayl[ıiİI]k\s+)?(?:Traffic|Bandwidth|Trafik|Kota)/iu',$text,$m)) {
            $out['traffic'] = str_replace(',','.',$m[1]).' '.strtoupper($m[2]);
        }
        if (preg_match('/(?:\d+\s*[×x]\s*)?\d+\s*(?:Gbps|Gbit|Mbps|Mbit)/iu',$text,$m)) $out['port'] = $m[0];
        return $out;
    }

    public static function specsDigest(array $specs): string
    {
        $norm=[];
        foreach (['cpu','ram','disk','traffic','port'] as $key) {
            if (isset($specs[$key]) && is_string($specs[$key]) && trim($specs[$key])!=='') $norm[$key]=trim($specs[$key]);
        }
        ksort($norm);
        return hash('sha256',json_encode($norm,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }

    /** @return array<string,array{old:?string,new:?string}> */
    public static function specDiff(array $old,array $new): array
    {
        $diff=[];
        foreach (['cpu','ram','disk','traffic','port'] as $key) {
            $before=isset($old[$key]) && is_string($old[$key]) && trim($old[$key])!=='' ? trim($old[$key]) : null;
            $after=isset($new[$key]) && is_string($new[$key]) && trim($new[$key])!=='' ? trim($new[$key]) : null;
            if ($before!==$after) $diff[$key]=['old'=>$before,'new'=>$after];
        }
        return $diff;
    }

    /** Replace only managed hardware/traffic lines in WISECP features text; keep custom marketing lines intact. */
    public static function mergeFeatures(string $existing,array $specs,string $lang='en'): string
    {
        $tr=str_starts_with(strtolower($lang),'tr');
        $managed=[];
        foreach (['cpu','ram','disk','traffic','port'] as $key) {
            $value=trim((string)($specs[$key] ?? ''));
            if ($value==='') continue;
            $clean=ClientView::text($value,'');
            if ($clean==='') continue;
            $managed[$key]=match ($key) {
                'traffic'=>($clean==='Unlimited' ? ($tr?'Sınırsız Trafik':'Unlimited Traffic') : $clean.($tr?' Trafik':' Traffic')),
                'port'=>$clean.($tr?' Hat':' Port'),
                default=>$clean,
            };
        }
        if (!$managed) return $existing;
        $patterns=[
            'cpu'=>'~^(?:\d+(?:\s*[-–]\s*\d+)?\s*(?:v?CPU|cores?)|Custom\s+CPU)$~iu',
            'ram'=>'~^(?:\d+(?:[.,]\d+)?\s*(?:GB|MB)\s*(?:DDR\d\s*)?RAM|Custom\s+RAM)$~iu',
            'disk'=>'~^(?:\d+(?:[.,]\d+)?\s*(?:GB|TB)\s*(?:NVMe|SSD|HDD|Disk|Storage)?|Custom\s+Disk)$~iu',
            'traffic'=>'~^(?:(?:Unlimited|Unmetered|S[ıiİI]n[ıiİI]rs[ıiİI]z|L[ıiİI]m[ıiİI]ts[ıiİI]z)|\d+(?:[.,]\d+)?\s*(?:TB|GB|MB))\s*(?:Monthly\s+|Ayl[ıiİI]k\s+)?(?:Traffic|Bandwidth|Trafik|Kota)$~iu',
            'port'=>'~^(?:\d+\s*[×x]\s*)?\d+\s*(?:Gbps|Gbit|Mbps|Mbit)(?:\s*(?:Port|Hat|Hız|Speed))?$~iu',
        ];
        $lines=preg_split('/\r?\n/',$existing) ?: [];
        $updated=[];
        $placed=[];
        foreach ($lines as $line) {
            $trimmed=trim($line);
            if ($trimmed==='') continue;
            $matchedKey=null;
            foreach ($patterns as $key=>$regex) {
                if (preg_match($regex,$trimmed)===1) { $matchedKey=$key; break; }
            }
            if ($matchedKey!==null) {
                if (isset($managed[$matchedKey]) && !isset($placed[$matchedKey])) {
                    $updated[]=$managed[$matchedKey];
                    $placed[$matchedKey]=true;
                }
                continue;
            }
            $updated[]=$trimmed;
        }
        foreach ($managed as $key=>$line) {
            if (!isset($placed[$key])) $updated[]=$line;
        }
        return implode("\n",$updated);
    }

    private static function cost(array $product,?string $source): array
    {
        $terms = [];
        $selected = null;
        foreach ($product['periods'] ?? [] as $term) {
            $cycle = $term['value'] ?? '';
            if (!isset(Catalog::TERMS[$cycle])) continue;
            if (isset($terms[$cycle])) return [$cycle,null];
            $terms[$cycle] = $term;
            if (!empty($term['selected'])) $selected = $cycle;
        }
        $cycle = isset($terms['m']) ? 'm' : ($selected ?? array_key_first($terms) ?? '');
        if (!$cycle) return ['',null];
        $term = $terms[$cycle];
        try {
            CatalogPricing::resolve($source,$product,...array_values($terms));
            $price = CatalogPricing::decimal($term['price'] ?? '');
            return [$cycle,bccomp($price,'0',8)>0 ? $price : null];
        } catch (DomainException) {
            return [$cycle,null];
        }
    }

    public static function listing(array $products,string $slug,Store $store,?string $source=null,
        ?ApiClient $api=null,?int $category=null,array $groups=[]): array
    {
        $out = $linked = $drafts = [];
        foreach ($products as $product) {
            $id = Catalog::id($product['id'] ?? null);
            if (isset($out[$id])) throw new DomainException('Duplicate provider product.');
            $name = self::text((string)($product['name'] ?? ''));
            $description = self::text((string)($product['description'] ?? ''));
            [$cycle,$cost] = self::cost($product,$source);
            $rowCategory = isset($product['category_id']) ? (int)$product['category_id'] : $category;
            $exclusive = Catalog::isResellerExclusive($rowCategory);
            $out[$id] = ['location'=>self::location($name,$description),'series'=>self::series($name,$slug),
                'specs'=>self::specs($description),'cost'=>$cost,'cycle'=>$cycle,
                'local_id'=>null,'local_name'=>'','local_price'=>null,
                'reseller_exclusive'=>$exclusive,'discount_eligible'=>!$exclusive];
            $saved = $store->get("catalog.product.$id");
            if (!$saved) continue;
            $local = Catalog::id($saved['local_id'] ?? null);
            $row = \Products::get($local);
            if (($row['module'] ?? '') !== 'WhiteLabelServices' || (int)($row['module_data']['wls_product_id'] ?? 0) !== $id) continue;
            $out[$id]['local_id'] = $local;
            $out[$id]['local_name'] = self::text((string)($row['name'] ?? $row['title'] ?? ''));
            $linked[$local] = [$id,(int)$saved['cid']];
            if ($api && $category && $source && ($row['visibility'] ?? '')==='invisible'
                && $source===($saved['pricing']['source_currency'] ?? null)) {
                $drafts[$local]=[$row,$saved];
            }
        }
        if (!$linked) return $out;
        foreach (\Products::catalog_prices_bulk(array_keys($linked)) as $local=>$rows) {
            [$id,$cid] = $linked[$local];
            if (isset($drafts[$local])) {
                [$nativeRow,$mapping]=$drafts[$local];
                try {
                    $native??=new CatalogNative($api);
                    $out[$id]['publish']=$native->publication($id,$mapping,$category,$groups,$nativeRow,
                        CatalogNative::priceTerms($rows,$cid));
                } catch (\Throwable) {
                    // Keep an incomplete draft available for review, never offer to publish it.
                }
            }
            $targetCycle = $out[$id]['cycle'];
            foreach ($rows as $row) {
                if ((int)$row['cid'] !== $cid || PlanChange::cycle($row) !== $targetCycle) continue;
                if ($out[$id]['local_price'] !== null) {
                    $out[$id]['local_price'] = null;
                    break;
                }
                $out[$id]['local_price'] = bcadd(CatalogPricing::decimal($row['amount']),'0',2);
            }
        }
        return $out;
    }

    public static function groups(): array
    {
        if (!\Admin::isPrivilege(['PRODUCTS_OPERATION'])) throw new DomainException('Access denied.');
        if (!class_exists(\WISECP\models\admin\products::class,false)) require_once MODEL_DIR.'admin'.DS.'products.php';
        $rows = (new \WISECP\models\admin\products())->all_categories_for_products('server',0);
        $groups = [];
        foreach ($rows as $row) {
            $title = self::text((string)($row['title'] ?? ''));
            if ($title !== '') $groups[Catalog::id($row['id'])] = $title;
        }
        return $groups;
    }

    private static function flag(mixed $value): bool
    {
        return match ($value) {
            true,1,'1','on'=>true,
            false,0,'0','off'=>false,
            default=>throw new DomainException('Invalid import setting.'),
        };
    }

    public static function placement(array $item,array $listing,string $slug,array $input,array $groups,Store $store): array
    {
        $raw = $item['name'];
        $inputCategory = isset($input['category_id']) ? (int)$input['category_id'] : 0;
        if ($inputCategory>0 && isset($listing['category_id']) && (int)$listing['category_id']!==$inputCategory) {
            throw new DomainException('Plan changed category.');
        }
        $exclusive = Catalog::isResellerExclusive($inputCategory ?: (isset($listing['category_id']) ? (int)$listing['category_id'] : null));
        $description = self::text((string)($listing['description'] ?? ''));
        $location = self::location($raw,$description);
        $series = self::series($raw,$slug);
        $mode = $input['group_mode'] ?? 'by_location';
        $key = $mode;
        $groupId = null;
        if ($mode === 'single' || $mode === 'by_location') {
            if ($mode === 'by_location') $key = ($exclusive ? 'reseller.' : '').$location.($series==='lxc' ? '.lxc' : '.servers');
            elseif ($exclusive) $key = 'reseller';
            $labels = self::groupLabels($key);
            $group = self::groupLabel($labels,\Language::selected());
            $matches = array_keys(array_intersect($groups,$labels));
            $saved = $store->get("catalog.category.Product.$key");
            if ($saved && !isset($groups[Catalog::id($saved)])) {
                CatalogNative::requireDeletedGroup((int)$saved);
                $saved = null;
            }
            if ($saved) {
                $groupId = Catalog::id($saved);
                $group = $groups[$groupId];
            } elseif (count($matches) === 1) {
                $groupId = $matches[0];
                $group = $groups[$groupId];
            } elseif ($matches) throw new DomainException('Several server categories match. Choose one explicitly.');
        } else {
            $groupId = Catalog::id($mode);
            $group = $groups[$groupId] ?? throw new DomainException('Select an active server category.');
        }
        $brand = $input['brand_prefix'] ?? '';
        if (!is_string($brand)) throw new DomainException('Invalid brand prefix.');
        $item['name'] = self::name($raw,$brand,self::flag($input['strip_location'] ?? false));
        $hidden = self::flag($input['hidden'] ?? true) || $item['warnings'];
        return $item + compact('location','series','group','hidden') + [
            'group_mode'=>(string)$mode,'group_key'=>(string)$key,'group_id'=>$groupId,
            'specs'=>self::specs($description),
            'reseller_exclusive'=>$exclusive,'discount_eligible'=>!$exclusive,
        ];
    }

    public static function groupLabel(array $labels,string $language): string
    {
        $locale = strtolower(str_replace('_','-',trim($language)));
        return $labels[$locale] ?? $labels[explode('-',$locale,2)[0]] ?? $labels['en'];
    }

    public static function groupLabels(string $key): array
    {
        if ($key === 'single') return ['en'=>'Cloud Servers','tr'=>'Cloud Sunucular','de'=>'Cloud-Server',
            'fr'=>'Serveurs Cloud','es'=>'Servidores Cloud','ru'=>'Облачные серверы','az'=>'Bulud serverləri','ar'=>'خوادم سحابية',
            'nl'=>'Cloudservers','it'=>'Server Cloud','pt-br'=>'Servidores em nuvem','pt'=>'Servidores na nuvem','uk'=>'Хмарні сервери'];
        if ($key === 'reseller') return ['en'=>'Reseller-Exclusive Servers','tr'=>'Bayilere Özel Sunucular','de'=>'Reseller-Exklusiv-Server',
            'fr'=>'Serveurs exclusifs revendeurs','es'=>'Servidores exclusivos para revendedores','ru'=>'Серверы для реселлеров','az'=>'Bayilərə özəl serverlər','ar'=>'خوادم حصرية للموزعين',
            'nl'=>'Reseller-exclusieve servers','it'=>'Server esclusivi rivenditori','pt-br'=>'Servidores exclusivos para revendedores','pt'=>'Servidores exclusivos para revendedores','uk'=>'Сервери для реселерів'];
        $resellerPrefix = str_starts_with($key,'reseller.');
        [$location,$kind] = explode('.',$resellerPrefix ? substr($key,9) : $key);
        // VDS and Cloud Flex share a category. Location keys stay independent of the translated titles.
        $names = [
            'en'=>['servers'=>'Servers','lxc'=>'LXC Containers','other'=>'Other %s',
                'tr'=>'Türkiye %s (Istanbul)','de'=>'Germany %s (Frankfurt)','us'=>'USA %s (New York)'],
            'tr'=>['servers'=>'Sunucular','lxc'=>'LXC Konteyner','other'=>'Diğer %s',
                'tr'=>'Türkiye %s (İstanbul)','de'=>'Almanya %s (Frankfurt)','us'=>'ABD %s (New York)'],
            'de'=>['servers'=>'Server','lxc'=>'LXC-Container','other'=>'Weitere %s',
                'tr'=>'Türkei %s (Istanbul)','de'=>'Deutschland %s (Frankfurt)','us'=>'USA %s (New York)'],
            'fr'=>['servers'=>'Serveurs','lxc'=>'Conteneurs LXC','other'=>'Autres %s',
                'tr'=>'%s Turquie (Istanbul)','de'=>'%s Allemagne (Francfort)','us'=>'%s États-Unis (New York)'],
            'es'=>['servers'=>'Servidores','lxc'=>'Contenedores LXC','other'=>'Otros %s',
                'tr'=>'%s Turquía (Estambul)','de'=>'%s Alemania (Fráncfort)','us'=>'%s EE. UU. (Nueva York)'],
            'nl'=>['servers'=>'Servers','lxc'=>'LXC Containers','other'=>'Overige %s',
                'tr'=>'Turkije %s (Istanboel)','de'=>'Duitsland %s (Frankfurt)','us'=>'VS %s (New York)'],
            'it'=>['servers'=>'Server','lxc'=>'Container LXC','other'=>'Altri %s',
                'tr'=>'%s Turchia (Istanbul)','de'=>'%s Germania (Francoforte)','us'=>'%s USA (New York)'],
            'pt-br'=>['servers'=>'Servidores','lxc'=>'Containers LXC','other'=>'Outros %s',
                'tr'=>'%s Turquia (Istambul)','de'=>'%s Alemanha (Frankfurt)','us'=>'%s EUA (Nova York)'],
            'pt'=>['servers'=>'Servidores','lxc'=>'Contentores LXC','other'=>'Outros %s',
                'tr'=>'%s Turquia (Istambul)','de'=>'%s Alemanha (Frankfurt)','us'=>'%s EUA (Nova Iorque)'],
            'ru'=>['servers'=>'Серверы','lxc'=>'LXC Контейнеры','other'=>'Другие %s',
                'tr'=>'%s Турция (Стамбул)','de'=>'%s Германия (Франкфурт)','us'=>'%s США (Нью-Йорк)'],
            'ar'=>['servers'=>'خوادم','lxc'=>'حاويات LXC','other'=>'%s أخرى',
                'tr'=>'%s تركيا (إسطنبول)','de'=>'%s ألمانيا (فرانكفورت)','us'=>'%s أمريكا (نيويورك)'],
            'az'=>['servers'=>'Serverləri','lxc'=>'LXC Konteynerlər','other'=>'Digər %s',
                'tr'=>'Türkiyə %s (İstanbul)','de'=>'Almaniya %s (Frankfurt)','us'=>'ABŞ %s (Nyu-York)'],
            'uk'=>['servers'=>'Сервери','lxc'=>'LXC Контейнери','other'=>'Інші %s',
                'tr'=>'%s Туреччина (Стамбул)','de'=>'%s Німеччина (Франкфурт)','us'=>'%s США (Нью-Йорк)'],
        ];
        $labels = [];
        foreach ($names as $locale=>$row) {
            $base = sprintf($row[$location],$row[$kind]);
            $labels[$locale] = $resellerPrefix
                ? (($locale==='tr' ? 'Bayilere Özel — ' : 'Reseller — ').$base)
                : $base;
        }
        return $labels;
    }
}
