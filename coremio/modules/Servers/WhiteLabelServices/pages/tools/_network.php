<?php
defined('CORE_FOLDER') or exit;
if ($tool==='firewall-rules'):
    if (!empty($data['smtp_locked'])): ?>
        <p class="alert alert-info wls-notice"><?= $icon('reset-password').$t('smtpLocked') ?></p>
    <?php endif;
    if (!empty($data['unlinked'])):
        if ($available('enable')): ?>
        <div class="wls-line">
            <?php $select('preset',$labels['theme'],['basic'=>$labels['basic'],'web'=>$labels['web'],'windows'=>'Windows','empty'=>$labels['strict']],'basic',$pending);
            $button('enable','',[],false,'networkRisk'); ?>
        </div>
        <?php else: echo $empty; endif; ?>
    <?php elseif (empty($data['isolated'])): ?><p class="wls-empty"><?= $t('shared') ?></p>
    <?php elseif ($available('disable') || $available('reapply')): ?>
        <div class="wls-line"><?php $button('reapply','',[],false,'networkRisk'); $button('disable','',[],true,'networkRisk'); ?></div>
    <?php endif; ?>
    <?php foreach ($items as $row):
        $family=$row['family']==='ipv6'?'IPv6':'IPv4';
        $protocol=strtoupper(str_replace('_',' / ',$row['preset']));
        $detail=implode(' · ',array_filter([$family,$protocol,$row['port']]));
        ?>
        <div class="wls-line wls-rule">
            <div>
                <div data-detail>
                    <bdi dir="ltr"><?= $h($detail) ?></bdi>
                    <?php if (!empty($row['any'])): ?><span><?= $t('anyIp') ?></span>
                    <?php elseif (!empty($row['source'])): ?><bdi dir="ltr" data-rule-source><?= $ipText($row['source']) ?></bdi><?php endif; ?>
                </div>
                <?php if (!empty($row['note'])): ?><small dir="auto"><?= $h($row['note']) ?></small><?php endif; ?>
            </div>
            <?php if (!empty($row['editable']) && !empty($data['isolated'])) {
                $source=!empty($row['any'])?$labels['anyIp']:($row['source'] ?? '');
                $subject=implode(' · ',array_filter([$detail,$source,$row['note'] ?? '']));
                $button('delete','',['id'=>(string)$row['id']],true,'networkRisk',$subject);
            } ?>
        </div>
    <?php endforeach; if (!$items && !empty($data['isolated'])) echo $empty; ?>
    <?php if (!empty($data['isolated']) && !empty($data['can_add']) && $available('create')): ?>
        <fieldset class="wls-line" data-firewall data-client-family="<?= $h(str_contains($data['client_ip']??'',':')?'6':'4') ?>" <?= $pending?'disabled':'' ?>>
            <?php
            $presets=[];
            foreach ($data['presets']??[] as $name) {
                $presets[$name]=match ($name) {
                    'mysql'=>'MySQL','postgresql'=>'PostgreSQL',default=>strtoupper(str_replace('_',' / ',$name)),
                };
            }
            $client=$data['client_ip']??'';
            $version=str_contains($client,':')?'6':'4';
            $sources=['cidr'=>$labels['source']];
            if ($client) $sources['myip']=$labels['myIp'].' · '.$client;
            $sources['any']=$labels['anyIp'];
            $select('family',$labels['ipVersion'],[4=>'IPv4',6=>'IPv6'],$version);
            $select('preset',$labels['serviceProtocol'],$presets);
            ?>
            <label hidden><?= $t('portRange') ?><input name="port" type="text" dir="ltr" maxlength="11" placeholder="8080 / 8000-8100"
                data-port-error="<?= $t('invalidPort') ?>" disabled spellcheck="false" class="form-control"></label>
            <?php $select('source_type',$labels['allowFrom'],$sources,'cidr'); ?>
            <label><?= $t('source') ?><input name="source" required dir="ltr" placeholder="192.0.2.1/32" maxlength="49"
                data-source-error="<?= $t('sourceError') ?>" autocapitalize="none" spellcheck="false" class="form-control"></label>
            <label><?= $t('ruleNote') ?><input name="note" dir="auto" maxlength="64" pattern="[^&lt;&gt;]*" class="form-control"></label>
            <?php $button('create','',[],false,'networkRisk'); ?>
        </fieldset>
    <?php endif; ?>
<?php else:
    $interfaces=$data['interfaces'] ?? [];
    $adapters=$tool==='network-config'?($data['adapters'] ?? []):[];
    $networks=$data['networks'] ?? [];
    foreach ($adapters as $adapter): ?>
        <div class="wls-line wls-adapter">
            <div>
                <strong data-detail><?= $t('network') ?> <bdi dir="ltr"><?= $h($adapter['id']) ?></bdi></strong>
                <?php if ($adapter['model']!==''): ?><bdi dir="ltr"><?= $h($adapter['model']) ?></bdi><?php endif; ?>
                <dl>
                <?php foreach (['mac'=>'MAC','ip'=>'IP','gateway'=>$labels['gateway'],'mask'=>$labels['mask']] as $key=>$label):
                    if (($adapter[$key] ?? '')==='') continue; ?>
                    <div><dt><?= $h($label) ?></dt><dd><bdi dir="ltr"><?= $ipText($adapter[$key]) ?></bdi><?php $copy($adapter[$key],$label); ?></dd></div>
                <?php endforeach; ?>
                </dl>
            </div>
            <?php if ($adapter['removable']) $button('remove-interface','',['interface'=>(string)$adapter['id']],true,'networkRisk',$adapter['id']); ?>
        </div>
    <?php endforeach; ?>
    <?php if ($tool==='network-config' && $networks && $available('attach-interface')): ?>
        <div class="wls-line">
            <?php if (array_keys($networks)===['default']) $button('attach-interface','',['network'=>'default']);
            else { $select('network',$labels['network-config'],$networks,'',$pending); $button('attach-interface'); } ?>
        </div>
    <?php endif; ?>
    <?php foreach ($items as $row): ?>
        <div class="wls-line wls-address">
            <div><small><?= str_contains($row['ip'],':')?'IPv6':'IPv4' ?></small>
                <div><bdi dir="ltr" data-detail><?= $ipText($row['ip']) ?></bdi><?php $copy($row['ip'],'IP'); ?></div>
            </div>
            <?php if ($row['iface']!==''): ?><span><?= $t('network') ?> <bdi dir="ltr"><?= $h($row['iface']) ?></bdi></span><?php endif; ?>
            <?php if ($tool==='network-config' && $row['managed'] && $row['id']!==''):
                if ($row['iface']!=='' && in_array($row['iface'],$interfaces,true)) $button('unassign','',['interface'=>$row['iface'],'ipam_id'=>$row['id']],true,'networkRisk',$row['ip']);
                elseif ($row['iface']==='' && $interfaces && $available('assign')) {
                    $select('interface',$labels['network'],array_combine($interfaces,$interfaces),'',$pending);
                    $button('assign','',['ipam_id'=>$row['id']],false,'',$row['ip']);
                }
            endif; ?>
        </div>
    <?php endforeach; if (!$items && !$adapters) echo $empty; ?>
<?php endif; ?>
