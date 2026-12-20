<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use DomainException, PDO, Utility, WDB;
defined('CORE_FOLDER') or exit;

/** Edit only this module's non-secret server fields, leaving credentials and other settings untouched. */
final class AccountSettings
{
    private const SECTIONS=[
        'helpdesk'=>['support',['auto_forward_tickets','ticket_department']],
        'renewal'=>['renewals',['cancel_mode','auto_renew']],
        'billing'=>['finance',['auto_credit','credit_cap','credit_currency','order_cap']],
    ];

    public function __construct(private ApiClient $api,private Store $store) {}

    private static function allowed(string $section): bool
    {
        return isset(self::SECTIONS[$section]) && !empty(\UserManager::LoginData('admin')['id'])
            && \Admin::isPrivilege(['MODULES_SERVERS_SETTINGS'])
            && AdminGuard::allows(self::SECTIONS[$section][0],static fn($p)=>\Admin::isPrivilege([$p]));
    }

    /** Another tab may safely edit a different section while this form is open. */
    private static function digest(string $section,ApiClient $api): string
    {
        $fields=$api->fields();
        $snapshot=[];
        foreach (self::SECTIONS[$section][1] as $key) $snapshot[$key]=$fields[$key]??null;
        $secret=(string)\Config::get('crypt/user');
        AdminGuard::ensure($secret!=='');
        return hash_hmac('sha256',serialize([$api->accountKey(),$api->serverId(),$section,$snapshot]),$secret);
    }

    public function revision(string $section): string
    {
        return self::allowed($section)?self::digest($section,$this->api):'';
    }

    private static function flag(array $input,string $key): string
    {
        if (!array_key_exists($key,$input)) return '0';
        AdminGuard::ensure(in_array($input[$key],['0','1'],true));
        return $input[$key];
    }

    private function helpdesk(array $input): array
    {
        $auto=self::flag($input,'auto_forward_tickets');
        $raw=$input['ticket_department']??null;
        if (in_array($raw,['','0'],true)) {
            AdminGuard::ensure($auto==='0');
            return ['auto_forward_tickets'=>'0','ticket_department'=>''];
        }
        $id=AdminGuard::id($raw);
        $reply=$this->api->request('GET','/ticket/departments');
        AdminGuard::ensure(!PlanChange::failed($reply) && is_array($reply['departments']??null));
        $seen=[];
        foreach ($reply['departments'] as $department) {
            $number=AdminGuard::id($department['id']??null);
            AdminGuard::ensure(!isset($seen[$number]) && is_string($department['name']??null));
            $seen[$number]=trim($department['name']);
        }
        AdminGuard::ensure(($seen[$id]??'')!=='');
        return ['auto_forward_tickets'=>$auto,'ticket_department'=>(string)$id];
    }

    private static function renewal(array $input): array
    {
        $mode=$input['cancel_mode']??null;
        AdminGuard::ensure(in_array($mode,['manual','auto','disabled'],true));
        return ['cancel_mode'=>$mode,'auto_renew'=>self::flag($input,'auto_renew')];
    }

    private static function amount(mixed $value): int
    {
        AdminGuard::ensure(is_string($value) && preg_match('/^\d{1,11}(?:[.,]\d{1,2})?$/D',$value)===1);
        return AdminGuard::cents(str_replace(',','.',$value));
    }

    /** Use the same provider-and-amount locks as Billing. Never replace an existing currency pin. */
    private function billing(array $input,array &$pins): array
    {
        $auto=self::flag($input,'auto_credit');
        $credit=self::amount($input['credit_cap']??null);
        $order=self::amount($input['order_cap']??null);
        AdminGuard::ensure($auto==='0' || $credit>0);
        $balance=$this->api->request('GET','/balance');
        AdminGuard::ensure(!PlanChange::failed($balance) && is_array($balance['details']??null));
        $currency=Lifecycle::billingCurrency($balance['details']);
        if (($input['credit_currency']??null)!==$currency) throw new DomainException('account_settings_stale');
        if ($auto==='1' || $order>0) {
            $provider=$this->api->providerKey();
            if ($auto==='1') $pins["credit-limit.$provider.$credit"]=$currency;
            if ($order>0) $pins["order-limit.$provider.$order"]=$currency;
        }
        return ['auto_credit'=>$auto,'credit_currency'=>$currency,'credit_cap'=>number_format($credit/100,2,'.',''),
            'order_cap'=>number_format($order/100,2,'.','')];
    }

