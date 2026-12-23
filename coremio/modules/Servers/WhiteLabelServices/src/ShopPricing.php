<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

final class ShopPricing
{
    public static function source(ApiClient $api): string
    {
        $balance=$api->request('GET','/balance')['details'] ?? [];
        $code=CatalogPricing::code($balance);
        AdminGuard::ensure($code!==null && preg_match('/^[A-Z]{3}$/D',$code)===1);
        return $code;
    }

    // Account currency from /balance. Some portal endpoints (/order, /quote) return USD amounts for non-USD accounts; Catalog::portalRate() verifies and converts them.
    public static function resolve(string $source,mixed $markup): array
    {
        $markup=CatalogPricing::decimal($markup);
        AdminGuard::ensure(bccomp($markup,'500',8)<=0);
        $id=AdminGuard::id(\Config::get('general/currency') ?: \Money::local_cid());
        $target=self::target($id);
        return ['source_currency'=>$source,'currency'=>$target['code'],'currency_id'=>$id,
            'rate'=>self::exchangeRate($source,$target),'markup'=>$markup];
    }

    /** Resolve the requested WISECP currency, including services billed outside the shop default. */
    public static function target(int $id): array
    {
        AdminGuard::ensure($id>0);
        $target=\Money::Currency($id,true);
        $currency=$target['code'] ?? '';
        AdminGuard::ensure((int)($target['id'] ?? 0)===$id && preg_match('/^[A-Z]{3}$/D',$currency)===1
            && ($target['status'] ?? 'active')==='active');
        return $target;
    }

    public static function exchangeRate(string $source,array $target): string
    {
        $currency=$target['code'];
        $rate='1';
        if ($source!==$currency) {
            $from=\Money::Currency($source,true);
            AdminGuard::ensure(($from['code'] ?? null)===$source && ($from['status'] ?? 'active')==='active');
            $base=CatalogPricing::decimal($from['rate'] ?? null);
            $destination=CatalogPricing::decimal($target['rate'] ?? null);
            AdminGuard::ensure(bccomp($base,'0',8)>0);
            $rate=bcdiv($destination,$base,8);
            AdminGuard::ensure(bccomp($rate,'0',8)>0);
        }
        return $rate;
    }
}
