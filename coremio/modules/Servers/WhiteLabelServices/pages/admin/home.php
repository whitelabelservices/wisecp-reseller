<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$e=static fn($s)=>htmlspecialchars(is_scalar($s)?(string)$s:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$t=static fn($key)=>$e($labels[$key] ?? ucfirst(str_replace('_',' ',$key)));
$href=static fn(array $params)=>$e(\LinkGenerator::wQS($url,$params+['server'=>$server,'tab'=>$tab,'wls_lang'=>$language]));
$select=static function ($key,$items,$value='') use ($e,$t) {
    echo '<label>'.$t($key).'<select name="'.$e($key).'">';
    foreach ($items as $id=>$text) echo '<option value="'.$e($id).'"'.((string)$id===(string)$value?' selected':'').'>'.$e($text).'</option>';
    echo '</select></label>';
};
$field=static function ($key,$v='',$type='text',$required=true) use ($e,$t) {
    echo '<label>'.$t($key).'<input name="'.$e($key).'" type="'.$type.'" value="'.$e($v).'"'
        .($type==='password'?' autocomplete="new-password"':'').($required?' required':'').'></label>';
};
$check=static function ($key,$value='1',$checked=false,$text=null) use ($e,$t) {
    echo '<label class="wa-check"><input type="checkbox" name="'.$e($key).'" value="'.$e($value).'"'
        .($checked?' checked':'').'>'.($text===null?$t($key):$e($text)).'</label>';
};
$start=static function ($values=[],$class='') use ($e) {
    echo '<form method="post" class="wa-form '.$e($class).'">';
    foreach ($values as $k=>$v) echo '<input type="hidden" name="'.$e($k).'" value="'.$e($v).'">';
};
$end=static function ($buttons) use ($t) {
    foreach ((array)$buttons as $key) echo '<button class="wls-btn wls-btn-primary" type="submit" value="'.$key.'">'.$t(in_array($key,['alerts','brand'],true)?'save':$key).'</button>';
    echo '<output aria-live="polite"></output></form>';
};
$cards=static function ($items,array $totals=[]) use ($e,$t,$labels) {
    echo '<dl class="wa-cards">';
    foreach ($items as $key=>$v) {
        if (is_bool($v)) $v=$v?'yes':'no';
        $toggle=isset($totals[$key]) ? ' data-open-count="'.(int)$v.'" data-all-count="'.(int)$totals[$key].'"' : '';
        echo '<div><dt>'.$t($key).'</dt><dd'.$toggle.'>'.$e($labels[$v] ?? $v ?? '—').'</dd></div>';
    }
    echo '</dl>';
};
$statusLabel=static function ($value) use ($e,$labels) {
    if (!is_scalar($value) || $value==='') return '—';
    $key=strtolower((string)$value);
    return $e($labels['status_'.$key] ?? $labels[$key] ?? ClientView::text($value,'—'));
};
$record=static fn(string $resource,int $id,array $query=[])=>$e(\LinkGenerator::admin($resource.'-1',['detail'],'',['id'=>$id]+$query));
$settingsUrl=\Admin::isPrivilege(['MODULES_SERVERS_SETTINGS'])
    ? $e(\LinkGenerator::admin('products-2',['servers','edit'],'',['id'=>$server])).'#serverFieldsContainer' : '';
$prefsArea=['support'=>'helpdesk','finance'=>'billing','renewals'=>'renewal'][$tab]??'';
$prefsRevision='';
if ($prefsArea && $settingsUrl && isset($api,$store,$data)) {
    try { $prefsRevision=(new AccountSettings($api,$store))->revision($prefsArea); }
    catch (\Throwable) { $prefsRevision=''; }
}
$productUrl=static fn(int $id)=>$e(\LinkGenerator::admin('products',['edit'],'',['id'=>$id]));
// Format only the text presented to staff. Form fields and calculations use their original numbers.
$amountText=static fn($value)=>number_format((float)$value,2,$language==='tr'?',':'.',$language==='tr'?'.':',');
$table=static function ($rows,$cols,$mark=false) use ($e,$t,$labels,$statusLabel,$amountText,$language,$tab) {
    if (!$rows) { echo '<p>'.$t($rows===null?'unknown':'empty').'</p>'; return; }
    echo '<div class="wa-scroll" tabindex="0" role="region" aria-label="'.$t($cols[0]).'"><table class="pricing-table wa-responsive"><thead><tr>';
    if ($mark) echo '<th></th>';
    foreach ($cols as $key) echo '<th scope="col">'.$t($key).'</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        if ($mark) echo '<td>'.(in_array($row['state'],['ok','difference'],true)?'<input aria-label="#'.$e($row['local_id']).'" type="checkbox" name="ids[]" value="'.$e($row['local_id']).'">':'').'</td>';
        foreach ($cols as $key) {
            $v=$row[$key] ?? null;
            $route=['customer'=>'users','local_id'=>'services','local_invoice'=>'invoices','ticket'=>'tickets'][$key] ?? '';
            $text=$e(is_bool($v)?$labels[$v?'yes':'no']:($v===null || $v===''?'—':$v));
            if ($language==='tr' && in_array($key,['date','time'],true) && is_string($v)
                && preg_match('/^(\d{4})-(\d{2})-(\d{2})( \d{2}:\d{2}(?::\d{2})?)?$/D',$v,$parts)) {
                $text=$e($parts[3].'.'.$parts[2].'.'.$parts[1].($parts[4] ?? ''));
            }
            if ($tab==='finance' && $language==='tr' && is_numeric($v) && in_array($key,['total','mrr','cost','profit','commission'],true)) {
                $text=$amountText($v);
            }
            if (in_array($key,['state','status','action','local_status','power','tool','command'],true)) $text=$statusLabel($v);
            if ($route && (int)$v>0) $text='<a href="'.$e(\LinkGenerator::admin($route.'-1',['detail'],'',['id'=>(int)$v])).'">#'.$text.'</a>';
            if ($key==='profit' && is_numeric($v) && (float)$v<0) $text='<strong class="wa-error">'.$t('monthly_loss').' · '.$text.'</strong>';
            echo '<td data-label="'.$t($key).'">'.$text.'</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
};
require __DIR__.'/icons.php';
$sections=['nav_home'=>['overview','finance'],'nav_manage'=>['catalog','services','firewall'],
    'nav_ops'=>['renewals','upgrades','support','reseller'],'nav_settings'=>['brand','alerts','system','updates']];
$subpage=array_intersect_key($_GET,array_flip(['category','group','invoice','ticket_number','news_id','unread','renew_page','change_page','change_q','change_state']));
$subpage=array_filter($subpage,'is_scalar');
$ui=static fn(string $tr,string $en):string=>$e($language==='tr'?$tr:$en);
$sectionLabel=static fn(string $key):string=>$t($key==='catalog'?'catalog_short':$key);
?>
<section id="wls-admin" data-wls-tab="<?=$e($tab)?>" lang="<?=$language?>" data-url="<?=$e($url)?>" data-server="<?=$server?>" data-token="<?=$e($token ?? '')?>"
    data-scope="<?=$e(isset($api) ? $api->accountKey() : '')?>" data-labels="<?=$e(json_encode($labels,JSON_UNESCAPED_UNICODE))?>">
    <div class="wls-overlay" data-close-menu></div>
    <aside class="wls-sidebar" id="wa-sidebar">
        <div class="wls-sidebar-header">
            <a class="wls-logo" href="<?=$href(['tab'=>'overview'])?>">
                <svg class="wa-emblem" width="38" height="38" viewBox="0 0 40 40" aria-hidden="true">
                    <defs><linearGradient id="wa-ink" x2=".9" y2="1"><stop stop-color="#a5a0ff"/><stop offset=".55" stop-color="#7065ff"/><stop offset="1" stop-color="#4b39e0"/></linearGradient></defs>
                    <rect width="40" height="40" rx="12" fill="url(#wa-ink)"/>
                    <path fill="#fff" d="M7 14 20 7l13 7-13 7z"/>
                    <path fill="#fff" opacity=".82" d="m7 18 13 7 13-7v4l-13 7-13-7z"/>
                    <path fill="#fff" opacity=".54" d="m7 25 13 7 13-7v3l-13 7-13-7z"/>
                </svg>
                <span class="wls-logo-text"><span class="wls-logo-title">WLS Panel</span>
                    <span class="wls-logo-sub"><?=$t('panel')?> v<?=$e($version)?></span></span>
            </a>
            <button type="button" class="wls-sidebar-close" data-close-menu aria-label="<?=$t('close')?>"><?=$icon('close')?></button>
        </div>
        <nav class="wls-sidebar-nav-wrap" aria-label="<?=$t('panel')?>">
            <?php foreach ($sections as $title=>$keys):
                $keys=array_filter($keys,fn($key)=>$this->allowed($key));
                if (!$keys) continue; ?>
                <div><div class="wls-nav-group-label"><?=$t($title)?></div>
                <ul class="wls-nav">
                    <?php foreach ($keys as $key): ?>
                    <li><a title="<?=$sectionLabel($key)?>" href="<?=$href(['tab'=>$key])?>" <?=$tab===$key?'class="active" aria-current="page"':''?>>
                        <span class="wls-nav-left"><?=$icon($key)?><span><?=$sectionLabel($key)?></span></span>
                        <?php if ($tab===$key): ?><?=$icon('next')?><?php endif ?>
                    </a></li>
                    <?php endforeach ?>
                </ul></div>
            <?php endforeach ?>
        </nav>
        <div class="wls-sidebar-footer">
            <div class="wls-lang-bar"><span class="wls-lang-bar-label"><?=$t('language')?></span>
            <div class="wls-lang-pills">
                <?php foreach (['tr','en'] as $locale): ?>
                <a lang="<?=$locale?>" class="<?=$language===$locale?'active':''?>" href="<?=$href(['wls_lang'=>$locale]+$subpage)?>"><?=strtoupper($locale)?></a>
                <?php endforeach ?>
            </div></div>
            <a class="wls-back-link" title="<?=$t('go_back')?>" href="<?=$e(\LinkGenerator::admin('dashboard'))?>"><?=$icon('back')?><span><?=$t('go_back')?></span></a>
        </div>
    </aside>
    <div class="wls-topbar">
        <div class="wls-topbar-left">
            <button type="button" class="wa-rail" data-rail aria-expanded="true" aria-controls="wa-sidebar" aria-label="<?=$ui('Kenar menüsünü daralt veya genişlet','Collapse or expand navigation')?>" title="<?=$t('menu')?>"><?=$icon('rail')?></button>
            <button type="button" class="wls-mobile-toggle" data-menu aria-controls="wa-sidebar" aria-expanded="false" aria-label="<?=$t('menu')?>"><?=$icon('menu')?></button>
            <button type="button" class="wls-cmd-trigger" aria-label="<?=$t('jump')?>" data-jump>
                <?=$icon('search')?><span class="wls-cmd-text"><?=$t('jump')?></span><kbd>Ctrl K</kbd>
            </button>
        </div>
        <div class="wls-topbar-right">
            <button type="button" class="wls-topbar-pill" data-theme-switch aria-label="<?=$t('theme_light')?>">
                <?=$icon('sun'),$icon('moon')?><span><?=$t('theme_light')?></span>
            </button>
            <?php if ($this->allowed('support') && $this->allowed('alerts')):
                $unread=$tab==='support'?(int)($data['notification_count']??0):0; ?>
                <a class="wa-bell" href="<?=$href(['tab'=>'support'])?>#wd-notifications" aria-label="<?=$ui('Bildirim merkezini aç','Open notification centre')?><?=$unread?' · '.$unread.' '.$ui('yeni','unread'):''?>" title="<?=$ui('Bildirim merkezi','Notification centre')?>"><?=$icon('alerts')?><?php if ($unread): ?><span aria-hidden="true"><?=min($unread,99)?><?=$unread>99?'+':''?></span><?php endif ?></a>
            <?php endif; ?>
            <label class="wa-host"><span class="wa-avatar" aria-hidden="true"><?=$icon('server')?></span>
                <?php if (count($servers)>1): ?>
                <select aria-label="<?=$t('server')?>" data-servers><?php foreach ($servers as $id=>$name): ?>
                    <option value="<?=$href(['server'=>(int)$id])?>" <?=$server===(int)$id?'selected':''?>><?=$t('account')?> #<?=(int)$id?></option>
                <?php endforeach ?></select>
                <?php else: ?><span><?=$t('account')?> #<?=(int)$server?></span><?php endif ?>
            </label>
        </div>
    </div>
    <dialog class="wa-jump" aria-label="<?=$t('jump')?>">
        <div class="wa-dialog-head"><?=$icon('search')?><input type="search" placeholder="<?=$t('jump')?>" aria-label="<?=$t('jump')?>">
            <button type="button" data-close-dialog aria-label="<?=$t('close')?>"><?=$icon('close')?></button>
        </div>
        <div data-results aria-live="polite" aria-atomic="true"></div>
    </dialog>
    <div class="wls-main" role="main">
        <div class="wls-page-header">
            <h1><?=$t($tab)?></h1>
            <?php if ($tab==='overview'): ?>
            <div class="wa-overview-actions">
                <button type="button" class="wa-refresh" data-refresh-view title="<?=$ui('Verileri yenile','Refresh data')?>" aria-label="<?=$ui('Verileri yenile','Refresh data')?>"><?=$icon('refresh')?></button>
                <?php if ($this->allowed('catalog')): ?>
                <a class="wls-btn wls-btn-primary" href="<?=$href(['tab'=>'catalog'])?>#wa-import"><?=$icon('download')?><?=$ui('Ürün içe aktar','Import products')?></a>
                <?php endif ?>
            </div>
            <?php elseif ($tab==='catalog' && $data!==null): ?>
            <label class="wa-category"><?=$icon('folder')?><?=$t('category')?>
                <select name="category" data-category>
                    <?php
                    $catGroups=$data['category_groups'] ?? Catalog::splitCategories($data['categories']);
                    if (!empty($catGroups['reseller'])): ?>
                        <?php if (!empty($catGroups['standard'])): ?>
                        <optgroup label="<?=$t('catalog_group_standard')?>">
                            <?php foreach ($catGroups['standard'] as $cat): ?>
                            <option value="<?=(int)$cat['id']?>" data-href="<?=$href(['category'=>$cat['id']])?>" <?=$data['category']===(int)$cat['id']?'selected':''?>><?=$e($cat['name'])?></option>
                            <?php endforeach ?>
                        </optgroup>
                        <?php endif ?>
                        <optgroup label="<?=$t('catalog_group_reseller')?>">
                            <?php foreach ($catGroups['reseller'] as $cat): ?>
                            <option value="<?=(int)$cat['id']?>" data-href="<?=$href(['category'=>$cat['id']])?>" <?=$data['category']===(int)$cat['id']?'selected':''?>><?=$e($cat['name'])?></option>
                            <?php endforeach ?>
                        </optgroup>
                    <?php else: foreach ($data['categories'] as $cat): ?>
                    <option value="<?=(int)$cat['id']?>" data-href="<?=$href(['category'=>$cat['id']])?>" <?=$data['category']===(int)$cat['id']?'selected':''?>><?=$e($cat['name'])?></option>
                    <?php endforeach; endif ?>
                </select>
            </label>
            <?php else: ?>
            <button type="button" class="wa-refresh" data-refresh-view title="<?=$ui('Sayfayı yenile','Refresh page')?>" aria-label="<?=$ui('Sayfayı yenile','Refresh page')?>"><?=$icon('refresh')?></button>
            <?php endif ?>
        </div>
        <?php if ($data===null): ?><div data-wls-error role="alert"><p><?=$t('error')?></p><a href="<?=$href($subpage)?>"><?=$t('retry_view')?></a></div>
        <?php else:
            require __DIR__.'/guide.php';
            require __DIR__.'/section.php';
        endif ?>
    </div>
</section>
