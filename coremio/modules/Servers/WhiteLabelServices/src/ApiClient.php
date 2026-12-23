<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use RuntimeException;
defined('CORE_FOLDER') or exit;

class ApiClient
{
    public const WRONG_LOGIN='Invalid WLS username or password.';
    private array $session=[];
    private array $pendingReads=[];
    private string $host;
    private ?Store $store=null;
    private $transport;

    public function __construct(private array $server,?callable $transport=null)
    {
        $this->host=strtolower(trim((string)($server['name']??'')));
        $this->transport=$transport;
    }
    public static function fromId(int $id): self
    {
        $row=\Products::get_server($id);
        if (($row['type']??'')!=='WhiteLabelServices' || ($row['status']??'')!=='active') throw new RuntimeException('Inactive WLS server.');
        $row['fields']=is_array($row['fields']??null)?$row['fields']:(json_decode($row['fields']?:'{}',true)?:[]);
        return new self($row);
    }
    public function server(): array {return $this->server;}
    public function serverId(): int {return (int)($this->server['id']??0);}
    public function accountKey(): string {return hash('sha256',$this->serverId()."\n".$this->host."\n".strtolower(trim($this->server['username']??'')));}
    public function fields(): array
    {
        $fields=(array)($this->server['fields']??[]);
        foreach (['auto_credit','auto_renew','auto_forward_tickets','console_enabled'] as $key) {
            $fields[$key]=filter_var($fields[$key]??false,FILTER_VALIDATE_BOOL);
        }
        return $fields;
    }

    public function providerKey(): string
    {
        if ($this->transport) return $this->accountKey();
        $this->authenticate();
        return $this->session['provider'];
    }

    private function pin(array $session): array
    {
        [$status,$details]=$this->exchange('GET','/details',[],$session['token']);
        $id=(string)($details['client']['id']??'');
        if ($status!==200 || !ctype_digit($id) || !(int)$id) throw new RuntimeException('Verify WLS account identity.');
        $provider=hash('sha256',$this->host."\n".$id);
        $pinned=$this->store?->get('provider');
        if ($pinned!==null && $pinned!==$provider) throw new RuntimeException('WLS account changed. Review the server.');
        $this->store?->put('provider',$provider);
        $session['provider']=$provider;
        return $session;
    }
    public function verify(): bool
    {
        $details=$this->request('GET','/details');
        return !empty($details['client']['id']);
    }

    private function exchange(string $method,string $path,array $data,string $token,bool $pdf=false): array
    {
        if ($this->transport) return ($this->transport)($method,$path,$data,$token);
        $headers=['Accept: '.($pdf?'application/pdf':'application/json'),'Content-Type: application/json'];
        if ($token!=='') $headers[]='Authorization: Bearer '.$token;
        $body=null;
        if ($method==='GET' || $method==='DELETE') {
            if ($data) $path.=(str_contains($path,'?')?'&':'?').http_build_query($data);
        } else $body=json_encode((object)$data,JSON_THROW_ON_ERROR);
        $timeout=$method==='POST' && preg_match('~^/service/[1-9][0-9]*/vms$~D',$path) ? 105 : 18;
        [$status,$raw]=Http::send($this->host,$method,'/api'.$path,$headers,$body,443,$timeout);
        if ($pdf && $status===200 && str_starts_with($raw,'%PDF-')) return [$status,$raw];
        if ($status===200 && $method==='GET' && str_starts_with($path,'/ticket/attachment/')) {
            $json=json_decode($raw,true);
            return [$status,is_array($json)?$json:$raw];
        }
        $out=json_decode($raw,true);
        if ($status===204) $out=['success'=>true];
        return [$status,$out];
    }

    public const RESELLER_ERRORS = [
        'unauthorized','invalid_token','wronglogin','owner_only','invalid_brand_host',
        'program_not_available','already_reseller','already_applied','wait_before_applying_again',
        'on_hold','invalid_form','about_too_short','text_too_long','busy','internal_error',
    ];

