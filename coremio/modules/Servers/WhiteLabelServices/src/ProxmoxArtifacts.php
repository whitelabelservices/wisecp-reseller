<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

defined('CORE_FOLDER') or exit;

trait ProxmoxArtifacts
{
    private ?string $aliasKey = null;

    private function discoverStorage(array $acl): array
    {
        $result = [];
        $rows = $this->rows("$this->base/storage?content=backup");
        // Pool grants may omit the standard WLS backup storage from the node listing.
        // Query effective rights at its exact path. Parent grants can be non-propagating.
        if (!in_array('backup',array_column($rows,'storage'),true)) {
            try {
                $path = '/storage/backup';
                $map = $this->rows('/access/permissions?path='.rawurlencode($path))[$path] ?? [];
                if (!empty($map['Datastore.Audit']) || !empty($map['Datastore.AllocateSpace']) || !empty($map['Datastore.Allocate'])) {
                    $status = $this->rows("$this->base/storage/backup/status");
                    if (!empty($status['active']) && ($status['enabled'] ?? true)
                        && in_array('backup',explode(',',(string)($status['content'] ?? 'backup')),true)) {
                        $acl[$path] = $map;
                        $rows[] = ['storage'=>'backup','type'=>$status['type'] ?? ''];
                    }
                }
            } catch (\RuntimeException) {
                // A denied or unavailable default storage must not hide other authorized stores.
            }
        }
        foreach ($rows as $row) {
            $name = (string)($row['storage'] ?? '');
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D',$name)
                || !($row['active'] ?? true) || !($row['enabled'] ?? true)) continue;
            $key = '/storage/'.$name;
            $map = $acl[$key] ?? [];
            if (!$map) $map = $this->rows('/access/permissions?path='.rawurlencode($key))[$key] ?? [];
            $delete = !empty($map['Datastore.Allocate']);
            $write = $delete || !empty($map['Datastore.AllocateSpace']);
            if ($write || !empty($map['Datastore.Audit'])) {
                $result[$name] = compact('write','delete') + ['pbs'=>($row['type'] ?? '') === 'pbs'];
            }
        }
        return $result;
    }

    /** Aliases survive page reloads. No caller-supplied path is ever sent to PVE. */
    private function alias(string $kind,string $reference,int $time): string
    {
        if ($this->aliasKey === null) {
            $key = $this->scope.'.aliases';
            $this->aliasKey = $this->store->locked($key,function () use ($key) {
                $secret = $this->store->get($key);
                if (!$secret) {
                    $secret = bin2hex(random_bytes(32));
                    $this->store->put($key,$secret);
                }
                return $secret;
            });
        }
        return substr(hash_hmac('sha256',json_encode([$this->scope,$this->cluster,$this->type,$kind,$reference,$time],
            JSON_THROW_ON_ERROR),$this->aliasKey),0,32);
    }

    private function ownedVolume(string $storage,string $volume): bool
    {
        if (!str_starts_with($volume,$storage.':backup/') || str_contains($volume,'..')) return false;
        $relative = substr($volume,strlen($storage)+8);
        $type = $this->type === 'qemu' ? 'vm' : 'ct';
        return (bool)preg_match("~^(?:vzdump-$this->type-$this->vmId-|$type/$this->vmId/)[A-Za-z0-9_.:+-]+$~D",$relative);
    }

    private function inventory(string $tool): array
    {
        self::check(!empty($this->permissions()[$tool]));
        $result = [];
        if ($tool === 'snapshots') {
            $rows = $this->rows("$this->guest/snapshot");
            self::check(array_is_list($rows),502);
            $parent=null;
            foreach ($rows as $row) {
                if (($row['name']??'')==='current' && (string)($row['vmid']??$this->vmId)===$this->vmId) {
                    $parent=$row['parent']??null;
                }
            }
            foreach ($rows as $row) {
                $name = (string)($row['name'] ?? '');
                if ($name === 'current') continue;
                self::check((bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,99}$/D',$name)
                    && (string)($row['vmid'] ?? $this->vmId) === $this->vmId,502);
                $time = (int)($row['snaptime'] ?? 0);
                $id = $this->alias($tool,$name,$time);
                self::check(!isset($result[$id]),502);
                $locked = !empty($row['snapstate']) || !empty($row['locked']);
                $display=compact('id','name','locked','time')+[
                    'vmstate'=>in_array($row['vmstate']??null,[1,'1',true],true),
                    'is_current_parent'=>$name===$parent,
                    'description'=>is_string($row['description']??null)?$row['description']:'',
                    'size'=>$row['size']??null,
                ];
                $result[$id] = ['display'=>$display,'reference'=>$name];
            }
        } else {
            foreach ($this->storage as $storage=>$permissions) {
                $rows = $this->rows("$this->base/storage/$storage/content?content=backup&vmid=$this->vmId");
                self::check(array_is_list($rows),502);
                foreach ($rows as $row) {
                    $volume = (string)($row['volid'] ?? '');
                    if ((string)($row['vmid'] ?? $this->vmId) !== $this->vmId || !$this->ownedVolume($storage,$volume)) continue;
                    $time = (int)($row['ctime'] ?? 0);
                    $id = $this->alias($tool,$volume,$time);
                    self::check(!isset($result[$id]),502);
                    $name = (string)($row['notes'] ?? '');
                    if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{1,38}$/D',$name)) $name = gmdate('Y-m-d H-i-s',$time);
                    $locked = !empty($row['locked']);
                    $protected = !empty($row['protected']);
                    $deletable = $permissions['delete'] && !$protected;
                    $result[$id] = ['display'=>compact('id','name','locked','time','protected','deletable')+['size'=>$row['size']??null],
                        'reference'=>$volume,'storage'=>$storage,'deletable'=>$deletable];
                }
            }
        }
        return $result;
    }

    public function snapshots(): array { return array_column($this->inventory('snapshots'),'display'); }
    public function backups(): array { return array_column($this->inventory('server-backups'),'display'); }

    private function backupAction(string $action,array $target,string $name,string $status,string $mode): mixed
    {
        if ($action === 'create') {
            $available = array_filter($this->storage,fn($r)=>$r['write']);
            $storage = isset($available['backup']) ? 'backup' : array_key_first($available);
            self::check($storage !== null);
            self::check(in_array($mode,['snapshot','suspend','stop'],true));
            $params = ['vmid'=>$this->vmId,'storage'=>$storage,'mode'=>$mode,'notes-template'=>$name];
            if (!$available[$storage]['pbs']) $params['compress'] = 'zstd';
            return $this->request('POST',"$this->base/vzdump",$params);
        }
        if ($action === 'delete') {
            self::check($target['deletable']);
            return $this->request('DELETE',"$this->base/storage/".$target['storage'].'/content/'.rawurlencode($target['reference']));
        }
        self::check($status === 'stopped');
        $lxc = $this->type === 'lxc';
        $config = $this->rows("$this->guest/config");
        $params = ['vmid'=>$this->vmId,'force'=>1];
        if ($lxc) $params += ['ostemplate'=>$target['reference'],'restore'=>1];
        else $params['archive'] = $target['reference'];
        foreach ($lxc ? ['rootfs'] : ['scsi0','virtio0','sata0','nvme0','ide0','scsi1'] as $key) {
            $disk = (string)($config[$key] ?? '');
            if (!str_contains($disk,'media=cdrom') && preg_match('/^([A-Za-z0-9][A-Za-z0-9_.-]*):/D',$disk,$m)) {
                $params['storage'] = $m[1];
                break;
            }
        }
        self::check(isset($params['storage']));
        return $this->request('POST',"$this->base/$this->type",$params);
    }

    public function mutate(string $tool,string $action,array $data): array
    {
        self::check(in_array($tool,['server-backups','snapshots'],true)
            && in_array($action,['create','restore','delete'],true) && !empty($this->permissions()["$tool.$action"]));
        $items = $this->inventory($tool);
        $target = [];
        $name = '';
        foreach ($items as $item) self::check(!$item['display']['locked']);
        if ($action === 'create') {
            $name = (string)($data['name'] ?? '');
            self::check((bool)preg_match('/^[A-Za-z][A-Za-z0-9_-]{1,38}$/D',$name) && $name !== 'current'
                && !in_array($name,array_column(array_column($items,'display'),'name'),true));
        } else {
            $id = $data['id'] ?? '';
            self::check(is_string($id) && isset($items[$id]));
            $target = $items[$id];
        }
        $current = $this->rows("$this->guest/status/current");
        self::check(empty($current['lock']) && !empty($current['status']));
        if ($tool === 'snapshots') {
            $path = "$this->guest/snapshot";
            $params=['snapname'=>$name];
            if ($action==='create') {
                $description=$data['description']??'';
                $memory=$data['memory']??'0';
                self::check(is_string($description) && mb_strlen($description)<=200 && !preg_match('/[\p{C}]/u',$description)
                    && in_array($memory,['0','1'],true));
                if ($description!=='') $params['description']=$description;
                if ($memory==='1') {
                    self::check($current['status']==='running' && $this->type==='qemu');
                    $params['vmstate']=1;
                }
            }
            $upid = match($action) {
                'create'=>$this->request('POST',$path,$params),
                'restore'=>$this->request('POST',$path.'/'.$target['reference'].'/rollback'),
                'delete'=>$this->request('DELETE',$path.'/'.$target['reference']),
            };
        } else {
            $upid = $this->backupAction($action,$target,$name,$current['status'],$data['mode']??'snapshot');
        }
        if ($upid === null && $action === 'delete') return ['success'=>true];
        self::check(is_string($upid) && str_starts_with($upid,"UPID:$this->node:") && strlen($upid) <= 1024,502);
        $task = bin2hex(random_bytes(16));
        $this->store->put("$this->scope.task.$task",['upid'=>$upid,'cluster'=>$this->cluster,
            'node'=>$this->node,'type'=>$this->type,'expires'=>time()+86400]);
        return compact('task');
    }

    public function task(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) return 'unknown';
        $record = $this->store->get("$this->scope.task.$id");
        if (!$record || $record['expires'] < time()) return 'unknown';
        try {
            if (empty($this->permissions()['graphs']) || $record['cluster'] !== $this->cluster
                || $record['type'] !== $this->type || $record['node'] !== $this->node) return 'unknown';
            $row = $this->rows("$this->base/tasks/".rawurlencode($record['upid']).'/status');
            if (($row['status'] ?? '') === 'running') return 'pending';
            if (($row['status'] ?? '') !== 'stopped' || empty($row['exitstatus'])) return 'unknown';
            return $row['exitstatus'] === 'OK' ? 'success' : 'failed';
        } catch (\Throwable) {
            return 'unknown';
        }
    }
}
