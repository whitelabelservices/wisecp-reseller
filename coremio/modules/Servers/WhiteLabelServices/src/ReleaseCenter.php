<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use DomainException, Throwable;
defined('CORE_FOLDER') or exit;

/** One module directory for all reseller accounts. Release state is installation-wide. */
final class ReleaseCenter
{
    private const PUBLIC_KEY=<<<'PEM'
-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEGl4Klj6qoWcs7t9gKtOU7EZmw5RN
Y972MJEEnVQnWIdR1EpbdYqLGlRuJhLk2Z57eHz4EfRIsFr1a2XN9zLuOg==
-----END PUBLIC KEY-----
PEM;
    private const PREFIX='WhiteLabelServices-WISECP-';
    private static function valid(bool $v): void { if (!$v) throw new DomainException('release_invalid'); }
    public static function automatic(string $from,string $to,string $policy): bool
    {
        foreach ([$from,$to] as $v) if (!preg_match('/^\d+\.\d+\.\d+$/D',$v)) return false;
        [$major,$minor]=explode('.',$from);
        [$next,$newMinor]=explode('.',$to);
        return version_compare($to,$from,'>') && $major===$next && ($policy==='minor' || ($policy==='patch' && $minor===$newMinor));
    }

    private static function module(): string {return dirname(__DIR__);}
    private static function version(): string {return (require __DIR__.'/../config.php')['version'];}
    private static function base(): string {return dirname(self::module(),5).'/.wisecp-releases';}
    private static function package(): ReleasePackage {return new ReleasePackage(self::module(),self::base(),self::PUBLIC_KEY);}
    private static function feed(): ReleaseFeed {return new ReleaseFeed(self::base(),self::PUBLIC_KEY,self::package());}
    private static function path(string $version): string
    {
        self::valid((bool)preg_match('/^\d+\.\d+\.\d+$/D',$version));
        return self::base().'/'.self::PREFIX.$version.'.zip';
    }
    private static function checks(): array
    {
        $dir=self::base();
        $exists=is_dir($dir);
        $available=$exists?$dir:dirname($dir);
        return [
            'runtime'=>PHP_VERSION_ID>=80200 && function_exists('token_get_all'),
            'signature'=>extension_loaded('openssl') && (bool)openssl_pkey_get_public(self::PUBLIC_KEY),
            'zip'=>class_exists(\ZipArchive::class),'hash'=>in_array('sha256',hash_algos(),true),
            'private'=>realpath($available)===$available && (!$exists || (fileperms($dir)&0077)===0)
                && !str_starts_with($dir,dirname(self::module(),4).'/') && is_writable($available),
            'target'=>realpath(self::module())===self::module() && is_writable(dirname(self::module())),
            'disk'=>@disk_free_space($available)>=67108864 && (@stat($available)['dev']??null)===(@stat(self::module())['dev']??-1),
            'native'=>class_exists(\ServerModule::class) && class_exists(\ModuleAdminArea::class) && is_file(self::module().'/bootstrap.php'),
        ];
    }
    private static function read(Store $store): array
    {
        $state=$store->get('state',[]);
        // Never extend existing local-only automatic install consent to network downloads.
        $state['release_source']??=$state===[]?'github':'local';
        return $state+['policy'=>'notify','checked'=>0,'verified'=>false,'available'=>'','digest'=>'',
            'result'=>'idle','backups'=>[],'tree'=>'','last_good'=>'','blocked'=>''];
    }
    public static function view(): array
    {
        $state=self::read(new Store('distribution'));
        return array_intersect_key($state,array_flip(['available','verified','checked','policy','release_source','result','backups','digest']))
            + ['version'=>self::version(),'checks'=>self::checks(),'revision'=>self::revision($state),
                'current_backup'=>self::currentBackup($state)];
    }

    private static function revision(array $state): string
    {
        return hash('sha256',json_encode(array_keys($state['backups']),JSON_THROW_ON_ERROR));
    }

    private static function currentBackup(array $state): bool
    {
        $latest=reset($state['backups']);
        return $latest && $latest['version']===self::version() && $latest['digest']===$state['tree'];
    }
    private static function check(array &$state): void
    {
        $previous=$state;
        $state['checked']=time();
        $state['available']=$state['digest']='';
        $state['verified']=false;
        $state['result']='current';
        if ($state['release_source']==='github') {
            try {
                $remote=self::feed()->latest(self::version());
            } catch (DomainException $e) {
                // A network outage must never authorize automatic installation of a stale release.
                if ($e->getMessage()!=='release_unavailable' || !$previous['verified']
                    || !version_compare($previous['available'],self::version(),'>')) throw $e;
                $path=self::feed()->path($previous['available']);
                self::package()->verified($path,$previous['available'],$previous['digest']);
                $state['available']=$previous['available'];
                $state['digest']=$previous['digest'];
                $state['verified']=true;
                $state['result']='cached';
                return;
            }
            if ($remote) {
                $state['available']=$remote['version'];
                $state['digest']=$remote['digest'];
                $state['verified']=true;
                $state['result']='ready';
            }
            return;
        }
        $dir=self::base();
        if (!is_dir($dir)) return;
        self::valid(realpath($dir)===$dir && (fileperms($dir)&0077)===0);
        $version=self::version();
        foreach (scandir($dir)?:[] as $file) {
            if (!preg_match('/^WhiteLabelServices-WISECP-(\d+\.\d+\.\d+)\.zip$/D',$file,$m)) continue;
            if (version_compare($m[1],$version,'>')) $version=$m[1];
        }
        if ($version===self::version()) return;
        $state['available']=$version;
        $path=self::path($version);
        self::valid(!is_link($path) && is_file($path) && filesize($path)<=8388608);
        $hash=hash_file('sha256',$path);
        self::package()->verified($path,$version,$hash);
        $state['verified']=true;
        $state['digest']=$hash;
        $state['result']='ready';
    }

