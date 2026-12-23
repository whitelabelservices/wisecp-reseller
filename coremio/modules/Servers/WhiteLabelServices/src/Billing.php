<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
use RuntimeException, Throwable, Services, Invoices;
defined('CORE_FOLDER') or exit;

trait Billing
{
    private static function amount(mixed $raw): int
    {
        if (!is_numeric($raw) || !preg_match('/^\d{1,11}(?:\.\d{1,2}0*)?$/D',(string)$raw)) throw new RuntimeException('Check invoice amount.');
        return (int)round((float)$raw*100);
    }

    /** A formatted amount or a currency symbol alone cannot authorize a payment. */
    public static function billingCurrency(array $row): string
    {
        $value=$row['currency']??null;
        $codes=is_array($value)?[$value['code']??null,$value['currency_code']??null]:[is_numeric($value)?null:$value];
        $codes[]=$row['currency_code']??null;
        $currency=null;
        foreach ($codes as $code) {
            if ($code===null || $code==='') continue;
            $code=is_string($code)?strtoupper(trim($code)):'';
            if (!preg_match('/^[A-Z]{3}$/D',$code) || ($currency!==null && $code!==$currency))
                throw new RuntimeException('Verify WLS currency.');
            $currency=$code;
        }
        return $currency??throw new RuntimeException('Missing WLS currency.');
    }

    /** A limit changed while fetching a quote invalidates it. Never block replay of a recorded receipt. */
    private function confirmOrderPolicy(int $id): void
    {
        try {
            $account=ApiClient::fromId($this->api->serverId());
            $limit=static fn(ApiClient $api)=>self::amount(($api->fields()['order_cap']??'')===''?'0':$api->fields()['order_cap']);
            if ($account->accountKey()!==$this->api->accountKey() || $limit($account)!==$limit($this->api))
                throw new RuntimeException('Order account or limit changed.');
        } catch (Throwable $error) {
            $this->review("order.$id",$id,'Review the tax-inclusive WLS order quote before placing the order.');
            throw new RuntimeException('Review the current WLS order account and limit.',0,$error);
        }
    }

    /** Quote the exact configuration before any supplier order, including directly consumed credit. */
    private function checkOrderCost(int $local,array $payload,?string $catalogCurrency): ?array
    {
        if ($this->store->get("op.order.$local")) return null;
        $message='Review the tax-inclusive WLS order quote before placing the order.';
        try {
            $limit=$this->api->fields()['order_cap']??'0';
            $cap=self::amount($limit===''?'0':$limit);
            if ($cap>0) {
                $currency=ShopPricing::source($this->api);
                $key='order-limit.'.$this->api->providerKey().'.'.$cap;
                $this->claims->locked($key,function() use ($key,$currency,$catalogCurrency) {
                    $previous=$this->claims->get($key);
                    if (($previous!==null && $previous!==$currency) || ($catalogCurrency && $catalogCurrency!==$currency))
                        throw new RuntimeException('Order currency changed.');
                    if ($previous===null) $this->claims->put($key,$currency);
                });
                $factor=Catalog::portalFactor($this->api,(int)$payload['product_id'],$currency);
                $reply=$this->api->request('POST','/quote',[
                    'pay_method'=>$payload['pay_method'],'output'=>'short',
                    'items'=>[['type'=>'product']+array_diff_key($payload,['pay_method'=>true])],
                ]);
                Quote::checkProduct($reply,(int)$payload['product_id'],$payload['cycle']);
                $quote=Quote::summary($reply,$currency,$factor['rate']);
                $gross=self::amount($quote['gross_total']);
                if ($gross<1 || $gross>$cap) throw new RuntimeException('Review order cost.');
            }
            if (($this->store->get("review.order.$local")['message']??'')===$message) $this->store->delete("review.order.$local");
            return $cap>0 ? ['currency'=>$quote['currency'],'gross_total'=>$quote['gross_total']]+($factor['converted']?['converted'=>true]:[]) : null;
        } catch (Throwable $e) {
            $this->review("order.$local",$local,$message);
            throw new RuntimeException($message);
        }
    }

