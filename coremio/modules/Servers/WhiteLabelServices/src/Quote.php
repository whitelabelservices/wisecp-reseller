<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use DomainException;
defined('CORE_FOLDER') or exit;

final class Quote
{
    /** Older replies omit cycle. Every explicit value must match the requested term. */
    public static function checkProduct(array $reply,int $product,string $cycle): void
    {
        $item=$reply['items'][0]??null;
        if (PlanChange::failed($reply) || !is_array($item) || count($reply['items'])!==1
            || !isset($reply['summary']['total']) || !filter_var($item['valid']??false,FILTER_VALIDATE_BOOL)
            || AdminGuard::id($item['product']['id']??null)!==$product)
            throw new DomainException('Unverified WLS quote.');
        foreach ([$item['cycle']??null,$item['product']['cycle']??null] as $quoted) {
            if ($quoted!==null && $quoted!==$cycle) throw new DomainException('Conflicting WLS quote period.');
        }
    }

    private static function money(string $amount): string
    {
        return bcadd($amount,'0.005',2);
    }

    /**
     * One product, in the reseller account currency. WLS total is due after credit.
     * When $portalRate !== '1', the raw quote payload is in USD and is scaled into $accountCurrency
     * after verifying internal total consistency (prevents double conversion and rounding noise).
     */
    public static function summary(array $response,?string $accountCurrency=null,string $portalRate='1'): array
    {
        $portalRate=CatalogPricing::decimal($portalRate);
        if (bccomp($portalRate,'0',8)<=0) throw new DomainException('Invalid portal currency rate.');
        $converted=bccomp($portalRate,'1',8)!==0;
        $sum=$response['summary']??[];
        $item=$response['items'][0]??[];
        $product=$item['product']??[];
        $recurring=$sum['recurring'][0]??[];
        $taxes=$sum['tax']??[];
        if (!is_array($sum) || !is_array($item) || !is_array($product) || !is_array($recurring)
            || !is_array($taxes) || !empty($product['out_of_stock']) || !empty($item['error'])
            || !filter_var($item['valid']??true,FILTER_VALIDATE_BOOL))
            throw new DomainException('Unavailable WLS quote.');
        if ($converted) {
            if (!$accountCurrency || strtoupper(trim($accountCurrency))==='USD')
                throw new DomainException('Invalid quote conversion currency.');
            $declared=CatalogPricing::resolve(null,$response,$sum,$item,$product,$recurring);
            if ($declared!==null && $declared!=='USD')
                throw new DomainException('Conflicting quote currency.');
            $currency=strtoupper(trim($accountCurrency));
        } else {
            $currency=CatalogPricing::resolve($accountCurrency,$response,$sum,$item,$product,$recurring);
        }
        $base=$sum['subtotal']??$sum['cost']??$product['price']??null;
        if (!$currency || ($base===null && !isset($sum['total']) && !isset($recurring['price'])))
            throw new DomainException('Incomplete WLS quote.');

        $subtotal=CatalogPricing::decimal($base??0);
        $setup=CatalogPricing::decimal($sum['setup_fee']??$product['setup']??0);
        $discount=CatalogPricing::decimal($sum['discount']??0);
        $credit=CatalogPricing::decimal($sum['credit']??0);
        $total=isset($sum['total'])?CatalogPricing::decimal($sum['total']):null;
        $renewal=CatalogPricing::decimal($recurring['price']??0);
        $tax='0';
        $labels=[];
        foreach ($taxes as $row) {
            if (!is_array($row) || !is_string($row['name']??'Tax')) throw new DomainException('Invalid WLS tax.');
            CatalogPricing::resolve($converted?'USD':$currency,$row);
            $tax=bcadd($tax,CatalogPricing::decimal($row['tax']??null),8);
            $name=mb_substr(trim(strip_tags($row['name']??'Tax')),0,80);
            $rate=$row['value']??'';
            $labels[]=$name.($rate===''?'':' '.CatalogPricing::decimal($rate).'%');
        }

        $gross=bcadd(bcsub(bcadd($subtotal,$setup,8),$discount,8),$tax,8);
        if (bccomp($gross,'0',8)===0 && bccomp($discount,'0',8)===0)
            $gross=bccomp($renewal,'0',8)>0?$renewal:bcadd($credit,$total??'0',8);
        $rawNet=bcsub($gross,$credit,8);
        $net=self::money($rawNet);
        if (bccomp($gross,'0',8)<0 || bccomp($rawNet,'0',8)<0 || bccomp($net,'0',2)<0 || ($total!==null && bccomp($net,self::money($total),2)!==0))
            throw new DomainException('Conflicting WLS quote totals.');

        if ($converted) {
            $subtotal=bcmul($subtotal,$portalRate,8);
            $setup=bcmul($setup,$portalRate,8);
            $discount=bcmul($discount,$portalRate,8);
            $tax=bcmul($tax,$portalRate,8);
            $credit=bcmul($credit,$portalRate,8);
            $gross=bcmul($gross,$portalRate,8);
            $rawNet=bcmul($rawNet,$portalRate,8);
            $renewal=bcmul($renewal,$portalRate,8);
            $net=self::money($rawNet);
        }

        return [
            'subtotal'=>self::money($subtotal),'setup_fee'=>self::money($setup),'discount'=>self::money($discount),
            'tax_total'=>self::money($tax),'tax_label'=>implode(', ',$labels),'gross_total'=>self::money($gross),
            'credit'=>self::money($credit),'total'=>$net,'recurring_price'=>self::money(bccomp($renewal,'0',8)>0?$renewal:$gross),
            'currency'=>$currency,
        ];
    }
}
