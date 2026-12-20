<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** The browser requests one account projection. Only the server can choose invoices. */
final class AdminForecast
{
    public const LIMIT=8;

    public function __construct(private ApiClient $api) {}

    public static function missing(array $invoices): array
    {
        $missing=[];
        foreach ($invoices as $id=>$bill) {
            if (strtolower($bill['status']??'')==='unpaid' && (empty($bill['items']) || !is_array($bill['items']))) $missing[]=$id;
        }
        return $missing;
    }

    /** Exclude display names and other volatile metadata from the account snapshot. */
    public function revision(array $invoices,array $inventory,string $currency,mixed $credit,string $today): string
    {
        $missing=self::missing($invoices);
        if (!$missing || count($missing)>self::LIMIT || !$currency || !is_numeric($credit) || !is_finite((float)$credit)) return '';
        $bills=$services=[];
        foreach ($invoices as $id=>$bill) {
            if (strtolower($bill['status']??'')!=='unpaid') continue;
            // A missing currency may be supplied by the detail, a conflicting one must never be replaced.
            if (!empty($bill['currency_code']) || (!empty($bill['currency']) && !is_numeric($bill['currency']))) {
                try { if (Lifecycle::billingCurrency($bill)!==$currency) return ''; }
                catch (\RuntimeException) { return ''; }
            }
            $lines=[];
            foreach (is_array($bill['items']??null)?$bill['items']:[] as $item)
                $lines[]=[$item['type']??null,$item['service_id']??$item['item_id']??null];
            $bills[$id]=[$bill['currency']??$bill['currency_code']??null,$bill['duedate']??null,
                $bill['total']??null,AdminReport::outstanding($bill),$lines];
        }
        foreach ($inventory as $id=>$service) {
            if (strtolower($service['status']??'')!=='active' || Cancellation::requested($service)) continue;
            $services[$id]=[$service['billingcycle']??null,$service['next_due']??$service['expires']??null,$service['total']??null,
                $service['currency']??$service['currency_code']??null];
        }
        ksort($bills,SORT_NUMERIC);
        ksort($services,SORT_NUMERIC);
        return hash('sha256',serialize([$this->api->accountKey(),$today,$currency,(float)$credit,$bills,$services]));
    }

    private function prime(array $requests): void
    {
        if (method_exists($this->api,'primeAdminReads')) $this->api->primeAdminReads($requests);
    }

    private function read(string $path,array $params=[]): array
    {
        $reply=$this->api->request('GET',$path,$params);
        AdminGuard::ensure(!PlanChange::failed($reply));
        return $reply;
    }

    public function verify(array $input,callable $invoice): array
    {
        $revision=$input['forecast_revision']??null;
        AdminGuard::ensure(AdminGuard::allows('finance',fn($key)=>\Admin::isPrivilege([$key]))
            && is_string($revision) && preg_match('/^[a-f0-9]{64}$/D',$revision)===1
            && !array_diff_key($input,array_flip(['forecast_revision','operation','action','server','scope','token'])));
        $this->prime([['/invoice',['page'=>1]],['/service',['page'=>1]],['/balance',[]]]);
        $bills=AdminReport::pages(fn($page)=>$this->read('/invoice',['page'=>$page]),'invoices');
        krsort($bills,SORT_NUMERIC);
        $services=AdminReport::pages(fn($page)=>$this->read('/service',['page'=>$page]),'services');
        $balance=$this->read('/balance')['details']??[];
        $currency=Lifecycle::billingCurrency($balance);
        $credit=$balance['acc_credit']??null;
        $today=date('Y-m-d');
        if (!hash_equals($this->revision($bills,$services,$currency,$credit,$today),$revision)) return ['state'=>'changed'];

        $ids=self::missing($bills);
        $this->prime(array_map(static fn($id)=>["/invoice/$id",[]],$ids));
        foreach ($ids as $id) {
            $summary=$bills[$id];
            $detail=$invoice($id);
            // A concurrent payment or a different due date makes the visible register stale.
            if (strtolower($detail['status']??'')!=='unpaid' || $detail['currency']!==$currency
                || (isset($summary['duedate']) && AdminReport::date($summary['duedate'])!==AdminReport::date($detail['duedate']??null))
                || (isset($summary['total'],$detail['total']) && AdminGuard::cents($summary['total'])!==AdminGuard::cents($detail['total']))
                || ((isset($summary['balance']) || isset($summary['remaining'])) && AdminReport::outstanding($summary)!==AdminReport::outstanding($detail)))
                return ['state'=>'changed'];
            $bills[$id]=$detail;
        }
        if (self::missing($bills)) return ['state'=>'partial'];
        $runway=AdminReport::runway($bills,$services,$currency,$credit,$today);
        if (!$runway['balances']) return ['state'=>'partial'];
        $charges=round((float)$credit-$runway['balances'][30],2);
        $coverage=$charges>0 && $credit>=0 ? min(100,100*((float)$credit/$charges)) : null;
        // AdminReport emits only dates, validated service IDs, counts and amounts.
        return ['state'=>'complete','revision'=>$revision,'currency'=>$currency,'charges'=>$charges,'coverage'=>$coverage]+$runway;
    }
}
