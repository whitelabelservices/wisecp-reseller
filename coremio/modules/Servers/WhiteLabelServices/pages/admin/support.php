<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
$tr=$language==='tr';
$compose=static function () use ($t): void {
    echo '<label>'.$t('ticket_text').'<textarea required rows="5" maxlength="10000" name="body"></textarea></label>';
};
// Treat supplier email as untrusted input. Only visible text ever reaches the view.
$feedText=static function(mixed $raw) use ($tr): string {
    if (!is_scalar($raw)) return '';
    $text=str_replace(["\r\n","\r","\0"],["\n","\n",''],(string)$raw);
    for ($i=0;$i<3;++$i) {
        $decoded=html_entity_decode($text,ENT_QUOTES|ENT_HTML5|ENT_SUBSTITUTE,'UTF-8');
        if ($decoded===$text) break;
        $text=$decoded;
    }
    if (preg_match('~<(?:[!?]|/?[a-z][\w:-]*(?:\s|/?>))~i',$text)) {
        if (class_exists(\DOMDocument::class)) {
            $document=new \DOMDocument();
            $loaded=$document->loadHTML('<?xml encoding="UTF-8"?>'.$text,
                LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING|LIBXML_COMPACT);
            $body=$loaded?$document->getElementsByTagName('body')->item(0):null;
            if (!$body) return '';
            $visible=static function(\DOMNode $node) use (&$visible): string {
                if ($node instanceof \DOMText) return preg_replace('/\s+/u',' ',$node->data) ?? '';
                if (!$node instanceof \DOMElement) return '';
                $tag=strtolower($node->tagName);
                if (in_array($tag,['head','title','style','script','noscript','svg','iframe','object','template','form'],true)
                    || $node->hasAttribute('hidden') || strtolower($node->getAttribute('aria-hidden'))==='true'
                    || preg_match('~(?:display\s*:\s*none|visibility\s*:\s*hidden|mso-hide\s*:\s*all)~i',$node->getAttribute('style'))) return '';
                $value='';
                foreach ($node->childNodes as $child) $value.=$visible($child);
                if ($tag==='br') return "\n";
                if (in_array($tag,['p','div','tr','li','h1','h2','h3','h4','h5','h6','section','blockquote','table','article'],true)) return "\n".$value."\n";
                return $value.(in_array($tag,['td','th'],true)?' ':'');
            };
            $text=$visible($body);
        } else {
            // DOM is optional on WISECP. Never emit tags, attributes or embedded source.
            $text=preg_replace('~<!--.*?(?:-->|$)|<(head|title|style|script|noscript|svg|iframe|object|template|form)\b[^>]*>.*?(?:</\1\s*>|$)~is','',$text) ?? '';
            $text=preg_replace('~<([a-z]+)\b[^>]*(?:\shidden\b|display\s*:\s*none|visibility\s*:\s*hidden)[^>]*>.*?(?:</\1\s*>|$)~is','',$text) ?? '';
            $text=strip_tags(preg_replace('~<(?:br|/p|/div|/tr|/li|/h[1-6])\b[^>]*>~i',"\n",$text) ?? '');
        }
        $text=preg_replace(['~\h+~u','~ *\n[\s]*~u'],[' ',"\n"],$text) ?? '';
    }
    $hidden=$tr?'[gizlendi]':'[hidden]';
    $text=preg_replace([
        '~-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)~is',
        '~\b(?:bearer|basic)\h+[a-z0-9+/_.=-]{6,}~i',
        '~\b(?:pass(?:word|wd)?|pwd|parola(?:m|m[ıiİI]z|s[ıiİI]|n[ıiİI]z)?|[şs][ıiİI]fre(?:m|m[ıiİI]z|s[ıiİI]|n[ıiİI]z)?|ap[ıiİI][ _-]?(?:key|anahtar[ıiİI])|(?:(?:access|refresh|auth|ap[ıiİI])[ _-]?)?token|authorization|cookie|(?:client[ _-]?)?secret|private[ _-]?key)\b\h*(?:[:=]|\bis\b)\s*[^\n]+~iu',
    ],$hidden,$text) ?? '';
    $text=preg_replace('~(?:\b(?:[a-z][\w+.-]*://|www\.|mailto:|data:|javascript:)|(?<!:)//|\b(?:[\w-]+\.)+[a-z]{2,}[/?])[^\s<>"\']+~iu','',$text) ?? '';
    return trim(preg_replace('~\n{3,}~',"\n\n",$text) ?? '');
};
$feedTitle=static function(array $row) use ($feedText,$e): string {
    $title=preg_replace('~\s+~u',' ',$feedText($row['title'] ?? $row['subject'] ?? '')) ?? '';
    return $e($title!==''?$title:'#'.ClientView::text($row['id'] ?? '','—'));
};
$feedMessage=static function(array $row) use ($feedText,$e,$tr): void {
    $body=$feedText($row['body'] ?? $row['message'] ?? $row['content'] ?? $row['description'] ?? '');
    if ($body==='') return;
    $brief=preg_replace('~\s+~u',' ',$body) ?? '';
    if (mb_strlen($brief)<=160 && substr_count($body,"\n")<3) {
        echo '<p class="wa-message">'.$e($body).'</p>';
        return;
    }
    if (mb_strlen($brief)>150) $brief=rtrim(mb_substr($brief,0,150)).'…';
    ?>
    <details class="wd-full-message">
        <summary><span class="wd-excerpt"><?=$e($brief)?></span>
            <span class="wd-more"><?=$tr?'Tam metni göster':'Show full text'?></span>
            <span class="wd-less"><?=$tr?'Daralt':'Collapse'?></span>
        </summary>
        <p class="wa-message"><?=$e($body)?></p>
    </details>
    <?php
};
$feedPager=static function(string $key) use ($icon,$t,$tr): void { ?>
    <nav class="wd-pager" aria-label="<?=$t($key)?>" data-feed-pages hidden
        data-size-label="<?=$tr?'Sayfa başına kayıt':'Items per page'?>" data-size-short="<?=$tr?'Kayıt':'Items'?>">
        <?=$icon('next')?>
    </nav>
<?php };
$listing=$data['supplier_tickets'];
$states=$groups=[];
$groupCounts=['wait'=>0,'answer'=>0,'closed'=>0];
$stateKey=static fn($status)=>strtolower(trim(ClientView::text($status??'','')));
$stateGroup=static fn($key)=>match($key) {
    'answered','staff-reply','admin-reply'=>'answer',
    'closed','resolved'=>'closed',
    default=>'wait',
};
$ticketStatus=static function($status,bool $badge=true) use ($tr,$stateKey,$stateGroup,$statusLabel): string {
    $key=$stateKey($status);
    $tone=match($stateGroup($key)) {'answer'=>'good','wait'=>'warn',default=>''};
    $label=match($key) {
        'open'=>$tr?'Açık':'Open',
        'answered','staff-reply','admin-reply'=>$tr?'WLS yanıtladı':'WLS replied',
        'customer-reply','customer reply','client-reply'=>$tr?'Yanıt bekliyor':'Awaiting reply',
        'in progress','in-progress','inprogress'=>$tr?'İşlemde':'In progress',
        'on hold','on-hold'=>$tr?'Beklemede':'On hold',
        'closed'=>$tr?'Kapalı':'Closed',
        'resolved'=>$tr?'Çözüldü':'Resolved',
        ''=>$tr?'Durum yok':'No status',
        default=>$statusLabel($status),
    };
    return $badge?'<span class="wa-badge" data-tone="'.$tone.'">'.$label.'</span>':$label;
};
$deskTime=static function($date) use ($tr,$e): string {
    if (!is_string($date) || !preg_match('~^(\d{4})-(\d\d)-(\d\d)(?:[ T](\d\d:\d\d)(?::\d\d)?)?~',$date,$m)
        || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) return '';
    $short=$tr?"$m[3].$m[2].$m[1]":"$m[1]-$m[2]-$m[3]";
    return $e($short.(isset($m[4])?' · '.$m[4]:''));
};
$thread=$data['thread'] ?? null;
$ticketNumber=$thread['ticket']['ticket_number'] ?? '';
$linked=array_column($data['tickets'],null,'number');
$department=(int)($data['ticket_department']??0);
$departments=$data['departments']??[];
$departmentName=trim((string)($departments[$department]??''));
$ready=$department>0 && $departmentName!=='';
$manualTarget=!$department && !empty($data['can_notify']) && !empty($departments);
foreach ($listing ?? [] as $number=>$row) {
    $key=$stateKey($row['status']??'');
    if ($key!=='') $states[$key]=$row['status'];
    $groups[$number]=$stateGroup($key);
    ++$groupCounts[$groups[$number]];
}
if ($listing) {
    $rank=['answer'=>0,'wait'=>1,'closed'=>2];
    uasort($listing,static function($a,$b) use ($groups,$rank) {
        return $rank[$groups[$a['ticket_number']]]<=>$rank[$groups[$b['ticket_number']]]
            ?: strcmp((string)($b['lastreply']??$b['date']??''),(string)($a['lastreply']??$a['date']??''));
    });
}
?>
<div class="wd-desk wd-support" data-default-pane="<?=isset($data['article'])?'wd-news':($data['unread']?'wd-notifications':'wd-tickets')?>">
<nav class="wd-sections" aria-label="<?=$ui('Destek bölümleri','Support sections')?>">
    <a href="#wd-tickets"><?=$icon('support')?><?=$ui('WLS talepleri','WLS tickets')?><?php if (is_array($listing)): ?><span><?=count($listing)?></span><?php endif ?></a>
    <a href="#wd-forward"><?=$icon('renewals')?><?=$ui('WISECP iletimi','WISECP forwarding')?><span><?=count($data['tickets'])?></span></a>
    <?php if ($data['can_notify']): ?>
        <a href="#wd-notifications"><?=$icon('alerts')?><?=$ui('Hesap bildirimleri','Account notices')?><?php if (!empty($data['notification_count'])): ?><span class="wd-unread"><?=(int)$data['notification_count']?> <?=$ui('yeni','unread')?></span><?php endif ?></a>
    <?php endif ?>
    <a href="#wd-news"><?=$icon('folder')?><?=$ui('Haberler','News')?></a>