    private function creditLimitKey(int $cap): string
    {
        return 'credit-limit.'.$this->api->providerKey().'.'.$cap;
    }

    private function restrictedCurrency(?string $pinned): ?string
    {
        $legacy=$this->api->fields()['credit_currency']??'';
        if ($legacy==='') return $pinned;
        $legacy=self::billingCurrency(['currency_code'=>$legacy]);
        if ($pinned!==null && $pinned!==$legacy) throw new RuntimeException('Review the WLS credit limit.');
        return $legacy;
    }

    /** Finance can show the restriction without approving a new cap. */
    public function creditLimitCurrency(): ?string
    {
        $fields=$this->api->fields();
        if (empty($fields['auto_credit'])) return null;
        $cap=self::amount($fields['credit_cap']??0);
        return $cap ? $this->restrictedCurrency($this->claims->get($this->creditLimitKey($cap))) : null;
    }

    private function pinCreditCurrency(int $cap,string $currency): void
    {
        $key=$this->creditLimitKey($cap);
        $this->claims->locked($key,function() use ($key,$currency) {
            $pinned=$this->claims->get($key);
            $allowed=$this->restrictedCurrency($pinned);
            if ($allowed!==null && $allowed!==$currency) throw new RuntimeException('Review the WLS credit limit currency.');
            if ($pinned===null) $this->claims->put($key,$currency);
        });
    }

    /** The supplier subtracts wallet credit from total. Remaining is not the order price. */
    private static function verifyOrderInvoice(array $bill,array $order): void
    {
        $items=$bill['items']??null;
        $status=strtolower($bill['status']??'');
        $invoiceId=AdminGuard::id($bill['id']);
        if (!is_array($items) || !$items || !in_array($status,['paid','unpaid'],true)
            || self::billingCurrency($bill)!==$order['currency']) throw new RuntimeException('Unverified order invoice.');
        foreach ($items as $item) {
            if (!is_array($item) || !in_array(strtolower($item['type']??''),['hosting','service'],true)
                || (string)AdminGuard::id(array_key_exists('service_id',$item)?$item['service_id']:($item['item_id']??null))!==$order['remote']
                || (array_key_exists('item_id',$item) && (string)AdminGuard::id($item['item_id'])!==$order['remote'])
                || (array_key_exists('invoice_id',$item) && AdminGuard::id($item['invoice_id'])!==$invoiceId))
                throw new RuntimeException('Unmatched order invoice item.');
        }
        $net=self::amount($bill['total']??'');
        $gross=$net+self::amount(array_key_exists('credit',$bill)?$bill['credit']:0);
        // Converted non-USD quotes allow at most 5 minor units (0.05) of FX rounding difference.
        $tolerance=!empty($order['converted']) ? 5 : 0;
        if (abs($gross-self::amount($order['gross_total']))>$tolerance
            || (array_key_exists('subtotal',$bill) && $gross!==self::amount($bill['subtotal'])
                +self::amount($bill['tax']??0)+self::amount($bill['tax2']??0)))
            throw new RuntimeException('Order invoice amount changed.');
        $due=null;
        foreach (['remaining','balance'] as $field) {
            if (!array_key_exists($field,$bill)) continue;
            $amount=self::amount($bill[$field]);
            if ($amount>$net || ($due!==null && $amount!==$due)) throw new RuntimeException('Conflicting invoice balances.');
            $due=$amount;
        }
        if (($status==='paid' && $due>0) || ($status==='unpaid' && ($due??$net)===0))
            throw new RuntimeException('Unconfirmed invoice balance.');
    }

