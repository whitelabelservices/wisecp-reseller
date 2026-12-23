<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** Normalize to known catalog cities. Never persist a location ID, host, free-form note or raw API form. */
final class ServiceRegion
{
    public static function city(mixed $value): string
    {
        if (is_array($value)) $value=$value['city'] ?? $value['name'] ?? $value['title'] ?? '';
        if (!is_string($value) || mb_strlen($value)>150 || preg_match('~[./:@<>\p{C}\\\\]~u',$value)!==0) return '';
        return ClientView::location($value);
    }

    /** Look up the selected item, not the first available city in a plan. */
    public static function selected(array $service): string
    {
        foreach (['location','location_name','city','region'] as $key) {
            if ($city=self::city($service[$key] ?? '')) return $city;
        }
        foreach (is_array($service['forms'] ?? null) ? $service['forms'] : [] as $form) {
            if (!is_array($form)) continue;
            $rawVar=trim((string)($form['variable'] ?? ''));
            if ($rawVar==='') $rawVar=trim((string)($form['metadata']['variable'] ?? ''));
            if (strtolower($rawVar)!=='location') continue;
            $value=$form['value'] ?? '';
            if (!is_scalar($value) || (string)$value==='') continue;
            foreach (is_array($form['items'] ?? null)?$form['items']:[] as $option) {
                if (is_scalar($option['id']??null) && (string)$option['id']===(string)$value) return self::city($option);
            }
            return self::city($value);
        }
        return '';
    }

    /** @return array{0:string,1:string} city plus a stable, non-sensitive CSV source */
    public static function report(array $remote,array $options,array $state): array
    {
        if ($city=self::selected($remote)) return [$city,'wls'];
        $sid=(string)($options['config']['wls_service_id'] ?? '');
        if ($sid!=='' && (string)($state['service_id'] ?? '')===$sid && ($city=self::city($state['location'] ?? ''))) return [$city,'sync'];
        if ($city=self::city($remote['name'] ?? '')) return [$city,'wls_plan'];
        foreach ([$options['category_name'] ?? '',$options['local_category_name'] ?? ''] as $candidate) {
            if ($city=self::city($candidate)) return [$city,'wisecp_category'];
        }
        return ['','unknown'];
    }
}
