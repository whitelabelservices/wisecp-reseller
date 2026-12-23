<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

final class AdminGuard
{
    public const TABS = [
        'overview'=>'PRODUCTS_OPERATION','catalog'=>'PRODUCTS_OPERATION',
        'services'=>'SERVICES_OPERATION','renewals'=>'SERVICES_OPERATION','upgrades'=>'SERVICES_OPERATION',
        'finance'=>'INVOICES_OPERATION','firewall'=>'SERVICES_OPERATION',
        'support'=>'TICKETS_OPERATION','alerts'=>'MODULES_SERVERS_SETTINGS',
        'brand'=>'MODULES_SERVERS_SETTINGS','system'=>'MODULES_SERVERS_SETTINGS',
        'reseller'=>'MODULES_SERVERS_SETTINGS','updates'=>'MODULES_SERVERS_SETTINGS',
    ];

    public static function allows(string $tab, callable $has): bool
    {
        return isset(self::TABS[$tab]) && $has('PRODUCTS_OPERATION') && $has(self::TABS[$tab])
            && ($tab!=='updates' || $has('AUTOMATION_SETTINGS'))
            && ($tab!=='upgrades' || $has('INVOICES_OPERATION'));
    }

    public static function root(): bool
    {
        return !empty(\UserManager::LoginData('admin')['id']) && defined('Admin::ROOT_PRIVILEGE_ID')
            && is_callable(['Admin','get_privilege_id']) && \Admin::get_privilege_id()===\Admin::ROOT_PRIVILEGE_ID;
    }

    public static function ensure(bool $condition): void
    {
        if (!$condition) throw new \DomainException('invalid');
    }

    public static function context(string $method, bool $csrf, string $actual, string $form, int $server, int $selected): void
    {
        self::ensure($method === 'POST' && $csrf && $actual !== '' && hash_equals($actual,$form)
            && $server > 0 && $server === $selected);
    }

    public static function id(mixed $id): int
    {
        self::ensure(is_int($id) || is_string($id));
        self::ensure((string)(int)$id === (string)$id && (int)$id > 0);
        return (int)$id;
    }

    public static function cents(mixed $value): int
    {
        self::ensure(is_numeric($value) && preg_match('/^\d{1,11}(?:\.\d{1,2}0*)?$/D',(string)$value)===1);
        return (int)round((float)$value*100);
    }

    public static function invoice(array $invoice, ?array $server, string $id, string $amount, string $currency): void
    {
        if (!isset($invoice['balance']) && !isset($invoice['remaining'])) {
            self::ensure(self::cents($invoice['credit'] ?? 0)===0);
        }
        $total = self::cents($invoice['balance'] ?? $invoice['remaining'] ?? $invoice['total'] ?? '');
        self::ensure((string)($invoice['id'] ?? '') === $id && strtolower($invoice['status'] ?? '')==='unpaid'
            && $total > 0 && $total === self::cents($amount)
            && preg_match('/^[A-Z]{3}$/D',$currency)===1 && ($invoice['currency'] ?? '') === $currency
            && ($server === null || (($server['credit_currency'] ?? '') === $currency
                && $total <= self::cents($server['credit_cap'] ?? ''))));
    }

    public static function approve(array $row, int $request, string $mode): array
    {
        self::ensure($mode==='manual' && $request>0 && ($row['request_id'] ?? null)===$request
            && ($row['status'] ?? null)==='pending' && ($row['revoked'] ?? null)===false
            && ($row['approved'] ?? null)===false);
        $row['approved']=true;
        return $row;
    }
}
