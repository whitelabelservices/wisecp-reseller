<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use RuntimeException, Throwable, Tickets, Services, Invoices;
defined('CORE_FOLDER') or exit;

final class Automation
{
    private Store $store;
    private Lifecycle $lifecycle;
    private int $alertFailures=0;
    public function __construct(private ApiClient $api,?Store $store=null)
    {
        $this->store=$store??new Store($api->accountKey());
        $this->lifecycle=new Lifecycle($api,$store);
    }

    private function ticket(int $id): array
    {
        $ticket=Tickets::get_request($id);
        $local=(int)($ticket['service']??0);
        $service=Services::get($local,'',true);
        $link=$this->store->get("binding.$local");
        if ((int)($ticket['id']??$id)!==$id || !$local || ($link['local_id']??null)!==$local || empty($link['service_id'])
            || $this->store->get('owner.'.$link['service_id'])!==$local
            || empty($ticket['user_id']) || (int)($service['owner_id']??0)!==(int)$ticket['user_id']
            || ($service['module']??'')!=='WhiteLabelServices' || ($service['type']??'')!=='server'
            || (int)($service['options']['server_id']??0)!==$this->api->serverId()
            || ($service['options']['config']['wls_account']??'')!==$this->api->accountKey()
            || ($service['options']['config']['wls_service_id']??'')!==$link['service_id'])
            throw new RuntimeException('Ticket is not linked to this WLS account.');
        return [$ticket,$local,$link['service_id']];
    }

    /** Hold potentially sensitive messages for staff review, never include their contents in the journal. */
    private static function publicText(string $raw,int $length): string
    {
        $text=trim(html_entity_decode(strip_tags(preg_replace('~<(?:br|/p|/div)\b[^>]*>~i',"\n",$raw)),ENT_QUOTES|ENT_HTML5,'UTF-8'));
        $probe=$text;
        for ($i=0;$i<3;$i++) {
            $decoded=rawurldecode(html_entity_decode($probe,ENT_QUOTES|ENT_HTML5,'UTF-8'));
            if ($decoded===$probe) break;
            $probe=$decoded;
        }
        $probe=mb_strtolower(str_replace('İ','i',$probe),'UTF-8');
        $pattern='~(?:-----begin [a-z ]*private key-----|(?:[a-z][\w.+-]*://)[^\s/]+:[^\s/]+@'
            .'|\b(?:bearer|basic)\s+[a-z0-9+/_.=-]{6,}'
            .'|\b(?:pass(?:word|wd)?|pwd|parola(?:m|m[ıi]z|s[ıi]|n[ıi]z)?|[şs][ıi]fre(?:m|m[ıi]z|s[ıi]|n[ıi]z)?|'
            .'ap[ıi][\s_-]?(?:key|anahtar[ıi])|(?:access|refresh|auth|ap[ıi])?[\s_-]?token|authorization|cookie|(?:client[\s_-]?)?secret|private[\s_-]?key|'
            .'contraseña|mot de passe|passwort|пароль|كلمة المرور)\b\s*(?:[:=]|(?:is|ist|es)\s+|(?=\S*[\d!@#$%^&*_=-])\S{5,}))~u';
        if ($text==='' || preg_match($pattern,$probe)!==0) throw new RuntimeException('Review sensitive ticket before forwarding.');
        return mb_substr($text,0,$length);
    }

    /** Changed or legacy jobs require staff review. Never reroute an existing message silently. */
    public function processForward(string $key,array $job): void
    {
        $id=(int)($job['ticket']??0);
        if ($id<=0 || $key!=="forward.$id" || $this->store->get($key)!==$job) return;
        $department=(int)($job['department']??0);
        if (!$this->store->get("support.$id")) {
            $valid=!empty($this->api->fields()['auto_forward_tickets']) && $department>0
                && $department===(int)($this->api->fields()['ticket_department']??0)
                && (new SupportDesk($this->api,$this->store))->hasDepartment($department);
            if ($valid) {
                $account=ApiClient::fromId($this->api->serverId());
                $valid=$account->accountKey()===$this->api->accountKey()
                    && !empty($account->fields()['auto_forward_tickets'])
                    && (int)($account->fields()['ticket_department']??0)===$department;
            }
            if ($valid) {
                try { $this->forward($id,$department,$job); }
                catch (\DomainException) { $valid=false; }
            }
            if (!$valid) $this->lifecycle->review($key,(int)($job['local_id']??0),'Review the ticket and forwarding destination.');
        }
        $this->store->delete($key);
    }