    private function invoice(string $id,?array $order=null): array
    {
        try {
            if (!ctype_digit($id) || !(int)$id) throw new RuntimeException('Invalid WLS invoice.');
            $row=$this->api->request('GET',"/invoice/$id")['invoice']??[];
            if ((string)($row['id']??'')!==$id) throw new RuntimeException('Invoice mismatch.');
            if (array_key_exists('invoice_id',$row) && (string)AdminGuard::id($row['invoice_id'])!==$id)
                throw new RuntimeException('Conflicting WLS invoice reference.');
            if ($order!==null) self::verifyOrderInvoice($row,$order);
            return $row;
        } catch (Throwable $e) {
            // Ordinary invoice reminders are cleared when paid. A price discrepancy must survive that cleanup.
            // Do not persist a permanent cost mismatch on transient HTTP/network/lock errors.
            $code=(int)$e->getCode();
            $transient=in_array($code,[401,429,500,502,503,504],true)
                || (!$e instanceof \DomainException && (str_contains($e->getMessage(),'connection failed')
                    || str_contains($e->getMessage(),'DNS lookup failed')
                    || str_contains($e->getMessage(),'operation in progress')));
            if ($order!==null && !$transient) $this->review('order.cost.'.$order['local_id'],$order['local_id'],
                'Reconcile the original WLS order quote and invoice.',$id);
            throw $e;
        }
    }

    public function payInvoice(string $id,float|string $expectedAmount,string $expectedCurrency,bool $automatic=false,
        string $remote='',?callable $approval=null,?array $order=null,int $localId=0): array
    {
        $bill=$this->invoice($id,$order);
        if (strtolower($bill['status']??'')==='paid') {
            $this->store->delete("review.invoice.$id");
            return ['paid'=>true];
        }
        $currency=self::billingCurrency($bill);
        $cents=self::amount($bill['balance']??$bill['remaining']??$bill['total']??'');
        if (strtolower($bill['status']??'')!=='unpaid' || !$cents || $cents!==self::amount($expectedAmount)
            || $currency!==$expectedCurrency ||
            (!isset($bill['balance']) && !isset($bill['remaining']) && self::amount($bill['credit']??0)!==0))
            throw new RuntimeException('Review current WLS invoice total and currency.');
        foreach (['remaining','balance'] as $field) {
            if (array_key_exists($field,$bill) && self::amount($bill[$field])!==$cents)
                throw new RuntimeException('Conflicting invoice balances.');
        }
        if ($automatic) {
            $f=$this->api->fields();
            $total=self::amount($bill['total']??'');
            $cap=self::amount($f['credit_cap']??0);
            if (!$total || $cents>$total || $total>$cap || empty($f['auto_credit'])
                || !$remote || empty($bill['items']) || !is_array($bill['items'])) throw new RuntimeException('Automatic credit requires approval.');
            foreach ($bill['items'] as $item) {
                if (!is_array($item) || (!isset($item['service_id']) && !isset($item['item_id']))
                    || !is_string($item['type']??null) || !in_array(strtolower($item['type']),['hosting','service','upgrade'],true))
                    throw new RuntimeException('Mixed or unmatched invoice.');
                foreach (['service_id'=>$remote,'item_id'=>$remote,'invoice_id'=>$id] as $field=>$expected) {
                    if (array_key_exists($field,$item) && ((!is_string($item[$field]) && !is_int($item[$field])) || (string)$item[$field]!==$expected))
                        throw new RuntimeException('Conflicting invoice line references.');
                }
            }
        }
        $balance=$this->api->request('GET','/balance')['details']??[];
        if (self::amount($balance['acc_credit']??0)<$cents || self::billingCurrency($balance)!==$currency)
            throw new RuntimeException('Verify WLS balance and currency.');
        if ($approval) $approval();
        if ($automatic) $this->pinCreditCurrency($cap,$currency);
        $this->once("credit.$id",$localId,[$currency,$cents],function() use ($id,$cents) {
            $this->api->request('POST',"/invoice/$id/credit",['amount'=>number_format($cents/100,2,'.','')]);
            return ['submitted'=>true];
        });
        if (strtolower($this->invoice($id,$order)['status']??'')!=='paid') throw new RuntimeException('WLS payment awaiting confirmation.');
        $this->store->delete("review.invoice.$id");
        return ['paid'=>true];
    }