</nav>
<div id="wd-tickets" class="wd-workspace" data-desk-pane tabindex="-1">
<section class="wa-panel wd-sheet wd-register wd-inbox" aria-label="<?=$t('supplier_tickets')?>">
    <div class="wa-heading">
        <h3><?=$icon('inbox')?><?=$ui('Gelen kutusu','Inbox')?></h3>
        <button type="button" class="wls-btn wls-btn-primary" data-desk-compose aria-haspopup="dialog" aria-controls="wd-compose-dialog"><?=$icon('brand')?><?=$ui('Yeni talep','New ticket')?></button>
    </div>
    <?php if (!$listing): ?>
        <div class="wd-blank">
            <?=$icon($listing===null?'alert':'inbox')?>
            <strong><?=$listing===null?$ui('Talepler yüklenemedi','Could not load tickets'):$ui('Henüz talep yok','No tickets yet')?></strong>
            <?php if ($listing===null): ?><a class="wd-inline" href="<?=$href([])?>#wd-tickets"><?=$ui('Tekrar dene','Try again')?></a>
            <?php else: ?><p><?=$ui('WLS ekibine yazmak için Yeni talep’i seçin.','Choose New ticket to contact the WLS team.')?></p><?php endif ?>
        </div>
    <?php else: ?>
        <div class="wd-ticket-filters">
            <label><?=$icon('search')?><input type="search" data-filter aria-label="<?=$ui('Talep numarası, konu veya bölüm ara','Search ticket number, subject or department')?>" placeholder="<?=$ui('Numara veya konu ara','Number or subject')?>"></label>
            <select data-filter-state aria-label="<?=$t('status')?>">
                <option value=""><?=$t('all_states')?></option>
                <?php foreach ($states as $key=>$status): ?>
                    <option value="<?=$e($key)?>"><?=$ticketStatus($status,false)?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="wa-scroll" tabindex="0" role="region" aria-label="<?=$t('supplier_tickets')?>">
            <table id="wd-ticket-list" class="pricing-table wa-responsive" aria-label="<?=$t('supplier_tickets')?>">
                <tbody>
                <?php foreach ($listing as $row):
                    $number=$row['ticket_number'];
                    $ticketLink=$href(['ticket_number'=>$number]).'#wd-thread';
                    $active=$ticketNumber===$number;
                    $stamp=$deskTime($row['lastreply'] ?? '') ?: $deskTime($row['date'] ?? '');
                    $subject=trim((string)($row['subject']??'')) ?: ($tr?'Konusuz talep':'Untitled ticket');
                    $dept=trim((string)($row['deptname']??''));
                    ?>
                    <tr data-state="<?=$e($stateKey($row['status']??''))?>" <?=$active?'class="wa-selected"':''?>>
                        <td><a class="wd-conversation" href="<?=$ticketLink?>" <?=$active?'aria-current="page"':''?>>
                            <span class="wd-ticket-meta"><b>#<?=$e($number)?></b><?=$ticketStatus($row['status']??'')?></span>
                            <strong><?=$e($subject)?></strong>
                            <span class="wd-ticket-meta"><span><?=$e($dept?:($tr?'Bölüm belirtilmedi':'No department'))?></span>
                                <?php if ($stamp): ?><time title="<?=$t('ticket_last')?>"><?=$stamp?></time><?php endif ?>
                            </span>
                        </a></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
        <nav class="wd-pager" aria-label="<?=$t('supplier_tickets')?>" hidden
            data-size-label="<?=$ui('Sayfa başına talep','Tickets per page')?>" data-size-short="<?=$ui('Satır','Rows')?>">
            <?=$icon('next')?>
        </nav>
        <div class="wd-blank" data-no-rows role="status" hidden>
            <strong><?=$t('no_matches')?></strong>
            <button class="wa-row-link" type="button" data-reset-inbox><?=$ui('Filtreleri temizle','Clear filters')?></button>
        </div>
    <?php endif ?>