    private static function errorCodes(mixed $response): array
    {
        if (!is_array($response)) return [];
        $codes=[];
        foreach (['error','errors'] as $key) {
            $raw=$response[$key] ?? null;
            if ($raw===null || $raw==='' || $raw===[]) continue;
            $items=is_string($raw) ? [$raw] : (is_array($raw) ? $raw : []);
            foreach ($items as $error) {
                if (is_string($error) && trim($error)!=='') $codes[]=strtolower(trim($error));
            }
        }
        return array_values(array_unique($codes));
    }

    private static function hasAuthError(mixed $response): bool
    {
        return self::hasErrorCode($response,'unauthorized') || self::hasErrorCode($response,'invalid_token');
    }

    private static function hasErrorCode(mixed $response,string $code): bool
    {
        return in_array(strtolower($code),self::errorCodes($response),true);
    }

    public static function resellerErrorCode(mixed $response): string
    {
        foreach (self::errorCodes($response) as $code) {
            if (in_array($code,self::RESELLER_ERRORS,true)) return $code;
        }
        return 'reseller_error';
    }

    private static function isWrongLogin(mixed $response): bool
    {
        return self::hasErrorCode($response,'wronglogin');
    }

    private function authenticate(bool $force=false): string
    {
        Http::host($this->host);
        $username=trim((string)($this->server['username']??''));
        $password=(string)($this->server['password']??'');
        if ($username==='' || $password==='') throw new RuntimeException('WLS credentials required.');
        if (!$this->transport && $this->serverId()>0) $this->store??=new Store($this->accountKey());
        $key='session.'.$this->serverId();
        $fetch=function() use ($key,$username,$password,$force) {
            $session=$this->store?->get($key,[])??$this->session;
            $fingerprint=$this->store ? hash_hmac('sha256',$password,\Config::get('crypt/user')) : 'test';
            if (($session['credential']??'')!==$fingerprint || ($this->store && empty($session['provider']))) $session=[];
            if ((!$force || ($session['token']??null)!==($this->session['token']??null)) && ($session['until']??0)>time()) return $this->session=$session;
            $res=null;
            if (!empty($session['refresh'])) {
                [$code,$res]=$this->exchange('POST','/token',['refresh_token'=>$session['refresh']],'');
                if ($code!==200) $res=null;
            }
            if (empty($res['token']) || !is_string($res['token'])) {
                [$code,$res]=$this->exchange('POST','/login',['username'=>$username,'password'=>$password],'');
            }
            if (self::isWrongLogin($res)) throw new RuntimeException(self::WRONG_LOGIN,401);
            if ($code!==200 || empty($res['token']) || !is_string($res['token']) || trim($res['token'])==='' || preg_match('/[\x00-\x1f\x7f]/',$res['token'])) throw new RuntimeException('WLS authentication failed.',401);
            $refresh=$res['refresh']??$res['refresh_token']??'';
            $session=['credential'=>$fingerprint,'token'=>$res['token'],'refresh'=>is_string($refresh)?$refresh:'','until'=>time()+600];
            if ($this->store) $session=$this->pin($session);
            $this->store?->put($key,$session);
            return $this->session=$session;
        };
        $session=$this->store ? $this->store->locked($key,$fetch) : $fetch();
        return $session['token'];
    }

    private function call(string $method,string $path,array $data,bool $pdf=false): mixed
    {
        if (!preg_match('~^/[A-Za-z0-9][A-Za-z0-9_./%?=&+:-]*$~D',$path) ||
            preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\\\\\x00-\x1f]~',rawurldecode($path))) throw new RuntimeException('Invalid WLS route.');
        for ($i=0;$i<2;$i++) {
            [$code,$result]=$this->exchange($method,$path,$data,$this->authenticate($i===1),$pdf);
            // Never replay non-idempotent POST/PUT/DELETE requests on body-level auth errors.
            $authRetry=$code===401 || ($method==='GET' && !$pdf && $code===200 && self::hasAuthError($result));
            if (!$authRetry) break;
        }
        return self::checkedReply($method,$path,$code,$result,$pdf);
    }

