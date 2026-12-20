<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** Merge WISECP's current and historical changes with the account's durable job and receipt records. */
final class AdminChanges
{
    private AdminBilling $billing;
    private const PAGE_SIZE=25;
    public const STATES=['pending','review','completed','failed','cancelled','archived'];
    private array $products=[],$services=[],$invoices=[];
    public function __construct(private ApiClient $api,private Store $store)
    {
        $this->billing=new AdminBilling($api,$store);
    }

    private function entries(): array
    {
        $tasks=[];
        $bindings=$this->store->entries('binding.',5000);
        $ids=array_values(array_filter(array_map('intval',array_column($bindings,'local_id'))));
        if ($ids) {
            $query=\WDB::select('id,owner_id,old_pid,new_pid,status')->from('users_products_updowngrades')
                ->where('owner_id','IN',$ids,'&&')->where('type','=','up')->order_by('id DESC');
            foreach (($query->build() ? $query->fetch_assoc() : []) ?: [] as $row) {
                $local=(int)$row['owner_id'];
                $id=(int)$row['id'];
                if (!$id || !isset($bindings["binding.$local"])) continue;
                $kind=(int)$row['old_pid']===(int)$row['new_pid'] ? 'cycle' : 'upgrade';
                $tasks["$kind.$id"]=['kind'=>$kind,'id'=>$id,'local'=>$local];
            }
        }
        $records=$this->store->entries('review.job.',5000);
        foreach (['upgrade','cycle','resource'] as $kind) {
            foreach (['','review.','op.'] as $prefix) {
                $stem=$prefix.$kind.'.';
                foreach ($this->store->entries($stem,5000) as $key=>$record) {
                    $local=(int)($record['local_id'] ?? 0);
                    if (!$local || !isset($bindings["binding.$local"])) continue;
                    $suffix=substr($key,strlen($stem));
                    if ($kind==='cycle' && str_starts_with($suffix,"$local.")) $suffix=substr($suffix,strlen("$local."));
                    if (!preg_match('/^[1-9]\d*$/D',$suffix)) continue;
                    $id=(int)$suffix;
                    $tasks["$kind.$id"] ??=compact('kind','id','local');
                    $records[$key]=$record;
                }
            }
        }
        // Worker rows and open reviews stay above historical native changes.
        $open=$history=[];
        foreach ($tasks as $key=>$task) {
            ['kind'=>$kind,'id'=>$id,'local'=>$local]=$task;
            $code=$kind==='cycle'?"cycle.$local.$id":$key;
            $job=$records[$code] ?? [];
            $receipt=$records["op.$key"] ?? [];
            $review=$records["review.$code"] ?? $records["review.$key"] ?? $records['review.job.'.hash('sha256',$code)] ?? [];
            $task+=compact('job','receipt','review');
            if ($job || $review || ($receipt['status'] ?? '')==='sending') $open[]=$task;
            else $history[]=$task;
        }
        return array_merge($open,$history);
    }

    private function product(int $id): array
    {
        $product=$this->products[$id] ??= \Products::get($id);
        AdminGuard::ensure($id>0 && (int)($product['id'] ?? 0)===$id && ($product['module'] ?? '')==='WhiteLabelServices'
            && (int)($product['options']['server_id'] ?? 0)===$this->api->serverId());
        return [ClientView::text(CatalogPortal::name((string)($product['name'] ?? $product['title'] ?? ''),'',false),'#'.$id),
            AdminGuard::id($product['module_data']['wls_product_id'] ?? null)];
    }