</section>
<?php if ($thread):
    $ticket=$thread['ticket'];
    $ref=['ticket_number'=>$ticketNumber];
    $closed=$stateKey($ticket['status']??'')==='closed';
?>
<section class="wa-panel wd-sheet wd-thread" id="wd-thread" tabindex="-1" data-thread-view>
    <header class="wd-thread-head">
        <div class="wd-ticket-meta">
            <strong>#<?=$e($ticketNumber)?></strong>
            <?=$ticketStatus($ticket['status']??'')?>
            <a class="wd-inline" href="<?=$href([])?>#wd-tickets"><?=$icon('back')?><?=$t('ticket_back')?></a>
        </div>
        <h3><?=$e(SupportDesk::displayText($ticket['subject'] ?? ''))?></h3>
        <div class="wd-ticket-meta">
            <span><?=$e(isset($ticket['deptname']) ? SupportDesk::displayText($ticket['deptname']) : ($listing[$ticketNumber]['deptname']??'WLS'))?></span>
            <?php if (isset($linked[$ticketNumber])): ?>
                <a href="<?=$record('tickets',(int)$linked[$ticketNumber]['ticket'])?>">WISECP #<?=(int)$linked[$ticketNumber]['ticket']?></a>
            <?php endif ?>
            <?php if (!$closed): ?><a class="wd-inline" href="#wd-reply"><?=$icon('brand')?><?=$ui('Yanıt yaz','Write a reply')?></a><?php endif ?>
        </div>
    </header>
    <div class="wd-transcript" role="region" tabindex="0" aria-label="<?=$ui('Talep yazışmaları','Conversation')?>">
        <?php foreach (array_merge([$ticket],$thread['replies']) as $idx=>$message):
            $staff=$idx!==0 && in_array(strtolower($message['type'] ?? ''),['admin','staff'],true);
            $author=$idx===0?'ticket_original':($staff?'ticket_staff':'ticket_customer'); ?>
            <article class="wd-entry wd-bubble" data-author="<?=$staff?'wls':'reseller'?>">
                <div class="wa-heading">
                    <strong><?=$icon($staff?'support':'brand')?><?=$t($author)?></strong>
                    <time><?=$deskTime($message['date'] ?? '')?></time>
                </div>
                <p class="wa-message"><?=$e(SupportDesk::displayText($message['body'] ?? ''))?></p>
                <?php foreach ($message['files'] as $file) {
                    $start($ref+['file'=>$file],'wd-download');
                    echo '<span>'.$icon('download').$e($file).'</span>';
                    $end('ticket-file');
                } ?>
            </article>
        <?php endforeach; ?>
    </div>
    <?php if (!$closed): ?>
        <div id="wd-reply" tabindex="-1">
            <?php $start($ref,'wd-compose'); ?>
            <label><?=$ui('WLS ekibine yanıt','Reply to WLS')?><textarea required rows="3" maxlength="10000" name="body" placeholder="<?=$ui('Parola veya erişim anahtarı paylaşmayın.','Do not share passwords or access keys.')?>"></textarea></label>
            <?php $end('ticket-reply'); ?>
        </div>
    <?php else: ?>
        <p class="wa-muted"><?=$ui('Bu talep kapalı. Yeni bir yanıt göndermek için talebi yeniden açın.','This ticket is closed. Reopen it to send a reply.')?></p>
    <?php endif ?>
    <?php $start($ref,'wd-action');
    if ($closed) $end('ticket-open');
    else $end('ticket-close'); ?>