    public function forward(int $id,?int $manualDepartment=null,?array $queued=null): void
    {
        try {
            [$ticket,$local,$remote]=$this->ticket($id);
            if ($this->store->get("support.$id")) return;
            if ($queued!==null) AdminGuard::ensure(($queued['local_id']??null)===$local
                && ($queued['remote']??null)===$remote && ($queued['client']??null)===(int)$ticket['user_id']);
            if (!SupportDesk::canForward($ticket)) throw new RuntimeException('Check the ticket status before forwarding.');
            $department=$manualDepartment ?? (int)($this->api->fields()['ticket_department']??0);
            $rows=array_reverse(Tickets::get_request_replies($id,0,0,false)?:[]);
            $first=$rows[0]??[];
            if (!$department || !empty($first['admin']) || !empty($first['hidden']) || (int)($first['user_id']??0)!==(int)$ticket['user_id'] || empty($first['message']))
                throw new RuntimeException('Check ticket department and public client message.');
            $data=['dept_id'=>$department,'subject'=>self::publicText($ticket['title'],150),
                'body'=>'WLS #'.$remote."\n".self::publicText($first['message'],10000)];
        } catch (RuntimeException $error) {
            if ($queued===null) throw $error;
            throw new \DomainException('Review ticket before forwarding.',0,$error);
        }
        $result=$this->lifecycle->once("ticket.$id",$local,$data,function() use ($data) {
            $number=SupportDesk::number($this->api->request('POST','/tickets',$data));
            return ['number'=>$number];
        });
        $this->store->put("support.$id",$result+['forward'=>true,'local_id'=>$local,'remote'=>$remote,'client'=>(int)$ticket['user_id']]);
        $this->store->delete("review.forward.$id");
    }

    public function sameTicket(int $id,array $link): bool
    {
        [$ticket,$local,$remote]=$this->ticket($id);
        return $link['local_id']===$local && $link['remote']===$remote && $link['client']===(int)$ticket['user_id'];
    }

