<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;

defined('CORE_FOLDER') or exit;
require_once __DIR__.'/bootstrap.php';

final class AdminArea extends \ModuleAdminArea
{
    public static function manifest(): array
    {
        return ['title'=>'WhiteLabelServices','privileges'=>['PRODUCTS_OPERATION'],
            'menu'=>['path'=>['PRODUCTS','GROUP_HOSTING_SERVER'],'name'=>'WhiteLabelServices']];
    }

    public function available(): bool
    {
        return (bool)\Products::has_active_server('WhiteLabelServices');
    }

    private function allowed(string $tab): bool
    {
        return !empty(\UserManager::LoginData('admin')['id'])
            && AdminGuard::allows($tab,fn($key)=>\Admin::isPrivilege([$key]));
    }

    private function language(): string
    {
        $language=$_GET['wls_lang'] ?? \Language::selected();
        return $language==='tr' ? 'tr' : 'en';
    }

    private function labels(): array
    {
        $base=__DIR__.'/lang/admin/';
        $locale=$this->language();
        $labels=(require $base.$locale.'.php') + (require $base.'en.php');
        foreach (['operations','release','fleet'] as $section) {
            $path=__DIR__.'/lang/'.$section.'/'.$locale.'.php';
            if (is_file($path)) $labels+=require $path;
        }
        $tools=require __DIR__.'/lang/tools/'.$locale.'.php';
        $labels+=array_intersect_key($tools,array_flip(array_merge(AdminActions::TOOLS,['running','stopped','suspended'])));
        $labels['cloud-pool']=$labels['pool'];
        return $labels;
    }

    public function page_home(array $params): array
    {
        $labels=$this->labels();
        $tab=$_GET['tab'] ?? 'overview';
        if (!is_string($tab) || !$this->allowed($tab)) return ['content'=>$labels['denied']];
        $stmt=\WDB::select('id')->from('servers')->where('type','=','WhiteLabelServices','&&')->where('status','=','active');
        $servers=[];
        foreach (($stmt->build() ? $stmt->fetch_assoc() : []) ?: [] as $row) {
            $id=(int)$row['id'];
            if ($id>0) $servers[$id]=$labels['account'].' #'.$id;
        }
        $selected=$_GET['server'] ?? array_key_first($servers);
        if ((!is_string($selected) && !is_int($selected)) || !isset($servers[$selected])) return ['content'=>$labels['denied']];
        $server=(int)$selected;
        $canRelease=$tab==='updates' && AdminGuard::root();
        $data=null;
        $staffPortal=null;
        try {
            Store::install();
            $api=ApiClient::fromId($server);
            $store=new Store($api->accountKey());
            $token=\Validation::get_csrf_token('wls.'.$server.'.'.$api->accountKey(),false);
            if ($tab==='reseller' && session_status()===PHP_SESSION_ACTIVE) session_write_close();
            $data=(new AdminData($api,$store))->read($tab,$_GET);
            // Only staff with server settings rights may open an existing provider browser session.
            // Never include the API session, username or service identifiers in a URL.
            if ($tab==='system' && \Admin::isPrivilege(['MODULES_SERVERS_SETTINGS'])) {
                try { $staffPortal='https://'.Http::host((string)($api->server()['name']??'')).'/clientarea/'; }
                catch (\Throwable) { $staffPortal=null; }
            }
        } catch (\Throwable $error) {
            $data=null;
            if ($tab==='services' && $error instanceof \DomainException && $error->getMessage()==='services_limit')
                $labels['error']=$labels['services_limit'];
        }
        $url=$this->link();
        $language=$this->language();
        $version=(require __DIR__.'/config.php')['version'];
        $assets=htmlspecialchars($this->module_url().'assets/',ENT_QUOTES);
        // The host may cache each page asset independently across upgrades and rollbacks.
        $asset=static fn(string $file)=>$assets.$file.'?v='.rawurlencode($version).'.'
            .substr(hash_file('sha256',__DIR__.'/assets/'.$file),0,12);
        ob_start();
        try {
            require __DIR__.'/pages/admin/home.php';
            $content=ob_get_clean();
        } catch (\Throwable) {
            ob_end_clean();
            $content=$labels['error'];
        }
        $scripts='<script src="'.$asset('toast.js').'" defer></script><script src="'.$asset('admin.js').'" defer></script>';
        $scripts.='<script src="'.$asset('navigation.js').'" defer></script>';
        if ($tab==='catalog') $scripts.='<script src="'.$asset('catalog.js').'" defer></script>';
        if ($tab==='finance') $scripts.='<script src="'.$asset('report.js').'" defer></script>';
        $styles='';
        $sheets=['inter','admin','console'];
        if ($tab==='catalog') $sheets[]='catalog';
        if ($tab==='firewall') {
            $sheets[]='firewall';
            $scripts.='<script src="'.$asset('firewall.js').'" defer></script>';
        }
        if (in_array($tab,['finance','support'],true)) {
            $sheets[]='desk';
            $scripts.='<script src="'.$asset('desk.js').'" defer></script>';
        }
        if (in_array($tab,['services','renewals','upgrades'],true)) $sheets[]='fleet';
        if ($tab==='services') {
            $sheets[]='import';
            $scripts.='<script src="'.$asset('fleet.js').'" defer></script><script src="'.$asset('import.js').'" defer></script>';
        }
        $sheets[]='clarity';
        if (in_array($tab,['support','renewals','finance'],true)) {
            $sheets[]='preferences';
            $scripts.='<script src="'.$asset('preferences.js').'" defer></script>';
        }
        if (in_array($tab,['brand','alerts'],true)) $sheets[]='studio';
        $sheets[]='toast';
        foreach ($sheets as $sheet) $styles.='<link rel="stylesheet" href="'.$asset($sheet.'.css').'">';
        return ['content'=>$content,'page_styles'=>$styles,
            'page_scripts'=>$scripts];
    }

