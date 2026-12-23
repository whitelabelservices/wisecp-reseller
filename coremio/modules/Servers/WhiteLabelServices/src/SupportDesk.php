<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use Tickets, Throwable;
defined('CORE_FOLDER') or exit;

final class SupportDesk
{
    public function __construct(private ApiClient $api,private Store $store) {}

    /** Normalize display text only. Callers still escape it at the output boundary. */
    public static function displayText(mixed $value): string
    {
        $text=is_scalar($value)?(string)$value:'';
        for ($level=0;$level<3 && str_contains($text,'&');++$level) {
            $decoded=html_entity_decode($text,ENT_HTML5|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            if ($decoded===$text) break;
            $text=$decoded;
        }
        return $text;
    }

    private static function segment(mixed $value): string
    {
        AdminGuard::ensure((is_string($value) || is_int($value)) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D',(string)$value)===1
            && !preg_match('/^0+$/D',(string)$value));
        return (string)$value;
    }

    /** A numeric internal id may differ from the public ticket number. */
    public static function number(array $response): string
    {
        AdminGuard::ensure(!PlanChange::failed($response));
        $ticket=$response['ticket'] ?? null;
        $number=$response['ticket_number'] ?? null;
        if (is_array($ticket)) {
            AdminGuard::ensure(!PlanChange::failed($ticket));
            $ticket=$ticket['ticket_number'] ?? $number ?? $ticket['id'] ?? null;
        }
        if ($ticket!==null && $number!==null) AdminGuard::ensure(self::segment($ticket)===self::segment($number));
        return self::segment($number ?? $ticket ?? $response['id'] ?? null);
    }

    private static function files(mixed $files): array
    {
        if (!is_array($files) || isset($files['filename']) || isset($files['name']) || isset($files['file'])) $files=[$files];
        $out=[];
        foreach ($files as $file) {
            if (is_array($file)) $file=$file['filename'] ?? $file['file'] ?? $file['name'] ?? '';
            if (is_string($file) && preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,190}$/D',$file)) $out[]=$file;
        }
        return array_values(array_unique($out));
    }

    public static function thread(ApiClient $api,string $number): array
    {
        $response=$api->request('GET','/tickets/'.self::segment($number));
        $ticket=$response['ticket'] ?? null;
        $replies=$response['replies'] ?? $ticket['replies'] ?? [];
        AdminGuard::ensure(is_array($ticket) && self::number($response)===$number && is_array($replies));
        $fields=static function(array $row): array {
            return ['files'=>self::files($row['attachments'] ?? $row['attachment'] ?? [])]
                +array_intersect_key($row,array_flip(['id','date','subject','body','status','type','deptname']));
        };
        return ['ticket'=>['ticket_number'=>$number]+$fields($ticket),'replies'=>array_map($fields,$replies)];
    }

    /** Enforce assigned-ticket visibility on the supplier list, details and all actions. */
    private function linked(): array
    {
        $links=$blocked=[];
        $automation=new Automation($this->api,$this->store);
        $records=$this->store->entries('support.',5000);
        AdminGuard::ensure(count($records)<5000);
        foreach ($records as $key=>$row) {
            $id=AdminGuard::id(substr($key,8));
            $number=self::segment($row['number'] ?? null);
            $local=Tickets::get_request($id);
            try {
                if (!$local || !Tickets::staff_can_access($local) || !$automation->sameTicket($id,$row)) {
                    $blocked[$number]=true;
                    continue;
                }
            } catch (Throwable) {
                $blocked[$number]=true;
                continue;
            }
            $links[$number]=['number'=>$number,'ticket'=>$id,'status'=>$row['status'] ?? '',
                'title'=>ClientView::text(self::displayText($local['title'] ?? ''),'')];
        }
        return [array_diff_key($links,$blocked),$blocked];
    }

    public function tickets(): array
    {
        [, $blocked]=$this->linked();
        return $this->visibleTickets($blocked);
    }

    private function visibleTickets(array $blocked): array
    {
        $rows=[];
        for ($page=1; $page<=50; ++$page) {
            $result=$this->api->request('GET','/tickets',$page===1?[]:['page'=>$page]);
            $list=$result['tickets'] ?? null;
            AdminGuard::ensure(is_array($list));
            foreach ($list as $item) {
                $number=self::number($item);
                if (isset($blocked[$number])) continue;
                AdminGuard::ensure(!isset($rows[$number]));
                foreach (['subject','deptname'] as $field) {
                    if (isset($item[$field])) $item[$field]=self::displayText($item[$field]);
                }
                $rows[$number]=['ticket_number'=>$number]+array_intersect_key($item,array_flip(['subject','status','date','deptname','lastreply']));
            }
            $meta=$result['pagination'] ?? $result['meta'] ?? $result;
            if (empty($meta['next_page']) && empty($meta['has_more']) && ($meta['total_pages'] ?? 1)<=$page) return $rows;
        }
        throw new \DomainException('Incomplete ticket list.');
    }

    /** Read only IDs for the most recent bound tickets, then recheck the native staff ACL and current owner. */
    private function localOptions(): array
    {
        $bindings=$this->store->entries('binding.',5000);
        $ids=array_filter(array_map('intval',array_column($bindings,'local_id')),static fn($id)=>$id>0);
        if (!$ids || !AdminGuard::allows('support',fn($p)=>\Admin::isPrivilege([$p]))) return [];
        $q=\WDB::select('id,service')->from('tickets')->where('service','IN',array_values($ids))->order_by('id DESC');
        $q->limit(50);
        if (!$q->build()) return [];
        $options=[];
        $automation=new Automation($this->api,$this->store);
        foreach (array_slice($q->fetch_assoc() ?: [],0,50) as $row) {
            $id=(int)($row['id']??0);
            $service=(int)($row['service']??0);
            $binding=$bindings["binding.$service"] ?? [];
            if ($id<=0 || !$service || empty($binding['service_id']) || $this->store->get("support.$id")) continue;
            try {
                $ticket=Tickets::get_request($id);
                if (!$ticket || !Tickets::staff_can_access($ticket) || (int)($ticket['service']??0)!==$service
                    || !self::canForward($ticket)
                    || !$automation->sameTicket($id,['local_id'=>$service,'remote'=>$binding['service_id'],'client'=>(int)($ticket['user_id']??0)])) continue;
                $options[$id]=ClientView::text(self::displayText($ticket['title']??''),'');
            } catch (Throwable) { continue; }
        }
        return $options;
    }

    public static function canForward(array $ticket): bool
    {
        return $ticket && empty($ticket['locked'])
            && !in_array(strtolower(trim((string)($ticket['status']??''))),['closed','resolved'],true);
    }

    public function hasDepartment(int $id): bool
    {
        return $id>0 && trim($this->departments()[$id]??'')!=='';
    }

    private function departments(): array
    {
        $out=[];
        $reply=$this->api->request('GET','/ticket/departments');
        AdminGuard::ensure(!PlanChange::failed($reply) && is_array($reply['departments']??null));
        foreach ($reply['departments'] as $row) {
            $id=AdminGuard::id($row['id'] ?? null);
            AdminGuard::ensure(!isset($out[$id]) && is_string($row['name'] ?? null));
            $out[$id]=self::displayText($row['name']);
        }
        return $out;
    }

    /** Pin a manual submission to the department seen by staff, without changing cron routing. */
    public function forwardDepartment(array $input): int
    {
        $configured=(int)($this->api->fields()['ticket_department'] ?? 0);
        $id=AdminGuard::id($input['forward_department'] ?? null);
        AdminGuard::ensure($configured>0 ? $id===$configured : \Admin::isPrivilege(['MODULES_SERVERS_SETTINGS']));
        AdminGuard::ensure($this->hasDepartment($id));
        return $id;
    }

    private function feed(string $key,bool $unread=false): array
    {
        $result=$this->api->request('GET','/'.$key.($unread?'/new':''));
        $rows=$result[$key] ?? $result;
        AdminGuard::ensure(!PlanChange::failed($result) && is_array($rows));
        $out=[];
        foreach ($rows as $row) {
            $id=self::segment($row['id'] ?? $row['news_id'] ?? null);
            AdminGuard::ensure(!isset($out[$id]));
            $out[$id]=['id'=>$id]+array_intersect_key($row,array_flip(['title','subject','message','body','description','content','date','seen']));
        }
        return $out;
    }

    /** Bind confirmation to the account and unseen IDs actually presented, independent of feed ordering. */
    private function notificationBatch(array $rows,bool $unread): array
    {
        $ids=[];
        foreach ($rows as $row) {
            if (in_array($row['seen'] ?? null,[false,null,0,'0'],true)) $ids[]=$row['id'];
        }
        sort($ids,SORT_STRING);
        $revision=hash('sha256',serialize([$this->api->accountKey(),$unread,$ids]));
        return compact('ids','revision');
    }

    private function markNotifications(array $in): array
    {
        AdminGuard::ensure(\Admin::isPrivilege(['MODULES_SERVERS_SETTINGS']) && ($in['confirm'] ?? '')==='1'
            && is_string($in['notification_revision'] ?? null));
        $unread=($in['unread'] ?? '')==='1';
        $batch=$this->notificationBatch($this->feed('notifications',$unread),$unread);
        AdminGuard::ensure($batch['ids']!==[] && hash_equals($batch['revision'],$in['notification_revision']));
        // WLS only exposes an individual acknowledgement. Never retry ambiguous writes.
        $marked=0;
        foreach ($batch['ids'] as $id) {
            try {
                if (!PlanChange::failed($this->api->request('PUT',"/notifications/$id/ack"))) ++$marked;
            } catch (Throwable) { break; }
        }
        return ['marked'=>$marked,'unconfirmed'=>count($batch['ids'])-$marked];
    }

    private function details(string $number): array
    {
        AdminGuard::ensure(isset($this->tickets()[$number]));
        $thread=self::thread($this->api,$number);
        [, $blocked]=$this->linked();
        AdminGuard::ensure(!isset($blocked[$number]));
        return $thread;
    }

    public function read(array $query): array
    {
        [$linked,$blocked]=$this->linked();
        $fields=$this->api->fields();
        $data=['tickets'=>array_values($linked),'auto_forward_tickets'=>!empty($fields['auto_forward_tickets']),
            'ticket_department'=>$fields['ticket_department'] ?? null,'can_notify'=>\Admin::isPrivilege(['MODULES_SERVERS_SETTINGS']),
            'unread'=>($query['unread'] ?? '')==='1'];
        $parts=['supplier_tickets'=>fn()=>$this->visibleTickets($blocked),'departments'=>fn()=>$this->departments(),'news'=>fn()=>$this->feed('news')];
        if (!empty($data['ticket_department']) || $data['can_notify']) $parts['local_options']=fn()=>$this->localOptions();
        if ($data['can_notify']) $parts['notifications']=fn()=>$this->feed('notifications',$data['unread']);
        foreach ($parts as $key=>$load) {
            try { $data[$key]=$load(); } catch (Throwable) { $data[$key]=null; }
        }
        if (!empty($data['notifications'])) {
            $batch=$this->notificationBatch($data['notifications'],$data['unread']);
            $data['notification_count']=count($batch['ids']);
            $data['notification_revision']=$batch['revision'];
        }
        if (isset($query['ticket_number'])) {
            $number=self::segment($query['ticket_number']);
            AdminGuard::ensure(isset($data['supplier_tickets'][$number]));
            $data['thread']=self::thread($this->api,$number);
            [, $blocked]=$this->linked();
            AdminGuard::ensure(!isset($blocked[$number]));
        }
        if (isset($query['news_id'])) {
            $id=self::segment($query['news_id']);
            AdminGuard::ensure(isset($data['news'][$id]));
            $response=$this->api->request('GET',"/news/$id");
            $article=$response['news'] ?? $response;
            AdminGuard::ensure(is_array($article) && self::segment($article['id'] ?? $article['news_id'] ?? $id)===$id);
            $data['article']=$article;
        }
        return $data;
    }

    private static function message(mixed $text,int $max=10000): string
    {
        AdminGuard::ensure(is_string($text) && trim($text)!=='' && mb_strlen($text)<=$max && !str_contains($text,"\0"));
        return trim($text);
    }

    private function send(string $path,array $payload): array
    {
        // Keep bodies out of the journal. A lost HTTP response must not cause a second submission.
        $key='support-send.'.hash('sha256',json_encode([$path,$payload],JSON_THROW_ON_ERROR));
        return $this->store->locked($key,function() use ($key,$path,$payload) {
            $last=$this->store->get($key,[]);
            AdminGuard::ensure(($last['at'] ?? 0)<time()-300);
            $this->store->put($key,['at'=>time()]);
            try {
                $reply=$this->api->request('POST',$path,$payload);
            } catch (Throwable $e) {
                // Release the duplicate-send guard on explicit client-side rejections (no submission accepted).
                if (in_array((int)$e->getCode(),[400,401,403,404,422],true)) {
                    $this->store->delete($key);
                }
                throw $e;
            }
            if ($path==='/tickets') return ['ticket_number'=>self::number($reply)];
            AdminGuard::ensure(!PlanChange::failed($reply) && (in_array('reply_added',(array)($reply['info'] ?? []),true)
                || ($reply['status'] ?? false)===true || ($reply['success'] ?? false)===true));
            return [];
        });
    }

    public function run(string $action,array $in): array
    {
        if ($action==='ticket-sync') {
            $id=AdminGuard::id($in['ticket'] ?? null);
            [$linked]=$this->linked();
            AdminGuard::ensure(in_array($id,array_column($linked,'ticket'),true));
            (new Automation($this->api,$this->store))->pull($id);
            return [];
        }
        if ($action==='ticket-create') {
            $id=AdminGuard::id($in['dept_id'] ?? null);
            AdminGuard::ensure(isset($this->departments()[$id]));
            return $this->send('/tickets',['dept_id'=>$id,'subject'=>self::message($in['subject'] ?? null,150),
                'body'=>self::message($in['body'] ?? null)]);
        }
        if ($action==='notification-ack-all') return $this->markNotifications($in);
        if ($action==='notification-ack') {
            AdminGuard::ensure(\Admin::isPrivilege(['MODULES_SERVERS_SETTINGS']));
            $id=self::segment($in['notification_id'] ?? null);
            $feed=$this->feed('notifications');
            AdminGuard::ensure(isset($feed[$id]) && empty($feed[$id]['seen']));
            AdminGuard::ensure(!PlanChange::failed($this->api->request('PUT',"/notifications/$id/ack")));
            return [];
        }
        $number=self::segment($in['ticket_number'] ?? null);
        $thread=$this->details($number);
        if ($action==='ticket-file') {
            $file=$in['file'] ?? '';
            $files=array_merge($thread['ticket']['files'],...array_values(array_column($thread['replies'],'files')));
            AdminGuard::ensure(in_array($file,$files,true));
            $reply=$this->api->ticketAttachment($number,$file);
            $data=$reply['file'] ?? $reply['base64'] ?? $reply['data'] ?? null;
            AdminGuard::ensure(!PlanChange::failed($reply) && is_string($data) && $data!=='' && strlen($data)<=13981016
                && base64_decode($data,true)!==false);
            return ['file'=>$data,'filename'=>$file];
        }
        $status=strtolower(trim($thread['ticket']['status'] ?? ''));
        AdminGuard::ensure($status!=='' && ($status==='closed')===($action==='ticket-open'));
        $args=['number'=>ctype_digit($number) && (string)(int)$number===$number?(int)$number:$number];
        if ($action==='ticket-reply') return $this->send("/tickets/$number",$args+['body'=>self::message($in['body'] ?? null)]);
        AdminGuard::ensure(in_array($action,['ticket-open','ticket-close'],true));
        $verb=$action==='ticket-open'?'open':'close';
        $result=$this->api->request('PUT',"/tickets/$number/$verb",$args);
        AdminGuard::ensure(!PlanChange::failed($result) && (($result['status'] ?? false)===true || ($result['success'] ?? false)===true));
        return [];
    }
}
