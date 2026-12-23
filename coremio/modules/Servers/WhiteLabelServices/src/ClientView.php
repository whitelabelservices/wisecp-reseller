<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** Project provider data onto the fields customers can actually use. */
final class ClientView
{
    private const PRIVATE_WORDS='~(?:whitelabelservices|white[-_]?label|whmcs|dchost|prox[-_]?mox|host[-_]?bill|vzdump|(?<![a-z])(?:pbs|ceph|zfs|trist[0-9]+|defra[0-9]+|usnyc[0-9]+)(?![a-z])|(?:^|[^a-z])(?:wls|pve|node|cluster|storage|worker|backend|edge|gateway|hypervisor|dc|srv|host|kvm|nyc|fra|ist)(?:[-_]?[0-9]+|[-_][a-z]+[0-9]*)?(?![a-z])|(?:tr-ist|de-fra|us-nyc)-[0-9]+)~iu';

    public static function text(mixed $value,string $fallback=''): string
    {
        if (!is_scalar($value)) return $fallback;
        $v=trim(html_entity_decode((string)$value,ENT_QUOTES|ENT_HTML5,'UTF-8'));
        if (in_array($v,['Additional Storage','Extra Storage','SSD Storage','NVMe Storage','Storage'],true)) return $v;
        if ($v==='' || mb_strlen($v)>240 || preg_match(self::PRIVATE_WORDS,$v)!==0
            || preg_match('~(?:[<>@\\\\\p{C}]|://|:/|(?:^|\s)/|\bUPID:|(?:[a-z0-9-]+\.)+[a-z][a-z0-9-]*\b|(?:[0-9]+\.){3}[0-9]+|[0-9a-f]{0,4}::[0-9a-f:]{0,39}|(?:[0-9a-f]{1,4}:){4,}[0-9a-f]{1,4})~iu',$v)!==0) return $fallback;
        return $v;
    }

    /** Only attest a short customer note, never a free-form provider description. */
    public static function snapshotProof(string $name,mixed $value): string
    {
        if (!is_string($value) || trim($value)==='' || mb_strlen($value)>200 || self::text($value)!==trim($value)
            || preg_match('~(?:secret|password|token|api[_ -]?key|parola|şifre|[a-f0-9]{32,}|(?:^|\s)[a-z]+:/)~iu',$value)!==0) return '';
        return hash('sha256',$name."\0".trim($value));
    }

