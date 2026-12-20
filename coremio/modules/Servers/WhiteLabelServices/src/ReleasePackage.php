<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use DomainException, FilesystemIterator, RecursiveDirectoryIterator, RecursiveIteratorIterator, ZipArchive;
defined('CORE_FOLDER') or exit;

/** Install only a verified module tree. No ZIP entry is handed to extractTo(). */
final class ReleasePackage
{
    private const PREFIX='coremio/modules/Servers/WhiteLabelServices/';

    public function __construct(private string $module,private string $private,private string $publicKey) {}

    private static function check(bool $valid): void
    {
        if (!$valid) throw new DomainException('release_invalid');
    }

    private static function path(string $path): void
    {
        self::check(strlen($path)<240 && (bool)preg_match('~^(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.(?:php|css|js|svg)$~D',$path)
            && !str_contains($path,'..') && !str_contains($path,'/.') && $path[0]!=='.');
    }

    private static function directory(string $path): void
    {
        if (!is_dir($path)) self::check(mkdir($path,0700));
        self::check(!is_link($path) && realpath($path)===$path && (fileperms($path)&0077)===0);
    }

    public function version(array $files): string
    {
        foreach (['config.php','bootstrap.php','WhiteLabelServices.php','hooks.php','AdminArea.php'] as $name)
            self::check(isset($files[$name]));
        self::check((bool)preg_match("/'version'\s*=>\s*'(\d+\.\d+\.\d+)'/",$files['config.php'],$m));
        return $m[1];
    }

    public function digest(array $files): string
    {
        ksort($files,SORT_STRING);
        return hash('sha256',json_encode(array_map(static fn($s)=>hash('sha256',$s),$files),JSON_THROW_ON_ERROR));
    }

    public function verified(string $zip,string $version,string $digest): array
    {
        foreach ([$zip,$zip.'.sig',$zip.'.sha256'] as $file)
            self::check(is_file($file) && realpath($file)===$file && !is_link($file) && filesize($file)<=8388608);
        $bytes=file_get_contents($zip);
        self::check(is_string($bytes) && hash_equals(hash('sha256',$bytes),$digest)
            && trim((string)file_get_contents($zip.'.sha256'))===$digest.'  '.basename($zip)
            && openssl_verify($bytes,(string)file_get_contents($zip.'.sig'),$this->publicKey,OPENSSL_ALGO_SHA256)===1);
        // Reopen the verified bytes privately, independent of concurrent inbox uploads.
        self::directory($this->private);
        $safe=tempnam($this->private,'verified-');
        self::check($safe!==false && dirname($safe)===$this->private);
        try {
            self::check(file_put_contents($safe,$bytes,LOCK_EX)===strlen($bytes));
            $z=new ZipArchive();
            self::check($z->open($safe,ZipArchive::RDONLY|ZipArchive::CHECKCONS)===true);
            try {
                self::check($z->numFiles>0 && $z->numFiles<=700);
                $files=[];$seen=[];$total=0;
                for ($i=0;$i<$z->numFiles;$i++) {
                    $stat=$z->statIndex($i);
                    self::check($stat && str_starts_with($stat['name'],self::PREFIX) && $stat['size']<=2097152
                        && ($total+=$stat['size'])<=16777216);
                    $name=substr($stat['name'],strlen(self::PREFIX));
                    self::path($name);
                    self::check(!isset($seen[strtolower($name)]));
                    $seen[strtolower($name)]=true;
                    if ($z->getExternalAttributesIndex($i,$system,$attributes) && $system===ZipArchive::OPSYS_UNIX)
                        self::check(in_array(($attributes>>16)&0170000,[0,0100000],true));
                    $content=$z->getFromIndex($i);
                    self::check(is_string($content) && strlen($content)===$stat['size']);
                    if (str_ends_with($name,'.php')) {
                        try { token_get_all($content,TOKEN_PARSE); } catch (\ParseError) { self::check(false); }
                    }
                    $files[$name]=$content;
                }
                self::check($this->version($files)===$version && isset($files['src/ReleaseCenter.php']));
                return $files;
            } finally { $z->close(); }
        } finally { unlink($safe); }
    }

