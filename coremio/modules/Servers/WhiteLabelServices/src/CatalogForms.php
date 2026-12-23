<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined("CORE_FOLDER") or exit;

use DomainException;

final class CatalogForms
{
    // WLS Flex quotes zero for the plan itself. Only accept the resource model
    // whose non-optional minimums can be billed exactly by WISECP.
    public static function flexMinimum(array $product): array
    {
        $required = [
            'ipamlimit'=>['slider',1,1,true], 'cpu_cores'=>['sliderinput',1,1,false],
            'memory'=>['sliderinput',1,1,false], 'disk_size'=>['sliderinput',10,10,false],
            'backuplimit'=>['qty',0,1,false], 'snapshot_limit'=>['slider',2,1,true],
            'location'=>['servergroupselector',0,1,false],
        ];
        $base = '0';
        $rates = [];
        foreach ($product['config']['forms'] ?? [] as $form) {
            $id = Catalog::id($form['id'] ?? null);
            $variable = strtolower((string)($form['metadata']['variable'] ?? ''));
            $items = $form['items'] ?? [];
            if (!isset($required[$variable]) || !$items || isset($rates[$id])) throw new DomainException('Unknown Flex field.');
            [$type,$min,$step,$free] = $required[$variable];
            unset($required[$variable]);
            if (($form['type'] ?? '') !== $type || bccomp(CatalogPricing::decimal($form['setup'] ?? 0),'0',8)) {
                throw new DomainException('Unsupported Flex field.');
            }
            if ($variable === 'location') {
                foreach ($items as $item) {
                    foreach (['unit_price','price','setup'] as $key) {
                        if (bccomp(CatalogPricing::decimal($item[$key] ?? 0),'0',8)) throw new DomainException('Paid Flex location.');
                    }
                }
                continue;
            }
            $cfg = $form['config'] ?? [];
            $max = Catalog::id($cfg['maxvalue'] ?? null);
            // The DE cluster includes one snapshot, TR and US include two.
            if ($variable==='snapshot_limit' && self::quantity($cfg['minvalue'] ?? null)===1) $min=1;
            if (count($items)!==1 || self::quantity($cfg['minvalue'] ?? null)!==$min || $max<=$min || $max>2147483647
                || Catalog::id($cfg['step'] ?? 1)!==$step || ($max-$min)%$step!==0
                || self::quantity($cfg['initialval'] ?? $min)!==$min || !empty($cfg['dontchargedefault'])!==$free) {
                throw new DomainException('Unsupported Flex range.');
            }
            $item = reset($items);
            $price = CatalogPricing::decimal($item['unit_price'] ?? null);
            if (!empty($item['hidden']) || !bccomp($price,'0',8) || bccomp(CatalogPricing::decimal($item['price'] ?? $price),$price,8)
                || bccomp(CatalogPricing::decimal($item['setup'] ?? 0),'0',8)) {
                throw new DomainException('Unsupported Flex unit price.');
            }
            if (!$free) $base = bcadd($base,bcmul($price,(string)$min,8),8);
            $rates[$id] = ['resource'=>$variable,'rate_hash'=>hash('sha256',bcadd($price,'0',8))];
        }
        // A fixed-region plan has no location selector. A supplied selector must still be free.
        unset($required['location']);
        if ($required || !bccomp($base,'0',8)) throw new DomainException('Incomplete Flex configuration.');
        return [$base,$rates];
    }

    private static function fieldLabel(array $form,string $variable,int $position): string
    {
        $fallback=match ($variable) {
            'os','os_id','os_template','operating_system','template'=>'Operating system',
            'location'=>'Location','ipamlimit'=>'IP addresses','cpu_cores'=>'CPU cores',
            'memory'=>'Memory','disk_size'=>'Disk size','additional_storage'=>'Extra disk space',
            'backuplimit'=>'Backups','snapshot_limit'=>'Snapshots',default=>'Option '.$position,
        };
        return ClientView::text(strip_tags((string)($form['title'] ?? $form['name'] ?? '')),$fallback);
    }

    private static function choiceLabel(array $item,string $variable,int $position): string
    {
        $raw=strip_tags((string)($item['title'] ?? $item['name'] ?? ''));
        $label=ClientView::text($raw);
        if ($label!=='') return $label;
        if ($variable==='location' && ($city=ClientView::location($raw))!=='') return $city;
        return ClientView::image($raw) ?: 'Option '.$position;
    }