    private function row(array $task): array
    {
        ['kind'=>$kind,'id'=>$id,'local'=>$local,'job'=>$job,'receipt'=>$receipt,'review'=>$review]=$task;
        $row=['kind'=>$kind,'change_id'=>$id,'local_id'=>$local,'service_id'=>null,'state'=>'review',
            'reason'=>'change_binding','can_check'=>false,'local_invoice'=>null,'current_product'=>null,'target_product'=>null,
            'term'=>null,'target_term'=>null,'observed'=>null,'history'=>[]];
        try {
            [$service,$sid]=$this->services[$local] ??= $this->billing->service($local);
            $row['service_id']=$sid;
            $row['term']=PlanChange::cycle($service);
            foreach ([$job,$receipt,$review] as $record) {
                if ($record) AdminGuard::ensure(($record['local_id'] ?? null)===$local);
            }
            if ($job) AdminGuard::ensure((int)($job[$kind==='resource'?'item':'change'] ?? 0)===$id
                && (string)($job['remote'] ?? $sid)===(string)$sid);
            $row['reason']='change_native';
            $current=(int)$service['product_id'];
            [$row['current_product'],$package]=$this->product($current);
            $target=null;
            if ($kind==='resource') {
                $line=\Invoices::get_item($id);
                $invoice=AdminGuard::id($line['owner_id'] ?? null);
                AdminGuard::ensure((int)($line['id'] ?? 0)===$id && (int)($line['user_pid'] ?? 0)===$local
                    && (!$job || ($job['invoice'] ?? null)===$invoice));
                $row['target_product']=$row['current_product'];
                $row['target_term']=$row['term'];
                $status=$job?'inprocess':'archived';
            } else {
                $native=\Services::get_updowngrade($id);
                AdminGuard::ensure((int)($native['id'] ?? 0)===$id && (int)($native['owner_id'] ?? 0)===$local
                    && (int)($native['user_id'] ?? 0)===(int)$service['owner_id'] && ($native['type'] ?? '')==='up');
                $old=AdminGuard::id($native['old_pid'] ?? null);
                $new=AdminGuard::id($native['new_pid'] ?? null);
                AdminGuard::ensure(($kind==='cycle')===($old===$new));
                $row['original_product']=$this->product($old)[0];
                [$row['target_product'],$package]=$this->product($new);
                $opts=$native['options'] ?? [];
                $row['target_term']=PlanChange::cycle(['period'=>$opts['period'] ?? $opts['new_period'] ?? '',
                    'period_time'=>$opts['period_time'] ?? $opts['new_period_time'] ?? 0]);
                $status=$native['status'] ?? '';
                if ($job && $kind==='cycle') AdminGuard::ensure($row['target_term'] && $row['target_term']===$job['cycle']);
                if ($job && $kind==='upgrade') AdminGuard::ensure($job['package']===$package);
                $invoice=AdminGuard::id($native['invoice_id'] ?? null);
            }
            $row['native_status']=in_array($status,['completed','pending','waiting','inprocess','cancelled','archived','failed'],true) ? $status : 'unknown';
            $row['reason']='change_payment';
            $bill=$this->invoices[$local][$invoice] ??= AdminBilling::invoice($invoice,$service);
            $row['local_invoice']=$invoice;
            $times=['change_queued'=>$job['started'] ?? $job['created_at'] ?? null,
                'change_submitted'=>$receipt['created_at'] ?? null,'change_flagged'=>$review['created_at'] ?? null];
            foreach ($times as $key=>$stamp) if (is_int($stamp) && $stamp>0) $row['history'][$key]=$stamp;
            $unconfirmed=$receipt && ($receipt['status'] ?? '')!=='done';
            if (in_array($status,['cancelled','failed'],true)) {
                $row['state']=$status;
                $row['reason']='change_closed';
                return $row;
            }
            if (($bill['status'] ?? '')!=='paid') return $row;
            if (!$job && !$unconfirmed && !$review && in_array($status,['completed','archived'],true)) {
                $row['state']=$status;
                $row['reason']=$status==='archived'?'change_archived':'change_completed';
                return $row;
            }
            $row['reason']='change_native';
            if (($service['status'] ?? '')!=='active' || !$row['term'] || !$row['target_term']) return $row;
            if ($kind==='resource') {
                if (!$job) { $row['reason']='change_receipt'; return $row; }
                $target=(new Lifecycle($this->api))->paidResource($job);
                AdminGuard::ensure($target['package']===$package && $target['remote']===(string)$sid);
                $row['resource_id']=$target['field'];
                $row['target_value']=$target['value'];
            } elseif ($kind==='cycle') {
                AdminGuard::ensure($current===$new && $status==='completed' && $row['term']===$row['target_term']);
            } else {
                AdminGuard::ensure(in_array($status,['waiting','pending','inprocess','completed'],true)
                    && $current===($status==='completed'?$new:$old) && $row['term']===$row['target_term']);
            }
            $row['state']=$unconfirmed || $review ? 'review' : 'pending';
            $row['reason']=match (true) {
                (bool)$unconfirmed=>'change_receipt',
                !empty($review) && !$job && !$receipt=>'change_quote',
                !empty($review)=>'change_delayed',
                default=>'change_wait',
            };
            $row['can_check']=true;
            $row['revision']=hash('sha256',serialize([$this->api->accountKey(),$local,$sid,$kind,$id,$service['owner_id'],
                $current,$package,$invoice,$row['term'],$row['target_term'],$status,$target,$job,$receipt,$review]));
            $last=$this->store->get("admin.change.$kind.$id",[]);
            if (($last['revision'] ?? '')===$row['revision']) {
                $row['observed']=$last['result'];
                $row['history']['change_checked']=$last['time'];
            }
            asort($row['history']);
            // Provider identifiers used for the GET comparison never enter the rendered list.
            $row['_target']=$target;
            $row['_package']=$package;
        } catch (\Throwable) {
            $row['can_check']=false;
        }
        return $row;
    }