    private static function remember(ReleasePackage $pkg,array &$state,array $backup): void
    {
        $state['backups']=[$backup['key']=>$backup]+$state['backups'];
        while (count($state['backups'])>3) {
            $removed=array_pop($state['backups']);
            try { $pkg->drop($removed); } catch (Throwable) { /* Keep an altered backup for manual inspection. */ }
        }
    }

    private static function manageBackups(array &$state,string $action,array $in): void
    {
        self::valid(($in['installed']??null)===self::version() && ($in['revision']??null)===self::revision($state));
        $checks=self::checks();
        self::valid($checks['private']);
        $pkg=self::package();
        if ($action==='release-delete') {
            $key=$in['backup']??'';
            self::valid(is_string($key) && isset($state['backups'][$key]) && $state['backups'][$key]['key']===$key);
            $pkg->drop($state['backups'][$key]);
            unset($state['backups'][$key]);
            $state['result']='backup_deleted';
            return;
        }
        self::valid($action==='release-backup' && !in_array(false,$checks,true) && !self::currentBackup($state));
        $zip=self::path(self::version());
        if (!is_file($zip)) $zip=self::feed()->path(self::version());
        $backup=$pkg->snapshot($zip,self::version());
        $state['tree']=$backup['digest'];
        self::remember($pkg,$state,$backup);
        $state['result']='backed_up';
    }

    private static function apply(array &$state,string $action,array $in): void
    {
        self::valid(!in_array(false,self::checks(),true) && !file_exists(self::module().'/manifest.json'));
        $pkg=self::package();
        $tree=$pkg->installed();
        self::valid(($in['installed']??null)===$pkg->version($tree) && $in['installed']===self::version());
        if ($action==='release-apply') {
            $version=$state['available'];
            self::valid($state['verified'] && version_compare($version,self::version(),'>') && $version===($in['version']??null)
                && $state['digest']===($in['digest']??null));
            $path=$state['release_source']==='github'?self::feed()->path($version):self::path($version);
            $files=$pkg->verified($path,$version,$state['digest']);
        } else {
            $record=$state['backups'][$in['backup']??'']??[];
            self::valid($action==='release-rollback' && $record && ($in['revision']??null)===self::revision($state)
                && $state['tree']===$pkg->digest($tree));
            $files=$pkg->backup($record);
            $version=$record['version'];
        }
        $backup=$pkg->replace($files,static function() use($version) {
            if (self::version()!==$version || !is_readable(self::module().'/pages/admin/home.php')
                || !is_readable(self::module().'/cronjobs/Execute.php')) return false;
            return Store::verifySchema() && !in_array(false,self::checks(),true);
        });
        $state['tree']=$pkg->digest($files);
        self::remember($pkg,$state,$backup);
        if ($action==='release-rollback') $state['policy']='notify';
        $state['result']=$action==='release-rollback'?'restored':'installed';
        $state['available']=$state['digest']=$state['blocked']='';
        $state['verified']=false;
        $state['checked']=time();
    }

    public static function action(string $action,array $in): array
    {
        self::valid(in_array($action,['release-check','release-policy','release-apply','release-rollback','release-backup','release-delete'],true)
            && ($action==='release-check' || (($in['confirm']??'')==='1' && AdminGuard::root())));
        return self::run($action,$in);
    }

    public static function tick(): void
    {
        try {
            $store=new Store('distribution');
            if (self::read($store)['checked']<time()-43200) self::run('scheduled',[]);
        } catch (Throwable) { /* The WISECP service queue must remain independent of updates. */ }
    }

    private static function run(string $action,array $in): array
    {
        $store=new Store('distribution');
        return $store->locked('release',static function() use ($store,$action,$in) {
            $s=self::read($store);
            if (in_array($action,['release-backup','release-delete'],true)) {
                // A stale backup form must not invalidate a pending release or its policy.
                self::manageBackups($s,$action,$in);
                $store->put('state',$s);
                return ['result'=>$s['result']];
            }
            try {
                if ($action==='release-policy') {
                    self::valid(in_array($in['policy']??null,['notify','patch','minor'],true));
                    $source=$in['release_source']??$s['release_source'];
                    self::valid(in_array($source,['github','local'],true));
                    if ($s['release_source']!==$source) {
                        $s['checked']=0;
                        $s['verified']=false;
                        $s['available']=$s['digest']='';
                        $s['release_source']=$source;
                    }
                    $s['policy']=$in['policy'];
                    $s['result']='saved';
                } elseif ($action==='scheduled' || $action==='release-check') {
                    if ($action==='scheduled' && $s['checked']>=time()-43200) return [];
                    self::check($s);
                    if ($action==='scheduled' && $s['result']==='ready' && $s['verified'] && $s['blocked']!==$s['digest']
                        && self::automatic(self::version(),$s['available'],$s['policy'])) {
                        self::apply($s,'release-apply',['installed'=>self::version(),'version'=>$s['available'],'digest'=>$s['digest']]);
                    }
                } else self::apply($s,$action,$in);
                $store->put('state',$s);
                return ['result'=>$s['result']];
            } catch (Throwable $e) {
                if ($s['digest']!=='') $s['blocked']=$s['digest'];
                $s['verified']=false;
                $offline=$e instanceof DomainException && $e->getMessage()==='release_unavailable';
                $s['result']=$offline?'unavailable':'invalid';
                $store->put('state',$s);
                throw new DomainException($offline?'release_unavailable':'release_invalid',0,$e);
            }
        });
    }
}