    private function settle(int $local,string $remote,string $id,callable $approval,?array $quote=null): void
    {
        if (!$id && $quote===null) return;
        $order=$quote===null?null:['local_id'=>$local,'remote'=>$remote]+$quote;
        try {
            $bill=$this->invoice($id,$order);
            if (strtolower($bill['status']??'')==='paid') return;
            if (!empty($this->api->fields()['auto_credit'])) {
                $approveCredit=function() use ($approval) {
                    $approval();
                    $account=ApiClient::fromId($this->api->serverId());
                    if ($account->accountKey()!==$this->api->accountKey() || empty($account->fields()['auto_credit'])
                        || ($account->fields()['credit_cap']??null)!==($this->api->fields()['credit_cap']??null)
                        || ($account->fields()['credit_currency']??null)!==($this->api->fields()['credit_currency']??null))
                        throw new RuntimeException('WLS credit settings changed.');
                };
                $this->payInvoice($id,(string)($bill['balance']??$bill['remaining']??$bill['total']??''),self::billingCurrency($bill),true,$remote,$approveCredit,$order,$local);
                return;
            }
        } catch (Throwable $error) {
            if ((int)$error->getCode()===429) throw $error;
        }
        if ($order!==null && $this->store->get("review.order.cost.$local")) return;
        $creditOp=$this->claims->get('op.'.$this->api->providerKey().".credit.$id");
        if ($creditOp) {
            $this->review("credit.$id",$local,'Credit submission requires reconciliation. Do not pay manually.',$id);
            return;
        }
        $this->review("invoice.$id",$local,'Check provider invoice and pay manually.',$id);
    }

    private static function renewalInvoiceId(array $reply): string
    {
        $invoice=$reply['invoice']??[];
        if (PlanChange::failed($reply) || !is_array($invoice) || PlanChange::failed($invoice))
            throw new RuntimeException('Unconfirmed WLS renewal.');
        try {
            $flat=array_key_exists('invoice_id',$reply)?AdminGuard::id($reply['invoice_id']):null;
            $nested=array_key_exists('invoice',$reply)?AdminGuard::id($invoice['id']??null):null;
        } catch (\DomainException) {
            throw new RuntimeException('Invalid WLS renewal invoice.');
        }
        if (($flat===null && $nested===null) || ($flat!==null && $nested!==null && $flat!==$nested))
            throw new RuntimeException('Verify WLS renewal invoice.');
        return (string)($flat??$nested);
    }

    public function renew(int $local,string $target,bool $manual,callable $approval): bool
    {
        $s=$this->local($local);
        $link=$this->link($local);
        $remote=$link['service_id'];
        if ($s['status']!=='active' || !$target || strtotime($target)>strtotime($s['duedate'])) throw new RuntimeException('WLS renewal not due.');
        $key='renew.'.$local.'.'.strtotime($target);
        if (($this->store->get('op.'.$key)['status']??'')==='done') {
            $this->store->delete("review.$key");
            return true;
        }
        $term=PlanChange::cycle($s);
        $billing=new AdminBilling($this->api,$this->store);
        // Run the same checks again after fetching the invoice and balance, before spending credit.
        // The supplier may already have advanced next_due after accepting the renewal.
        $confirm=function(bool $credit=true) use ($approval,$local,$s,$target,$term,$link,$billing,$remote,$manual) {
            $currentTerm=$billing->term((int)$remote);
            $svc=$billing->remote((int)$remote);
            $approval();
            [$current,$sid]=$billing->service($local);
            if (!$billing->renewable($local,$current,$svc) || (string)$sid!==$remote
                || (int)$current['owner_id']!==(int)$s['owner_id'] || $this->link($local)!==$link
                || !AdminReport::date($current['duedate']??null) || strtotime($target)>strtotime($current['duedate']))
                throw new RuntimeException('WLS renewal authorization changed.');
            $due=AdminReport::date($svc['next_due']??null);
            $targetDate=AdminReport::date($target);
            if (!$due || !$targetDate) throw new RuntimeException('Verify WLS renewal date.');
            if (!$credit && $due>=$targetDate) return false;
            if (!$term || $currentTerm!==$term || PlanChange::cycle($current)!==$term
                || $this->store->entries("cycle.$local.",1))
                throw new RuntimeException('WLS billing period changed.');
            $account=ApiClient::fromId($this->api->serverId());
            if ($account->accountKey()!==$this->api->accountKey()
                || (!$manual && (empty($this->api->fields()['auto_renew']) || empty($account->fields()['auto_renew']))))
                throw new RuntimeException('WLS renewal policy changed.');
            return true;
        };
        try {
            if (!$confirm(false)) {
                $this->store->delete("review.$key");
                return true;
            }
        } catch (Throwable $e) {
            $this->review($key,$local,'Check the service, cancellation and paid period before WLS renewal.');
            if ((int)$e->getCode()===429) throw $e;
            return false;
        }
        $r=$this->once($key,$local,[$remote,$target,$term],function() use ($remote){
            $reply=$this->api->request('POST',"/service/$remote/renew",['id'=>(int)$remote]);
            return ['invoice'=>self::renewalInvoiceId($reply)];
        });
        $stamp=strtotime($target);
        $this->store->put("verify-renewal.$local.$stamp",['local_id'=>$local,'remote'=>$remote,'target'=>$stamp,
            'due'=>AdminReport::date($target) ?? date('Y-m-d',$stamp),'started'=>time(),'next'=>time()+120]);
        $this->settle($local,$remote,$r['invoice'],$confirm);
        $this->store->delete("review.$key");
        return true;
    }