</section>
<?php else: ?>
<section class="wa-panel wd-sheet wd-unselected">
    <div>
        <span class="wd-welcome-icon"><?=$icon('support')?></span>
        <h3><?=$ui('Görüşmeyi açmak için bir talep seçin','Select a ticket to open the conversation')?></h3>
        <p><?=$ui('WLS ekibine yanıt verebilir, ekleri indirebilir veya kapalı bir talebi yeniden açabilirsiniz. Buradaki mesajlar müşteriye gönderilmez.','Reply to WLS, download attachments or reopen a closed ticket. Messages here are not sent to your customer.')?></p>
        <?php if ($listing): ?>
        <dl class="wd-ticket-summary">
            <div><dt><?=$ui('WLS yanıtladı','WLS replied')?></dt><dd><?=$groupCounts['answer']?></dd></div>
            <div><dt><?=$ui('Açık / bekleyen','Open or waiting')?></dt><dd><?=$groupCounts['wait']?></dd></div>
            <div><dt><?=$ui('Kapalı','Closed')?></dt><dd><?=$groupCounts['closed']?></dd></div>
        </dl>
        <?php endif ?>
        <a href="#wd-forward" class="wd-inline"><?=$ui('Mevcut bir WISECP talebini ilet','Forward an existing WISECP ticket')?><?=$icon('arrow-right')?></a>
    </div>