    /**
     * Call allowlisted /reseller endpoints. Refreshes the token once on HTTP 401, GET HTTP 200
     * auth errors, or a pure POST auth rejection without side-effect fields; checks success===true.
     */
    public function callReseller(string $method,string $path,array $data=[]): array
    {
        $valid=($method==='GET' && in_array($path,['/reseller','/reseller/plans','/reseller/services','/reseller/history','/reseller/packages'],true))
            || ($method==='POST' && $path==='/reseller/apply');
        if (!$valid) throw new \DomainException('reseller_error');
        if ($method!=='GET') $this->pendingReads=[];
        for ($i=0;$i<2;$i++) {
            [$code,$result]=$this->exchange($method,$path,$data,$this->authenticate($i===1),false);
            $purePostAuth=$method==='POST' && $code===200 && is_array($result)
                && array_diff(array_keys($result),['success','status','error','errors'])===[]
                && ($result['success']??false)===false && self::hasAuthError($result);
            $authRetry=$code===401 || ($method==='GET' && $code===200 && self::hasAuthError($result)) || $purePostAuth;
            if (!$authRetry) break;
        }
        if ($code===204 || !is_array($result)) throw new RuntimeException("WLS reseller request rejected (HTTP $code).",$code);
        if (!empty($result['error']) || !empty($result['errors']) || ($result['success']??false)!==true) {
            $error=self::resellerErrorCode($result);
            if ($error!=='reseller_error') throw new \DomainException($error,$code);
            throw new RuntimeException("WLS reseller request rejected (HTTP $code).",$code);
        }
        if ($code<200 || $code>=300) throw new RuntimeException("WLS reseller request rejected (HTTP $code).",$code);
        return $result;
    }

    private static function checkedReply(string $method,string $path,int $code,mixed $result,bool $pdf=false): mixed
    {
        // WLS returns explicit pre-allocation failures with HTTP 200. Do not generalize this to lost or ambiguous replies.
        if ($method==='POST' && $code===200 && preg_match('~^/service/[1-9][0-9]*/vms$~D',$path)
            && is_array($result) && !array_diff(array_keys($result),['status','error'])
            && (!array_key_exists('status',$result) || in_array($result['status'],[false,0,'0','false','error','failed'],true))
            && !empty($result['error']) && is_array($result['error']) && array_is_list($result['error'])
            && count(array_filter($result['error'],'is_string'))===count($result['error'])
            && !array_diff($result['error'],['limit_exceeded_mem','limit_exceeded_cpu','limit_exceeded_ips','limit_exceeded_disk'])) {
            throw new RuntimeException('WLS declined the requested pool resources.',422);
        }
        if ($code<200 || $code>=300 || ($pdf?!is_string($result):!is_array($result)) ||
            (!$pdf && (!empty($result['error']) || !empty($result['errors']) || ($result['success']??true)===false || ($result['status']??true)===false))) {
            throw new RuntimeException("WLS request rejected (HTTP $code).",$code);
        }
        return $result;
    }

