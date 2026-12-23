<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use RuntimeException;
use Throwable;
defined('CORE_FOLDER') or exit;

final class Http
{
    /** Per PHP request only. Slots retain a verified TLS connection and no response data. */
    private static array $reads=[];
    private const READ_TIMEOUT=18;
    private const CONCURRENCY=4;

    public static function host(string $host): string
    {
        $host=strtolower(trim($host));
        if (!str_contains($host,'.') || !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) ||
            !preg_match('/\.[a-z]{2,63}$/D',$host)) throw new RuntimeException('Invalid WLS hostname.');
        return $host;
    }

    private static function validPath(string $path): bool
    {
        return preg_match('~^/(?!/)[^\x00-\x20#\\\\\x7f]*$~D',$path)===1
            && preg_match('~%(?![0-9A-Fa-f]{2})~',$path)!==1
            && preg_match('~[\\\\\x00-\x1f\x7f]~',rawurldecode($path))!==1
            && preg_match('~(?:^|/)\.{1,2}(?:/|$)~',rawurldecode(explode('?',$path,2)[0]))!==1;
    }

    private static function validHeaders(array $headers): bool
    {
        foreach ($headers as $header) {
            if (!is_string($header) || strpbrk($header,"\r\n\0")!==false) return false;
        }
        return true;
    }

    public static function send(string $host,string $method,string $path,array $headers=[],?string $body=null,int $port=443,int $timeout=self::READ_TIMEOUT): array
    {
        $host=self::host($host);
        if (!in_array($port,[443,8006],true) || !self::validPath($path) || !self::validHeaders($headers)
            || !in_array($method,['POST','PUT','GET','DELETE','PATCH'],true)) throw new RuntimeException('Invalid WLS request.');
        return self::single(self::options($host,$method,$headers,$port,$timeout),$path,$body);
    }

    /** Resolve once. Every member, including serial fallback reads, uses the same verified IP. */
    private static function options(string $host,string $method,array $headers,int $port,int $timeout): array
    {
        $ips=gethostbynamel($host) ?: [];
        if (!$ips) throw new RuntimeException('WLS DNS lookup failed.');
        foreach ($ips as $ip) {
            if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)) throw new RuntimeException('WLS destination rejected.');
        }
        return [
            CURLOPT_URL=>'https://'.$host.($port===443?'':':'.$port),
            CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>$timeout,CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',
            CURLOPT_RESOLVE=>["$host:$port:".$ips[0]],CURLOPT_USERAGENT=>'WhiteLabelServices-WISECP/1.0.1',
        ];
    }

    /** Bounded, anonymous request. The release feed validates any redirect before another request. */
    public static function github(string $host,string $path,int $limit,int $timeout): array
    {
        if (!in_array($host,['api.github.com','github.com','release-assets.githubusercontent.com'],true)
            || !self::validPath($path) || $limit<1 || $limit>8388608
            || $timeout<1 || $timeout>12) throw new RuntimeException('Invalid distribution request.');
        $options=self::options($host,'GET',[],443,$timeout);
        $options[CURLOPT_URL].=$path;
        $body='';
        $options[CURLOPT_WRITEFUNCTION]=static function($ch,string $chunk) use (&$body,$limit) {
            // GitHub can include a small HTML body with the redirect, even for a tiny signature.
            if (strlen($body)+strlen($chunk)>max(8192,$limit)) return 0;
            $body.=$chunk;
            return strlen($chunk);
        };
        $ch=curl_init();
        if (!$ch || !curl_setopt_array($ch,$options) || !curl_exec($ch)) throw new RuntimeException('Download unavailable.');
        return [curl_getinfo($ch,CURLINFO_HTTP_CODE),$body,curl_getinfo($ch,CURLINFO_REDIRECT_URL)];
    }

    private static function prepare(object $ch,array $options,string $path,string &$response): void
    {
        $options[CURLOPT_URL].=$path;
        $options[CURLOPT_WRITEFUNCTION]=static function($ch,$chunk) use (&$response) {
            if (strlen($response)+strlen($chunk)>16777216) return 0;
            $response.=$chunk;
            return strlen($chunk);
        };
        if (!curl_setopt_array($ch,$options)) throw new RuntimeException('Invalid transport options.');
    }

    private static function single(array $options,string $path,?string $body=null): array
    {
        $key=$options[CURLOPT_CUSTOMREQUEST]==='GET' && $body===null ? hash('sha256',serialize($options)) : null;
        $ch=$key!==null && isset(self::$reads[$key]) ? self::$reads[$key] : curl_init();
        if (!$ch) throw new RuntimeException('Unable to start WLS request.');
        if ($key!==null) unset(self::$reads[$key]);
        $response='';
        self::prepare($ch,$options,$path,$response);
        if ($body!==null && !curl_setopt($ch,CURLOPT_POSTFIELDS,$body)) throw new RuntimeException('Invalid transport options.');
        $ok=curl_exec($ch);
        $status=curl_getinfo($ch,CURLINFO_HTTP_CODE);
        $code=curl_errno($ch);
        if ($key!==null && $ok && $status>=200 && $status<300) {
            curl_reset($ch);
            if (count(self::$reads)>=8) array_shift(self::$reads);
            self::$reads[$key]=$ch;
        }
        if (!$ok) throw new RuntimeException("WLS connection failed ($code).");
        return [$status,$response];
    }

    /** @return list<array{int,string}|Throwable> Results follow input order, not completion order. */
    public static function readBatch(string $host,array $paths,array $headers=[]): array
    {
        if (!array_is_list($paths) || count($paths)>10) throw new RuntimeException('Invalid WLS read batch.');
        $results=array_fill(0,count($paths),null);
        $pending=[];
        foreach ($paths as $i=>$path) {
            if (!is_string($path) || !str_starts_with($path,'/api/') || !self::validPath($path)) {
                $results[$i]=new RuntimeException('Invalid WLS read path.');
            } else $pending[$i]=$path;
        }
        if (!$pending) return $results;
        try {
            if (!self::validHeaders($headers)) throw new RuntimeException('Invalid WLS headers.');
            $options=self::options(self::host($host),'GET',$headers,443,self::READ_TIMEOUT);
            if (count($pending)>1 && self::canBatch()) {
                self::parallel($options,$pending,$results);
            } else {
                foreach ($pending as $i=>$path) {
                    try { $results[$i]=self::single($options,$path); }
                    catch (Throwable $error) { $results[$i]=$error; }
                }
            }
        } catch (Throwable $error) {
            // Never replay started requests after a multi-engine error.
            foreach ($pending as $i=>$path) $results[$i]??=$error;
        }
        return $results;
    }

    private static function canBatch(): bool
    {
        foreach (['init','add_handle','exec','info_read','remove_handle','select','close'] as $fn) {
            if (!function_exists('curl_multi_'.$fn)) return false;
        }
        return true;
    }

    private static function parallel(array $options,array $pending,array &$results): void
    {
        $multi=curl_multi_init();
        if (!$multi) throw new RuntimeException('Unable to start WLS batch.');
        $active=$buffers=[];
        try {
            while ($pending || $active) {
                while ($pending && count($active)<self::CONCURRENCY) {
                    $i=array_key_first($pending);
                    $path=$pending[$i];
                    unset($pending[$i]);
                    try {
                        $ch=curl_init();
                        if (!$ch) throw new RuntimeException('Unable to start WLS request.');
                        $buffers[$i]='';
                        self::prepare($ch,$options,$path,$buffers[$i]);
                        if (curl_multi_add_handle($multi,$ch)!==CURLM_OK) throw new RuntimeException('Unable to queue WLS read.');
                        $active[spl_object_id($ch)]=[$i,$ch];
                    } catch (Throwable $error) {
                        $results[$i]=$error;
                        unset($buffers[$i],$ch);
                    }
                }
                if (!$active) break;
                do {
                    $state=curl_multi_exec($multi,$running);
                } while ($state===CURLM_CALL_MULTI_PERFORM);
                if ($state!==CURLM_OK) throw new RuntimeException('WLS batch failed.');
                while ($done=curl_multi_info_read($multi)) {
                    $ch=$done['handle'];
                    $key=spl_object_id($ch);
                    [$i]=$active[$key];
                    $code=$done['result'];
                    $results[$i]=$code===CURLE_OK
                        ? [(int)curl_getinfo($ch,CURLINFO_HTTP_CODE),$buffers[$i]]
                        : new RuntimeException("WLS connection failed ($code).");
                    if (curl_multi_remove_handle($multi,$ch)!==CURLM_OK) throw new RuntimeException('WLS batch cleanup failed.');
                    unset($active[$key],$buffers[$i],$ch);
                }
                if ($active && !$running) throw new RuntimeException('Incomplete WLS batch.');
                if ($active && (!$pending || count($active)>=self::CONCURRENCY)
                    && curl_multi_select($multi,0.25)<0) usleep(10000);
            }
        } finally {
            foreach ($active as [, $ch]) curl_multi_remove_handle($multi,$ch);
            curl_multi_close($multi);
        }
    }
}
