<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

use RuntimeException;

defined('CORE_FOLDER') or exit;

/** One request, one WLS service, one authorized PVE cluster and guest. */
final class Proxmox
{
    use ProxmoxArtifacts;

    private const WORKER = 'whmcs.whitelabelservices.us';
    // Pinned to the published WLS registry. A new destination requires review.
    private const CLUSTERS = [
        'tr-ist-1'=>['console.whitelabelservices.us',443],
        'de-fra-1'=>['console-de.whitelabelservices.us',443],
        'us-nyc-1'=>['console-nyc.whitelabelservices.us',443],
        'us-nyc-2'=>['console-nyc.whitelabelservices.us',443],
    ];
    private string $cluster, $node, $type, $base, $guest, $ticket, $csrf;
    private ?array $rights = null;
    private array $storage = [];
    private Store $store;
    private string $scope;

    public function __construct(private ApiClient $api, private string $serviceId, private string $vmId)
    {
        $this->store = new Store($api->accountKey());
        $this->scope = 'pve.'.hash('sha256',$serviceId.':'.$vmId);
    }

    private static function check(bool $valid,int $code=422): void
    {
        if (!$valid) throw new RuntimeException('WLS bridge request rejected.',$code);
    }

    private static function response(#[\SensitiveParameter] array $reply): array
    {
        [$status,$body] = $reply;
        self::check($status >= 200 && $status < 300,(int)$status);
        $data = json_decode($body,true);
        self::check(is_array($data) && empty($data['errors']) && empty($data['error']),502);
        return $data;
    }

    private static function worker(string $path, #[\SensitiveParameter] array $body): array
    {
        return self::response(Http::send(self::WORKER,'POST',$path,
            ['Accept: application/json','Content-Type: application/json'],
            json_encode($body,JSON_THROW_ON_ERROR),443,10));
    }

    private function request(string $method,string $path,#[\SensitiveParameter] array $params=[]): mixed
    {
        [$host,$port] = self::CLUSTERS[$this->cluster];
        $headers = ['Accept: application/json','Content-Type: application/x-www-form-urlencoded'];
        if (isset($this->ticket)) {
            $headers[] = 'Cookie: PVEAuthCookie='.$this->ticket;
            if ($method !== 'GET') $headers[] = 'CSRFPreventionToken: '.$this->csrf;
        }
        $body = $params ? http_build_query($params,'','&',PHP_QUERY_RFC3986) : null;
        $data = self::response(Http::send($host,$method,'/api2/json'.$path,$headers,$body,$port));
        self::check(array_key_exists('data',$data),502);
        return $data['data'];
    }

    private function rows(string $path): array
    {
        $rows = $this->request('GET',$path);
        self::check(is_array($rows),502);
        return $rows;
    }

    private function connect(): void
    {
        self::check((bool)preg_match('/^[1-9]\d{0,17}$/D',$this->serviceId)
            && (bool)preg_match('/^[1-9]\d{0,9}$/D',$this->vmId));
        $path = '/service/'.$this->serviceId;
        $detail = $this->api->request('GET',"$path/vms/$this->vmId");
        $vm = $detail['vm'] ?? $detail['vms'][$this->vmId] ?? [];
        self::check(is_array($vm) && $vm && (!isset($detail['vms']) || count($detail['vms']) === 1));
        foreach ([$detail,$vm] as $row) {
            self::check((string)($row['service_id'] ?? $this->serviceId) === $this->serviceId);
            foreach (['vmid','vm_id'] as $field) self::check((string)($row[$field] ?? $this->vmId) === $this->vmId);
        }
        self::check((string)($vm['id'] ?? $vm['vmid'] ?? $vm['vm_id'] ?? (isset($detail['vms']) ? $this->vmId : '')) === $this->vmId);
        $service = $this->api->request('GET',$path)['service'] ?? [];
        self::check((string)($service['id'] ?? $service['service_id'] ?? '') === $this->serviceId);
        $user = trim((string)($service['username'] ?? ''));
        $pass = (string)($service['password'] ?? '');
        self::check($user !== '' && $pass !== '' && stripos($user,'@pam') === false);
        $ids = [];
        foreach ($vm['interfaces'] ?? [] as $iface) {
            foreach ($iface['ip'] ?? [] as $ip) if (!empty($ip['server_id'])) $ids[] = (int)$ip['server_id'];
        }
        $hints = ['ipv4'=>(string)($vm['ipv4'] ?? $service['ip'] ?? ''),
            'location'=>(string)($vm['location'] ?? $service['location'] ?? ''),
            'server_ids'=>array_values(array_unique($ids)),'product_id'=>(int)($service['product_id'] ?? 0),
            'cached_cluster_id'=>(string)($vm['cluster_id'] ?? '')];
        $candidate = self::worker('/v1/resolve-cluster',$hints)['candidates'][0] ?? [];
        $this->cluster = (string)($candidate['id'] ?? '');
        self::check(isset(self::CLUSTERS[$this->cluster]) && ($candidate['enabled'] ?? true)
            && self::CLUSTERS[$this->cluster] === [$candidate['api_host'] ?? '',(int)($candidate['api_port'] ?? 443)]
            && (!$hints['cached_cluster_id'] || $hints['cached_cluster_id'] === $this->cluster));
        // No retry against other clusters or credentials following a denial.
        $login = $this->request('POST','/access/ticket',[
            'username'=>str_contains($user,'@') ? $user : $user.'@pve','password'=>$pass,
        ]);
        $this->ticket = (string)($login['ticket'] ?? '');
        $this->csrf = (string)($login['CSRFPreventionToken'] ?? '');
        self::check($this->ticket !== '' && $this->csrf !== '' && !preg_match('/[\x00-\x20;\x7f]/',$this->ticket.$this->csrf));
        $matches = array_values(array_filter($this->rows('/cluster/resources?type=vm'),
            fn($r)=>(string)($r['vmid'] ?? '') === $this->vmId));
        self::check(count($matches) === 1);
        $this->node = (string)($matches[0]['node'] ?? '');
        $this->type = (string)($matches[0]['type'] ?? '');
        self::check((bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D',$this->node)
            && in_array($this->type,['qemu','lxc'],true));
        $this->base = '/nodes/'.$this->node;
        $this->guest = "$this->base/$this->type/$this->vmId";
    }

    private function consoleEnabled(): bool
    {
        return in_array($this->api->fields()['console_enabled'] ?? null,[true,1,'1'],true);
    }

    private function consoleHost(): string
    {
        $domain = (string)($this->api->fields()['console_domain'] ?? '');
        // A browser must never receive the provider worker, origin or a cluster address.
        self::check($domain === trim($domain) && $domain !== '');
        $domain=Http::host($domain);
        $origin=method_exists($this->api,'server')?strtolower((string)($this->api->server()['name']??'')):'';
        self::check($domain!==$origin && $domain!==self::WORKER
            && !in_array($domain,array_column(self::CLUSTERS,0),true)
            && !preg_match('/(?:whitelabelservices|whitelabel|dchost|proxmox|hostbill)/i',$domain)
            && !preg_match('/\.(?:local|internal|lan|localhost|arpa)$/D',$domain));
        return $domain;
    }

    public function permissions(): array
    {
        if ($this->rights !== null) return $this->rights;
        $this->rights = [];
        $this->connect();
        $acl = $this->rows('/access/permissions');
        $key = '/vms/'.$this->vmId;
        $vm = $acl[$key] ?? $this->rows('/access/permissions?path='.rawurlencode($key))[$key] ?? [];
        $audit = !empty($vm['VM.Audit']);
        $backup = $audit && !empty($vm['VM.Backup']);
        $snap = $audit && !empty($vm['VM.Snapshot']);
        $console = !empty($vm['VM.Console']) && $this->consoleEnabled();
        if ($console) {
            try { $this->consoleHost(); } catch (RuntimeException) { $console = false; }
        }
        if ($audit) {
            try { $this->storage = $this->discoverStorage($acl); }
            catch (RuntimeException) { $this->storage = []; }
        }
        return $this->rights = [
            'graphs'=>$audit,'vnc-console'=>$console,'snapshots'=>$audit,
            'snapshots.create'=>$snap,'snapshots.delete'=>$snap,
            'snapshots.restore'=>$audit && !empty($vm['VM.Snapshot.Rollback']),
            'server-backups'=>(bool)$this->storage,
            'server-backups.create'=>$backup && in_array(true,array_column($this->storage,'write'),true),
            'server-backups.delete'=>$backup && in_array(true,array_column($this->storage,'delete'),true),
            'server-backups.restore'=>$backup && $this->storage && !empty($vm['VM.Allocate']),
        ];
    }

    public function metrics(string $period='hour',string $cf='AVERAGE'): array
    {
        self::check(in_array($period,['hour','day','week','month','year'],true)
            && in_array($cf,['AVERAGE','MAX'],true) && !empty($this->permissions()['graphs']));
        return $this->rows("$this->guest/rrddata?timeframe=$period&cf=$cf");
    }

    public function console(): array
    {
        self::check($this->consoleEnabled());
        $host = $this->consoleHost();
        self::check(!empty($this->permissions()['vnc-console']));
        $result = $this->request('POST',"$this->guest/vncproxy",['websocket'=>1]);
        $port = (int)($result['port'] ?? 0);
        $password = (string)($result['ticket'] ?? '');
        self::check($port >= 5900 && $port <= 65535 && $password !== '' && $password !== $this->ticket,502);
        $response = self::worker('/v1/console/session',[
            'cluster_id'=>$this->cluster,'node'=>$this->node,'vmid'=>$this->vmId,'vm_type'=>$this->type,
            'vnc_port'=>$port,'vnc_ticket'=>$password,'pve_ticket'=>$this->ticket,
        ]);
        $path = $response['ws_path'] ?? '/v1/console/ws';
        $token = $response['token'] ?? '';
        self::check(!empty($response['ok']) && $path === '/v1/console/ws' && is_string($token)
            && $token !== '' && $token !== $this->ticket && strlen($token) <= 16384,502);
        return ['url'=>'wss://'.$host.$path.'?token='.rawurlencode($token),'password'=>$password];
    }
}
