<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

final class PlanChange
{
    public static function cycle(array $input): ?string
    {
        $n=(int)($input['period_time']??$input['time']??0);
        $unit=$input['period']??'';
        if ($unit==='month' && in_array($n,[12,24,36],true)) {
            $unit='year';
            $n=intdiv($n,12);
        }
        return array_search([$n,$unit],Catalog::TERMS,true)?:null;
    }

    public static function failed(array $reply): bool
    {
        $status=$reply['status']??true;
        return !empty($reply['error']) || !empty($reply['errors']) || !filter_var($reply['success']??true,FILTER_VALIDATE_BOOL)
            || !is_scalar($status) || in_array(strtolower(trim((string)$status)),[
                '','0','false','fail','failed','failure','error','invalid','denied','rejected','unsuccessful','canceled','cancelled',
            ],true);
    }

    public static function validEstimate(array $response,string $sid,int $pkg,?array $resources=null): bool
    {
        $quote=$response['estimate']??$response['quote']??$response;
        if (!is_array($quote)) return false;
        foreach ([$response,$quote] as $data) {
            if (self::failed($data) || ($data['success']??true)!==true || !empty($data['invoice_id']) || !empty($data['order_id'])
                || !empty($data['invoice']) || !empty($data['order']) || (string)($data['service_id']??$sid)!==$sid
                || (string)($data['package_id']??$pkg)!==(string)$pkg || (string)($data['product_id']??$pkg)!==(string)$pkg) return false;
            if ($resources!==null && isset($data['resources'])) {
                if (!is_array($data['resources']) || count($data['resources'])!==count($resources)) return false;
                foreach ($resources as $id=>$value) {
                    $echo=$data['resources'][$id]??null;
                    if ((!is_int($echo) && !is_string($echo)) || (string)$echo!==$value) return false;
                }
            }
        }
        $amount=$quote['total']??$quote['price']??$quote['amount']??null;
        return is_numeric($amount) && (bool)preg_match('/^\d{1,11}(?:\.\d{1,8})?$/D',(string)$amount);
    }

    private static function amount(mixed $value): int
    {
        if ($value===0 || $value==='0') return 0;
        $number=AdminGuard::id($value);
        AdminGuard::ensure($number<=2147483647);
        return $number;
    }

    /** Accept an exact, supported increase. Never clamp paid resources to another quantity. */
    public static function resourceDelta(array $options,array $target): array
    {
        $id=$target['field'];
        $value=$target['value'];
        AdminGuard::ensure(!self::failed($options) && is_array($options['resources'] ?? null)
            && (string)($options['service_id'] ?? $target['remote'])===$target['remote']);
        $matches=array_values(array_filter($options['resources'],static fn($row)=>(string)($row['id'] ?? '')===(string)$id));
        AdminGuard::ensure(count($matches)===1);
        $row=$matches[0];
        $type=$row['type'] ?? '';
        if (in_array($target['type'],['select','radio'],true)) {
            AdminGuard::ensure(in_array($type,['select','radio'],true));
            $items=$selected=[];
            foreach ($row['items'] ?? [] as $option) {
                $key=AdminGuard::id($option['id'] ?? null);
                AdminGuard::ensure(!isset($items[$key]));
                $items[$key]=$option;
                if (filter_var($option['selected'] ?? false,FILTER_VALIDATE_BOOL)) $selected[]=$key;
            }
            AdminGuard::ensure(count($selected)<=1);
            $current=AdminGuard::id($row['current_value'] ?? $selected[0] ?? null);
            AdminGuard::ensure(isset($items[$current],$items[$value]) && (!$selected || $selected[0]===$current)
                && empty($items[$value]['hidden']) && empty($items[$value]['disabled']));
            if ($current!==$value) {
                $old=CatalogPricing::decimal($items[$current]['price'] ?? null);
                $new=CatalogPricing::decimal($items[$value]['price'] ?? null);
                AdminGuard::ensure(bccomp($new,$old,8)>0);
            }
        } else {
            AdminGuard::ensure(in_array($type,['qty','slider','sliderinput'],true));
            $current=self::amount($row['current_value'] ?? null);
            $min=self::amount($row['min'] ?? null);
            $max=self::amount($row['max'] ?? null);
            $step=AdminGuard::id($row['step'] ?? 1);
            AdminGuard::ensure($value>=$current && $value<=$max && ($current===$value || ($value>=$min && ($value-$min)%$step===0)));
        }
        return $current===$value ? [] : [$id=>(string)$value];
    }

    public static function offered(array $response,int $id): bool
    {
        if ($id<=0 || self::failed($response) || !is_array($response['package'] ?? null)) return false;
        $ids=array_column($response['package'],'id');
        return count(array_filter($ids,static fn($value)=>$value===$id || $value===(string)$id))===1;
    }

    /** WISECP offers same-package cycle changes without running the module upgrade method. */
    public static function options(array $service,array $products): array
    {
        if (!$products || ($service['status']??'')!=='active' || !self::cycle($service)) return [];
        $id=(int)$service['id'];
        $api=ApiClient::fromId((int)$service['options']['server_id']);
        $store=new Store($api->accountKey());
        $link=$store->get("binding.$id");
        $cfg=$service['options']['config']??[];
        $remote=$link['service_id']??'';
        $pool=($link['pool'] ?? false)===true;
        if (!is_string($remote) || !preg_match('/^[1-9][0-9]*$/D',$remote) || ($link['local_id'] ?? null)!==$id
            || ($cfg['wls_account']??'')!==$api->accountKey() || ($cfg['wls_service_id']??'')!==$remote
            || $pool!==($cfg['wls_pool'] ?? false) || ($cfg['wls_vm_id']??null)!==($link['vm_id'] ?? null)
            || ($pool ? (($link['vm_id'] ?? null)!=='' || ($cfg['wls_ready'] ?? null)!==true) : empty($link['vm_id']))
            || $store->get("owner.$remote")!==$id) return [];
        $out=[];
        foreach ($products as $row) {
            $target=(int)$row['id'];
            $plan=\Products::get($target);
            if (($plan['module']??'')!=='WhiteLabelServices' || (int)($plan['options']['server_id']??0)!==$api->serverId()
                || empty($plan['module_data']['wls_product_id']) || !empty($plan['module_data']['wls_review'])) continue;
            $same=$target===(int)$service['product_id'];
            if ($pool!==CloudPool::matches($plan['module_data']) || ($pool && !$same)) continue;
            if ($same) {
                $terms??=$api->request('GET',"/service/$remote/cycle");
                if (self::failed($terms) || ($terms['current']??null)!==self::cycle($service)) continue;
            } else {
                $allowed??=$api->request('GET',"/service/$remote/upgrade");
                if (!self::offered($allowed,(int)$plan['module_data']['wls_product_id'])) continue;
            }
            $prices=[];
            foreach ($row['prices'] as $price) {
                $term=self::cycle($price);
                if (!$term || !is_numeric($price['payable']??null) || $price['payable']<=0) continue;
                if ($same && (empty($terms['cycles'][$term]) || $term===$terms['current'])) continue;
                if (!$same && $term!==self::cycle($service)) continue;
                $prices[]=$price;
            }
            if ($prices) $out[]=['prices'=>$prices]+$row;
        }
        return $out;
    }
}