    public function op_manage(\Operation $operation): bool
    {
        $operation->demo();
        try {
            $action=\Filter::init('POST/action','route');
            AdminGuard::ensure(($_SERVER['REQUEST_METHOD'] ?? '')==='POST' && $this->allowed(AdminActions::tab($action)));
            $id=AdminGuard::id($_POST['server'] ?? null);
            $api=ApiClient::fromId($id);
            $scope=$api->accountKey();
            $valid=\Validation::verify_csrf_token($_POST['token'] ?? '','wls.'.$id.'.'.$scope);
            AdminGuard::context($_SERVER['REQUEST_METHOD'],$valid,$scope,$_POST["scope"] ?? "",$api->serverId(),$id);
            // Do not hold the WISECP session lock while a background view waits on supplier data.
            if (in_array($action,['overview-activity','finance-forecast','service-identity','customer-lookup','import-match','release-check','reseller-refresh','reseller-apply'],true)
                && session_status()===PHP_SESSION_ACTIVE) session_write_close();
            $store=new Store($scope);
            try {
                $result=(new AdminActions($api,$store))->run($action,$_POST);
            } catch (\Throwable $error) {
                $transient=$error instanceof \DomainException && in_array($error->getMessage(),['busy','internal_error','unauthorized','invalid_token'],true);
                $historyStatus=($error instanceof \DomainException && !$transient) ? 'rejected' : 'unconfirmed';
                if ($action!=='reseller-refresh') AdminHistory::record($store,$action,$_POST,$historyStatus);
                throw $error;
            }
            $failed=$action==='test' && in_array('failed',$result['deliveries'] ?? [],true);
            if ($action!=='reseller-refresh') AdminHistory::record($store,$action,$_POST,$failed?'unconfirmed':'success',$result);
            $response=['status'=>'successful','result'=>$result];
        } catch (\Throwable $error) {
            $code=($error instanceof \DomainException && in_array($error->getMessage(),array_merge(['account_settings_stale','service_identity','service_busy','analytics_limit','release_invalid','release_unavailable','renew_changed','fleet_source','fleet_product_match','fleet_due','fleet_cycle','fleet_local','fleet_duplicate','fleet_changed','fleet_vm','fleet_price','fleet_catalog_missing',
                'fleet_unbind_error','fleet_cancel_error','fleet_busy','fleet_disabled','fleet_unsafe','fleet_unconfirmed','reseller_error'],ApiClient::RESELLER_ERRORS),true))
                ? $error->getMessage() : match (isset($store)?$action:'') {
                    'product-publish'=>'publish_error',
                    'reseller-apply','reseller-refresh'=>'reseller_error',
                    'settings-helpdesk','settings-renewal','settings-billing'=>'account_settings_error',
                    'change-check'=>'change_error','quote'=>'quote_error',
                    'bind','bind-preview'=>'bind_error','brand'=>'brand_error','deposit','pay','renew'=>$error instanceof \DomainException ? 'finance_rejected' : 'receipt_pending',
                    'create','rename','delete','addrule','delrule','attach','detach','reapply','protect'=>'firewall_error',default=>'error',
                };
            $response=['status'=>'error','code'=>$code,'message'=>$this->labels()[$code] ?? $this->labels()['error']];
        }
        return $operation->output($response);
    }
}
