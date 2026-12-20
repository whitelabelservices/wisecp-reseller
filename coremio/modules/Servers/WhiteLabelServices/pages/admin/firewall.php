<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$map=$data['map'];
$group=$data['group'];
$groups=$counts=$names=[];
$tr=$language==='tr';
foreach ($data['groups'] as $g) {
    try { $id=AdminGuard::id($g['id']??null); } catch (\DomainException) { continue; }
    $names[$id]=ClientView::text($g['name'] ?? '');
    $groups[$id]='#'.$id.' · '.($names[$id]?:$labels['group']);
    $counts[$id]=is_numeric($g['rules_count'] ?? null) ? max(0,(int)$g['rules_count']) : null;
}
$chosen=(int)($group['id'] ?? $data['selectedGroup'] ?? 0);
$assigned=[];
foreach ($map ?? [] as $sid=>$serverRow) {
    if ($serverRow['group']) $assigned[$serverRow['group']][$sid]=$serverRow;
}
$unprotected=$map===null ? null : count(array_filter($map,static fn($s)=>!$s['group']));
$templates=[
    'basic'=>$labels['basic'].' · SSH, ICMP',
    'web'=>$labels['web'].' · SSH, HTTP, HTTPS, ICMP',
    'windows'=>$labels['windows'].' · RDP, ICMP',
];
$approve=static function (string $action,string $message) use ($e,$end) {
    echo '<input type="hidden" data-confirm-prompt="'.$e($message).'">';
    $end($action);
};
$groupName=static function (string $value='') use ($ui,$e) { ?>
    <label><?=$ui('Grup adı','Group name')?><input name="name" maxlength="64" required
        value="<?=$e($value)?>" placeholder="<?=$ui('Örn. Web sunucuları','e.g. Web servers')?>"></label>
<?php };
$missing=$tr?'Belirtilmedi':'Not specified';
?>
<div class="wf-workspace" data-fw-workspace>
<nav class="wf-nav" data-fw-nav aria-label="<?=$ui('Güvenlik duvarı görünümleri','Firewall views')?>">
    <a href="#wa-group" aria-controls="wa-group" aria-current="page"><?=$icon('firewall')?><?=$ui('Gruplar','Groups')?><span><?=count($groups)?></span></a>
    <a href="#wf-servers" aria-controls="wf-servers"><?=$icon('server')?><?=$ui('Hizmetler','Services')?><span><?=$map===null?'—':count($map)?></span></a>
    <a href="#wf-unprotected" aria-controls="wf-servers"><?=$icon('alert')?><?=$ui('Korumasız','Unprotected')?><span><?=$unprotected??'—'?></span></a>
</nav>
<?php if ($map===null): ?>
    <div class="wf-callout" role="alert" data-fw-map-unavailable><?=$icon('alert')?><span><?=$t('map_unavailable')?></span>
        <a href="<?=$href($chosen?['group'=>$chosen]:[])?>"><?=$ui('Yenile','Reload')?></a>
    </div>