    /** WISECP 5.1's admin products model writes just the columns passed to update_server(). */
    private function update(string $section,string $revision,array $patch): ApiClient
    {
        $id=$this->api->serverId();
        $q=WDB::PDO()->pdo->prepare('SELECT id,type,status,name,username,fields FROM '.WDB::getPrefix().'servers WHERE id=? FOR UPDATE');
        AdminGuard::ensure($q->execute([$id]));
        $row=$q->fetch(PDO::FETCH_ASSOC);
        AdminGuard::ensure($row && (int)$row['id']===$id);
        $fresh=ApiClient::fromId($id);
        $locked=$fresh->server();
        foreach (['type','status','name','username'] as $column) {
            if (($row[$column]??null)!==($locked[$column]??null)) throw new DomainException('account_settings_stale');
        }
        if (!hash_equals(self::digest($section,$fresh),$revision)
            || ($fresh->server()['password']??null)!==($this->api->server()['password']??null))
            throw new DomainException('account_settings_stale');

        // Keep unknown objects (including empty objects), arrays and sealed fields intact.
        $raw=$row['fields']??'';
        $fields=$raw===''?new \stdClass():json_decode($raw,false,512,JSON_THROW_ON_ERROR);
        if ($fields===[]) $fields=new \stdClass();
        AdminGuard::ensure($fields instanceof \stdClass);
        // Do not rewrite malformed, stale or lossy JSON (for example an unknown large integer).
        $original=$raw===''?[]:json_decode($raw,true,512,JSON_BIGINT_AS_STRING|JSON_THROW_ON_ERROR);
        if ($original!==$locked['fields']) throw new DomainException('account_settings_stale');
        // A native unchecked checkbox is absent. WISECP considers any saved checkbox value selected.
        foreach ($patch as $key=>$value) {
            if ($value==='0' && in_array($key,['auto_credit','auto_forward_tickets','auto_renew'],true)) unset($fields->$key);
            else $fields->$key=$value;
        }
        $encoded=Utility::jencode($fields,JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
        AdminGuard::ensure(is_string($encoded));
        if (!class_exists(\WISECP\models\admin\products::class,false)) require_once MODEL_DIR.'admin'.DS.'products.php';
        $model=new \WISECP\models\admin\products();
        AdminGuard::ensure((bool)$model->update_server($id,['fields'=>$encoded]));
        $saved=ApiClient::fromId($id);
        AdminGuard::ensure($saved->accountKey()===$fresh->accountKey()
            && $saved->server()['fields']===json_decode($encoded,true,512,JSON_THROW_ON_ERROR));
        return $saved;
    }

    public function save(string $section,array $input): array
    {
        AdminGuard::ensure(self::allowed($section) && ($input['confirm']??null)==='1' && $this->api->serverId()>0);
        $revision=$input['settings_revision']??null;
        if (!is_string($revision) || !hash_equals(self::digest($section,$this->api),$revision))
            throw new DomainException('account_settings_stale');

        // Complete provider validation before acquiring database or advisory locks.
        $pins=[];
        $patch=match($section) {
            'helpdesk'=>$this->helpdesk($input),
            'renewal'=>self::renewal($input),
            'billing'=>$this->billing($input,$pins),
        };
        $claims=$pins?new Store('local-services'):null;
        $commit=fn()=>WDB::transaction(function() use ($section,$revision,$patch,$claims,$pins) {
            // Acquire the current server row before opening an InnoDB consistent-read snapshot.
            $saved=$this->update($section,$revision,$patch);
            foreach ($pins as $key=>$currency) {
                $existing=$claims->get($key);
                AdminGuard::ensure($existing===null || $existing===$currency);
                if ($existing===null) $claims->put($key,$currency);
            }
            return $saved;
        });
        foreach (array_reverse(array_keys($pins)) as $key) $commit=fn()=>$claims->locked($key,$commit);
        $this->api=$this->store->locked('account-settings',$commit);
        return ['saved'=>true];
    }
}