    public function changePeriod(array $job): bool
    {
        $local=(int)$job['local_id'];
        $change=(int)$job['change'];
        $target=$job['cycle'];
        $s=$this->local($local);
        $remote=$this->link($local)['service_id'];
        $row=Services::get_updowngrade($change);
        if (!$target || !$change || PlanChange::cycle($s)!==$target || $s['status']!=='active'
            || ($row['status']??'')!=='completed' || (int)$row['owner_id']!==$local || ($row['type']??'')!=='up'
            || (int)$row['user_id']!==(int)$s['owner_id'] || (int)$row['new_pid']!==(int)$s['product_id'] || !$row['invoice_id'])
            throw new RuntimeException('Review WLS cycle change.');
        $invoice=Invoices::get((int)$row['invoice_id']);
        if (($invoice['status']??'')!=='paid' || (int)$invoice['user_id']!==(int)$s['owner_id'])
            throw new RuntimeException('Unconfirmed WISECP cycle payment.');
        $path="/service/$remote/cycle";
        $options=$this->api->request('GET',$path);
        if (($options['current']??null)===$target) return true;
        if (!isset(Catalog::TERMS[$options['current']??'']) || empty($options['cycles'][$target]))
            throw new RuntimeException('WLS cycle unavailable.');
        $args=['id'=>(int)$remote,'cycle'=>$target];
        $this->once("cycle.$change",$local,$args,function() use ($args,$path) {
            if (empty($this->api->request('POST',$path,$args)['success'])) throw new RuntimeException('Unconfirmed cycle change.');
            return ['submitted'=>true];
        });
        return ($this->api->request('GET',$path)['current']??null)===$target;
    }