    private function readTree(string $base): array
    {
        self::check(is_dir($base) && realpath($base)===$base);
        $tree=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
        $files=[];$bytes=0;
        foreach ($tree as $entry) {
            self::check(!$entry->isLink());
            if ($entry->isDir()) continue;
            self::check($entry->isFile() && count($files)<700 && ($bytes+=$entry->getSize())<=16777216);
            $name=substr($entry->getPathname(),strlen($base)+1);
            self::path($name);
            $raw=file_get_contents($entry->getPathname());
            self::check(is_string($raw));
            $files[$name]=$raw;
        }
        $this->version($files);
        return $files;
    }

    public function installed(): array { return $this->readTree($this->module); }

    public function backup(array $record): array
    {
        self::check((bool)preg_match('/^[a-f0-9]{24}$/D',$record['key']??''));
        $tree=$this->readTree($this->private.'/backup-'.$record['key']);
        self::check(hash_equals($record['digest'],$this->digest($tree)) && $record['version']===$this->version($tree));
        return $tree;
    }

    public function drop(array $record): void
    {
        $files=$this->backup($record);
        $folder=$this->private.'/backup-'.$record['key'];
        self::discard($folder,$files);
        self::check(!file_exists($folder));
    }

    private static function discard(string $folder,array $files): void
    {
        $dirs=[];
        foreach ($files as $path=>$_) {
            self::path($path);
            $name=$folder.'/'.$path;
            if (is_file($name) && !is_link($name)) unlink($name);
            for ($sub=dirname($name);$sub!==$folder && str_starts_with($sub,$folder.'/');$sub=dirname($sub)) $dirs[$sub]=true;
        }
        krsort($dirs,SORT_STRING);
        foreach ($dirs as $sub=>$_) if (is_dir($sub)) rmdir($sub);
        if (is_dir($folder)) rmdir($folder);
    }

    private static function writeTree(string $stage,array $files): void
    {
        foreach ($files as $path=>$content) {
            self::path($path);
            $name=$stage.'/'.$path;
            if (!is_dir(dirname($name))) self::check(mkdir(dirname($name),0755,true));
            self::check(file_put_contents($name,$content,LOCK_EX)===strlen($content) && chmod($name,0644));
        }
    }

    /** A manual rollback point must match the signed package for the installed version. */
    public function snapshot(string $zip,string $version): array
    {
        self::check(is_file($zip) && realpath($zip)===$zip && filesize($zip)<=8388608);
        $files=$this->verified($zip,$version,hash_file('sha256',$zip));
        $digest=$this->digest($files);
        self::check($this->digest($this->installed())===$digest);
        $record=['version'=>$version,'digest'=>$digest,'key'=>bin2hex(random_bytes(12)),'at'=>time()];
        $folder=$this->private.'/backup-'.$record['key'];
        self::check(mkdir($folder,0700));
        try {
            self::writeTree($folder,$files);
            $this->backup($record);
            return $record;
        } catch (\Throwable $e) {
            self::discard($folder,$files);
            throw $e;
        }
    }

    public function replace(array $files,callable $healthy): array
    {
        self::directory($this->private);
        self::check(stat(dirname($this->module))['dev']===stat($this->private)['dev']);
        $key=bin2hex(random_bytes(12));
        $stage=$this->private.'/stage-'.$key;
        $backup=$this->private.'/backup-'.$key;
        $current=$this->installed();
        $record=['version'=>$this->version($current),'digest'=>$this->digest($current),'key'=>$key,'at'=>time()];
        $wanted=$this->digest($files);
        self::check(mkdir($stage,0700));
        try {
            self::writeTree($stage,$files);
            self::check($this->digest($this->readTree($stage))===$wanted && chmod($stage,0755));
            self::check(rename($this->module,$backup));
            try {
                self::check(rename($stage,$this->module));
                $this->backup($record);
                clearstatcache(true);
                if (function_exists('opcache_invalidate')) foreach ($files+$current as $path=>$_)
                    if (str_ends_with($path,'.php')) @opcache_invalidate($this->module.'/'.$path,true);
                self::check($this->digest($this->installed())===$wanted && $healthy()===true);
            } catch (\Throwable $e) {
                if (is_dir($this->module)) self::check(rename($this->module,$stage));
                self::check(rename($backup,$this->module));
                clearstatcache(true);
                if (function_exists('opcache_invalidate')) foreach ($current as $path=>$_)
                    if (str_ends_with($path,'.php')) @opcache_invalidate($this->module.'/'.$path,true);
                throw new DomainException('release_invalid',0,$e);
            }
            return $record;
        } finally {
            if (is_dir($stage) && is_dir($this->module)) self::discard($stage,$files);
        }
    }
}
