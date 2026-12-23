<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** A renewal is actionable only when its paid line, extension, service and live period agree. */
final class AdminBilling
{
    private const PAGE_SIZE=6;
    public function __construct(private ApiClient $api,private Store $store) {}

    public function service(int $id): array
    {
        $row=\Services::get($id,'',true);
        $options=$row['options'] ?? [];
        $config=$options['config'] ?? [];
        $link=$this->store->get("binding.$id",[]);
        $sid=AdminGuard::id($link['service_id'] ?? null);
        AdminGuard::ensure($id>0 && (int)($row['id'] ?? 0)===$id && (int)($row['owner_id'] ?? 0)>0
            && ($row['type'] ?? '')==='server' && ($row['module'] ?? '')==='WhiteLabelServices'
            && (int)($options['server_id'] ?? 0)===$this->api->serverId()
            && ($config['wls_account'] ?? '')===$this->api->accountKey()
            && (string)($config['wls_service_id'] ?? '')===(string)$sid
            && (string)($config['wls_vm_id'] ?? '')===(string)($link['vm_id'] ?? '')
            && !empty($config['wls_pool'])===!empty($link['pool'])
            && ($link['local_id'] ?? null)===$id && $this->store->get("owner.$sid")===$id);
        return [$row,$sid];
    }

    public static function invoice(int $id,array $service): array
    {
        $bill=\Invoices::get($id);
        AdminGuard::ensure($id>0 && (int)($bill['id'] ?? 0)===$id && (int)($bill['user_id'] ?? 0)===(int)$service['owner_id']);
        return $bill;
    }

    public function remote(int $sid): array
    {
        $reply=$this->api->request('GET',"/service/$sid");
        $row=$reply['service'] ?? [];
        AdminGuard::ensure(!PlanChange::failed($reply) && (string)($row['id'] ?? '')===(string)$sid);
        return $row;
    }

    /** The native renewal hook, worker and admin review must honor the same cancellation state. */
    public function renewable(int $id,array $service,array $remote): bool
    {
        $cancel=$this->store->get("cancellation.$id",[]);
        return ($service['status']??'')==='active' && empty($service['server_terminated'])
            && strtolower($remote['status']??'')==='active' && !Cancellation::requested($remote)
            && (!$cancel || ($cancel['revoked']??false)===true)
            && !$this->store->get("op.terminate.$id") && !$this->store->get("terminated.$id");
    }

    public function term(int $sid): string
    {
        $answer=$this->api->request('GET',"/service/$sid/cycle");
        $term=$answer['current'] ?? '';
        AdminGuard::ensure(!PlanChange::failed($answer) && (string)($answer['service_id'] ?? $sid)===(string)$sid && isset(Catalog::TERMS[$term]));
        return $term;
    }

    private static function event(array $job,int $id): array
    {
        $item=AdminGuard::id($job['item']);
        $line=\Invoices::get_item($item);
        AdminGuard::ensure((int)($line['id'] ?? 0)===$item && (int)($line['owner_id'] ?? 0)===AdminGuard::id($job['invoice'])
            && (int)($line['user_pid'] ?? 0)===$id && $job['local_id']===$id);
        $opts=$line['options'] ?? [];
        if (is_string($opts)) $opts=json_decode($opts,true,16,JSON_THROW_ON_ERROR);
        AdminGuard::ensure(in_array($opts['event'] ?? '',['service.renewal','ExtendOrderPeriod'],true));
        return $opts['event_data'] ?? [];
    }

    private function lines(?int $only=null): array
    {
        $lines=[];
        $all=$this->store->entries('line.',5000);
        AdminGuard::ensure(count($all)<5000);
        foreach ($all as $key=>$job) {
            $id=(int)($job['local_id'] ?? 0);
            if (!$id || ($only && $id!==$only) || $key!=='line.'.($job['item'] ?? '')) continue;
            $lines[$id][]=$job;
        }
        return $lines;
    }