</section>
<?php endif ?>
<dialog class="wd-compose-dialog" id="wd-compose-dialog" aria-labelledby="wd-compose-heading">
    <div class="wa-heading">
        <h3 id="wd-compose-heading"><?=$icon('brand')?><?=$t('new_ticket')?></h3>
        <button type="button" class="wa-row-link" data-dismiss-compose aria-label="<?=$ui('Kapat','Close')?>"><?=$icon('x-circle')?></button>
    </div>
    <?php if ($departments): ?>
        <p class="wa-muted"><?=$t('ticket_guidance')?></p>
        <?php $start([],'wd-compose'); $select('dept_id',$departments,$department); ?>
        <label><?=$t('ticket_subject')?><input name="subject" maxlength="150" required placeholder="<?=$ui('Sorunu kısaca özetleyin','Summarize the issue')?>"></label>
        <?php $compose(); $end('ticket-create'); ?>
    <?php else: ?>
        <p><?=$ui('Destek bölümleri yüklenemedi. Sayfayı yenileyip tekrar deneyin.','Support departments could not be loaded. Refresh the page and try again.')?></p>
    <?php endif ?>
</dialog>
</div>
<section class="wa-panel wd-sheet wd-forward" id="wd-forward" data-desk-pane tabindex="-1">
    <div class="wa-heading">
        <h3><?=$icon('renewals')?><?=$t('linked_tickets')?></h3>
        <?php if (!empty($prefsRevision)): ?><span class="wa-badge"><?=$ui('İletilen talep','Forwarded tickets')?> · <?=count($linked)?></span>
        <?php elseif (!empty($settingsUrl)): ?><a href="<?=$settingsUrl?>" class="wd-inline"><?=$icon('system')?><?=$ui('İletim ayarlarını düzenle','Edit forwarding settings')?></a><?php endif ?>
    </div>
    <?php if (!empty($prefsRevision)): require __DIR__.'/preferences.php'; else: ?>
    <div class="wd-forward-state">
        <div><span><?=$t('auto_forward_tickets')?></span>
            <strong class="wa-badge" data-tone="<?=$data['auto_forward_tickets']?'good':''?>"><?=$data['auto_forward_tickets']?$ui('Açık','On'):$ui('Kapalı','Off')?></strong>
        </div>
        <div><span><?=$t('ticket_department')?></span>
            <strong><?=$ready?$e($departmentName).' · #'.$department:($department?$ui('Doğrulanamadı','Not verified'):($manualTarget?$ui('Talep başına seç','Choose per ticket'):$ui('Seçilmedi','Not selected')))?></strong>
        </div>
        <div><span><?=$ui('İletilen talep','Forwarded tickets')?></span><strong><?=count($linked)?></strong></div>
    </div>
    <?php endif ?>
    <ol class="wd-steps">
        <li><strong><?=$ui('Talebi seçin','Select a ticket')?></strong><p><?=$ui('Müşterinin bu hesaba bağlı bir hizmet için açtığı WISECP talebini bulun.','Find the customer’s WISECP ticket for a service linked to this account.')?></p></li>
        <li><strong><?=$ui('İçeriği kontrol edin','Review the content')?></strong><p><?=$ui('Konu, WLS hizmet numarası ve müşterinin ilk mesajı iletilir. Ekler ve özel notlar gönderilmez.','WLS receives the subject, WLS service number and the customer’s first public message. Attachments and private notes stay in WISECP.')?></p></li>
        <li><strong><?=$ui('Yanıtı inceleyin','Review the reply')?></strong><p><?=$ui('WLS yanıtları özel personel notu olarak eklenir. Müşteriye göndermek istediğiniz yanıtı WISECP’de siz yazın.','Replies from WLS become private staff notes. Write your customer-facing reply separately in WISECP.')?></p></li>
    </ol>
    <?php if ($data['auto_forward_tickets'] && $ready): ?>
        <p class="wd-hint"><?=$icon('info')?><?=$ui('Uygun yeni talepleri zamanlanmış görev iletir. Daha önce iletilen talepleri aşağıdaki listeden takip edin.','The scheduled task forwards eligible new tickets. Track previously forwarded tickets in the list below.')?></p>
    <?php endif ?>
    <?php if (!$ready && !$manualTarget): ?>
        <div class="wd-assist" data-department-required>
            <?=$icon('alert')?>
            <div>
                <strong><?=$department?$ui('WLS bölümünü doğrulayın','Verify the WLS department'):$ui('Önce hedef bölümü seçin','Choose a destination first')?></strong>
                <p><?=!empty($prefsRevision) ? $ui('Yukarıdan geçerli bir WLS bölümü seçip kaydedin. Bölümler yüklenmediyse sayfayı yenileyin.','Select and save a valid WLS department above. Refresh the page if the list is unavailable.') : $ui('WISECP sunucu ayarlarında WLS destek bölümü numarasını kaydedin. Otomatik iletim kapalıyken de tek tek talep gönderebilirsiniz.','Save the WLS support department ID in the WISECP server settings. You can forward individual tickets even when automatic forwarding is off.')?></p>
                <?php if ($departments): ?><div class="wd-departments"><?php foreach ($departments as $id=>$name): ?>
                    <span><?=$e($name)?> <b>#<?=(int)$id?></b></span>
                <?php endforeach ?></div><?php endif ?>
                <?php if (empty($settingsUrl)): ?><p><?=$ui('Ayarları değiştirmek için sunucu yöneticinize başvurun.','Ask your server administrator to update these settings.')?></p><?php endif ?>
            </div>
        </div>
    <?php else:
        $options=$data['local_options']??[];
        $start($ready?['forward_department'=>$department]:[],'wd-forward-form'); ?>
        <?php if ($ready): ?><input type="hidden" data-forward-target="<?=$e($departmentName)?> · #<?=$department?>"><?php endif ?>
        <div class="wd-forward-label"><strong><?=$ui('WISECP talebi ilet','Forward a WISECP ticket')?></strong>
            <?php if ($options): ?><button class="wa-row-link" type="button" data-toggle-lookup
                data-return="<?=$ui('Listeden seç','Choose from list')?>" data-number="<?=$ui('Numarayla gir','Enter a number')?>"><?=$ui('Numarayla gir','Enter a number')?></button><?php endif ?>
        </div>
        <?php if ($manualTarget): ?>
            <label><?=$ui('Bu talebin gönderileceği WLS bölümü','WLS department for this ticket')?>
                <select name="forward_department" required data-forward-department>
                    <option value=""><?=$ui('Bölüm seçin','Select a department')?></option>
                    <?php foreach ($departments as $id=>$name): if (trim($name)==='') continue; ?>
                        <option value="<?=(int)$id?>"><?=$e($name)?> · #<?=(int)$id?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <p class="wa-muted"><?=!empty($prefsRevision) ? $ui('Bu seçim yalnızca bu talep için geçerli. Varsayılan bölümü yukarıdan kaydedebilirsiniz.','This choice applies to this ticket only. Save a default department above.') : $ui('Bu seçim yalnızca bu talep için geçerli. Otomatik iletim için sunucu ayarlarında varsayılan bölümü kaydedin.', 'This choice applies to this ticket only. Set a default department in server settings for automatic forwarding.')?></p>
        <?php endif ?>
        <?php if ($options): ?>
            <label data-pick-local><?=$ui('Son talepler','Recent tickets')?>
                <select name="ticket" data-local-ticket required>
                    <option value=""><?=$ui('İletilecek talebi seçin','Select a ticket to forward')?></option>
                    <?php foreach ($options as $id=>$title): ?>
                        <option value="<?=(int)$id?>" data-record="<?=$record('tickets',(int)$id)?>">#<?=(int)$id?><?=$title!==''?' · '.$e($title):''?></option>
                    <?php endforeach ?>
                </select>
            </label>
        <?php endif ?>
        <label data-enter-local <?=$options?'hidden':''?>><?=$ui('WISECP talep kimliği (ID)','WISECP ticket ID')?>
            <input inputmode="numeric" pattern="[1-9][0-9]{0,15}" name="ticket" required <?=$options?'disabled':''?> placeholder="<?=$ui('Talep bağlantısındaki sayısal ID','Numeric ID from the ticket link')?>">
        </label>
        <a class="wd-inline" data-check-local data-ticket-link="<?=$record('tickets',0)?>" target="_blank" rel="noopener noreferrer" hidden><?=$icon('eye')?><?=$ui('Talebi WISECP’de incele','Review ticket in WISECP')?> ↗</a>
        <p class="wa-muted"><?=$options?$ui('Bağlı hizmetlerin son 50 talebi arasından seçim yapın. Daha eski bir talep için bağlantısındaki ID’yi girin.','Choose an eligible ticket from the latest 50 for linked services. For older tickets, enter the ID from the ticket link.'):$ui('Seçilebilecek güncel bir talep yok. Bağlı hizmete ait bir WISECP talebinin ID’sini girebilirsiniz.','No recent ticket is available to select. Enter a WISECP ticket ID for a linked service.')?></p>
        <?php $end('forward'); ?>
    <?php endif ?>
    <div class="wd-forward-log">
        <h3><?=$ui('İletim geçmişi','Forwarding history')?></h3>
        <?php if (!$linked): ?>
            <p class="wa-muted"><?=$ui('Bu hesapta görebildiğiniz iletilmiş bir talep yok. İlk iletimden sonra WISECP ve WLS talep numaraları burada birlikte görünür.','No forwarded tickets are visible in this account. After forwarding, both ticket numbers appear here.')?></p>
        <?php else: ?>
            <div class="wa-scroll" tabindex="0" role="region" aria-label="<?=$t('linked_tickets')?>">
                <table class="pricing-table wa-responsive">
                    <thead><tr><th><?=$t('ticket')?></th><th><?=$ui('WLS talebi','WLS ticket')?></th><th><?=$ui('WLS durumu','WLS status')?></th><th><?=$ui('Özel notlar','Private notes')?></th></tr></thead>
                    <tbody>
                    <?php foreach ($linked as $item):
                        $localId=(int)$item['ticket'];
                        $supplier=$listing[$item['number']]??null; ?>
                        <tr>
                            <td data-label="<?=$t('ticket')?>"><a href="<?=$record('tickets',$localId)?>">#<?=$localId?><?=!empty($item['title'])?' · '.$e($item['title']):''?></a></td>
                            <td data-label="<?=$ui('WLS talebi','WLS ticket')?>">
                                <?php if ($supplier): ?><a href="<?=$href(['ticket_number'=>$item['number']])?>#wd-thread">#<?=$e($item['number'])?></a>
                                <?php else: ?>#<?=$e($item['number'])?><?php endif ?>
                            </td>
                            <td data-label="<?=$ui('WLS durumu','WLS status')?>"><?=$ticketStatus($supplier['status']??$item['status']??'')?></td>
                            <td data-label="<?=$ui('Özel notlar','Private notes')?>">
                                <?php $start(['ticket'=>$localId],'wd-apply-notes');
                                $end('ticket-sync'); ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        <?php endif ?>
    </div>
