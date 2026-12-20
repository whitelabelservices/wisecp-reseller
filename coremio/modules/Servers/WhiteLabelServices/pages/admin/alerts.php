<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

$alerts=$data['alerts'];
$events=$alerts['events'] ?? [];
$channels=$alerts['channels'] ?? [];
$tr=$language==='tr';
$drift=$data['exchangeThreshold'] ?? 1;
$percent=$tr?'%'.str_replace('.',',',(string)$drift):$drift.'%';
$eventInfo=[
    'balance'=>['finance',$ui('Düşük bakiye','Low balance'),$ui('Bayi bakiyesi belirlediğiniz tutarın altına düştüğünde.','When your reseller balance drops below the amount you set.')],
    'overdue'=>['clock',$ui('Geciken kurulum','Delayed setup'),$ui('Sanal makine oluşturma işlemi inceleme gerektirdiğinde.','When a virtual machine needs attention during setup.')],
    'cancellation'=>['x-circle',$ui('İptal talebi','Cancellation request'),$ui('Bir hizmetin iptali için işlem yapmanız gerektiğinde.','When a service cancellation needs your attention.')],
    'upgrade'=>['upgrades',$ui('Paket değişikliği','Plan change'),$ui('Paket, kaynak veya dönem değişikliği kontrol beklediğinde.','When a plan, resource or billing cycle change needs review.')],
    'exchange'=>['rising',$ui('Döviz kuru','Exchange rate'),$ui('Günlük kontrolde kur bulunamazsa veya katalog kurundan en az '.$percent.' saparsa.','If the daily check finds a missing rate or a change of at least '.$percent.' from the catalog rate.')],
    'renewal'=>['renewals',$ui('Yenileme ve fatura','Renewal and invoice'),$ui('Bir yenileme ya da sağlayıcı faturası kontrol beklediğinde.','When a renewal or provider invoice needs review.')],
    'support'=>['support',$ui('Destek yanıtı','Support reply'),$ui('İlettiğiniz talebe gelen yanıt WISECP’ye özel not olarak eklendiğinde.','When a reply to a forwarded ticket is added as a private note in WISECP.')],
    'version'=>['updates',$ui('Sürüm değişikliği','Version change'),$ui('Kurulu modülün sürümü değiştiğinde.','When the installed module version changes.')],
];
$channelInfo=[
    'native'=>['WISECP',$ui('Personel panelinde genel bir uyarı gösterir. Ayrıntılar Sistem ekranındadır.','Shows a general staff alert. Find the event in System.'),[]],
    'slack'=>['Slack',$ui('Seçtiğiniz Slack kanalına mesaj gönderir.','Posts messages to your Slack channel.'),['slack'=>$ui('Slack gelen webhook adresi','Slack incoming webhook URL')]],
    'discord'=>['Discord',$ui('Bağladığınız Discord kanalına mesaj gönderir.','Posts messages to your Discord channel.'),['discord'=>$ui('Discord webhook adresi','Discord webhook URL')]],
    'telegram'=>['Telegram',$ui('Botunuzla bir sohbete veya gruba gönderir.','Uses your bot to send to a chat or group.'),['telegram'=>$ui('Telegram bot anahtarı','Telegram bot token'),'chat_id'=>$t('chat_id')]],
    'webhook'=>['Webhook',$ui('Kendi uygulamanıza imzalı bir bildirim gönderir.','Sends a signed notification to your application.'),['webhook'=>$ui('HTTPS adresi','HTTPS URL'),'secret'=>$t('secret')]],
];
$instructions=[
    'slack'=>$ui('Slack’te gelen webhook için hedef kanalı seçin. Oluşturulan HTTPS adresini buraya yapıştırın.','Choose the destination channel for the incoming webhook in Slack. Paste its HTTPS URL here.'),
    'discord'=>$ui('Discord kanalının entegrasyonlarından bir webhook oluşturun ve adresini kopyalayın.','Create a webhook in the Discord channel integrations and copy its URL.'),
    'telegram'=>$ui('Botla sohbet başlatın veya botu gruba ekleyin. Bot anahtarını ve sayısal sohbet kimliğini girin.','Start a chat with the bot or add it to a group. Enter its token and the numeric chat ID.'),
    'webhook'=>$ui('Uygulamanızın HTTPS adresini ve en az 32 karakterlik, boşluksuz imza anahtarını girin.','Enter your application’s HTTPS URL and a signing key of at least 32 characters without spaces.'),
];
$canTest=\Admin::isPrivilege(['AUTOMATION_SETTINGS']);
$start([],'bs-alert-form');
?>
<div class="bs-config" data-alert-settings>
    <div class="bs-pair">
        <section class="bs-panel" aria-labelledby="bs-events-title">
            <div class="bs-heading">
                <h3 id="bs-events-title"><?=$icon('alerts')?><?=$ui('Bildirilecek olaylar','Events to monitor')?></h3>
                <span class="bs-count" data-alert-count="events"><?=count($events)?> / <?=count(AdminActions::EVENTS)?></span>
            </div>
            <div class="bs-options">
                <?php foreach (AdminActions::EVENTS as $key): [$glyph,$caption,$desc]=$eventInfo[$key]; ?>
                    <div class="bs-row">
                        <label class="wa-check bs-option">
                            <span class="bs-mark"><?=$icon($glyph)?></span>
                            <span class="bs-copy"><strong><?=$caption?></strong><small><?=$desc?></small></span>
                            <input type="checkbox" name="events[]" value="<?=$key?>" data-alert-event="<?=$key?>" autocomplete="off" <?=in_array($key,$events,true)?'checked':''?>>
                        </label>
                        <?php if ($key==='balance'): ?>
                        <label class="bs-amount">
                            <span><?=$t('threshold')?></span>
                            <span><input type="text" inputmode="decimal" maxlength="14" pattern="[0-9]{1,11}([.,][0-9]{1,2})?" required name="threshold"
                                title="<?=$ui('Pozitif bir tutar veya sıfır girin. En fazla iki ondalık basamak kullanın.','Enter a non-negative amount with up to two decimal places.')?>" value="<?=$e($alerts['threshold'] ?? 0)?>">
                            <b><?=$e($data['alertCurrency'] ?: ($tr?'Hesap para birimi':'Account currency'))?></b></span>
                        </label>
                        <?php elseif ($key==='exchange' && $this->allowed('catalog')): ?>
                            <a class="bs-shortcut" href="<?=$href(['tab'=>'catalog'])?>#pricing-policy"><?=$ui('Kur eşiğini düzenle','Edit exchange threshold')?><?=$icon('arrow-right')?></a>
                        <?php endif ?>
                    </div>
                <?php endforeach ?>
            </div>
        </section>
        <div class="bs-destinations">
            <section class="bs-panel" aria-labelledby="bs-channels-title">
                <div class="bs-heading">
                    <h3 id="bs-channels-title"><?=$icon('link')?><?=$ui('Gönderim kanalları','Delivery channels')?></h3>
                    <span class="bs-count" data-alert-count="channels"><?=count($channels)?> / <?=count(AdminActions::CHANNELS)?></span>
                </div>
                <div class="bs-options">
                    <?php foreach (AdminActions::CHANNELS as $channel):
                        [$name,$description,$fields]=$channelInfo[$channel];
                        $configured=$fields && !array_diff(array_keys($fields),array_keys(array_filter($data['savedFields'])));
                    ?>
                    <div class="bs-row bs-channel">
                        <label class="wa-check bs-option">
                            <span class="bs-copy"><strong><?=$e($name)?></strong><small><?=$description?></small></span>
                            <input type="checkbox" name="channels[]" value="<?=$channel?>" data-alert-channel="<?=$channel?>" data-target-name="<?=$e($name)?>"
                                autocomplete="off" <?=in_array($channel,$channels,true)?'checked':''?>>
                        </label>
                        <?php if (!$fields && $this->allowed('system')): ?>
                            <a class="bs-shortcut" href="<?=$href(['tab'=>'system'])?>#ws-inbox"><?=$ui('Bildirim geçmişi','Notification history')?><?=$icon('arrow-right')?></a>
                        <?php elseif ($fields): ?>
                        <details class="bs-credentials" data-alert-credentials="<?=$channel?>">
                            <summary aria-label="<?=$e($name)?> · <?=$ui('Bağlantı ayarları','Connection settings')?>">
                                <span><?=$ui('Bağlantı ayarları','Connection settings')?></span>
                                <span data-field-state="<?=$configured?'saved':'empty'?>"><?=$configured?$ui('Kayıtlı','Saved'):$ui('Kurulmadı','Not set up')?></span>
                                <?=$icon('next')?>
                            </summary>
                            <div class="bs-fields">
                                <p><?=$instructions[$channel]?></p>
                                <?php foreach ($fields as $fieldKey=>$fieldTitle): $saved=!empty($data['savedFields'][$fieldKey]); ?>
                                <label><?=$fieldTitle?>
                                    <input type="password" name="<?=$fieldKey?>" autocomplete="new-password" spellcheck="false"
                                        data-saved="<?=$saved?'1':'0'?>" maxlength="2048" <?=$fieldKey==='secret'?'minlength="32"':''?>
                                        pattern="<?=match ($fieldKey) {
                                            'chat_id'=>'-?[0-9]+', 'telegram'=>'[0-9]+:[A-Za-z0-9_\x2D]+', 'secret'=>'\S+', default=>'https://\S+'
                                        }?>" title="<?=$instructions[$channel]?>"
                                        placeholder="<?=$saved?$ui('Kayıtlı değeri korumak için boş bırakın','Leave blank to keep the saved value'):$ui('Henüz kayıtlı değil','No value saved yet')?>">
                                </label>
                                <?php endforeach ?>
                                <p><?=$ui('Alanları boş bırakırsanız kayıtlı bilgiler korunur. Kanalın işaretini kaldırmak gönderimi durdurur.','Blank fields keep saved credentials. Uncheck this channel to stop delivery.')?></p>
                            </div>
                        </details>
                        <?php endif ?>
                    </div>
                    <?php endforeach ?>
                </div>
                <div class="bs-channel-note"><?=$icon('firewall')?><p><?=$ui('Her olay seçili tüm kanallara gider. Dış kanallar hizmet veya talep numarası alabilir. Yalnızca yetkili kişilerin eriştiği kanalları seçin.','Each event goes to every selected channel. External messages may include service or ticket numbers. Only select destinations accessible to authorized staff.')?></p></div>
            </section>
        </div>
    </div>
    <div class="bs-save">
        <p role="status" data-alert-state></p>
        <button class="wls-btn wls-btn-primary" value="alerts" type="submit"><?=$ui('Ayarları kaydet','Save settings')?></button>
        <output aria-live="polite"></output>
    </div>
</div>
</form>
<?php if ($canTest):
    $start([],'bs-test-form');
?>
<div data-alert-test class="bs-test">
    <div>
        <h3><?=$icon('bolt')?><?=$ui('Teslimatı sına','Test delivery')?></h3>
        <p data-alert-targets><?=$channels?$ui('Kayıtlı kanallar','Saved channels').' · '.$e(implode(', ',array_map(static fn($key)=>$channelInfo[$key][0],array_intersect(AdminActions::CHANNELS,$channels)))):$ui('Önce bir kanal seçip ayarları kaydedin.','Select a channel and save your settings first.')?></p>
    </div>
    <button type="submit" class="wls-btn wls-btn-secondary" value="test" <?=$channels?'':'disabled'?>><?=$t('test')?></button>
    <output data-alert-results aria-live="polite" aria-atomic="true" aria-label="<?=$ui('Kanal sonuçları','Channel results')?>"></output>
</div>
</form>
<?php endif ?>