    public static function parse(array $product, CatalogPricing $pricing, array &$warnings,array $flex=[],bool $forOrder=false,string $costScale='1'): array
    {
        $forms = $product['config']['forms'] ?? null;
        if (!is_array($forms)) throw new DomainException('Missing order form.');
        $costScale = CatalogPricing::decimal($costScale);
        if (bccomp($costScale,'0',8)<=0) throw new DomainException('Invalid option currency scale.');
        $scaled = bccomp($costScale,'1',8) !== 0;
        $expectedCurrency = $scaled ? 'USD' : $pricing->details['source_currency'];
        $result = [];
        foreach ($forms as $form) {
            CatalogPricing::resolve($expectedCurrency,$form);
            $id = Catalog::id($form['id'] ?? null);
            if (isset($result[$id])) throw new DomainException('Duplicate form.');
            $type = $form['type'] ?? '';
            $items = $form['items'] ?? [];
            $variable = strtolower((string)($form['metadata']['variable'] ?? ''));
            if ($type === 'sshkeyselect') {
                // Customer keys never come from a reseller's account. WLS permits
                // omitting the empty optional cloud-init selector.
                if (!empty($form['required']) || !empty($form['price']) || !empty($form['setup'])) {
                    $warnings[] = "SSH key provisioning requires review #$id";
                }
                continue;
            }
            $range = in_array($type, ['qty','slider','sliderinput'], true);
            if (!$items || (!$range && !in_array($type, ['select','radio','servergroupselector','servicegroupselector'], true))) {
                $warnings[] = "Unsupported form #$id";
                continue;
            }
            $choices = [];
            $quantity = null;
            $paid = false;
            foreach ($items as $item) {
                if (!empty($item['hidden']) && !$range) continue;
                $itemId = Catalog::id($item['id'] ?? null);
                CatalogPricing::resolve($expectedCurrency,$item);
                $price = CatalogPricing::decimal($item['unit_price'] ?? $item['price'] ?? 0);
                $setup = CatalogPricing::decimal($item['setup'] ?? 0);
                if ($scaled) {
                    $price = bcmul($price,$costScale,8);
                    $setup = bcmul($setup,$costScale,8);
                }
                $min = $max = $step = 1;
                $included = 0;
                if ($range) {
                    $cfg = $form['config'] ?? [];
                    $min = self::quantity($cfg['minvalue'] ?? 0);
                    $max = self::quantity($cfg['maxvalue'] ?? null);
                    $step = Catalog::id($cfg['step'] ?? 1);
                    if (!empty($cfg['dontchargedefault'])) {
                        $included = self::quantity($cfg['initialval'] ?? $min);
                        $min = max($min, $included);
                    }
                    if (count($items) !== 1 || $max < $min || $max > 2147483647) {
                        $warnings[] = "Unsupported range #$id";
                        continue;
                    }
                    // WISECP bills an optional quantity as extra units. Preserve the
                    // free base in the mapping and add it back for the provider.
                    if (isset($flex[$id])) {
                        // Each native quantity is a whole provider step. The base
                        // plan already pays for the mandatory minimum.
                        $included = $min;
                        $quantity = compact('included','max','step') + $flex[$id];
                        $min = $max = $included + $step;
                    } elseif ($min === $included && $max - $min > 20 && $step === 1
                        && (bccomp($price,'0',8) || bccomp($setup,'0',8))) {
                        $quantity = compact('included','max','step');
                        $min = $max = $included + 1;
                    } elseif (intdiv($max - $min,$step) > 1000) {
                        $warnings[] = "Unsupported range #$id";
                        continue;
                    }
                }
                for ($qty = $min; $qty <= $max; $qty += $step) {
                    $key = $range ? $qty + 1 : $itemId;
                    if (isset($choices[$key])) throw new DomainException('Duplicate option.');
                    $units = (string)($qty - $included);
                    $amount = $pricing->sale(bcmul($price, $units, 8));
                    $fee = $pricing->sale(bcmul($setup, $units, 8));
                    $paid = $paid || $amount !== '0.00' || $fee !== '0.00';
                    $label = $range ? (string)$qty : self::choiceLabel($item,$variable,count($choices)+1);
                    if ($quantity) $label = '+'.$step;
                    $choices[$key] = ['item'=>$itemId,'qty'=>$qty,'label'=>$label,'amount'=>$amount,'setup'=>$fee];
                }
            }
            if (!$choices) {
                $warnings[] = "No available choices #$id";
                continue;
            }
            $kind = $paid ? 'addon' : 'requirement';
            if ($paid && array_filter($choices,fn($c)=>$c['setup'] !== '0.00') &&
                array_filter($choices,fn($c)=>$c['amount'] !== '0.00')) {
                $warnings[] = "Combined setup and recurring option requires review #$id";
            }
            $name = self::fieldLabel($form,$variable,count($result)+1);
            if (isset($flex[$id])) $name .= ' ('.$quantity['included'].' + n × '.$quantity['step'].')';
            elseif ($quantity && $quantity['included']) $name .= ' (+'.$quantity['included'].')';
            $result[$id] = compact('type','name','kind','choices');
            if ($quantity) $result[$id]['quantity'] = $quantity;
            if ($forOrder && $range && !$quantity && $kind==='addon' && !empty($cfg['dontchargedefault'])
                && $included===$min && isset($choices[$included+1])) {
                $result[$id]['free_default']=$included+1;
            }
            if ($range && $kind === 'addon' && in_array($variable,['backuplimit','snapshot_limit'],true)) {
                $result[$id]['quota'] = $variable === 'backuplimit' ? 'wls_backup_limit' : 'wls_snapshot_limit';
            }
        }
        return $result;
    }