</section>
<?php if ($data['can_notify']): ?>
<section class="wa-panel wd-sheet wd-notices" id="wd-notifications" data-desk-pane tabindex="-1">
    <div class="wa-heading">
        <h3><?=$icon('alerts')?><?=$t('supplier_notifications')?></h3>
        <a class="wd-inline" href="<?=$href(['unread'=>(int)!$data['unread']])?>#wd-notifications"><?=$t($data['unread']?'notification_all':'notification_unread')?></a>
    </div>
    <?php if (!empty($data['notification_count'])) {
        $start(['unread'=>(int)$data['unread'],'notification_revision'=>$data['notification_revision']],'wa-notifications');
        $allPages=count($data['notifications'])>5 ? ($tr?' Tüm sayfalar dahildir.':' Includes all pages.') : '';
        echo '<input type="hidden" data-confirm-prompt="'.$e(sprintf($labels['notification_confirm_all'],$data['notification_count']).$allPages).'">';
        echo '<span class="wa-muted">'.$ui('Okunmamış','Unread').' ('.(int)$data['notification_count'].')</span>';
        $end('notification-ack-all');
    }
    ?>
    <?php if ($data['notifications']===null): ?>
        <p role="status"><?=$tr?'Bildirim listesine ulaşılamadı.':'Notifications could not be loaded.'?></p>
    <?php endif ?>
    <a class="wd-inline wd-refresh" data-notice-refresh href="<?=$href(['unread'=>(int)$data['unread']])?>#wd-notifications"<?=$data['notifications']===null?'':' hidden'?>><?=$icon('refresh')?><?=$tr?'Bildirimleri yenile':'Refresh notifications'?></a>
    <?php if ($data['notifications']===[]): $note('empty'); elseif ($data['notifications']): ?>
    <div class="wd-feed" id="wd-notification-list" tabindex="-1">
    <?php $position=0; foreach ($data['notifications'] as $row): $position++; $title=$feedTitle($row); ?>
        <article class="wd-entry">
            <div class="wa-heading">
                <strong><?=$title?></strong>
                <span class="wa-muted"><?=$e($feedText($row['date'] ?? ''))?></span>
            </div>
            <?php $feedMessage($row); ?>
            <?php if (in_array($row['seen'] ?? null,[false,null,0,'0'],true)):
                $start(['notification_id'=>$row['id']],'wd-ack'); ?>
                <button class="wls-btn wls-btn-secondary" type="submit" value="notification-ack"
                    aria-label="<?=$t('notification-ack')?> · <?=$title?> · #<?=$position?>"><?=$icon('check')?><?=$t('notification-ack')?></button>
                <output aria-live="polite"></output>
                </form>
            <?php else: ?>
                <span class="wd-read"><?=$icon('check')?><?=$t('notification_read')?></span>
            <?php endif ?>
        </article>
    <?php endforeach ?>
    </div>
    <?php $feedPager('supplier_notifications'); endif ?>
</section>
<?php endif ?>
<section class="wa-panel wd-sheet wd-news" id="wd-news" data-desk-pane tabindex="-1">
    <h3><?=$icon('folder')?><?=$t('news')?></h3>
    <?php if (isset($data['article'])): $article=$data['article']; ?>
        <div class="wa-heading">
            <strong><?=$feedTitle($article)?></strong>
            <a class="wd-inline" href="<?=$href([])?>#wd-news"><?=$icon('back')?><?=$t('news_back')?></a>
        </div>
        <?php $feedMessage($article); ?>
    <?php elseif (!$data['news']): $note($data['news']===null?'unknown':'empty'); else: ?>
        <div class="wd-feed" id="wd-news-list" tabindex="-1">
        <?php foreach ($data['news'] as $row): ?>
            <a class="wd-story" href="<?=$href(['news_id'=>$row['id']])?>#wd-news">
                <strong><?=$feedTitle($row)?></strong>
                <span class="wa-muted"><?=$e($feedText($row['date'] ?? ''))?></span>
            </a>
        <?php endforeach ?>
        </div>
        <?php $feedPager('news'); ?>
    <?php endif ?>
</section>
</div>