    public static function host(mixed $value): string
    {
        if (!is_string($value)) return '';
        $v=strtolower(rtrim(trim($value),'.'));
        return strlen($v)<=253 && str_contains($v,'.') && filter_var($v,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            && !filter_var($v,FILTER_VALIDATE_IP) && !preg_match(self::PRIVATE_WORDS,$v)
            && !preg_match('/\.(?:local|internal|lan|localhost|arpa)$/D',$v) ? $v : '';
    }

    /** Only expose the counters enabled on this WISECP service. Missing samples are not zero. */
    public static function telemetry(array $vm,array $cards,int $sampledAt): array
    {
        $counter=static function($value): ?int {
            if (!is_int($value) && !is_string($value)) return null;
            $n=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            return $n===false ? null : $n;
        };
        $traffic=isset($cards['resource_allocation']['bandwidth']) && is_array($vm['bandwidth']??null)
            ? $vm['bandwidth'] : [];
        return [
            'sampled_at'=>$sampledAt,
            'uptime'=>isset($cards['server_info']['status']) ? $counter($vm['uptime']??null) : null,
            'in_bytes'=>$counter($traffic['data_received']??null),
            'out_bytes'=>$counter($traffic['data_sent']??null),
        ];
    }

    /** Only display an FQDN that the customer or reseller supplied locally. */
    public static function identity(mixed $provided,array $known): string
    {
        $v=self::host($provided);
        return $v!=='' && in_array($v,array_map([self::class,'host'],$known),true)?$v:'';
    }

    public static function ptr(mixed $provided,array $known): string
    {
        return self::identity($provided,$known);
    }

    public static function image(mixed $name): string
    {
        if (!is_string($name)) return '';
        $name=preg_replace('/[_-]+/',' ',$name);
        // Return only recognized OS families, numeric versions and fixed variant names.
        if (!preg_match('/\b(Windows(?: Server)?|AlmaLinux|Alma Linux|Ubuntu|Debian|CentOS(?: Stream)?|Fedora|Arch Linux|Rocky(?: Linux)?|Oracle Linux|FreeBSD|OpenBSD|NetBSD|Alpine(?: Linux)?|openSUSE(?: Leap)?|SUSE|RHEL|Red Hat Enterprise Linux|CloudLinux|Kali(?: Linux)?|Gentoo|MikroTik(?: CHR)?|RouterOS|FreePBX|Pardus|NixOS|Amazon Linux|Flatcar|CoreOS)\b(?:\s*(\d{1,4}(?:\.\d{1,3}){0,2})(?![\d.]))?(?:\s+(LTS|Stream|Standard|Datacenter|Desktop|Server|Pro|Home|Core|Minimal|Enterprise|R2|Cloud|64 bit)\b)?/i',$name,$m)) return '';
        return trim(preg_replace('/\s+/',' ',$m[0]));
    }

    public static function location(mixed $name): string
    {
        if (!is_string($name)) return '';
        return match (true) {
            (bool)preg_match('/\b(?:istanbul|İstanbul|TR|Turkey|Türkiye)\b/iu',$name)=>'İstanbul',
            (bool)preg_match('/\b(?:Frankfurt|DE|Germany|Deutschland|Almanya)\b/iu',$name)=>'Frankfurt',
            (bool)preg_match('/\b(?:New York|NYC|US|USA|United States)\b/iu',$name)=>'New York',
            default=>'',
        };
    }

    public static function connection(mixed $ip,mixed $os,mixed $user): array
    {
        if (!is_string($ip) || !filter_var($ip,FILTER_VALIDATE_IP) || !is_string($os) || $os==='') return [];
        if (stripos($os,'Windows')===0) return ['RDP'=>'mstsc /v:'.(str_contains($ip,':')?'['.$ip.']':$ip)];
        if (!is_string($user) || !preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,31}$/D',$user) || self::text($user)==='') return [];
        return ['SSH'=>'ssh '.$user.'@'.$ip];
    }

    /** The server re-derives references from the authorized inventory before each write. */
    public static function reference(string $id): string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D',$id) && self::text($id)!=='' && !str_starts_with($id,'ref_')) return $id;
        return 'ref_'.substr(hash('sha256',$id),0,32);
    }

    public static function interface(mixed $id): string
    {
        return is_scalar($id) && preg_match('/^(?:net|eth|ens|enp|nic)?[0-9]{1,4}$/iD',(string)$id)?(string)$id:'';
    }

    public static function brand(array $brand,string $region=''): array
    {
        $public=array_intersect_key($brand,array_flip(['color','layout','theme','header','components']));
        foreach (['radius'=>['rounded','sharp','pill'],'density'=>['comfortable','compact']] as $key=>$choices) {
            $public[$key]=in_array($brand[$key]??null,$choices,true) ? $brand[$key] : $choices[0];
        }
        $public['title']=self::text($brand['title']??'');
        $public['banners']=[];
        $now=time();
        $region=match(self::location($region)) {'İstanbul'=>'TR','Frankfurt'=>'DE','New York'=>'US',default=>''};
        foreach ($brand['banners']??[] as $row) {
            if (!is_array($row) || !in_array($row['location']??'ALL',['ALL',$region],true)
                || (int)($row['starts']??0)>$now || (!empty($row['ends']) && (int)$row['ends']<=$now)) continue;
            $text=self::text($row['text']??'');
            if ($text!=='' && in_array($row['level']??'',['info','warning','danger','success'],true))
                $public['banners'][]=['text'=>$text,'level'=>$row['level']];
        }
        return $public;
    }
}