<?php endif ?>
<section id="wa-group" tabindex="-1" aria-label="<?=$t('groups')?>">
    <aside class="wf-directory">
        <div class="wf-heading">
            <h3><?=$ui('Grup seç','Select a group')?></h3>
            <details data-fw-box>
                <summary class="wf-inline" data-fw-create><?=$icon('catalog')?><?=$ui('Yeni grup','New group')?></summary>
                <div class="wf-editor">
                    <h3><?=$ui('Güvenlik grubu oluştur','Create firewall group')?></h3>
                    <p><?=$ui('Şablon, gruptaki ilk izinleri belirler. Kuralları kontrol ettikten sonra Hizmetler sekmesinden bir sunucu bağlayın.',
                        'The template sets the initial rules. Review them, then attach a server under Services.')?></p>
                    <?php $start(); $groupName();
                    $select('template',$templates+['empty'=>$tr?'Boş · Gelen bağlantıların tümü engellenir':'Empty · Blocks all incoming connections']);
                    $end('create'); ?>
                </div>
            </details>
        </div>
        <?php if (count($groups)>1): ?>
        <input type="search" data-fw-group-search placeholder="<?=$ui('Grup adı veya numarası','Group name or number')?>" aria-label="<?=$ui('Grup ara','Search groups')?>">
        <?php endif ?>
        <?php if ($groups): ?>
        <select data-fw-picker hidden aria-label="<?=$ui('Grup seç','Select a group')?>">
            <?php if (!isset($groups[$chosen])): ?><option value=""><?=$ui('Grup seç','Select a group')?></option><?php endif ?>
            <?php foreach ($groups as $id=>$label): ?>
                <option value="<?=$id?>"<?=$chosen===$id?' selected':''?>><?=$e($label)?></option>
            <?php endforeach ?>
        </select>
        <?php endif ?>
        <div class="wf-group-list">
        <?php foreach ($groups as $id=>$label):
            $n=$map===null?null:count($assigned[$id]??[]);
            $ruleTotal=$group && $chosen===$id ? count($group['rules']) : $counts[$id]; ?>
            <a class="wa-group" href="<?=$href(['group'=>$id])?>#wa-group" data-fw-group-id="<?=$id?>" <?=$chosen===$id?'aria-current="page"':''?>>
                <strong><?=$e($label)?></strong>
                <small><?php if ($ruleTotal!==null): ?><?=$ruleTotal?> <?=$ui('kural','rules')?> · <?php endif ?>
                    <?=$n===null?$ui('Bağlantı bilinmiyor','Links unknown'):($n.' '.$ui('hizmet','services'))?></small>
                <?=$icon('next')?>
            </a>
        <?php endforeach ?>
        </div>
        <?php if (!$groups): ?><p><?=$ui('Henüz grup yok. Yeni grup ile başlayın.','No groups yet. Start with New group.')?></p><?php endif ?>
        <p data-fw-no-group hidden role="status"><?=$t('no_matches')?></p>
    </aside>
    <div class="wf-detail">
    <?php if (!empty($data['groupError'])): ?>
        <div class="wf-empty" role="alert"><?=$icon('alert')?>
            <strong><?=$ui('Grup ayrıntısı alınamadı.','Group details are unavailable.')?></strong>
            <span><?=$ui('Başka bir grup seçebilir veya bu grubu yeniden yükleyebilirsiniz.','Select another group or reload this one.')?></span>
            <a href="<?=$href(['group'=>$chosen])?>#wa-group"><?=$ui('Tekrar dene','Retry')?></a>
        </div>
    <?php elseif (!$group): ?>
        <div class="wf-empty"><?=$icon('firewall')?>
            <strong><?=$groups?$ui('Kuralları görmek için bir grup seçin','Select a group to view its rules'):$ui('İlk güvenlik grubunuzu oluşturun','Create your first firewall group')?></strong>
            <span><?=$ui('Grup kuralları, bağladığınız tüm hizmetlerde geçerli olur. Hizmetler sekmesinden tek bir sunucu için de grup oluşturabilirsiniz.',
                'Rules apply to all services attached to a group. You can also create a group for one server under Services.')?></span>
            <a href="#wf-servers"><?=$ui('Hizmetleri aç','View services')?> <?=$icon('arrow-right')?></a>
        </div>
    <?php else:
        $target=['group'=>$chosen];
        $headingName=$groups[$chosen];
        $linked=$group['servers'];
        $linkedIds=[];
        foreach (is_array($linked)?$linked:[] as $serverRow) {
            $sid=filter_var($serverRow['service_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($sid) $linkedIds[$sid]=$serverRow;
        }
        $members=$assigned[$chosen]??[];
        $consistent=is_array($linked) && $map!==null && count($linkedIds)===count($linked)
            && count($members)===count($linked) && !array_diff_key($linkedIds,$members)
            && (!isset($group['links_count']) || (int)$group['links_count']===count($linked));
        $canDelete=$consistent && !$members && empty($group['links_count']);
        $scopeText=$consistent
            ? ($tr?'Bağlı hizmet sayısı · '.count($members):'Linked services · '.count($members))
            : ($tr?'Bu değişiklik gruba bağlı tüm hizmetleri etkiler.':'This change affects every service in this group.');
        ?>
        <div class="wf-heading wf-active">
            <div>
                <h3><?=$e($headingName)?></h3>
                <a href="#wf-linked" class="wf-inline"><?=$icon('link')?><?=$ui('Bağlı hizmetler','Linked services')?> · <?=$consistent?count($members):$ui('Kontrol et','Review')?></a>
            </div>
            <details data-fw-box>
                <summary class="wls-btn wls-btn-secondary" data-fw-settings><?=$icon('system')?><?=$ui('Grup ayarları','Group settings')?></summary>
                <div class="wf-editor">
                    <h3><?=$ui('Grup ayarları','Group settings')?></h3>
                    <p><?=$e($headingName)?></p>
                    <?php $start($target); $groupName(ClientView::text($group['name'] ?? '',$names[$chosen]));
                    $end('rename');
                    if ($canDelete): ?>
                        <details class="wf-destructive"><summary><?=$t('delete')?></summary>
                            <?php $start($target);
                            $approve('delete',$tr?"#$chosen numaralı grup ve tüm kuralları kalıcı olarak silinsin mi?":"Permanently delete group #$chosen and all its rules?"); ?>
                        </details>
                    <?php else: ?><p><?=$ui('Grubu silmek için tüm hizmetleri ayırın ve boş olduğunu doğrulayın.','To delete this group, detach its services and verify it is empty.')?></p><?php endif ?>
                </div>
            </details>
        </div>
        <?php if (!$consistent && $map!==null): ?>
            <div class="wf-callout" data-fw-mismatch><?=$icon('alert')?>
                <span><?=$ui('Bağlı hizmetler iki listede doğrulanamadı. Kuralları değiştirmeden önce grubu yenileyin.',
                    'Linked services could not be verified in both lists. Refresh the group before changing rules.')?></span>
                <a href="<?=$href($target)?>#wa-group"><?=$ui('Yenile','Refresh')?></a>
            </div>
        <?php endif ?>
        <div class="wf-heading wf-rule-head">
            <h4><?=$ui('Gelen trafik','Inbound traffic')?> <span class="wf-number"><?=count($group['rules'])?></span></h4>
            <?php if ($group['can_add']): ?>
            <details data-fw-box>
                <summary class="wls-btn wls-btn-primary" data-fw-new-rule><?=$icon('firewall')?><?=$ui('Kural ekle','Add rule')?></summary>
                <div class="wf-editor">
                    <h3><?=$ui('Gelen trafiğe izin ver','Allow inbound traffic')?></h3>
                    <p><strong><?=$e($headingName)?></strong> · <?=$ui('Yalnızca gereken hizmeti ve kaynağı açın. Kural bu gruba bağlı tüm sunuculara uygulanır.',
                        'Allow only the required service and source. The rule applies to every server in this group.')?></p>
                    <?php
                    $peer=AdminActions::clientIp();
                    $peerFamily=$peer==='' ? 0 : (str_contains($peer,':')?6:4);
                    $start($target,'wa-firewall-rule');
                    $select('family',[4=>'IPv4',6=>'IPv6']);
                    $presets=['ssh'=>'SSH · 22','http'=>'HTTP · 80','https'=>'HTTPS · 443','mysql'=>'MySQL · 3306',
                        'postgresql'=>'PostgreSQL · 5432','rdp'=>'RDP · 3389','dns_udp'=>'DNS / UDP · 53','dns_tcp'=>'DNS / TCP · 53',
                        'tcp'=>$tr?'TCP · Özel port':'TCP · Custom port','udp'=>$tr?'UDP · Özel port':'UDP · Custom port'];
                    $select('preset',array_combine(AdminActions::PRESETS,array_map(
                        static fn($value)=>$presets[$value] ?? strtoupper($value),AdminActions::PRESETS))); ?>
                    <label data-rule-port hidden><?=$t('port')?>
                        <input name="port" placeholder="8000-8100" maxlength="11" pattern="[1-9][0-9]{0,4}(-[1-9][0-9]{0,4})?" aria-describedby="wa-port-help" disabled>
                        <small id="wa-port-help"><?=$t('fw_port_hint')?></small>
                    </label>
                    <label><?=$t('fw_source')?>
                        <select name="source_type">
                            <option value="cidr"><?=$t('fw_cidr')?></option>
                            <?php if ($peerFamily): ?><option value="myip" data-peer-family="<?=$peerFamily?>"><?=$t('fw_myip')?> · IPv<?=$peerFamily?></option><?php endif ?>
                            <option value="any"><?=$t('fw_any')?></option>
                        </select>
                    </label>
                    <label data-rule-source><?=$t('fw_cidr')?><input name="source" placeholder="192.0.2.0/24" maxlength="49" required></label>
                    <label><?=$ui('Not (isteğe bağlı)','Note (optional)')?><input name="note" maxlength="64" placeholder="<?=$ui('Örn. Ofis ağı','e.g. Office network')?>"></label>
                    <p class="wa-warning wa-wide" data-rule-any hidden role="status"><?=$t('fw_any_warning')?></p>
                    <p class="wa-muted wa-wide" data-rule-peer hidden role="status"><?=$t('fw_peer_hint')?> · <?=$e($peer)?></p>
                    <p class="wf-preview" aria-live="polite"><span><?=$ui('İzin verilecek bağlantı','Connection to allow')?></span><strong data-fw-preview></strong></p>
                    <?php
                    $approve('addrule',$tr?"#$chosen numaralı grupta bu bağlantıya izin verilsin mi?\n$scopeText"
                        :"Allow this connection in group #$chosen?\n$scopeText");
                    ?>
                </div>
            </details>
            <?php endif ?>
        </div>
        <p class="wf-explainer"><?=$t($group['can_add']?'firewall_hint':'fw_read_only')?></p>
        <?php if ($group['rules']): ?>
            <div class="wf-rule-filters">
                <input type="search" data-fw-filter-rule placeholder="<?=$ui('Protokol, port, IP veya not ara','Search protocol, port, IP or note')?>" aria-label="<?=$ui('Kurallarda ara','Search rules')?>">
                <select data-fw-family aria-label="<?=$t('family')?>"><option value=""><?=$ui('Tüm IP sürümleri','All IP versions')?></option>
                    <option value="4">IPv4</option><option value="6">IPv6</option></select>
                <span data-fw-rule-count role="status"></span>
            </div>
        <?php else: ?>
            <div class="wf-callout"><?=$icon('alert')?><span><?=$ui('Listelenen gelen trafik kuralı yok. Hizmeti bağlamadan önce yönetim erişiminizi kontrol edin.',
                'No inbound rules are listed. Confirm management access before linking a service.')?></span></div>
        <?php endif ?>
        <?php
        // Use only provider fields normalized by AdminReport. Missing values stay unknown.
        $eligible=array_fill_keys($group['deletable'],true);
        $removeOptions=[];
        $requested=is_string($_GET['rule_id'] ?? null) ? $_GET['rule_id'] : '';
        $selected=isset($eligible[$requested])?$requested:'';
        $readonly=$ui('Salt okunur','Read only');
        $columns=[$t('preset'),$t('family'),$ui('Port','Port'),$ui('Kaynak','Source'),$t('fw_note_display'),$t('actions')];
        if ($group['rules']): ?>
            <div class="wa-scroll wf-rules" role="region" aria-label="<?=$ui('Güvenlik duvarı kuralları','Firewall rules')?>" tabindex="0">
                <table class="pricing-table wa-responsive">
                    <thead><tr><?php foreach ($columns as $name): ?><th scope="col"><?=$name?></th><?php endforeach ?></tr></thead>
                    <tbody>
                    <?php foreach ($group['rules'] as $rule):
                        $rid=$rule['id'];
                        $protocol=$rule['preset'] ? strtoupper(str_replace('_',' / ',$rule['preset'])) : $missing;
                        $family=$rule['family']?'IPv'.$rule['family']:$missing;
                        $port=$rule['port'] ?? (in_array($rule['preset'],['icmp','gre','esp','ah'],true)?'—':$missing);
                        $source=$rule['source_type']==='any'?$labels['fw_any']:($rule['source'] ?? $missing);
                        if (isset($eligible[$rid])) {
                            $removeOptions[$rid]=implode(' · ',[$family,$protocol,'Port '.$port,$source,'#'.$rid]);
                        } ?>
                        <tr data-fw-rule="<?=$rid?>" data-ip-family="<?=(int)$rule['family']?>" <?=((string)$rid===$selected)?'class="wa-selected"':''?>>
                            <td data-label="<?=$columns[0]?>"><strong><?=$e($protocol)?></strong> <span class="wa-muted">#<?=$rid?></span></td>
                            <td data-label="<?=$columns[1]?>"><?=$e($family)?></td>
                            <td data-label="<?=$columns[2]?>"><?=$e($port)?></td>
                            <td data-label="<?=$columns[3]?>"><?=$e($source)?></td>
                            <td data-label="<?=$columns[4]?>"><?=$e($rule['fw_note_display'])?></td>
                            <td data-label="<?=$columns[5]?>">
                                <?php if (isset($removeOptions[$rid])): ?>
                                <a class="wf-remove-link" data-remove-rule="<?=$rid?>" aria-controls="wf-remove"
                                    href="<?=$href($target+['rule_id'=>$rid])?>#wf-remove"
                                    aria-label="<?=$t('delrule')?> · <?=$e($removeOptions[$rid])?>">
                                    <?=$icon('x-circle')?><?=$ui('Kaldır','Remove')?>
                                </a>
                                <?php else: ?>
                                <span class="wf-readonly"><?=$icon('firewall')?><?=$readonly?></span>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            <p data-fw-no-rule role="status" hidden><?=$t('no_matches')?></p>
        <?php endif ?>
        <?php if ($removeOptions): ?>
            <details class="wf-remove" id="wf-remove"<?=$selected!==''?' open':''?>>
                <summary><?=$t('delrule')?></summary>
                <?php $start($target,'wf-remove-form'); ?>
                    <label class="wf-rule-target"><?=$ui('Kaldırılacak kural','Rule to remove')?>
                        <select name="rule_id" required aria-describedby="wf-effect">
                            <?php foreach ($removeOptions as $rid=>$text): ?>
                                <option value="<?=$rid?>"<?=((string)$rid===$selected)?' selected':''?>><?=$e($text)?></option>
                            <?php endforeach ?>
                        </select>
                    </label>
                    <p class="wf-effect" id="wf-effect"><?=$icon('alert')?>
                        <span><strong><?=$e($headingName)?></strong> · <?=$ui('Bu değişiklik gruba bağlı tüm sunucuları etkiler. Yönetim erişiminizin kesilmeyeceğini kontrol edin.',
                        'This change affects all servers in the group. Check that you will retain management access.')?></span>
                    </p>
                    <strong data-remove-description aria-live="polite"></strong>
                    <button type="button" class="wls-btn wls-btn-secondary" data-remove-cancel hidden><?=$ui('Vazgeç','Cancel')?></button>
                    <?php $approve('delrule',$tr?"#$chosen numaralı gruptan bu kural kaldırılsın mı? Yönetim erişiminiz kesilebilir.\n$scopeText"
                        :"Remove this rule from group #$chosen? You could lose management access.\n$scopeText"); ?>
            </details>
        <?php endif ?>
        <?php if ($group['managed']): ?>
            <div class="wf-managed">
                <strong><?=$icon('firewall')?><?=$ui('Yönetilen kurallar','Managed rules')?></strong>
                <?php foreach ($group['managed'] as $fixed): ?>
                    <span><?=$fixed['direction']==='out'?$ui('Çıkış','Outbound'):$ui('Sabit kural','Fixed rule')?>
                        <?=$e(implode(' · ',array_filter([$fixed['protocol'],$fixed['port'],$fixed['action']])))?></span>
                <?php endforeach ?>
                <span><?=$ui('Salt okunur','Read only')?></span>
            </div>
        <?php endif ?>
        <div id="wf-linked" tabindex="-1">
            <div class="wf-heading">
                <h4><?=$ui('Bağlı hizmetler','Linked services')?></h4>
                <?php if ($map): ?><a class="wf-inline" href="#wf-servers"><?=$icon('link')?><?=$ui('Bağlantıları yönet','Manage links')?></a><?php endif ?>
            </div>
            <?php if ($linkedIds || $members): ?>
                <div class="wf-members">
                <?php foreach ($linkedIds+$members as $sid=>$serverRow):
                    $ref=$members[$sid]??null;
                    $state=$serverRow['status']??$serverRow['state_label']??$serverRow['state']??'';
                    $product=$ref['product']??''; ?>
                    <div data-fw-link="<?=$sid?>">
                        <strong>WLS #<?=$sid?></strong>
                        <?php if ($product!==''): ?><span><?=$e($product)?></span><?php endif ?>
                        <?php if (!empty($ref['local_id'])): ?><a href="<?=$record('services',(int)$ref['local_id'])?>">WISECP #<?=(int)$ref['local_id']?></a><?php endif ?>
                        <?php if (!isset($linkedIds[$sid],$members[$sid])): ?><span class="wa-badge" data-tone="warn"><?=$ui('Doğrulanamadı','Unverified')?></span>
                        <?php elseif ($state!==''): ?><span><?=$statusLabel($state)?></span><?php endif ?>
                        <?php if ($ref): ?><a class="wf-inline" href="#wf-servers" data-fw-manage="<?=$sid?>"><?=$t('manage')?> <?=$icon('arrow-right')?></a><?php endif ?>
                    </div>
                <?php endforeach ?>
                </div>
            <?php elseif ($consistent): ?>
                <p class="wf-explainer"><?=$ui('Bu grup henüz bir hizmeti korumuyor. Hizmetler sekmesinden bir hizmet seçip bu gruba bağlayabilirsiniz.',
                    'This group is not protecting a service yet. Choose a service under Services to attach it.')?></p>
            <?php else: ?><p class="wf-explainer"><?=$ui('Hizmet bağlantılarını doğrulamak için ekranı yenileyin.','Refresh to verify service links.')?></p><?php endif ?>
        </div>
    <?php endif ?>
    </div>
</section>
<section class="wa-panel" id="wf-servers" tabindex="-1" aria-label="<?=$t('protection_map')?>">
    <div class="wf-heading" id="wf-unprotected">
        <h3><?=$icon('server')?><?=$ui('Hizmet koruması','Service protection')?></h3>
        <?php if ($map): ?>
        <div class="wa-tools">
            <input data-fw-search-service type="search" aria-label="<?=$t('search')?>" placeholder="<?=$ui('Hizmet no., ürün veya grup','Service ID, product or group')?>">
            <select data-fw-filter-service aria-label="<?=$t('state')?>">
                <option value=""><?=$ui('Tüm hizmetler','All services')?> (<?=count($map)?>)</option>
                <option value="protected"><?=$t('protected')?> (<?=count($map)-$unprotected?>)</option>
                <option value="unprotected"><?=$t('unprotected')?> (<?=$unprotected?>)</option>
            </select>
        </div>
        <?php endif ?>
    </div>
    <?php if (!$map): ?>
        <p class="wf-explainer"><?=$map===null?$t('map_unavailable'):$ui('Bu hesapta güvenlik grubu bağlanabilecek hizmet bulunamadı.','This account has no services available for firewall assignment.')?></p>
    <?php else: ?>
    <p class="wf-explainer"><?=$ui('Her hizmete tek bir grup bağlanır. Grubu değiştirirseniz eski izinlerin yerini yeni grubun kuralları alır.',
        'Each service uses one group. Changing groups replaces the current rules with those of the new group.')?></p>
    <div class="wa-scroll" role="region" tabindex="0" aria-label="<?=$t('protection_map')?>">
        <table class="pricing-table wa-responsive">
            <thead><tr><?php foreach (['service_id','local_id','product','protection','group','actions'] as $key): ?><th scope="col"><?=$t($key)?></th><?php endforeach ?></tr></thead>
            <tbody><?php foreach ($map as $sid=>$row):
                $gid=$row['group'];
                $known=$gid && isset($groups[$gid]);
                $targets=$groups;
                unset($targets[$gid]);
                $product=$row['product']?:'';
                $badge=$known?$groups[$gid]:($gid?'#'.$gid:'');
                $actions=[];
                if ($targets) $actions['attach']=$gid?$ui('Grubu değiştir','Change group'):$ui('Mevcut gruba bağla','Use existing group');
                if (!$gid) $actions['protect']=$ui('Yeni grupla koru','Protect with new group');
                if ($known && $row['can_reapply']) $actions['reapply']=$ui('Kuralları yeniden uygula','Reapply rules');
                if ($known) $actions['detach']=$ui('Gruptan ayır','Detach from group'); ?>
                <tr data-state="<?=$e($row['state'])?>" data-fw-service="<?=$sid?>">
                    <td data-label="<?=$t('service_id')?>"><strong>#<?=$sid?></strong></td>
                    <td data-label="<?=$t('local_id')?>"><?php if ($row['local_id']): ?><a href="<?=$record('services',(int)$row['local_id'])?>">#<?=(int)$row['local_id']?></a><?php else: ?><?=$ui('Eşleşmemiş','Not linked')?><?php endif ?></td>
                    <td data-label="<?=$t('product')?>"><?=$e($product?:$missing)?></td>
                    <td data-label="<?=$t('protection')?>"><span class="wa-badge" data-tone="<?=$gid?'good':'warn'?>"><?=$t($row['state'])?></span></td>
                    <td data-label="<?=$t('group')?>"><?php if ($known): ?><a href="<?=$href(['group'=>$gid])?>#wa-group"><?=$e($badge)?></a>
                        <?php else: ?><?=$gid?$e($badge):$ui('Grup yok','No group')?><?php endif ?></td>
                    <td data-label="<?=$t('actions')?>">
                        <?php if (!$actions): ?><?=$ui('Grubu doğrulamak için yenileyin','Refresh to verify this group')?>
                        <?php else: ?>
                        <details data-fw-box>
                            <summary class="wf-inline" aria-label="<?=$t('manage')?> · WLS #<?=$sid?>"><?=$icon($gid?'system':'firewall')?><?=$gid?$t('manage'):$ui('Koru','Protect')?></summary>
                            <div class="wf-editor">
                                <h3><?=$ui('Hizmet koruması','Service protection')?> · WLS #<?=$sid?></h3>
                                <p><?php if ($product!==''): ?><?=$e($product)?> · <?php endif ?><?=$ui('Mevcut grup','Current group')?> <strong><?=$gid?$e($badge):$ui('Yok','None')?></strong></p>
                                <?php if (count($actions)>1): ?>
                                    <label class="wf-op" hidden><?=$ui('İşlem','Action')?>
                                        <select data-fw-operation><?php foreach ($actions as $action=>$label): ?>
                                            <option value="<?=$action?>"><?=$label?></option>
                                        <?php endforeach ?></select>
                                    </label>
                                <?php endif ?>
                                <?php if ($targets):
                                    $start(['service_id'=>$sid,'previous_group'=>$gid ?: 0]); ?>
                                    <label><?=$ui('Hedef grup','Target group')?>
                                        <select name="group" required>
                                            <option value=""><?=$ui('Grubu seçin','Choose a group')?></option>
                                            <?php foreach ($targets as $targetId=>$label): ?>
                                            <option value="<?=$targetId?>"><?=$e($label)?></option>
                                            <?php endforeach ?>
                                        </select>
                                    </label>
                                    <p><?=$ui('SSH veya uzak masaüstü erişiminizin hedef grupta açık olduğunu kontrol edin.',
                                        'Check that the target group allows your SSH or remote desktop connection.')?></p>
                                    <?php $approve('attach',$tr?"WLS #$sid için seçilen grup kuralları uygulansın mı? SSH veya uzak masaüstü erişiminiz kesilebilir."
                                        :"Apply the selected group rules to WLS #$sid? You could lose SSH or remote desktop access.");
                                endif;
                                if (!$gid):
                                    $start(['service_id'=>$sid]); $groupName('VM '.$sid); $select('template',$templates); ?>
                                    <p><?=$ui('Yeni grup oluşturulur ve kuralları hemen bu hizmete uygulanır.',
                                        'Creates a new group and immediately applies its rules to this service.')?></p>
                                    <?php $approve('protect',$tr?"WLS #$sid için yeni grup oluşturulsun ve şablonun kuralları hemen uygulansın mı?"
                                        :"Create a group for WLS #$sid and apply its template rules immediately?");
                                elseif ($known):
                                    $change=['service_id'=>$sid,'group'=>$gid];
                                    if ($row['can_reapply']):
                                        $start($change);
                                        $approve('reapply',$tr?"#$gid numaralı grubun kuralları WLS #$sid hizmetine yeniden uygulansın mı?"
                                            :"Reapply the rules of group #$gid to WLS #$sid?");
                                    endif;
                                    $start($change); ?>
                                    <p class="wf-callout"><?=$ui('Bu hizmet grup korumasını kaybeder. Grup ve diğer hizmetler değişmez.',
                                        'This service loses group protection. The group and other services remain unchanged.')?></p>
                                    <?php $approve('detach',$tr?"WLS #$sid hizmeti #$gid numaralı gruptan ayrılsın mı? Bu hizmet grup korumasını kaybeder."
                                        :"Detach WLS #$sid from group #$gid? This service will lose group protection.");
                                endif; ?>
                            </div>
                        </details>
                        <?php endif ?>
                    </td>
                </tr>
            <?php endforeach ?></tbody>
        </table>
    </div>
    <p data-fw-no-service hidden role="status"><?=$t('no_matches')?></p>
    <?php endif ?>
</section>
<dialog class="wf-dialog" aria-labelledby="wf-dialog-title">
    <button type="button" data-fw-close aria-label="<?=$t('close')?>"><?=$icon('close')?></button>
</dialog>
</div>
