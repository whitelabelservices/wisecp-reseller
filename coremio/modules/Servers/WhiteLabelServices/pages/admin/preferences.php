<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
if (empty($prefsRevision)) return;
[$wpToggle,$wpEnabled,$wpTitle]=match($prefsArea) {
    'helpdesk'=>['auto_forward_tickets',!empty($data['auto_forward_tickets']),$t('auto_forward_tickets')],
    'renewal'=>['auto_renew',$autoRenew,$t('auto_renew')],
    'billing'=>['auto_credit',$auto,$ui('Bakiyeden otomatik ödeme','Automatic credit payments')],
};
?>

<form method="post" class="wa-form wp-settings" data-settings="<?=$prefsArea?>" id="wp-<?=$prefsArea?>" <?=$prefsArea==='helpdesk'?'':'hidden'?>>
    <input type="hidden" name="settings_revision" value="<?=$e($prefsRevision)?>">
    <div class="wp-fields">
        <label class="wp-toggle">
            <span><?=$wpTitle?></span>
            <span class="wp-state">
                <input type="checkbox" name="<?=$wpToggle?>" value="1" role="switch" aria-label="<?=$wpTitle?>" <?=$wpEnabled?'checked':''?> autocomplete="off">
                <span class="wp-track" aria-hidden="true"></span>
                <strong data-pref-status data-on="<?=$ui('Açık','On')?>" data-off="<?=$ui('Kapalı','Off')?>"><?=$wpEnabled?$ui('Açık','On'):$ui('Kapalı','Off')?></strong>
            </span>
        </label>
        <?php if ($prefsArea==='helpdesk'): ?>
        <label><?=$t('ticket_department')?>
            <select name="ticket_department" data-target-error="<?=$ui('Otomatik iletim için bir WLS bölümü seçin.','Choose a WLS department for automatic forwarding.')?>">
                <option value=""><?=$ui('Her talepte seç','Choose for each ticket')?></option>
                <?php if ($department && !$ready): ?><option value="<?=$department?>" selected data-unverified><?=$ui('Doğrulanamadı','Not verified')?> · #<?=$department?></option><?php endif ?>
                <?php foreach ($departments as $wpId=>$wpName): if (!(int)$wpId || trim($wpName)==='') continue; ?>
                    <option value="<?=(int)$wpId?>" <?=(int)$wpId===$department?'selected':''?>><?=$e($wpName)?> · #<?=(int)$wpId?></option>
                <?php endforeach ?>
            </select>
        </label>
        <div class="wp-context" aria-live="polite">
            <p data-pref-when="on"><?=$ui('Yeni ve uygun müşteri taleplerinin ilk mesajı, konusu ve WLS hizmet numarası seçilen bölüme otomatik gönderilir. Hassas bilgi filtresi her özel bilgiyi yakalayamaz. Önceden incelemek için otomatik iletimi kapatın.','Eligible new customer tickets automatically share the first message, subject and WLS service number with the selected department. Filtering can miss sensitive information. Turn off automatic forwarding to review each message first.')?></p>
            <p data-pref-when="off"><?=$ui('Talepleri siz gönderirsiniz. İsterseniz her gönderimde bölüm seçebilir veya sabit bir bölüm kaydedebilirsiniz.','You decide which tickets to send. Choose a department each time or save a default here.')?></p>
        </div>
        <?php elseif ($prefsArea==='renewal'): ?>
        <label><?=$t('cancel_mode')?>
            <select name="cancel_mode">
                <?php foreach (['manual','auto','disabled'] as $wpOption): ?>
                    <option value="<?=$wpOption?>" <?=$mode===$wpOption?'selected':''?>><?=$t($wpOption)?></option>
                <?php endforeach ?>
            </select>
        </label>
        <div class="wp-context" aria-live="polite">
            <p data-pref-when="on"><?=$ui('Ödenmiş uygun yenilemeler WLS’ye otomatik iletilir.','Eligible paid renewals go to WLS automatically.')?></p>
            <p data-pref-when="off"><?=$ui('Ödenen yenilemeleri siz takip edersiniz.','You handle paid renewals manually.')?></p>
            <p data-pref-mode="manual"><?=$ui('İptal, siz onaylayana kadar bekler.','Cancellations wait for your approval.')?></p>
            <p data-pref-mode="auto"><?=$ui('WISECP hizmeti sonlandırdığında iptal ayrıca onay alınmadan WLS’ye iletilebilir.','When WISECP terminates a service, cancellation may go to WLS without further approval.')?></p>
            <p data-pref-mode="disabled"><?=$ui('İptal WLS’ye gönderilmez. WLS ücretleri devam edebilir.','Cancellations stay in WISECP. WLS charges may continue.')?></p>
        </div>
        <?php else: ?>
        <input type="hidden" name="credit_currency" value="<?=$e($currency)?>">
        <?php foreach (['credit_cap','order_cap'] as $wpKey): ?>
        <label><?=$t($wpKey)?>
            <span class="wp-money">
                <input name="<?=$wpKey?>" type="text" inputmode="decimal" pattern="[0-9]{1,11}([.,][0-9]{1,2})?" maxlength="14" required
                    title="<?=$ui('0 veya pozitif bir tutar girin. En fazla iki ondalık basamak kullanın.','Enter zero or a positive amount, with up to two decimal places.')?>"
                    data-positive="<?=$ui('Otomatik ödeme için sıfırdan büyük bir fatura sınırı girin.','Set an invoice limit above zero to enable automatic payments.')?>"
                    value="<?=$e($data['fields'][$wpKey]??'0')?>">
                <span><?=$e($currency)?></span>
            </span>
        </label>
        <?php endforeach ?>
        <div class="wp-context" aria-live="polite">
            <p data-pref-when="on"><?=$ui('Uygun faturalar belirttiğiniz sınıra kadar WLS bakiyenizden ödenebilir.','Eligible invoices up to your limit may be paid from WLS credit.')?></p>
            <p data-pref-when="off"><?=$ui('Modül açık faturalara otomatik bakiye uygulamaz.','The module will not apply credit automatically to open invoices.')?></p>
            <p><?=$ui('WLS, otomatik ödeme kapalıyken de yeni sipariş tutarını bakiyeden düşebilir. İlk sipariş sınırı için 0 girerseniz teklif kontrolü yapılmaz.','WLS may debit new orders even with automatic payments off. Enter 0 for the first order limit to skip the quote check.')?></p>
        </div>
        <?php endif ?>
    </div>
    <div class="wp-footer">
        <span class="wp-draft" role="status" hidden><?=$prefsArea==='helpdesk'
            ? $ui('Talep göndermeden önce değişiklikleri kaydedin veya geri alın.','Save or discard your changes before forwarding a ticket.')
            : $ui('Kaydedilmemiş değişiklikler','Unsaved changes')?></span>
        <button type="button" class="wc-shortcut" data-pref-reset><?=$ui('Vazgeç','Cancel')?></button>
        <button type="submit" class="wls-btn wls-btn-primary" value="settings-<?=$prefsArea?>"><?=$ui('Ayarları kaydet','Save settings')?></button>
    </div>
    <output aria-live="polite"></output>
</form>
