<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

final class AdminAlerts
{
    private const DRIFT_PERCENT = 1.0;

    /** Send only the presence of each credential to the settings view. */
    public static function settings(Store $store): array
    {
        $alerts=$store->get('alerts',[]);
        $secrets=$store->get('alertSecrets',[]);
        $savedFields=[];
        foreach (['slack','discord','telegram','chat_id','webhook','secret'] as $key)
            $savedFields[$key]=is_string($secrets[$key] ?? null) && $secrets[$key]!=='';
        $currency=$store->get('policy',[])['source_currency'] ?? '';
        $alertCurrency=is_string($currency) && preg_match('/^[A-Z]{3}$/D',$currency) ? $currency : '';
        $exchangeThreshold=(float)($store->get('pricing_settings',[])['threshold'] ?? self::DRIFT_PERCENT);
        return compact('alerts','savedFields','alertCurrency','exchangeThreshold');
    }

    /** The scheduler decides which events and destinations have consent. */
    public static function events(Store $store): array
    {
        return $store->locked('monitor',static function () use ($store): array {
            $version=(require dirname(__DIR__).'/config.php')['version'];
            $state=$store->get('monitor',[]);
            $events=[];
            $previous=$state['version'] ?? '';
            if ($previous!=='' && $previous!==$version) {
                $events['version']="WhiteLabelServices installed version changed from $previous to $version.";
            }
            $day=gmdate('Y-m-d');
            if (($state['day'] ?? '')!==$day) {
                $policy=$store->get('policy',[]);
                $threshold=(float)($store->get('pricing_settings',[])['threshold'] ?? self::DRIFT_PERCENT);
                $state['fx']=self::exchange($policy,$threshold);
                $state['day']=$day;
                $state['checked']=time();
                if (isset($state['fx']['message'])) $events['exchange']=$state['fx']['message'];
            } elseif (!$events) {
                return [];
            }
            $state['version']=$version;
            $store->put('monitor',$state);
            return $events;
        });
    }

    private static function exchange(array $policy,float $threshold): array
    {
        $from=$policy['source_currency'] ?? '';
        $to=$policy['currency'] ?? '';
        if (!$policy || $from===$to) return [];
        if (!preg_match('/^[A-Z]{3}$/D',$from) || !preg_match('/^[A-Z]{3}$/D',$to)) {
            return ['status'=>'unknown','message'=>'WLS catalog currency pair unavailable.'];
        }

        // WISECP Money::exChange divides by the source rate, then multiplies by
        // the target rate. Read the active local rows without invoking rate providers.
        $source=\Money::Currency($from,true)['rate'] ?? null;
        $target=\Money::Currency($to,true)['rate'] ?? null;
        $base=$policy['rate'] ?? null;
        $pair="$from/$to";
        foreach ([$source,$target,$base] as $number) {
            if (!is_numeric($number) || !is_finite((float)$number) || $number<=0) {
                return ['pair'=>$pair,'status'=>'unknown','message'=>"WLS $pair exchange rate unavailable. Check active WISECP currencies and catalog policy."];
            }
        }
        $rate=$target/$source;
        $drift=round(($rate/$base-1)*100,8);
        $result=['pair'=>$pair,'rate'=>round($rate,8),'drift'=>sprintf('%+.2f%%',$drift),'status'=>'ok'];
        if (abs($drift)>=$threshold) {
            $result['status']='review';
            $result['message']="WLS $pair rate differs from the catalog by ".$result['drift'].'. Review product prices.';
        }
        return $result;
    }

    public static function notify(Store $store,string $event,string $text): string
    {
        if ($event!=='test' && !in_array($event,AdminActions::EVENTS,true)) {
            throw new \DomainException('Unknown WLS notification.');
        }
        // Admin::notify in 5.1 has no per-module privilege filter. Never put the
        // original message, IDs, URLs or provider data in the global staff feed.
        $test=$event==='test';
        $level=$test || $event==='version' ? 'info' : 'warning';
        $message=$test ? 'WhiteLabelServices • Test notification.' : 'WhiteLabelServices • Check the System panel for new alerts.';
        $id=\Admin::notify($test?'wls-test':'wls-system-alert',['message'=>$message],$level,[
            'owner'=>'system','owner_id'=>0,'dedupe'=>!$test,
        ]);
        $status=$id>0?'accepted':'recorded';
        $logged=self::record($store,$event,'native',$status);
        return $logged || $id>0 ? $status : 'failed';
    }

    /** Keep only known codes in the scoped inbox. A journal outage must not block the next channel. */
    public static function record(Store $store,string $event,string $channel,string $status): bool
    {
        if (($event!=='test' && !in_array($event,AdminActions::EVENTS,true))
            || !in_array($channel,AdminActions::CHANNELS,true)
            || !in_array($status,['accepted','recorded','failed'],true)) return false;
        try {
            $store->locked('inbox',static function () use ($store,$event,$channel,$status):void {
                $history=$store->get('inbox',[]);
                array_unshift($history,['time'=>time()]+compact('event','channel','status'));
                $store->put('inbox',array_slice($history,0,50));
            });
            return true;
        } catch (\Throwable) {
            error_log('WLS notification history unavailable.');
            return false;
        }
    }
}