    public function paidResource(array $job): array
    {
        $local=AdminGuard::id($job['local_id']);
        $invoice=AdminGuard::id($job['invoice']);
        $line=Invoices::get_item(AdminGuard::id($job['item']));
        $bill=Invoices::get($invoice);
        $service=$this->local($local);
        $link=$this->link($local);
        $config=$service['options']['config'] ?? [];
        $info=$service['options']['creation_info'] ?? [];
        $cycle=PlanChange::cycle($service);
        $pool=($link['pool'] ?? false)===true;
        AdminGuard::ensure($cycle && ($service['status'] ?? '')==='active' && (int)($service['id'] ?? 0)===$local
            && ($link['local_id'] ?? null)===$local && ($config['wls_ready'] ?? false)===true && empty($info['wls_review'])
            && $pool===($link['vm_id']==='') && $pool===(($config['wls_pool'] ?? false)===true)
            && (int)($service['invoice_id'] ?? 0)!==$invoice && ($bill['status'] ?? '')==='paid'
            && AdminGuard::id($bill['user_id'] ?? null)===(int)$service['owner_id']
            && (int)($line['owner_id'] ?? 0)===$invoice && (int)($line['id'] ?? 0)===$job['item']
            && (int)($line['user_pid'] ?? 0)===$local);
        $options=$line['options'] ?? [];
        if (is_string($options)) $options=json_decode($options,true,512,JSON_THROW_ON_ERROR);
        $event=$options['event'] ?? '';
        $data=$options['event_data'] ?? [];
        AdminGuard::ensure(in_array($event,['AddonOrder','AddonUpgrade'],true) && AdminGuard::id($data['service_id'] ?? null)===$local);
        $record=AdminGuard::id($data[$event==='AddonOrder'?'addon_id':'addon_record_id'] ?? null);
        $addons=Services::addons($local);
        $addon=array_column($addons,null,'id')[$record] ?? [];
        $native=AdminGuard::id($addon['addon_id'] ?? null);
        AdminGuard::ensure((int)($addon['owner_id'] ?? 0)===$local && in_array($addon['status'] ?? '',['active','inprocess'],true)
            && !Services::addon_ids_with_cancellation([$record]) && PlanChange::cycle($addon)===$cycle
            && AdminGuard::id($data['option_id'] ?? null)===(int)$addon['option_id']
            && AdminGuard::id($data['option_quantity'] ?? null)===(int)$addon['option_quantity']
            && ($event==='AddonOrder' ? (int)($addon['invoice_id'] ?? 0)===$invoice
                : (AdminGuard::id($data['addon_id'] ?? null)===$native && PlanChange::cycle($data)===$cycle)));
        $active=array_filter($addons,static fn($a)=>(int)($a['addon_id'] ?? 0)===$native && $a['status']!=='cancelled');
        $matches=array_filter($info['wls_forms'] ?? [],static fn($field)=>($field['kind'] ?? '')==='addon' && ($field['local_id'] ?? null)===$native);
        AdminGuard::ensure(count($active)===1 && count($matches)===1);
        $field=reset($matches);
        return ['remote'=>(string)AdminGuard::id($link['service_id']),'package'=>AdminGuard::id($info['wls_product_id'] ?? null),
            'field'=>AdminGuard::id(array_key_first($matches)),'type'=>$field['type'],'cycle'=>$cycle,'owner'=>(int)$service['owner_id'],
            'value'=>CatalogForms::resourceValue($field,$addon,$cycle)];
    }

    private static function upgradeReceipt(array $reply,string $remote): array
    {
        if (PlanChange::failed($reply) || (string)($reply['service_id'] ?? $remote)!==$remote)
            throw new RuntimeException('Upgrade result requires review.');
        if (isset($reply['invoice_id']) || isset($reply['invoice'])) return ['invoice'=>self::renewalInvoiceId($reply)];
        if (($reply['success'] ?? false)!==true && empty($reply['info'])) throw new RuntimeException('Unconfirmed upgrade.');
        return ['invoice'=>''];
    }

    public function upgradeResource(array $job): bool
    {
        $target=$this->paidResource($job);
        $local=$job['local_id'];
        $remote=$target['remote'];
        $key='resource.'.$job['item'];
        $path="/service/$remote/upgrade";
        $service=$this->api->request('GET',"/service/$remote")['service'] ?? [];
        AdminGuard::ensure((string)($service['id'] ?? '')===$remote && strtolower($service['status'] ?? '')==='active'
            && (string)($service['product_id'] ?? $service['package_id'] ?? '')===(string)$target['package']);
        $resources=PlanChange::resourceDelta($this->api->request('GET',$path),$target);
        $confirm=function() use ($job,$target) {
            if ($this->paidResource($job)!==$target) throw new RuntimeException('Paid resource changed.');
        };
        $confirm();
        if (!$resources) return true;
        $args=['id'=>(int)$remote,'resources'=>$resources];
        if (!$this->store->get("op.$key")) {
            $estimate=$this->api->request('POST',$path,$args+['send'=>false]);
            if (!PlanChange::validEstimate($estimate,$remote,$target['package'],$resources))
                throw new RuntimeException('Verify provider resource estimate.');
            $confirm();
        }
        $receipt=$this->once($key,$local,$args,function() use ($path,$args,$remote) {
            return self::upgradeReceipt($this->api->request('POST',$path,$args+['send'=>true]),$remote);
        });
        $this->settle($local,$remote,$receipt['invoice'],$confirm);
        $applied=PlanChange::resourceDelta($this->api->request('GET',$path),$target)===[];
        $confirm();
        return $applied;
    }

