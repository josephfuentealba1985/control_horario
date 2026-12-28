<?php
declare(strict_types=1);
// Gráficas SVG sin estilos en línea ni librerías (compatibles con la CSP).

function week_day_name(string $date): string {
    return ['1'=>'Lun','2'=>'Mar','3'=>'Mié','4'=>'Jue','5'=>'Vie','6'=>'Sáb','7'=>'Dom'][(new DateTimeImmutable($date))->format('N')];
}

/** Barra de avance semanal. La marca indica cuánto debería llevarse a esta altura. */
function week_progress_chart(array $summary,array $details,string $today): void {
    $goal=(int)$summary['expected']; if($goal<=0) return;
    $done=0; $due=0;
    foreach($details as $d) {
        // Hoy sólo exige horas cuando la jornada ya está cerrada o justificada.
        $closed=($d['record'] && $d['record']['clock_out']) || $d['status']==='Completo';
        if($d['date']<$today || ($d['date']===$today && $closed)) { $due+=$d['expected']; $done+=$d['credited']; }
    }
    $balance=$done-$due;
    $total=(int)$summary['credited']; $pct=(int)round(100*$total/$goal);
    $worked=min(100,100*(int)$summary['minutes']/$goal);
    $justified=min(100-$worked,100*(int)$summary['justified']/$goal);
    $mark=min(99.5,100*$due/$goal);
    [$tone,$message]=$total>=$goal?['good','Meta semanal cumplida']:($balance<0?['warn','Te faltan '.hours(-$balance).' para ir al día']:['good',$balance>0?'Llevas '.hours($balance).' a favor':'Vas al día']);
    $n=static fn(float $v):string=>number_format($v,2,'.','');
    ?><section class="week-progress" aria-label="Avance semanal">
<div class="wp-head"><div><p>Tu avance semanal</p><strong><?= e(hours($total)) ?> <span>de <?= e(hours($goal)) ?> h</span></strong></div><div class="wp-side"><b><?= $pct ?>%</b><span class="wp-status <?= $tone ?>"><?= e($message) ?></span></div></div>
<svg class="wp-bar" width="100%" height="22" role="img" aria-label="<?= e($pct.'% de la meta semanal. '.$message) ?>">
<svg x="0" y="4" width="100%" height="14"><rect class="wp-track" width="100%" height="14" rx="7"/><rect class="wp-worked" width="<?= $n($worked) ?>%" height="14" rx="7"/><rect class="wp-justified" x="<?= $n($worked) ?>%" width="<?= $n($justified) ?>%" height="14"/></svg>
<?php if($due>0 && $due<$goal): ?><rect class="wp-mark" x="<?= $n($mark) ?>%" width="3" height="22" rx="1.5"><title>Esperado a la fecha: <?= e(hours($due)) ?></title></rect><?php endif; ?></svg>
<?php if($due>0 && $due<$goal): ?><p class="wp-note">La línea marca lo esperado a la fecha: <?= e(hours($due)) ?> h</p><?php endif; ?></section><?php
}

/** Barras por día: trabajadas + justificadas frente a la meta de cada jornada. */
function week_bar_chart(array $details,string $today): void {
    $peak=480; foreach($details as $d) $peak=max($peak,(int)$d['credited'],(int)$d['expected']);
    $step=$peak>720?240:120; $max=(int)ceil($peak/$step)*$step;
    $top=28; $height=160; $base=$top+$height; $left=30; $slot=(420-$left)/max(1,count($details));
    $y=static fn(int $m):float=>round($base-$height*$m/$max,2);
    // Rectángulo con las esquinas superiores redondeadas.
    $bar=static function(float $x,float $from,float $to,float $w,bool $round,string $class) : void {
        if($from-$to<=0) return; $r=$round?min(6,$from-$to):0;
        echo '<path class="'.$class.'" d="M'.$x.' '.$from.'V'.($to+$r).'q0 -'.$r.' '.$r.' -'.$r.'h'.($w-2*$r).'q'.$r.' 0 '.$r.' '.$r.'V'.$from.'Z"/>';
    };
    ?><svg class="week-svg" viewBox="0 0 420 222" role="img" aria-label="Horas computadas por día frente a la meta. El detalle está en «Detalle de la semana».">
<?php for($m=0;$m<=$max;$m+=$step): ?><line class="grid" x1="<?= $left ?>" x2="420" y1="<?= $y($m) ?>" y2="<?= $y($m) ?>"/><text class="axis" x="<?= $left-6 ?>" y="<?= $y($m)+4 ?>" text-anchor="end"><?= intdiv($m,60) ?>h</text><?php endfor;
    foreach(array_values($details) as $i=>$d):
        $cx=round($left+$slot*($i+.5),2); $x=$cx-14; $isToday=$d['date']===$today;
        $worked=(int)$d['minutes']; $credited=(int)$d['credited']; $expected=(int)$d['expected'];
        $open=$d['record'] && !$d['record']['voided'] && !$d['record']['clock_out'];
        $short=$expected>0 && $credited<$expected && ($d['date']<$today || ($isToday && $d['record'] && $d['record']['clock_out']));
        $value=$credited?hours($credited):''; $tone=$short?'warn':'';
        if($open) { $value=$isToday?'En curso':'Sin salida'; $tone=$isToday?'live':'warn'; }
        elseif(!$credited && $short) $value='0:00';
        $rest=!$expected && !$credited && !$open;
        $tip=week_day_name($d['date']).' '.substr(date_label($d['date']),0,5).' · '.$d['status']."\n".'Trabajadas '.hours($worked).' · Justificadas '.hours((int)$d['justified']).' · Meta '.hours($expected);
?><g class="day<?= $isToday?' is-today':'' ?>"><title><?= e($tip) ?></title><rect class="slot" x="<?= $cx-$slot/2+2 ?>" y="4" width="<?= $slot-4 ?>" height="216" rx="10"/>
<?php if($expected): ?><rect class="goal" x="<?= $x ?>" y="<?= $y($expected) ?>" width="28" height="<?= $base-$y($expected) ?>" rx="6"/><?php endif;
        $bar($x,$base,$y($worked),28,$credited<=$worked,'worked');
        $bar($x,$y($worked),$y($credited),28,true,'justified');
        if($rest): ?><text class="rest" x="<?= $cx ?>" y="<?= $base-10 ?>" text-anchor="middle"><?= $d['holiday']?'Feriado':'Libre' ?></text><?php endif;
        if($value!==''): ?><text class="value <?= $tone ?>" x="<?= $cx ?>" y="<?= $y(max($credited,$expected))-7 ?>" text-anchor="middle"><?= e($value) ?></text><?php endif; ?>
<text class="name" x="<?= $cx ?>" y="<?= $base+22 ?>" text-anchor="middle"><?= $isToday?'Hoy':e(week_day_name($d['date'])) ?></text></g>
<?php endforeach; ?></svg>
<ul class="chart-legend"><li class="l-worked">Trabajadas</li><li class="l-justified">Justificadas</li><li class="l-goal">Meta del día</li></ul><?php
}
