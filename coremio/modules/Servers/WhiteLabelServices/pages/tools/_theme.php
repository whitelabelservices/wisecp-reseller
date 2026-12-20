<?php
defined('CORE_FOLDER') or exit;
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$labels=$module->toolLabels();
$t=static fn($key)=>$h($labels[$key] ?? $key);
$brand=$data['brand'] ?? [];
$accent=preg_match('/^#[0-9a-f]{6}$/iD',$brand['color'] ?? '') ? $brand['color'] : '#4f46e5';
// Keep white text readable on both gradient stops, including very light reseller colors.
$rgb=array_map('hexdec',str_split(substr($accent,1),2));
$luminance=static function(array $colors): float {
    [$r,$g,$b]=array_map(static fn($x)=>$x<=10 ? $x/3294.6 : (($x/255+.055)/1.055)**2.4,$colors);
    return .2126*$r+.7152*$g+.0722*$b;
};
while ($luminance([$rgb[0]*.8+34,$rgb[1]*.8+34,$rgb[2]*.8+51])>.18) {
    $rgb=array_map(static fn($x)=>(int)floor($x*.94),$rgb);
}
$header=sprintf('#%02x%02x%02x',...$rgb);
$theme=in_array($brand['theme'] ?? '',['dark','light'],true) ? $brand['theme'] : '';
$locale=in_array($labels['locale'] ?? '',['tr','en','de','fr','es','ru','ar','az'],true)?$labels['locale']:'en';
$layout=in_array($brand['layout'] ?? '',['cards','topbar','compact'],true)?$brand['layout']:'cards';
$variant=in_array($brand['header'] ?? '',['gradient','solid','minimal','glass'],true)?$brand['header']:'gradient';
$radius=in_array($brand['radius']??'', ['sharp','rounded','pill'],true)?$brand['radius']:'rounded';
$density=($brand['density']??'')==='compact'?'compact':'comfortable';
$hidden=is_array($brand['components'] ?? null)?$brand['components']:[];
$show=static fn(string $key):bool=>!in_array($key,$hidden,true);
$attributes='lang="'.$locale.'" dir="'.($locale==='ar'?'rtl':'ltr').'" data-layout="'.$layout.'" data-header="'.$variant.'"'
    .' data-radius="'.$radius.'" data-density="'.$density.'"'
    .($theme?' data-bs-theme="'.$theme.'"':'').' style="--wls-accent:'.$h($accent).';--header:'.$header.'"'
    .' data-success="'.$t('success').'" data-waiting="'.$t('pending').'" data-unknown="'.$t('unknown').'"'
    .' data-accepted="'.$t('accepted').'" data-copied="'.$t('copied').'" data-copy-hint="'.$t('copyHint').'" data-denied="'.$t('denied').'"';
$ipText=static fn(string $ip)=>str_replace(':',':<wbr>',$h($ip));
$copy=static function($value,string $label='') use ($h,$t,&$icon) {
    if ($value!=='') echo '<button type="button" class="wls-small" data-copy="'.$h($value).'" aria-label="'.$t('copy').' '.$h($label).'" title="'.$t('copy').'">'.$icon('copy').'</button>';
};
$banners=static function() use ($brand,$h,&$icon) {
    foreach ($brand['banners'] ?? [] as $message) {
        if (!is_array($message) || !is_string($message['text'] ?? null) || trim($message['text'])==='') continue;
        $level=in_array($message['level'] ?? '',['info','warning','danger','success'],true)?$message['level']:'info';
        echo '<div class="alert wls-notice alert-'.$level.'" role="'.($level==='danger'?'alert':'status').'">'
            .$icon($level).'<span dir="auto">'.$h($message['text']).'</span></div>';
    }
};
