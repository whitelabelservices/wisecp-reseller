<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers;
use WISECP\Modules\Servers\WhiteLabelServices\{ApiClient,Automation,AdminReport,Lifecycle,Tools};
use RuntimeException;
defined('CORE_FOLDER') or exit;
require_once __DIR__.'/bootstrap.php';

class WhiteLabelServices extends \ServerModule
{
    use Tools;
    protected ?ApiClient $api=null;
    public string $entity_id_name='wls_service_id';

    protected function define_server_info(array $server=[]): void
    {
        $this->api=new ApiClient($server);
        $this->wlsView=null;
    }

    public function test_connect(): bool|array
    {
        try {if ($this->api?->verify()) return true;}
        catch (RuntimeException $e) {
            if ($e->getMessage()===ApiClient::WRONG_LOGIN) throw new RuntimeException($this->lang['wrong_login']??$this->lang['unavailable'],401);
        } catch (\Throwable) {}
        throw new RuntimeException($this->lang['unavailable']);
    }

    public function product_configuration(array $data=[]): array
    {
        $out=[];
        foreach (['wls_product_id'=>'','wls_promo_code'=>'','wls_snapshot_limit'=>0,
            'wls_backup_limit'=>0,'wls_disabled_tools'=>''] as $field=>$default) {
            $out[$field]=['name'=>$this->lang[$field]??$field,'type'=>'text','value'=>$data[$field]??$default];
        }
        return $out;
    }

    public function save_product_configuration(array &$values): void
    {
        $current=$this->product['module_data']??[];
        foreach (['wls_forms','wls_review','wls_source_currency'] as $key) {
            unset($values[$key]);
            if (isset($current[$key])) $values[$key]=$current[$key];
        }
        foreach (['wls_product_id','wls_backup_limit','wls_snapshot_limit'] as $key) {
            $num=(string)($values[$key]??'0');
            if (!ctype_digit($num) || (int)$num>2147483647 || (!(int)$num && !str_ends_with($key,'_limit')))
                throw new RuntimeException($this->lang['invalid']);
        }
        if (!empty($current['wls_forms']) && (string)$current['wls_product_id']!==(string)$values['wls_product_id'])
            throw new RuntimeException($this->lang['invalid']);
    }

    public function service_configuration(): array {return [];}
    public function save_service_configuration(array &$values): void
    {
        foreach (['wls_service_id','wls_vm_id','wls_account','wls_pool','wls_ready'] as $field) {
            if (isset($values[$field]) && $values[$field]!==($this->options['config'][$field]??null)) throw new RuntimeException($this->lang['readonly']);
            if (isset($this->options['config'][$field])) $values[$field]=$this->options['config'][$field];
        }
    }

    private function lifecycle(): Lifecycle
    {
        if (!$this->api || !$this->api->serverId() || ($this->server['status']??'active')!=='active') throw new RuntimeException($this->lang['unavailable']);
        return new Lifecycle($this->api);
    }

    public function create(): array|bool
    {
        $service=$this->service;
        $service['options']=$this->options;
        $service['requirements']=\Services::requirements($service['id'])?:[];
        $service['addons']=\Services::addons($service['id'])?:[];
        foreach (['requirement_params','addon_params','addon_params_by_id'] as $key) $service[$key]=$this->$key;
        return $this->lifecycle()->create($service,$this->product);
    }
    public function suspend(): bool {return $this->lifecycle()->power((int)$this->service['id'],false);}
    public function unsuspend(): bool {return $this->lifecycle()->power((int)$this->service['id'],true);}
    public function cancel(): bool {return $this->lifecycle()->cancelLocal((int)$this->service['id']);}
    public function terminate(): bool {return $this->lifecycle()->terminate((int)$this->service['id']);}
    public function upgrade(array $new_product=[]): bool {return $this->lifecycle()->upgrade((int)$this->service['id'],$new_product);}
    public function downgrade(array $new_product=[]): bool {throw new RuntimeException($this->lang['downgrade']);}
    public function renew(): bool {return (new Automation($this->api))->manualRenew((int)$this->service['id'],(int)strtotime($this->service['duedate']));}

    public function list(bool $rCount=false,array $filters=[],array $orders=[],int $start=0,int $end=-1): int|array
    {
        $out=[];
        $word=trim($filters['word']??'');
        $inventory=AdminReport::pages(fn($page)=>$this->api->request('GET','/service',['page'=>$page]),'services');
        foreach ($inventory as $id=>$row) {
            if (!in_array(strtolower($row['status']??''),['active','suspended'],true)) continue;
            $out[$id]=['ip'=>(string)($row['ip']??''),'hostname'=>(string)($row['domain']??''),'config.wls_service_id'=>(string)$id];
        }
        if ($word!=='') $out=array_filter($out,fn($row)=>stripos(implode(' ',$row),$word)!==false);
        return $rCount?count($out):array_slice(array_values($out),max(0,$start),$end>0?$end:null);
    }
}