    public function pull(int $id): void
    {
        $link=$this->store->get("support.$id");
        if (empty($link['forward']) || !$this->sameTicket($id,$link)) return;
        $thread=SupportDesk::thread($this->api,$link['number']);
        $added=$this->store->locked("support.$id",function() use ($id,$link,$thread) {
            if (!$this->sameTicket($id,$link) || $this->store->get("support.$id")!==$link) return false;
            $added=false;
            foreach ($thread['replies'] as $row) {
                if (!in_array(strtolower($row['type']??''),['admin','staff'],true) || !is_string($row['body']??null)) continue;
                // Keep the original provider body in the deduplication key for existing notes.
                $body=trim(SupportDesk::displayText(strip_tags($row['body'])));
                if ($body==='') continue;
                $key='note.'.$id.'.'.hash('sha256',($row['id']??$row['date']??'').$row['body']);
                if ($this->store->get($key)) continue;
                $note='WLS #'.$link['number']."\n".htmlspecialchars(mb_substr($body,0,10000),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                if (!$this->sameTicket($id,$link)) throw new RuntimeException('Ticket binding changed.');
                $index=Tickets::add_note($id,0,$note);
                if ((Tickets::get_notes($id)[$index]['message']??null)!==$note) throw new RuntimeException('Private note was not saved.');
                $this->store->put($key,time());
                $added=true;
            }
            $status=$thread['ticket']['status']??null;
            if (is_string($status) && $status!==($link['status']??'')) $this->store->put("support.$id",['status'=>$status]+$link);
            return $added;
        });
        if ($added) $this->alert('support','WLS ticket #'.$id.' has a new staff note.');
    }

    /** @return array<string,string> Channel names and safe acknowledgement states only. */
    public function testAlert(): array {return $this->alert('test','WhiteLabelServices test');}

    private function alert(string $event,string $text): array
    {
        $cfg=$this->store->get('alerts',[]);
        $test=$event==='test';
        if (!$test && !in_array($event,$cfg['events']??[],true)) return [];
        $channels=array_unique(array_intersect($cfg['channels']??[],AdminActions::CHANNELS));
        if (!$channels) {
            if ($test) throw new RuntimeException('Choose an alert channel.');
            ++$this->alertFailures;
            return [];
        }
        $secrets=$this->store->get('alertSecrets',[]);
        $results=[];
        foreach ($channels as $channel) {
            $key='alert.'.hash('sha256',$channel.$event.$text);
            try {
                if (!$test && $this->store->get($key,0)>time()-3600) continue;
                if ($channel==='native') {
                    $status=AdminAlerts::notify($this->store,$event,$text);
                } else {
                    $this->sendExternal($channel,$event,$text,$secrets);
                    $status='accepted';
                }
            } catch (Throwable) {
                // Transport messages can contain the full target URL, token or response body.
                $status='failed';
            }
            if ($status==='failed') ++$this->alertFailures;
            // The native notifier records its own acknowledgement in the same account inbox.
            if ($channel!=='native' || $status==='failed') AdminAlerts::record($this->store,$event,$channel,$status);
            $results[$channel]=$status;
            if (!$test && $status!=='failed') {
                try {$this->store->put($key,time());}
                catch (Throwable) {
                    ++$this->alertFailures;
                    error_log('WLS notification repeat protection unavailable.');
                }
            }
        }
        return $results;
    }

    private function sendExternal(string $channel,string $event,string $text,array $secrets): void
    {
        if (empty($secrets[$channel]) || ($channel==='telegram' && !isset($secrets['chat_id']))
            || ($channel==='webhook' && strlen($secrets['secret']??'')<32)) throw new RuntimeException('Incomplete WLS channel.');
        $headers=['Content-Type: application/json'];
        if ($channel==='telegram') {
            $host='api.telegram.org';
            $path='/bot'.$secrets['telegram'].'/sendMessage';
            $data=['chat_id'=>$secrets['chat_id'],'text'=>$text];
        } else {
            $url=parse_url($secrets[$channel]??'');
            if (($url['scheme']??'')!=='https' || isset($url['user']) || ($url['port']??443)!==443) throw new RuntimeException('Invalid WLS channel.');
            $host=$url['host'];
            $path=($url['path']??'/').(isset($url['query'])?'?'.$url['query']:'');
            $data=match($channel) {
                'slack'=>['text'=>$text],
                'discord'=>['content'=>$text,'allowed_mentions'=>['parse'=>[]]],
                'webhook'=>['event'=>$event,'message'=>$text,'timestamp'=>time()],
            };
        }
        $body=json_encode($data,JSON_THROW_ON_ERROR);
        if ($channel==='webhook') $headers[]='X-WLS-Signature: sha256='.hash_hmac('sha256',$body,$secrets['secret']);
        [$code]=Http::send($host,'POST',$path,$headers,$body,443,8);
        if ($code<200 || $code>=300) throw new RuntimeException('WLS notification failed.');
    }

    private function paidPeriod(array $job): ?string
    {
        $id=$job['local_id'];
        $line=Invoices::get_item($job['item']);
        $invoice=Invoices::get($job['invoice']);
        $service=Services::get($id,'',true);
        if ((int)($line['id']??0)!==$job['item'] || (int)($invoice['id']??0)!==$job['invoice']
            || (int)($line['owner_id']??0)!==$job['invoice'] || (int)($line['user_pid']??0)!==$id || ($invoice['status']??'')!=='paid'
            || !$service || (int)($invoice['user_id']??0)!==(int)$service['owner_id']) return null;
        $opts=is_array($line['options']??null)?$line['options']:json_decode($line['options']??'',true);
        if (!in_array($opts['event']??'',['service.renewal','ExtendOrderPeriod'],true)) return null;
        $event=$opts['event_data']??[];
        $due=$event['period_end']??'';
        if (!PlanChange::cycle($service) || PlanChange::cycle($event)!==PlanChange::cycle($service)) {
            $this->lifecycle->review('period.'.$job['item'],$id,'Check the billing period on the paid line and WISECP service.');
            return null;
        }
        $this->store->delete('review.period.'.$job['item']);
        if (!AdminReport::date($due) || !($target=strtotime($due)) || !empty($event['period_open'])) return null;
        $day=AdminReport::date($due);
        $extension=$this->store->get("extended.$id.$day") ?? $this->store->get("extended.$id.$target");
        if (!$extension || !AdminReport::date($extension['new']??null) || AdminReport::date($extension['new'])!==$day) return null;
        return $due;
    }

    private function renewLine(array $job,string $due,bool $manual): bool
    {
        return $this->lifecycle->renew($job['local_id'],$due,$manual,function() use($job,$due) {
            if ($this->paidPeriod($job)!==$due) throw new RuntimeException('Paid WISECP period changed.');
        });
    }

    private function processLine(string $key,array $job): void
    {
        $due=$this->paidPeriod($job);
        if ($due && $this->renewLine($job,$due,false)) $this->store->delete($key);
    }

    /** A renewal receipt is final for submission. Only observe the due date from here. */
    public function verifyRenewal(string $key,array $job): void
    {
        $id=(int)($job['local_id']??0);
        $target=(int)($job['target']??0);
        if (!$id || !$target || $key!=="verify-renewal.$id.$target" || ($job['next']??0)>time()
            || $this->store->get($key)!==$job) return;
        $billing=new AdminBilling($this->api,$this->store);
        $review="renew.$id.$target";
        $elapsed=time()-(int)$job['started'];
        try {
            [, $sid]=$billing->service($id);
            if ((string)$sid!==$job['remote']) throw new RuntimeException('Service changed.');
            $due=AdminReport::date($billing->remote($sid)['next_due']??null);
            $expectedDue=is_string($job['due']??null) ? AdminReport::date($job['due']) : date('Y-m-d',$target);
            if ($due && $expectedDue && $due>=$expectedDue) {
                $this->store->delete("review.$review");
                $this->store->delete($key);
                return;
            }
        } catch (Throwable $error) {
            if ((int)$error->getCode()===429) throw $error;
        }
        if ($elapsed>=900) $this->lifecycle->review($review,$id,'Confirm the renewed date at the provider.');
        $job['next']=time()+($elapsed<900 ? 180 : ($elapsed<86400 ? 1800 : 86400));
        $this->store->put($key,$job);
    }

    public function manualRenew(int $id,int $target): bool
    {
        foreach ($this->store->entries('line.',5000) as $key=>$job) {
            if ($job['local_id']!==$id) continue;
            $due=$this->paidPeriod($job);
            $targetDay=AdminReport::date(date('Y-m-d',$target));
            if ($due && $targetDay && (strtotime($due)===$target || AdminReport::date($due)===$targetDay) && $this->renewLine($job,$due,true)) {
                $this->store->delete($key);
                return true;
            }
        }
        throw new RuntimeException('A paid WISECP renewal and period extension are required.');
    }

    private function processUpgrade(string $key,array $job): void
    {
        $id=$job['change'];
        $row=Services::get_updowngrade($id);
        if (($row['status']??'')!=='inprocess' || (int)$row['owner_id']!==$job['local_id']) return;
        $svc=$this->api->request('GET','/service/'.$job['remote'])['service']??[];
        if ((string)($svc['id']??'')!==$job['remote']) throw new RuntimeException('WLS ownership mismatch.');
        if ((int)($svc['product_id']??$svc['package_id']??0)!==$job['package']) {
            if (time()-($job['started']??0)>1800) $this->lifecycle->review($key,$job['local_id'],'Confirm WLS package at provider.');
            return;
        }
        $r=Services::apply_updowngrade($id);
        if (($r['status']??'')==='completed') $this->store->delete($key);
    }

    public function tick(): array
    {
        return $this->store->locked('worker',function(){
            $this->store->put('heartbeat',time());
            $completed=$errors=$this->alertFailures=0;
            $rateLimited=false;
            $start=microtime(true);
            $batch=function(string $prefix,callable $fn) use (&$completed,&$errors,&$rateLimited,$start) {
                if ($rateLimited || microtime(true)-$start>35) return;
                $all=$this->store->entries($prefix,5000);
                $cursor='cursor.'.$prefix;
                $offset=(int)$this->store->get($cursor,0);
                if ($offset>=count($all)) $offset=0;
                foreach (array_slice($all,$offset,20,true) as $key=>$value) {
                    if ($rateLimited || microtime(true)-$start>35) break;
                    ++$offset;
                    try {$fn($key,$value);++$completed;}
                    catch (Throwable $e) {
                        ++$errors;
                        if ((int)$e->getCode()===429) { $rateLimited=true; break; }
                        $this->lifecycle->review('job.'.hash('sha256',$key),(int)($value['local_id']??0),'Review WLS job '.$prefix.' ('.(int)$e->getCode().')');
                    }
                }
                if ($all) $this->store->put($cursor,$offset);
            };
            $batch('pending.',function($key,$item){
                if ($item['next']<=time()) $this->lifecycle->sync((int)substr($key,8));
            });
            $batch('pool.',function($key,$state) {
                if (empty($state['pending']) || !preg_match('/^pool\.([1-9]\d*)$/D',$key,$match)) return;
                $id=(int)$match[1];
                $s=Services::get($id,'',true);
                if (($s['status']??'')!=='active') return;
                (new CloudPool($this->api,$id,$s['options']['config']??[]))->refresh();
            });
            $batch('tools.',fn($k,$v)=>ToolJournal::pollReceipt($this->api,$this->store,$k,$v));
            $batch('cycle.',function($key,$job) {
                if ($this->lifecycle->changePeriod($job)) {
                    $this->store->delete($key);
                    $this->store->delete('review.'.$key);
                } elseif (time()-$job['created_at']>1800) $this->lifecycle->review($key,$job['local_id'],'Confirm WLS billing period.');
            });
            $batch('line.',[$this,'processLine']);
            $batch('verify-renewal.',[$this,'verifyRenewal']);
            $batch('upgrade.',[$this,'processUpgrade']);
            $batch('resource.',function($key,$job) {
                if ($key!=='resource.'.$job['item']) throw new RuntimeException('Invalid resource job.');
                if ($this->lifecycle->upgradeResource($job)) {
                    $this->store->delete($key);
                    $this->store->delete('review.'.$key);
                    $this->store->delete('review.job.'.hash('sha256',$key));
                } elseif (time()-$job['created_at']>1800) $this->lifecycle->review($key,$job['local_id'],'Confirm the paid resource at the provider.');
            });
            $batch('forward.',[$this,'processForward']);
            if (!$rateLimited && microtime(true)-$start<=35 && time()-$this->store->get('poll',0)>=300) {
                $this->store->put('poll',time());
                $batch('support.',fn($k,$v)=>$this->pull((int)substr($k,8)));
                $batch('binding.',function($key,$link) {
                    $id=$link['local_id'];
                    if (!$this->store->get("pending.$id") && !$this->store->get("terminated.$id")
                        && time()-($this->store->get("state.$id",[])['time']??0)>=1800) $this->lifecycle->sync($id);
                });
                $alerts=$this->store->get('alerts',[]);
                foreach (AdminAlerts::events($this->store) as $event=>$text) $this->alert($event,$text);
                if (!$rateLimited && in_array('balance',$alerts['events']??[],true) && isset($alerts['threshold']) && is_numeric($alerts['threshold'])) {
                    try {
                        $balance=$this->api->request('GET','/balance')['details']['acc_credit']??null;
                        if (is_numeric($balance) && bccomp((string)$balance,(string)$alerts['threshold'],2)<0) {
                            $this->alert('balance','WLS credit is below the configured threshold.');
                        }
                    } catch (Throwable $e) {
                        ++$errors;
                        if ((int)$e->getCode()===429) $rateLimited=true;
                    }
                }
                $batch('review.',function($key,$item){
                    if (str_starts_with($key,'review.invoice.') && !empty($item['invoice_id'])) {
                        $invoice=(string)$item['invoice_id'];
                        $bill=$this->api->request('GET',"/invoice/$invoice")['invoice']??[];
                        if ((string)($bill['id']??'')===$invoice && strtolower($bill['status']??'')==='paid') {
                            $this->store->delete($key);
                            return;
                        }
                    }
                    $event=match(explode('.',$key)[1]){
                        'cancel','terminate'=>'cancellation',
                        'renew','invoice','credit','order','payment','period'=>'renewal',
                        'upgrade','cycle','resource'=>'upgrade',
                        'vm','pool','pool-power','resume','job'=>'overdue',
                        default=>null,
                    };
                    if ($event) $this->alert($event,'WLS #'.$item['local_id'].' • '.$item['message']);
                });
            }
            if (!$rateLimited) (new CatalogPolicy($this->api,$this->store))->tick($start+35);
            $errors+=$this->alertFailures;
            return compact('completed','errors');
        });
    }
}
