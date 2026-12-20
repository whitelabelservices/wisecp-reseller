<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use DomainException, Throwable;
defined('CORE_FOLDER') or exit;

/** Public GitHub releases only. The embedded public key is the sole trust anchor. */
final class ReleaseFeed
{
    private const REPO='whitelabelservices/wisecp-reseller';
    private const VERSION='(?:0|[1-9][0-9]{0,5})(?:\.(?:0|[1-9][0-9]{0,5})){2}';
    private const MAX=8388608;
    private float $deadline;
    public function __construct(private string $base,private string $key,private ReleasePackage $package) {}

    private static function valid(bool $ok): void
    {
        if (!$ok) throw new DomainException('release_invalid');
    }

    private function get(string $host,string $path,int $limit): string
    {
        for ($step=0;$step<2;$step++) {
            $timeout=min(12,(int)ceil($this->deadline-microtime(true)));
            if ($timeout<1) throw new DomainException('release_unavailable');
            try { [$code,$body,$redirect]=Http::github($host,$path,$limit,$timeout); }
            catch (Throwable) { throw new DomainException('release_unavailable'); }
            if ($code===200) {
                self::valid(strlen($body)>0 && strlen($body)<=$limit);
                return $body;
            }
            if ($code!==302) throw new DomainException('release_unavailable');
            // Never send cookies or credentials, including on the one permitted CDN hop.
            self::valid($host==='github.com' && is_string($redirect) && strlen($redirect)<=8192 &&
                preg_match('~^https://release-assets\.githubusercontent\.com(/github-production-release-asset/1503683932/[a-f0-9-]{36}\?[A-Za-z0-9_.%&=+:/-]+)$~D',$redirect,$m)===1);
            $host='release-assets.githubusercontent.com';
            $path=$m[1];
        }
        throw new DomainException('release_invalid');
    }

    public function path(string $version): string
    {
        self::valid(preg_match('~^'.self::VERSION.'$~D',$version)===1);
        return $this->base.'/github-'.$version.'/WhiteLabelServices-WISECP-'.$version.'.zip';
    }

    private function manifest(string $version,string $json,string $encoded): array
    {
        $sig=base64_decode(trim($encoded),true);
        self::valid($sig!==false && base64_encode($sig)===trim($encoded)
            && openssl_verify($json,$sig,$this->key,OPENSSL_ALGO_SHA256)===1);
        $m=json_decode($json,true,8);
        self::valid(is_array($m) && ($m['schema']??null)===1 && ($m['product']??null)===self::REPO
            && ($m['channel']??null)==='stable' && ($m['version']??null)===$version
            && ($m['filename']??null)===basename($this->path($version))
            && is_int($m['size']??null) && $m['size']>0 && $m['size']<=self::MAX
            && is_string($m['sha256']??null) && preg_match('/^[a-f0-9]{64}$/D',$m['sha256'])===1
            && is_string($m['commit']??null) && preg_match('/^[a-f0-9]{40}$/D',$m['commit'])===1
            && is_string($m['min_php']??null) && preg_match('~^'.self::VERSION.'$~D',$m['min_php'])===1
            && version_compare(PHP_VERSION,$m['min_php'],'>='));
        return $m;
    }

    public function latest(string $installed): ?array
    {
        $this->deadline=microtime(true)+24;
        $release=json_decode($this->get('api.github.com','/repos/'.self::REPO.'/releases/latest',262144),true,16);
        self::valid(is_array($release) && ($release['draft']??null)===false && ($release['prerelease']??null)===false
            && is_string($release['tag_name']??null) && preg_match('~^v('.self::VERSION.')$~D',$release['tag_name'],$matches)===1);
        $version=$matches[1];
        if (version_compare($version,$installed,'<=')) return null;
        $path=$this->path($version);
        $zip=basename($path);
        $limits=['manifest.json'=>16384,'manifest.json.sig'=>256,$zip=>self::MAX,$zip.'.sig'=>128,$zip.'.sha256'=>256];
        $sizes=[];
        self::valid(is_array($release['assets']??null) && array_is_list($release['assets']));
        foreach ($release['assets'] as $asset) {
            $name=$asset['name']??null;
            if (!is_string($name) || !isset($limits[$name])) continue;
            self::valid(!isset($sizes[$name]) && ($asset['state']??null)==='uploaded'
                && is_int($asset['size']??null) && $asset['size']>0 && $asset['size']<=$limits[$name]);
            $sizes[$name]=$asset['size'];
        }
        self::valid(count($sizes)===count($limits));
        $read=function(string $name) use($version,$sizes): string {
            $data=$this->get('github.com','/'.self::REPO.'/releases/download/v'.$version.'/'.$name,$sizes[$name]);
            self::valid(strlen($data)===$sizes[$name]);
            return $data;
        };
        $m=$this->manifest($version,$read('manifest.json'),$read('manifest.json.sig'));
        self::valid($m['size']===$sizes[$zip]);
        $result=['version'=>$version,'digest'=>$m['sha256']];
        $dir=dirname($path);
        if (!is_dir($this->base)) self::valid(@mkdir($this->base,0700));
        self::valid(realpath($this->base)===$this->base && (fileperms($this->base)&0077)===0 && !is_link($dir));
        $damaged=is_dir($dir);
        if ($damaged) {
            self::valid(realpath($dir)===$dir && (fileperms($dir)&0077)===0);
            try {
                $this->package->verified($path,$version,$m['sha256']);
                return $result;
            } catch (DomainException) {
                // Replace an incomplete cache only after a fresh download passes every check.
            }
        }
        self::valid(($damaged || !file_exists($dir)) && @disk_free_space($this->base)>=67108864);
        $stage=$this->base.'/download-'.bin2hex(random_bytes(12));
        self::valid(mkdir($stage,0700));
        $files=[$zip.'.sha256',$zip.'.sig',$zip];
        try {
            foreach ($files as $name) {
                $data=$read($name);
                $file=$stage.'/'.$name;
                self::valid(file_put_contents($file,$data,LOCK_EX)===strlen($data) && chmod($file,0600));
            }
            unset($data);
            $this->package->verified($stage.'/'.$zip,$version,$m['sha256']);
            $quarantine=$this->base.'/damaged-'.bin2hex(random_bytes(12));
            if ($damaged) self::valid(rename($dir,$quarantine));
            if (!rename($stage,$dir)) {
                if ($damaged) rename($quarantine,$dir);
                throw new DomainException('release_invalid');
            }
            return $result;
        } finally {
            if (is_dir($stage)) {
                foreach ($files as $name) if (is_file($stage.'/'.$name)) unlink($stage.'/'.$name);
                rmdir($stage);
            }
        }
    }
}
