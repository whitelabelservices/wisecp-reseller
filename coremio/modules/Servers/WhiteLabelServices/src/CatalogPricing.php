<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined("CORE_FOLDER") or exit;

use DomainException;

final class CatalogPricing
{
    public readonly array $details;

    public function __construct(array $in)
    {
        if (!function_exists('bcmul')) throw new DomainException('BCMath required.');
        $source = self::code(['currency_code'=>$in['source_currency'] ?? null]);
        $currency = self::code(['currency_code'=>$in['currency'] ?? null]);
        $rate = self::decimal($in['rate'] ?? '');
        if (!$source || !$currency
            || bccomp($rate, '0', 8) <= 0 || ($source === $currency && bccomp($rate, '1', 8))) {
            throw new DomainException('Invalid exchange rate or currency.');
        }
        $markup = self::decimal($in['markup'] ?? 0);
        $tax = self::decimal($in['tax'] ?? 0);
        $commission = self::decimal($in['commission'] ?? 0);
        if (bccomp($commission, '100', 8) >= 0) throw new DomainException('Invalid commission.');
        $margin = bcadd(bcdiv(bcmul($markup, '100', 8), bcadd('100', $markup, 8), 8), '0.005', 2);
        $this->details = compact('currency','rate','markup','tax','commission','margin') + [
            'source_currency'=>$source, 'date'=>gmdate('c'), 'round99'=>!empty($in['round99']),
        ];
    }

    public static function decimal(mixed $value): string
    {
        if (!is_numeric($value) || !preg_match('/^\d{1,12}(\.\d{1,8})?$/D', (string)$value)) {
            throw new DomainException('Invalid price or exchange rate.');
        }
        return (string)$value;
    }

    public static function code(array $row): ?string
    {
        return self::readCode($row,null);
    }

    private static function readCode(array $row,?string $source): ?string
    {
        $aliases = ['TL'=>'TRY','₺'=>'TRY','€'=>'EUR','£'=>'GBP','₹'=>'INR','₽'=>'RUB','US$'=>'USD','CA$'=>'CAD','AU$'=>'AUD'];
        $codes = [];
        $dollar = false;
        foreach (['currency_code','currency'] as $key) {
            $value = $row[$key] ?? null;
            if (is_array($value)) $value = $value['code'] ?? $value['currency_code'] ?? null;
            if ($value === null || $value === '' || ($key === 'currency' && is_numeric($value))) continue;
            if (!is_string($value)) throw new DomainException('Invalid currency.');
            $value = strtoupper(trim($value));
            if ($value === '$') {
                $dollar = true;
                continue;
            }
            $code = $aliases[$value] ?? $value;
            if (!preg_match('/^[A-Z]{3}$/D',$code)) throw new DomainException('Invalid currency.');
            $codes[$code] = true;
        }
        $formatted = $row['formatted'] ?? '';
        if (is_string($formatted)) {
            $text = html_entity_decode(strip_tags($formatted),ENT_QUOTES | ENT_HTML5,'UTF-8');
            preg_match_all('/(?<!\pL)(?:TRY|TL|EUR|USD|GBP|CAD|AUD|NZD|CHF|RUB|CNY|JPY|INR|AZN|AED|SAR|PLN|HKD|SGD|BRL|MXN)(?!\pL)|(?:US|CA|AU)?\$|₺|€|£|₹|₽/iu',$text,$matches);
            foreach ($matches[0] as $value) {
                $value = strtoupper($value);
                if ($value === '$') $dollar = true;
                else $codes[$aliases[$value] ?? $value] = true;
            }
        }
        if ($dollar) {
            $candidate = array_key_first($codes) ?? $source;
            $dollars = ['CAD','AUD','NZD','HKD','SGD','BRL','MXN'];
            $codes[in_array($candidate,$dollars,true) ? $candidate : 'USD'] = true;
        }
        if (count($codes)>1) throw new DomainException('Currency mismatch.');
        return array_key_first($codes);
    }

    public static function resolve(?string $source,array ...$rows): ?string
    {
        $source = self::code(['currency_code'=>$source]);
        foreach ($rows as $row) {
            $code = self::readCode($row,$source);
            if ($code && $source && $code !== $source) throw new DomainException('Currency mismatch.');
            $source ??= $code;
        }
        return $source;
    }

    public function currency(array $row): void
    {
        self::resolve($this->details['source_currency'],$row);
    }

    public function sale(mixed $cost, bool $round = false): string
    {
        $p = $this->details;
        $value = bcmul(self::decimal($cost), $p['rate'], 16);
        foreach (['markup','tax'] as $field) {
            $value = bcmul($value, bcdiv(bcadd('100', $p[$field], 8), '100', 10), 16);
        }
        $value = bcdiv(bcmul($value, '100', 16), bcsub('100', $p['commission'], 8), 16);
        $amount = bcadd($value, '0.005', 2);
        if (bccomp($value, '0', 16) && !bccomp($amount, '0', 2)) throw new DomainException('Price rounds to zero.');
        if ($round && $p['round99'] && bccomp($amount, '0', 2)) {
            $whole = bcadd($amount, '0', 0);
            if (bccomp($amount, $whole, 2) > 0) {
                $amount = bcadd($whole, '0.99', 2);
            }
        }
        return $amount;
    }
}