    private static function matches(array $row,string $search,string $state,array $labels): bool
    {
        if ($state!=='' && $row['state']!==$state) return false;
        if ($search==='') return true;
        $values=[$row['kind'],$labels['change_'.$row['kind']] ?? '',$row['state'],$labels['status_'.$row['state']] ?? '',
            $row['current_product'],$row['target_product'],$row['original_product'] ?? null];
        $ids=[$row['change_id'],$row['service_id'],$row['local_invoice'],$row['resource_id'] ?? null];
        if ($row['service_id']) $ids[]=$row['local_id'];
        foreach (array_filter($ids) as $id) $values[]='#'.$id;
        return mb_stripos(implode(' ',$values),$search,0,'UTF-8')!==false;
    }

    public function read(array $query): array
    {
        AdminGuard::ensure(AdminGuard::allows('upgrades',fn($p)=>\Admin::isPrivilege([$p])));
        $search=$query['change_q'] ?? '';
        $state=$query['change_state'] ?? '';
        AdminGuard::ensure(is_string($search) && mb_strlen($search)<=80 && preg_match('/[\p{C}]/u',$search)===0
            && ($state==='' || in_array($state,self::STATES,true)));
        $search=trim($search);
        $entries=$this->entries();
        $filtered=$state!=='' || $search!=='';
        $this->services=$this->products=$this->invoices=[];
        if ($filtered) {
            $locale=($query['wls_lang'] ?? \Language::selected())==='tr'?'tr':'en';
            $labels=require dirname(__DIR__).'/lang/admin/'.$locale.'.php';
            $matches=[];
            foreach ($entries as $entry) {
                $row=$this->row($entry);
                if (self::matches($row,$search,$state,$labels)) $matches[]=$row;
            }
            $entries=$matches;
        }
        $total=count($entries);
        $pages=max(1,(int)ceil($total/self::PAGE_SIZE));
        $page=min($pages,AdminGuard::id($query['change_page'] ?? 1));
        $changes=[];
        foreach (array_slice($entries,($page-1)*self::PAGE_SIZE,self::PAGE_SIZE) as $entry) {
            $row=$filtered ? $entry : $this->row($entry);
            unset($row['_target'],$row['_package']);
            $changes[]=$row;
        }
        $filters=array_filter(['change_q'=>$search,'change_state'=>$state],static fn($v)=>$v!=='');
        return compact('changes','page','pages','total','filters');
    }

    /** No worker methods are called. A comparison cannot clear or replay a charge. */
    public function check(array $in): array
    {
        AdminGuard::ensure(AdminGuard::allows('upgrades',fn($p)=>\Admin::isPrivilege([$p])));
        $this->services=$this->products=$this->invoices=[];
        $id=AdminGuard::id($in['change_id'] ?? null);
        $kind=$in['kind'] ?? '';
        $local=AdminGuard::id($in['local_id'] ?? null);
        $sid=AdminGuard::id($in['service_id'] ?? null);
        foreach ($this->entries() as $task) {
            if ($task['kind']!==$kind || $task['id']!==$id || $task['local']!==$local) continue;
            $row=$this->row($task);
            AdminGuard::ensure($row['can_check'] && $row['service_id']===$sid && is_string($in['revision'] ?? null)
                && hash_equals($row['revision'],$in['revision']));
            $remote=$this->billing->remote($sid);
            AdminGuard::ensure(strtolower($remote['status'] ?? '')==='active');
            $match=(int)($remote['product_id'] ?? $remote['package_id'] ?? 0)===$row['_package'];
            if ($kind==='cycle') $match=$match && $this->billing->term($sid)===$row['target_term'];
            if ($kind==='resource') $match=$match && PlanChange::resourceDelta(
                $this->api->request('GET',"/service/$sid/upgrade"),$row['_target'])===[];
            $result=$match?'change_matched':'change_different';
            $this->store->put("admin.change.$kind.$id",['revision'=>$row['revision'],'time'=>time(),'result'=>$result]);
            return ['message'=>$result];
        }
        throw new \DomainException('change');
    }
}