    private function inspect(int $id,int $target,array $jobs,?int $periodItem=null): array
    {
        $row=['local_id'=>$id,'target'=>$target,'service_id'=>null,'local_invoice'=>null,'paid_term'=>null,'term'=>null,
            'remote_term'=>null,'due'=>null,'estimate'=>null,'can_renew'=>false,'reason'=>'renew_binding'];
        try {
            [$service,$sid]=$this->service($id);
            $row['service_id']=$sid;
            $row['term']=PlanChange::cycle($service);
            $watch=$this->store->get("verify-renewal.$id.$target");
            if ($watch && ($watch['remote']??null)===(string)$sid) {
                $row['reason']='renew_tracking';
                $row['due']=AdminReport::date($this->remote($sid)['next_due']??null);
                return $row;
            }
            $row['reason']='renew_line';
            $matches=[];
            foreach ($jobs as $job) {
                if ($periodItem && $job['item']!==$periodItem) continue;
                try { $event=self::event($job,$id); } catch (\Throwable) { continue; }
                $end=$event['period_end'] ?? '';
                if (!AdminReport::date($end) || !($stamp=strtotime($end)) || ($target && $target!==$stamp)) continue;
                $matches[]=[$job,$event,$stamp];
            }
            if (count($matches)!==1) return $row;
            [[$job,$event,$target]]=$matches;
            $row['target']=$target;
            $row['paid_term']=PlanChange::cycle($event);
            $row['reason']='renew_payment';
            $bill=self::invoice((int)$job['invoice'],$service);
            $row['local_invoice']=(int)$bill['id'];
            if (($bill['status'] ?? '')!=='paid') return $row;
            $key="renew.$id.$target";
            $review=$this->store->get('review.'.$key,[]);
            $day=AdminReport::date($end);
            $extension=$this->store->get("extended.$id.$day") ?? $this->store->get("extended.$id.$target",[]);
            $row['reason']='renew_unavailable';
            $remote=$this->remote($sid);
            $row['due']=AdminReport::date($remote['next_due'] ?? null);
            try {
                $code=Lifecycle::billingCurrency($remote);
                $amount=AdminGuard::cents($remote['total'] ?? null);
                $row['estimate']=number_format($amount/100,2,'.','').' '.$code;
            } catch (\Throwable) {
                // No substitute currency or invented price when the remote record is incomplete.
            }
            $row['remote_term']=$this->term($sid);
            $row['reason']=match (true) {
                (bool)$this->store->get("op.$key")=>'renew_receipt',
                !$this->renewable($id,$service,$remote)=>'renew_inactive',
                !$row['term'],$row['term']!==$row['paid_term'],$row['term']!==$row['remote_term'],
                    (bool)$this->store->entries("cycle.$id.",1)=>'renew_term_mismatch',
                !empty($event['period_open']),!$extension,AdminReport::date($extension['new'] ?? '')!==$day,
                    !AdminReport::date($service['duedate'] ?? null),strtotime($service['duedate'])<$target=>'renew_extension',
                !$row['due']=>'renew_unavailable',
                $row['due']>=date('Y-m-d',$target)=>'renew_covered',
                $periodItem!==null,($review['status'] ?? '')!=='pending',($review['local_id'] ?? 0)!==$id=>'renew_waiting',
                default=>'renew_ready',
            };
            if ($row['reason']==='renew_ready') {
                $row['can_renew']=true;
                $row['revision']=hash('sha256',serialize([$this->api->accountKey(),$row,$service['owner_id'],$service['product_id'],
                    $job['item'],$service['duedate'],$extension,$event['period_end']]));
            }
        } catch (\Throwable) {
            // The last verification step supplies the bounded, localized reason for this row.
        }
        return $row;
    }

    public function renewals(array $query): array
    {
        $queue=[];
        foreach ($this->store->entries('review.renew.',5000) as $key=>$row) {
            if (($row['status'] ?? '')!=='pending' || !preg_match('/^review\.renew\.([1-9]\d*)\.([1-9]\d*)$/D',$key,$m)
                || ($row['local_id'] ?? 0)!==(int)$m[1]) continue;
            $queue[]=[(int)$m[1],(int)$m[2],null];
        }
        foreach ($this->store->entries('review.period.',5000) as $key=>$row) {
            if (($row['status'] ?? '')==='pending' && preg_match('/^review\.period\.([1-9]\d*)$/D',$key,$m) && !empty($row['local_id'])) {
                $queue[]=[(int)$row['local_id'],0,(int)$m[1]];
            }
        }
        $pages=max(1,(int)ceil(count($queue)/self::PAGE_SIZE));
        $page=min($pages,AdminGuard::id($query['renew_page'] ?? 1));
        $lines=$queue ? $this->lines() : [];
        $renewals=[];
        foreach (array_slice($queue,($page-1)*self::PAGE_SIZE,self::PAGE_SIZE) as [$id,$target,$item]) {
            $renewals[]=$this->inspect($id,$target,$lines[$id] ?? [],$item);
        }
        return compact('renewals','page','pages');
    }

    public function authorize(array $in): array
    {
        try {
            AdminGuard::ensure(AdminGuard::allows('upgrades',fn($p)=>\Admin::isPrivilege([$p])));
            $id=AdminGuard::id($in['local_id'] ?? null);
            $target=AdminGuard::id($in['target'] ?? null);
            $sid=AdminGuard::id($in['service_id'] ?? null);
            $row=$this->inspect($id,$target,$this->lines($id)[$id] ?? []);
            AdminGuard::ensure($row['can_renew'] && $sid===$row['service_id'] && is_string($in['revision'] ?? null)
                && hash_equals($row['revision'],$in['revision']));
            return $row;
        } catch (\Throwable) {
            throw new \DomainException('renew_changed');
        }
    }
}
