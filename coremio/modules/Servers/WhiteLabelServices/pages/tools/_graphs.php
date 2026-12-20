<?php
defined('CORE_FOLDER') or exit;
$reading=static function($value) use($locale): string {
    $number=(string)round($value,2);
    return $locale==='tr'?str_replace('.',',',$number):$number;
};
$periods=['hour','day','week','month','year'];
$metricLabels=['cpu'=>'cpuUsage','mem'=>'ram','disk'=>'disk','diskread'=>'diskread','diskwrite'=>'diskwrite','netin'=>'netin','netout'=>'netout'];
?>
<div class="wls-line" data-chart>
    <?php $select('period',$labels['period'],array_intersect_key($labels,array_flip($periods)),$data['period']);
    $select('cf',$labels['aggregation'],['AVERAGE'=>$labels['average'],'MAX'=>$labels['peak']],$data['cf']); ?>
    <label class="wls-check"><input type="checkbox" data-live checked><?= $t('live') ?></label>
</div>
<?php if (!array_filter($data['series'])) echo $empty; ?>
<div class="wls-charts">
<?php foreach ($data['series'] as $key=>$points):
    if (!$points || !isset($metricLabels[$key])) continue;
    $label=$metricLabels[$key];
    $unit=match($key){'cpu'=>'%','mem','disk'=>'MiB',default=>'KiB/s'};
    $factor=match($unit){'%'=>100,'MiB'=>1/1048576,default=>1/1024};
    $values=array_column($points,1);
    $scale=max($unit==='%'?1:0.000001,max($values));
    $samples=$line=[];
    $last=count($points)-1;
    $firstTime=$points[0][0];
    $span=$points[$last][0]-$firstTime;
    foreach ($points as $i=>[$time,$value]) {
        $x=round(500*($span>0?($time-$firstTime)/$span:($last?$i/$last:.5)),2);
        $y=round(96-90*$value/$scale,2);
        $line[]=$x.','.$y;
        $samples[]=[$time,round($value*$factor,2),$x,$y];
    }
?>
    <figure data-series="<?= $key ?>" data-samples="<?= $h(json_encode($samples)) ?>" data-unit="<?= $unit ?>">
        <figcaption><strong><?= $t($label) ?></strong><bdi dir="ltr" data-reading><?= $h($reading($samples[$last][1]).' '.$unit) ?></bdi></figcaption>
        <?php if (!$last): ?>
            <div class="wls-single">
                <strong data-one-sample><?= $t('oneSample') ?></strong>
                <span><?= $t($data['period']) ?></span>
                <time dir="ltr" data-sample-time datetime="<?= gmdate('c',$firstTime) ?>"><?= gmdate('Y-m-d H:i',$firstTime) ?> UTC</time>
            </div>
        <?php else: ?>
        <div class="wls-range"><span><?= $t($data['period']) ?></span>
            <bdi dir="ltr" data-time-range><?= gmdate('Y-m-d H:i',$firstTime) ?> – <?= gmdate('Y-m-d H:i',$points[$last][0]) ?> UTC</bdi>
        </div>
        <div class="wls-axis-grid" dir="ltr">
        <div data-y-axis aria-hidden="true">
            <?php foreach ([1,.6666667,.3333333,0] as $tick): ?><span><?= $reading($scale*$factor*$tick) ?></span><?php endforeach; ?>
        </div>
        <div class="wls-plot" role="slider" tabindex="0" dir="ltr" aria-label="<?= $t($label) ?>"
            aria-valuemin="0" aria-valuemax="<?= $last ?>" aria-valuenow="<?= $last ?>">
            <svg viewBox="0 0 500 100" preserveAspectRatio="none" aria-hidden="true">
                <path class="wls-gridlines" d="M0 6H500M0 36H500M0 66H500M0 96H500"/>
                <polygon points="0,96 <?= implode(' ',$line) ?> 500,96" fill="currentColor" opacity=".08"/>
                <polyline points="<?= implode(' ',$line) ?>" stroke="currentColor" fill="none" stroke-width="2" vector-effect="non-scaling-stroke"/>
            </svg>
            <span data-cursor style="left:<?= $x/5 ?>%;top:<?= $y ?>%"></span>
        </div>
        <div data-x-axis aria-hidden="true"><?php
            $tickFormat=$span>=86400?'m-d':'H:i';
            foreach ([$firstTime,$points[$last][0]] as $tick): ?><span><?= gmdate($tickFormat,(int)$tick) ?></span><?php endforeach; ?>
        </div>
        </div>
        <div class="wls-stats">
            <span><?= $t('average') ?> <bdi dir="ltr"><?= $reading(array_sum($values)/count($values)*$factor).' '.$unit ?></bdi></span>
            <span><?= $t('peak') ?> <bdi dir="ltr"><?= $reading(max($values)*$factor).' '.$unit ?></bdi></span>
        </div>
        <time dir="ltr" data-sample-time datetime="<?= gmdate('c',$points[$last][0]) ?>"><?= gmdate('Y-m-d H:i',$points[$last][0]) ?> UTC</time>
        <?php endif; ?>
    </figure>
<?php endforeach; ?>
</div>