    public function upgrade(int $id,array $new): bool
    {
        $s=$this->local($id);
        $remote=$this->link($id)['service_id'];
        $pkg=(int)($new['module_data']['wls_product_id']??0);
        if (!$pkg || $s['status']!=='active' || ($new['module']??'')!=='WhiteLabelServices'
            || !empty($new['module_data']['wls_review']) || !empty($s['options']['config']['wls_pool'])
            || CloudPool::matches($new['module_data'] ?? []) || (int)($new['options']['server_id']??0)!==$this->api->serverId())
            throw new RuntimeException('Unsupported WLS plan change.');
        $q=\WDB::PDO()->pdo->prepare('SELECT id,invoice_id,user_id,type FROM '.\WDB::getPrefix()."users_products_updowngrades WHERE owner_id=? AND new_pid=? AND old_pid=? AND status IN ('waiting','inprocess','pending') ORDER BY id DESC LIMIT 2");
        $q->execute([$id,$new['id'],$s['product_id']]);
        $changes=$q->fetchAll(\PDO::FETCH_ASSOC);
        $invoice=!empty($changes[0]['invoice_id'])?Invoices::get((int)$changes[0]['invoice_id']):[];
        if (count($changes)!==1 || $changes[0]['type']!=='up' || (int)$changes[0]['user_id']!==(int)$s['owner_id']
            || ($invoice['status']??'')!=='paid' || (int)$invoice['user_id']!==(int)$s['owner_id'])
            throw new RuntimeException('Confirm a single paid package change.');
        $change=(int)$changes[0]['id'];
        $svc=$this->api->request('GET',"/service/$remote")['service']??[];
        if ((string)($svc['id']??'')!==$remote) throw new RuntimeException('Check WLS service.');
        if ((int)($svc['product_id']??$svc['package_id']??0)===$pkg) {
            $this->store->delete("upgrade.$change");
            return true;
        }
        $key="upgrade.$change";
        if (!$this->store->get("op.$key") && !PlanChange::offered($this->api->request('GET',"/service/$remote/upgrade"),$pkg))
            throw new RuntimeException('The WLS package is unavailable.');
        $args=['id'=>(int)$remote,'package'=>$pkg];
        $path="/service/$remote/upgrade";
        $approval=function() use ($changes,$change,$id,$s,$remote,$new){
            $row=Services::get_updowngrade($change);
            $bill=Invoices::get((int)$changes[0]['invoice_id']);
            $current=$this->local($id);
            if (!in_array($row['status']??'', ['waiting','pending','inprocess'],true)
                || ($row['type'] ?? '')!=='up' || (int)($row['new_pid'] ?? 0)!==(int)$new['id']
                || (int)$row['owner_id']!==$id || (int)$row['invoice_id']!==(int)$changes[0]['invoice_id']
                || ($bill['status']??'')!=='paid' || (int)$bill['user_id']!==(int)$s['owner_id']
                || (int)$current['owner_id']!==(int)$s['owner_id'] || (int)$row['user_id']!==(int)$s['owner_id']
                || (int)$current['product_id']!==(int)$s['product_id'] || $current['status']!=='active' || $this->link($id)['service_id']!==$remote)
                throw new RuntimeException('WISECP upgrade payment changed.');
        };
        if (!$this->store->get("op.$key")) {
            $quote=$this->api->request('POST',$path,$args+['send'=>false]);
            if (!PlanChange::validEstimate($quote,$remote,$pkg)) {
                $this->review($key,$id,'Verify provider quote before upgrading.');
                throw new RuntimeException('Unconfirmed WLS upgrade quote.');
            }
            $approval();
        }
        $r=$this->once($key,$id,$args,function() use ($args,$path,$remote) {
            return self::upgradeReceipt($this->api->request('POST',$path,$args+['send'=>true]),$remote);
        });
        $this->settle($id,$remote,$r['invoice'],$approval);
        $this->store->put($key,['local_id'=>$id,'package'=>$pkg,'change'=>$change,'remote'=>$remote,'started'=>time()]);
        throw new RuntimeException('Waiting for WLS package confirmation.');
    }
}