    private static function quantity(mixed $value): int
    {
        if ($value === 0 || $value === '0') return 0;
        return Catalog::id($value);
    }

    private static function addon(array $field,array $addons,?string $cycle=null,?array $live=null): array
    {
        $selected = null;
        foreach ($addons as $addon) {
            if ((int)$addon['addon_id'] !== $field['local_id'] || ($addon['status'] ?? '') === 'cancelled') continue;
            if ($selected !== null || !in_array($addon['status'] ?? 'active',['active','inprocess'],true)) {
                throw new DomainException('Duplicate or inactive add-on.');
            }
            $selected = $addon;
        }
        $key = array_key_first($field['choices']);
        if ($selected) {
            $native = Catalog::id($selected['option_id'] ?? null);
            $variant = $field['variants'][$native] ?? null;
            // Existing services predate period-specific option IDs. They can still
            // read purchased quotas, but new orders require a verified variant.
            if ($cycle === null && !isset($field['variants']) && isset($field['choices'][$native])) {
                $variant = ['choice'=>$native];
            }
            if (!$variant || ($cycle !== null && !in_array($variant['cycle'],[$cycle,'onetime'],true))) {
                throw new DomainException('Add-on does not match the selected billing period.');
            }
            $key = $variant['choice'];
        }
        if (!isset($field['quantity'])) {
            if (!$selected) {
                // Admin orders may omit an included IP. Only use a free default confirmed by the current plan.
                $default=$live['free_default'] ?? null;
                $keys=array_keys(array_filter($field['choices'],static fn($v)=>isset($v['key']) && $v['key']===$default));
                if (count($keys)!==1) throw new DomainException('Missing required add-on.');
                $key=$keys[0];
                foreach ([$field['choices'][$key],$live['choices'][$default]??[]] as $choice) {
                    if (($choice['amount']??null)!=='0.00' || ($choice['setup']??null)!=='0.00')
                        throw new DomainException('Cannot default a paid option.');
                }
                return [$key,null];
            }
            if (self::quantity($selected['option_quantity'] ?? 1) > 1) throw new DomainException('Invalid selection count.');
            return [$key,null];
        }
        $rule = $field['quantity'];
        $extra = $selected ? self::quantity($selected['option_quantity'] ?? null) : 0;
        if ($extra > intdiv($rule['max'] - $rule['included'],$rule['step']) || !isset($field['choices'][$key])) {
            throw new DomainException('Invalid add-on quantity.');
        }
        return [$key,$rule['included'] + $extra * $rule['step']];
    }

    /** Translate one paid WISECP variant into the supplier's absolute resource value. */
    public static function resourceValue(array $field,array $addon,string $cycle): int
    {
        if ($field['kind']!=='addon') throw new DomainException('Invalid resource mapping.');
        [$key,$quantity]=self::addon($field,[$addon],$cycle);
        $choice=$field['choices'][$key] ?? null;
        if (!$choice || !bccomp(CatalogPricing::decimal($choice['amount'] ?? ''),'0',8))
            throw new DomainException('Resource has no recurring price.');
        return match ($field['type']) {
            'select','radio'=>Catalog::id($choice['item']),
            'slider','sliderinput','qty'=>Catalog::id($quantity ?? $choice['qty']),
            default=>throw new DomainException('Unsupported resource type.'),
        };
    }

    public static function quotas(array $mapping,array $addons): array
    {
        $result = [];
        foreach ($mapping as $field) {
            if (!isset($field['quota'])) continue;
            $key = $field['quota'];
            try {
                [$option,$quantity] = self::addon($field,$addons);
                $value = $quantity ?? $field['choices'][$option]['qty'] ?? 0;
                $result[$key] = min($result[$key] ?? $value,$value);
            } catch (DomainException) {
                $result[$key] = 0;
            }
        }
        return $result;
    }

    public static function selected(array $service, array $mapping, array $live,string $cycle): array
    {
        if (array_diff_key($live,$mapping) || array_diff_key($mapping,$live)) throw new DomainException('Order form changed.');
        $custom = [];
        foreach ($mapping as $id=>$field) {
            $quantity = null;
            if ($field['kind'] === 'requirement') {
                $choice = Catalog::id($service['requirement_params']['wls_'.$id] ?? null);
            } else {
                [$choice,$quantity] = self::addon($field,$service['addons'] ?? [],$cycle,$live[$id]);
            }
            $selected = $field['choices'][$choice] ?? null;
            $current = $live[$id]['choices'][$selected['key'] ?? $choice] ?? null;
            if (!$selected || !$current || $field['kind'] !== $live[$id]['kind'] || $field['type'] !== $live[$id]['type']
                || ($field['quantity'] ?? null) !== ($live[$id]['quantity'] ?? null)
                || $current['item'] !== $selected['item'] || $current['qty'] !== $selected['qty']) {
                throw new DomainException('Invalid or expired option.');
            }
            $custom[$id] = [$current['item']=>$field['type'] === 'servicegroupselector' ? 'main' : ($quantity ?? $current['qty'])];
        }
        return $custom;
    }
}