    /**
     * Only independent GETs for the current authorized admin view. Never persist a response
     * or put write/confirmation requests, ticket bodies or arbitrary routes in a batch.
     * @param list<array{string,array}> $requests
     */
    public function primeAdminReads(array $requests): void
    {
        if (count($requests)>10) throw new RuntimeException('Invalid admin batch.');
        $pending=[];
        foreach ($requests as [$path,$data]) {
            $valid=is_array($data) && array_keys($data)===['page'] && is_int($data['page'])
                && $data['page']>=1 && $data['page']<=30 && in_array($path,['/service','/invoice'],true);
            $valid=$valid || ($data===[] && (in_array($path,['/details','/news','/balance','/addfunds','/tickets','/ticket/departments',
                '/notifications','/notifications/new','/cloudfirewall/groups','/cloudfirewall/servers','/category'],true)
                || preg_match('~^/(?:invoice|order)/[1-9][0-9]{0,17}$~D',$path)));
            if (!$valid) throw new RuntimeException('Invalid admin read.');
            $pending[serialize([$path,$data])]=[$path,$data];
        }
        // A rejected token may be refreshed once for the entire view. Leave other results intact.
        for ($attempt=0;$pending && $attempt<2;$attempt++) {
            try {
                $token=$this->authenticate($attempt===1);
                $results=$this->adminBatch($pending,$token);
            } catch (\Throwable $error) {
                foreach ($pending as $key=>$_) $this->pendingReads[$key]=$error;
                break;
            }
            $retry=[];
            foreach ($pending as $key=>[$path,$data]) {
                try {
                    $reply=$results[$key]??null;
                    if ($reply instanceof \Throwable) throw $reply;
                    if (!is_array($reply) || count($reply)!==2) throw new RuntimeException('Missing admin response.');
                    [$code,$result]=$reply;
                    if (($code===401 || ($code===200 && self::hasAuthError($result))) && !$attempt) {
                        $retry[$key]=[$path,$data];
                        continue;
                    }
                    $this->pendingReads[$key]=self::checkedReply('GET',$path,$code,$result);
                } catch (\Throwable $error) {
                    $this->pendingReads[$key]=$error;
                }
            }
            $pending=$retry;
        }
    }

    private function adminBatch(array $pending,string $token): array
    {
        $results=[];
        if ($this->transport) {
            foreach ($pending as $key=>[$path,$data]) {
                try { $results[$key]=$this->exchange('GET',$path,$data,$token); }
                catch (\Throwable $error) { $results[$key]=$error; }
            }
            return $results;
        }
        $paths=[];
        foreach ($pending as [$path,$data]) $paths[]='/api'.$path.($data?'?'.http_build_query($data):'');
        $replies=Http::readBatch($this->host,$paths,['Accept: application/json','Content-Type: application/json','Authorization: Bearer '.$token]);
        foreach (array_keys($pending) as $i=>$key) {
            $reply=$replies[$i];
            if ($reply instanceof \Throwable) $results[$key]=$reply;
            else $results[$key]=[$reply[0],$reply[0]===204?['success'=>true]:json_decode($reply[1],true)];
        }
        return $results;
    }

    public function request(string $method,string $path,array $data=[]): array
    {
        if ($method!=='GET') $this->pendingReads=[];
        elseif ($this->pendingReads) {
            $key=serialize([$path,$data]);
            if (isset($this->pendingReads[$key])) {
                $result=$this->pendingReads[$key];
                unset($this->pendingReads[$key]);
                if ($result instanceof \Throwable) throw $result;
                return $result;
            }
        }
        return $this->call($method,$path,$data);
    }

    /** Called only after the staff member and attachment have been matched to the ticket. */
    public function ticketAttachment(string $number,string $file): array
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$number)
            || !preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]{0,190}$/D',$file))
            throw new RuntimeException('Invalid support attachment.');
        for ($i=0;$i<2;$i++) {
            [$code,$result]=$this->exchange('GET','/ticket/attachment/'.$file,['number'=>$number],$this->authenticate($i===1));
            if ($code!==401) break;
        }
        if ($code===200) {
            if (is_array($result) && empty($result['error']) && empty($result['errors']) && ($result['status']??true)!==false) return $result;
            if (is_string($result) && $result!=='' && strlen($result)<=8388608
                && !preg_match('/^\s*(?:<|\{|\[)/',$result)) return ['file'=>base64_encode($result)];
        }
        throw new RuntimeException('Support attachment unavailable.',(int)$code);
    }

    public function pdf(string $id): string
    {
        if (!ctype_digit($id)) throw new RuntimeException('Invalid invoice.');
        return $this->call('GET','/invoice/'.$id.'/pdf',[],true);
    }
}
