<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

final class AdminReport
{
    /** CatalogNative skips flagged existing plans, while new flagged plans are saved as hidden drafts. */
    public static function catalogPlan(array $item,bool $update): string
    {
        if (!empty($item['local_id'])) {
            return $update && ($item['status'] ?? '')==='existing' && empty($item['warnings']) ? 'update' : 'skip';
        }
        if ($update || ($item['status'] ?? '')!=='preview') return 'skip';
        return !empty($item['warnings']) || ($item['hidden'] ?? true) ? 'draft' : 'publish';
    }

    /** WLS fixed fees are denominated in the billing account's currency, before any storefront FX. */
    public static function paymentFees(array $response,string $currency): array
    {
        $rows=$response['payments'] ?? null;
        if (!is_array($rows) || count($rows)>250) return [];
        $out=[];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            try {
                $id=AdminGuard::id($row['id'] ?? null);
                CatalogPricing::resolve($currency,$row);
                $percent=AdminGuard::cents($row['percent_fee'] ?? null);
                $fixed=AdminGuard::cents($row['fixed_fee'] ?? null);
                if ($percent>=10000 || $fixed>99999999900 || isset($out[$id])) continue;
                $out[$id]=['name'=>ClientView::text($row['name'] ?? '','#'.$id),'currency'=>$currency,
                    'percent_fee'=>number_format($percent/100,2,'.',''),'fixed_fee'=>number_format($fixed/100,2,'.','')];
            } catch (\DomainException) { /* Do not turn unknown or incompatible fees into zero. */ }
        }
        return array_values($out);
    }

    /** Only browser-visible totals and stable, translatable reasons leave the import pipeline. */
    public static function catalogItem(array $item,array $pricing=[]): array
    {
        $out=array_intersect_key($item,array_flip(['id','local_id','status','prices','setup','current_prices','hidden','reseller_exclusive','discount_eligible','reseller_discount_rate']));
        $out['group']=ClientView::text($item['group'] ?? '','—');
        $out['name']=ClientView::text($item['name'] ?? '','Cloud Server');
        $out['options_count']=count($item['options'] ?? []);
        $out['warnings']=[];
        $out['margins']=[];
        if (in_array('Target currency changed',$item['warnings'] ?? [],true)) unset($out['current_prices']);
        foreach ($item['prices'] ?? [] as $term=>$sale) {
            if (!isset(Catalog::TERMS[$term],$item['costs'][$term],$pricing['rate'],$pricing['source_currency'],$pricing['currency'])) continue;
            try {
                $source=CatalogPricing::code(['currency_code'=>$pricing['source_currency']]);
                $currency=CatalogPricing::code(['currency_code'=>$pricing['currency']]);
                $rate=CatalogPricing::decimal($pricing['rate']);
                if (!$source || !$currency || bccomp($rate,'0',8)<=0 || ($currency===$source && bccomp($rate,'1',8)!==0)) continue;
                $converted=bcadd(bcmul(CatalogPricing::decimal($item['costs'][$term]),$rate,16),'0.005',2);
                $line=['cost'=>$converted]+self::termMargin($converted,$sale);
                if (!empty($item['reseller_discount_rate']) && isset($item['list_costs'][$term])) {
                    $line['list_cost']=bcadd(bcmul(CatalogPricing::decimal($item['list_costs'][$term]),$rate,16),'0.005',2);
                }
                if (isset($out['current_prices'][$term])) $line+=self::termMargin($converted,$out['current_prices'][$term],'current_');
                $out['margins'][$term]=$line;
            } catch (\DomainException) { /* Never estimate a missing cost or exchange rate. */ }
        }
        foreach ($item['warnings'] ?? [] as $warning) {
            $reason=preg_replace('/ #([1-9]\d*)$/D','',(string)$warning);
            $code=match ($reason) {
                'Local prices changed'=>'warn_local','Source currency changed'=>'warn_source',
                'Target currency changed'=>'warn_target','Options or option prices changed'=>'warn_options',
                'Add-on billing periods require review'=>'warn_period','Missing billing period'=>'warn_missing',
                'SSH key provisioning requires review'=>'warn_ssh','Unsupported form'=>'warn_form',
                'Unsupported range'=>'warn_range','No available choices'=>'warn_choice',
                'Combined setup and recurring option requires review'=>'warn_combined',
                default=>'catalog_review',
            };
            $row=['code'=>$code];
            if (preg_match('/ #([1-9]\d*)$/D',(string)$warning,$match)) $row['id']=(int)$match[1];
            $out['warnings'][]=$row;
        }
        return $out;
    }

    private static function termMargin(string $cost,mixed $sale,string $prefix=''): array
    {
        $sale=CatalogPricing::decimal($sale);
        $profit=bcsub($sale,$cost,2);
        $loss=bccomp($profit,'0',2)<0;
        $positive=bccomp($sale,'0',2)>0;
        $margin=$positive ? bcadd(bcdiv(bcmul($profit,'100',2),$sale,8),$loss?'-0.005':'0.005',2) : null;
        $tone=$loss?'margin_loss':($positive && bccomp(bcmul($profit,'100',2),bcmul($sale,'10',2),2)<0 ? 'margin_low':null);
        return [$prefix.'margin'=>$margin,$prefix.'tone'=>$tone,$prefix.'profit'=>$profit];
    }

    public static function monthly(mixed $amount, string $cycle): ?float
    {
        $months = match(strtolower($cycle)) {
            'monthly','m'=>1,'quarterly','q'=>3,'semi-annually','semiannually','s'=>6,
            'annually','annual','yearly','a'=>12,'biennially','b'=>24,'triennially','t'=>36,
            default=>0
        };
        return $months && is_numeric($amount) && $amount>=0 ? round((float)$amount/$months,4) : null;
    }

    public static function margin(float $revenue, ?float $cost): ?float
    {
        return $revenue>0 && $cost!==null ? round(100*($revenue-$cost)/$revenue,2) : null;
    }

    public static function csv(array $rows): string
    {
        $fp=fopen('php://temp','w+');
        if ($rows) fputcsv($fp,array_keys(reset($rows)),',','"','');
        foreach ($rows as $row) {
            fputcsv($fp,array_map(static function ($v) {
                if (is_string($v) && preg_match('/^(?:[\x00-\x20]*[=+@-]|[\t\r\n])/',$v)) return "'".$v;
                return $v;
            },$row),',','"','');
        }
        rewind($fp);
        $output=stream_get_contents($fp);
        fclose($fp);
        return $output;
    }

    /** Never hand a partial inventory to the synchronizer. */
    public static function pages(callable $fetch, string $key, ?callable $prepare=null): array
    {
        $rows=[];
        $pages=null;
        for ($page=1; $page<=30; $page++) {
            $data=$fetch($page);
            $batch=$data[$key] ?? null;
            $meta=$data['pagination'] ?? $data['meta'] ?? $data;
            $last=$meta['total_pages'] ?? $meta['pages'] ?? $meta['last_page'] ?? 1;
            AdminGuard::ensure($page<$last || (empty($meta['has_more']) && empty($meta['next_page'])));
            AdminGuard::ensure(is_array($batch) && ctype_digit((string)$last) && $last>=1 && $last<=30);
            $pages ??= (int)$last;
            AdminGuard::ensure((int)$last===$pages && ($pages===1 || $batch!==[])
                && (int)($meta['page'] ?? $meta['current_page'] ?? $page)===$page);
            foreach ($batch as $row) {
                $id=AdminGuard::id($row['id'] ?? null);
                AdminGuard::ensure(!isset($rows[$id]));
                $rows[$id]=$row;
            }
            if ($page===$pages) {
                AdminGuard::ensure((int)($meta['total'] ?? count($rows))===count($rows));
                return $rows;
            }
            if ($prepare) $prepare($page,$pages);
        }
        throw new \DomainException('pages');
    }

    public static function forecast(array $invoices, string $currency, mixed $credit, string $today): array
    {
        if (!is_numeric($credit) || !is_finite((float)$credit) || !preg_match('/^[A-Z]{3}$/D',$currency) || !self::date($today)) return [];
        $balances=array_fill_keys([7,14,30], (float)$credit);
        foreach ($invoices as $bill) {
            if (strtolower($bill['status'] ?? '')!=='unpaid') continue;
            $due=self::date($bill['duedate'] ?? null);
            $outstanding=self::outstanding($bill);
            if (($bill['currency'] ?? '')!==$currency || $outstanding===null || !$due) return [];
            foreach ($balances as $days=>$amount) {
                if (strtotime($due)<=strtotime("+$days days",strtotime($today))) {
                    $balances[$days]=round($amount-$outstanding,2);
                }
            }
        }
        return $balances;
    }

    public static function date(mixed $raw): ?string
    {
        if (!is_string($raw) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)(?:[T ]\d\d:\d\d(?::\d\d(?:\.\d+)?)?(?:Z|[+-]\d\d:\d\d)?)?$/D',trim($raw),$m)
            || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) return null;
        return $m[1].'-'.$m[2].'-'.$m[3];
    }

    /** Supplier dates are calendar dates, so a daylight-saving change must not affect the boundary. */
    public static function renewalRisk(array $row,string $today): bool
    {
        if (empty($row['service_id']) || empty($row['local_id']) || $row['local_status']!=='active'
            || in_array($row['state'],['conflict','missing','closed'],true) || !($date=self::date($row['due']))) return false;
        $due=new \DateTimeImmutable($date);
        $local=self::date($row['local_due']);
        return $due<=(new \DateTimeImmutable($today))->modify('+3 days')
            || ($local && $due->diff(new \DateTimeImmutable($local))->days>=3);
    }

    /** A provider subscription can be active before WISECP has actually handed over the VM. */
    public static function delivery(array $row,mixed $ready,bool $pending,?int $members=null): string
    {
        $status=strtolower($row['status'] ?? '');
        if (in_array($row['state'],['conflict','missing','closed'],true)
            || !in_array($row['local_status'],['active','waiting','inprocess'],true)
            || !in_array($status,['active','pending','provisioning'],true)) return 'delivery_unknown';
        if ($pending || $ready===false || in_array(strtolower($row['power'] ?? ''),['pending','creating','provisioning'],true))
            return 'delivery_preparing';
        if ($ready!==true || $row['local_status']!=='active' || $status!=='active') return 'delivery_unknown';
        if (!empty($row['pool'])) return $members===null ? 'delivery_unknown' : ($members===0?'delivery_empty':'delivery_pool');
        return !empty($row['vm_id']) && ToolContext::identifier((string)$row['vm_id']) ? 'delivery_ready' : 'delivery_unknown';
    }

    /** Group the complete inventory before paging, preserving provider order within each status. */
    public static function orderInventory(array $rows): array
    {
        $buckets=array_fill(0,5,[]);
        foreach ($rows as $row) {
            $status=!empty($row['service_id']) ? ($row['status']??'') : ($row['local_status']??'');
            $status=strtolower(trim((string)$status));
            $index=match ($status) {
                'active','completed'=>0,
                'suspend','suspended'=>1,
                'pending','waiting','inprocess','provisioning'=>2,
                'cancelled','canceled','terminated','closed'=>!empty($row['service_id']) ? 4 : 3,
                default=>3,
            };
            $row['ended']=$index===4;
            $row['lifecycle']=empty($row['service_id']) ? '' : match ($index) {
                0=>'active',1=>'suspended',2=>'pending',4=>in_array($status,['cancelled','canceled'],true)?'cancelled':'terminated',
                default=>'other',
            };
            $buckets[$index][]=$row;
        }
        return array_merge(...$buckets);
    }

    public static function compare(array $local,array $remote): string
    {
        $normalize=static fn($state)=>match (strtolower((string)$state)) {
            'active','completed'=>'active','waiting','inprocess','pending','provisioning'=>'pending',
            'suspended'=>'suspended','cancelled','canceled','terminated','expired','closed'=>'closed',
            default=>null,
        };
        $a=$normalize($local['status'] ?? '');
        $b=$normalize($remote['status'] ?? '');
        if (!$a || !$b) return 'unknown';
        if ($a==='closed' && $a===$b) return 'closed';
        $due=self::date($remote['next_due'] ?? $remote['expires'] ?? null);
        $localDue=self::date($local['duedate'] ?? null);
        $different=$due && $localDue && $due!==$localDue;
        if ($a!==$b) return $different ? 'both_difference' : 'status_difference';
        if (!$due || !$localDue) return 'unknown';
        return $different ? 'difference' : 'ok';
    }

    public static function outstanding(array $bill): ?float
    {
        $amount=$bill['balance'] ?? $bill['remaining'] ?? null;
        if ($amount===null) {
            if (!is_numeric($bill['credit'] ?? 0) || (float)($bill['credit'] ?? 0)!==0.0) return null;
            $amount=$bill['total'] ?? null;
        }
        return is_numeric($amount) && is_finite((float)$amount) && $amount>=0 ? round((float)$amount,2) : null;
    }

    /** Invoice amounts take priority. With incomplete line items we can only project invoices. */
    public static function runway(array $invoices,array $services,string $currency,mixed $credit,string $today): array
    {
        $empty=['balances'=>[],'shortfall'=>null,'upcoming'=>[],'covered'=>0];
        $balances=self::forecast($invoices,$currency,$credit,$today);
        if (!$balances || !self::date($today)) return $empty;
        $covered=$seen=$bills=$upcoming=[];
        $ambiguous=false;
        $includesFunding=false;
        foreach ($invoices as $bill) {
            if (strtolower($bill['status'] ?? '')!=='unpaid') continue;
            if (isset($bill['id'])) {
                if (isset($bills[$bill['id']])) return $empty;
                $bills[$bill['id']]=true;
            }
            if (empty($bill['items']) || !is_array($bill['items'])) { $ambiguous=true; continue; }
            foreach ($bill['items'] as $item) {
                $type=strtolower((string)($item['type'] ?? ''));
                // Credit lines refer to a funding request, even when item_id happens to match a service.
                // The open invoice is already included in forecast(). Never suggest funding another one.
                if (in_array($type,['credit','addfunds'],true)) {
                    $includesFunding=true;
                    continue;
                }
                if (!in_array($type,['hosting','service','renewal'],true)) {
                    if (!in_array($type,['upgrade','domain','addon','other','latefee','fee','tax'],true)) $ambiguous=true;
                    continue;
                }
                $id=$item['service_id'] ?? $item['item_id'] ?? null;
                if (!preg_match('/^[1-9][0-9]*$/D',(string)$id)) { $ambiguous=true; continue; }
                $covered[(int)$id]=true;
            }
        }
        $through=date('Y-m-d',strtotime('+30 days',strtotime($today)));
        $count=0;
        foreach ($services as $row) {
            if (strtolower($row['status'] ?? '')!=='active' || Cancellation::requested($row)) continue;
            $sid=(int)($row['id'] ?? 0);
            if (!$sid || isset($seen[$sid])) return $empty;
            $seen[$sid]=true;
            if (isset($covered[$sid])) { $count++; continue; }
            $rawDue=$row['next_due'] ?? $row['expires'] ?? null;
            // WLS may retain a historical product price even when the current cycle is Free.
            if (strtolower((string)($row['billingcycle']??''))==='free' && in_array($rawDue,[null,'','0000-00-00'],true)) continue;
            $due=self::date($rawDue);
            if (!$due) return $empty;
            if ($due>$through) continue;
            $cost=$row['total'] ?? null;
            $code=$row['currency'] ?? $row['currency_code'] ?? $currency;
            if ($ambiguous || $code!==$currency || !is_numeric($cost) || !is_finite((float)$cost) || $cost<0) return $empty;
            if ((float)$cost===0.0) continue;
            $upcoming[]=['service_id'=>$sid,'due'=>$due,'total'=>round((float)$cost,2),'currency'=>$currency];
            foreach ($balances as $days=>$amount) {
                if ($due<=date('Y-m-d',strtotime("+$days days",strtotime($today)))) $balances[$days]=round($amount-$cost,2);
            }
        }
        usort($upcoming,static fn($a,$b)=>[$a['due'],$a['service_id']]<=>[$b['due'],$b['service_id']]);
        return compact('balances','upcoming')+['includes_funding'=>$includesFunding,'shortfall'=>max(0.0,-$balances[30]),'covered'=>$count];
    }

    public static function firewallGroup(array $payload,int $id): array
    {
        $group=($payload['group'] ?? [])+$payload;
        AdminGuard::ensure(AdminGuard::id($group['id'] ?? null)===$id);
        if (isset($group['links'],$group['servers'])) AdminGuard::ensure($group['links']===$group['servers']);
        $group['servers']=$group['links'] ?? $group['servers'] ?? null;
        $rules=$group['rules'] ?? [];
        if (isset($rules['ipv4']) || isset($rules['ipv6'])) {
            $flat=[];
            foreach ([4,6] as $family) foreach ($rules['ipv'.$family] ?? [] as $row) {
                AdminGuard::ensure((int)($row['family'] ?? $family)===$family);
                $flat[]=['family'=>$family]+$row;
            }
            $rules=$flat;
        }
        $group['rules']=[];
        $group['deletable']=[];
        $group['can_add']=!array_key_exists('can_add_rule',$group) || filter_var($group['can_add_rule'],FILTER_VALIDATE_BOOL);
        $locked=[];
        $uncertain=false;
        $group['managed']=[];
        $locks=$group['locked_rules']??[];
        AdminGuard::ensure(is_array($locks));
        foreach ($locks as $entry) {
            // A provider-managed egress policy is a descriptor, not an editable
            // ingress rule. Only explicit numeric lock IDs refer to editable rows.
            if (is_array($entry) && !isset($entry['id'])) {
                $egress=($entry['direction']??'')==='out' && ($entry['locked']??null)===true;
                $uncertain=$uncertain || !$egress;
                $group['managed'][]=[
                    'direction'=>$egress?'out':null,
                    'action'=>in_array($entry['action']??null,['DROP','REJECT','ACCEPT'],true)?$entry['action']:null,
                    'protocol'=>in_array($entry['proto']??null,['tcp','udp','icmp'],true)?strtoupper($entry['proto']):null,
                    'port'=>is_scalar($entry['port']??null) && preg_match('/^[0-9]{1,5}(?:-[0-9]{1,5})?$/D',(string)$entry['port'])?(string)$entry['port']:null,
                ];
                continue;
            }
            $locked[]=AdminGuard::id(is_array($entry)?$entry['id']:$entry);
        }
        if ($uncertain) $group['can_add']=false;
        $seen=[];
        foreach ($rules as $rule) {
            $key=AdminGuard::id($rule['id'] ?? null);
            AdminGuard::ensure(!isset($seen[$key]));
            $seen[$key]=true;
            if (!$uncertain && empty($rule['locked']) && ($rule['direction'] ?? 'in')==='in' && !in_array($key,$locked,true)
                && (!array_key_exists('can_delete',$rule) || filter_var($rule['can_delete'],FILTER_VALIDATE_BOOL))) $group['deletable'][]=$key;
            $port=(string)($rule['port'] ?? $rule['port_display'] ?? '');
            $source=(string)($rule['source'] ?? $rule['source_display'] ?? '');
            [$ip,$mask]=array_pad(explode('/',$source,2),2,null);
            $preset=strtolower((string)($rule['preset'] ?? $rule['protocol'] ?? $rule['proto'] ?? ''));
            $family=(int)($rule['family'] ?? 0);
            $group['rules'][]=['id'=>$key,'family'=>in_array($family,[4,6],true)?$family:null,
                'preset'=>in_array($preset,[...AdminActions::PRESETS,'all','smtp'],true)?$preset:null,
                'port'=>preg_match('/^[0-9]{1,5}(?:-[0-9]{1,5})?$/D',$port)?$port:null,
                'source_type'=>($rule['source_type'] ?? '')==='any'||in_array(strtolower($source),['any','0.0.0.0/0','::/0'],true)?'any':'cidr',
                'source'=>filter_var($ip,FILTER_VALIDATE_IP) && ($mask===null || (ctype_digit($mask) && (int)$mask<=128)) ? $source : null,
                'fw_note_display'=>mb_substr(ClientView::text($rule['note'] ?? '','—'),0,64)];
        }
        return $group;
    }

    public static function convert(?float $amount, string $from, string $to, array $policy): ?float
    {
        if ($amount===null || !$from || !$to) return null;
        if ($from===$to) return $amount;
        if (($policy['source_currency'] ?? null)!==$from || ($policy['currency'] ?? null)!==$to
            || !is_numeric($policy['rate'] ?? null) || $policy['rate']<=0) return null;
        return round($amount*$policy['rate'],4);
    }

    /** Only complete, comparable rows contribute to totals. Preserve sub-cent monthly prorations until display. */
    public static function monthlyTotals(array $rows): array
    {
        $totals=[];
        foreach ($rows as $row) {
            $code=is_string($row['currency'] ?? null) && preg_match('/^[A-Z]{3}$/D',$row['currency']) ? $row['currency'] : '';
            $totals[$code] ??= ['mrr'=>'0','cost'=>'0','complete'=>0,'losses'=>0,'unknown'=>0];
            $fxSource=$row['source_currency'] ?? $row['cost_currency'] ?? null;
            if (!empty($row['fx_checked']) && !empty($fxSource)) {
                $totals[$code]['rates'][$fxSource]=['rate'=>$row['fx_rate'],'checked'=>$row['fx_checked']];
            }
            if (!$code || !is_numeric($row['mrr'] ?? null) || !is_numeric($row['cost'] ?? null)
                || !is_finite((float)$row['mrr']) || !is_finite((float)$row['cost'])) {
                ++$totals[$code]['unknown'];
                continue;
            }
            ++$totals[$code]['complete'];
            if ($row['mrr']<$row['cost']) ++$totals[$code]['losses'];
            foreach (['mrr','cost'] as $key) {
                $totals[$code][$key]=bcadd($totals[$code][$key],number_format((float)$row[$key],4,'.',''),4);
            }
        }
        foreach ($totals as &$total) {
            $total['profit']=bcsub($total['mrr'],$total['cost'],4);
            foreach (['mrr','cost','profit'] as $key) {
                $total[$key]=$total['complete'] ? number_format((float)$total[$key],2,'.','') : null;
            }
        }
        unset($total);
        ksort($totals);
        return $totals;
    }

    public static function group(array $rows,string $by): array
    {
        AdminGuard::ensure(in_array($by,['location','product'],true));
        $groups=[];
        foreach ($rows as $row) {
            $key=serialize([$row[$by],$row['currency']]);
            $groups[$key] ??= [$by=>$row[$by],'count'=>0,'currency'=>$row['currency'],'mrr'=>0.0,'cost'=>0.0,'commission'=>0.0];
            ++$groups[$key]['count'];
            foreach (['mrr','cost','commission'] as $field) {
                $value=$groups[$key][$field];
                $groups[$key][$field]=($value===null || !is_numeric($row[$field])) ? null : round($value+$row[$field],4);
            }
        }
        foreach ($groups as &$group) {
            $group['profit']=isset($group['mrr'],$group['cost']) ? round($group['mrr']-$group['cost'],2) : null;
            $group['margin']=isset($group['mrr']) ? self::margin($group['mrr'],$group['cost']) : null;
        }
        unset($group);
        return array_values($groups);
    }
}
