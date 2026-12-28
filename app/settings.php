<?php
declare(strict_types=1);

const HOLIDAY_URL='index.php?page=settings&tab=holidays';

function holiday_year(): string {
    $year=$_GET['year']??null;
    return is_string($year) && preg_match('/^[1-9][0-9]{3}$/D',$year) ? $year : substr(today(),0,4);
}

function holiday_calendar_url(): string {
    return HOLIDAY_URL.'&year='.holiday_year();
}

function settings_view(string $page): void {
    $tabs=['company'=>'Datos de la Empresa','gps'=>'Cercos GPS','mail'=>'Correo Electrónico','holidays'=>'Feriados','license'=>'Licencia (Registro LOOPERS)'];
    $tab=$_GET['tab']??'company';
    if(!is_string($tab)||!isset($tabs[$tab])||$tab==='gps') $tab='company';
    if($page==='geofences') $tab='gps';
    ?><nav class="settings-tabs" aria-label="Configuración">
    <?php foreach($tabs as $key=>$label):
        $url=$key==='gps'?'index.php?page=geofences':'index.php?page=settings&tab='.$key; ?>
        <a href="<?= e($url) ?>" <?= $key===$tab?'aria-current="page"':'' ?>><?= e($label) ?></a>
    <?php endforeach; ?></nav><?php
    match($tab) {
        'gps'=>geofences_view(), 'mail'=>mail_settings_view(), 'holidays'=>holidays_view(),
        'license'=>activation_view(), default=>company_view()
    };
}

function holiday_template(array $actor): void {
    require_role($actor,['admin']);
    require_once __DIR__.'/exporters.php';
    $file=xlsx_bytes(['Feriados'=>[['Fecha','Nombre']]]);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="plantilla-feriados.xlsx"');
    echo $file;
    exit;
}

function holiday_rows(string $path): array {
    $sheet=(new AttendanceXlsx($path))->read();
    $rows=$sheet['rows'];
    $first=array_shift($rows);
    $header=$first['cells']??[];
    if(($first['line']??0)!==1 || strtolower(trim($header[0]['value']??''))!=='fecha' ||
       strtolower(trim($header[1]['value']??''))!=='nombre' ||
       !empty($header[0]['formula']) || !empty($header[1]['formula']))
        throw new DomainException('La primera hoja debe comenzar con Fecha en A1 y Nombre en B1.');
    if(!$rows) throw new DomainException('Completa al menos un feriado debajo de los encabezados.');
    $result=[];
    foreach($rows as $row) {
        $cells=$row['cells'];
        $prefix='Fila '.$row['line'].'. ';
        foreach([0,1] as $i) {
            if(!empty($cells[$i]['formula']) || in_array($cells[$i]['type']??'',['b','e'],true))
                throw new DomainException($prefix.'Usa valores sin fórmulas ni errores.');
        }
        try { $date=import_date($cells[0]['value']??'',$sheet['date1904']); }
        catch(DomainException $error) { throw new DomainException($prefix.$error->getMessage()); }
        if($date<'1000-01-01') throw new DomainException($prefix.'Fecha fuera de rango.');
        $name=trim($cells[1]['value']??'');
        if($name==='' || preg_match_all('/./us',$name)>150) throw new DomainException($prefix.'Revisa el nombre del feriado. El máximo es de 150 caracteres.');
        if(isset($result[$date])) throw new DomainException($prefix.'La fecha '.date_label($date).' está repetida en el archivo.');
        $result[$date]=$name;
    }
    ksort($result);
    return $result;
}

function holiday_preview(array $actor): void {
    require_role($actor,['admin']);
    unset($_SESSION['holiday_preview']);
    $file=$_FILES['calendar']??[];
    if(($file['error']??null)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) ||
        strtolower(pathinfo($file['name'],PATHINFO_EXTENSION))!=='xlsx')
        throw new DomainException('Selecciona un archivo Excel .xlsx de hasta 5 MB.');
    $rows=holiday_rows($file['tmp_name']);
    $current=array_column(rows('SELECT date,name FROM ch_holidays'),'name','date');
    $_SESSION['holiday_preview']=['token'=>bin2hex(random_bytes(16)),'actor'=>$actor['id'],'expires'=>time()+1200,
        'rows'=>$rows,'before'=>array_intersect_key($current,$rows)];
    go(holiday_calendar_url().'&preview=1');
}

function holiday_confirm(array $actor): void {
    require_role($actor,['admin']);
    $preview=$_SESSION['holiday_preview']??null;
    if(!$preview || $preview['actor']!==$actor['id'] || $preview['expires']<time() ||
        !hash_equals($preview['token'],text_input('token',32,true)))
        throw new DomainException('La vista previa venció o cambió. Vuelve a cargar el archivo.');
    $reason=text_input('reason',1000,true);
    $replace=isset($_POST['replace']);
    $added=$updated=0;
    db()->beginTransaction();
    try {
        row('SELECT id FROM ch_settings WHERE id=1 FOR UPDATE');
        $current=array_column(rows('SELECT date,name FROM ch_holidays'),'name','date');
        foreach($preview['rows'] as $date=>$name) {
            $old=$current[$date]??null;
            if($old!==($preview['before'][$date]??null))
                throw new DomainException('El calendario cambió desde la vista previa. Vuelve a cargar el archivo.');
            if($old!==null && (!$replace || $old===$name)) continue;
            if($old===null) {
                query('INSERT INTO ch_holidays(date,name) VALUES(?,?)',[$date,$name]);
                $added++;
            } else {
                query('UPDATE ch_holidays SET name=? WHERE date=?',[$name,$date]);
                $updated++;
            }
            audit((int)$actor['id'],'holiday','holiday',$date,$old===null?null:['date'=>$date,'name'=>$old],
                ['date'=>$date,'name'=>$name],$reason);
        }
        db()->commit();
    } catch(Throwable $error) {
        if(db()->inTransaction()) db()->rollBack();
        throw $error;
    }
    unset($_SESSION['holiday_preview']);
    flash("Calendario actualizado. Agregados: $added · Modificados: $updated · Sin cambios: ".(count($preview['rows'])-$added-$updated));
    $years=array_unique(array_map(static fn($date)=>substr($date,0,4),array_keys($preview['rows'])));
    go(count($years)===1 ? HOLIDAY_URL.'&year='.$years[0] : holiday_calendar_url());
}

function holiday_form(?array $holiday=null): void { ?>
<form method="post" class="stack"><?= csrf_field() ?>
    <input type="hidden" name="action" value="holiday">
    <?php if($holiday): ?><input type="hidden" name="original_date" value="<?= e($holiday['date']) ?>"><?php endif; ?>
    <div class="form-grid">
        <label>Fecha<input type="date" name="date" required value="<?= e($holiday['date']??'') ?>"></label>
        <label>Nombre<input name="name" maxlength="150" required value="<?= e($holiday['name']??'') ?>"></label>
    </div>
    <label>Motivo del cambio<input name="reason" maxlength="1000" required></label>
    <button class="button secondary"><?= $holiday?'Guardar cambios':'Agregar feriado' ?></button>
</form>
<?php }

function holidays_view(): void {
    $preview=isset($_GET['preview'])?($_SESSION['holiday_preview']??null):null;
    if($preview && $preview['expires']>=time() && $preview['actor']===current_user()['id']):
        $new=count($preview['rows'])-count($preview['before']);
        $changes=count(array_diff_assoc($preview['before'],$preview['rows'])); ?>
    <section class="panel">
        <h2>Revisar importación</h2>
        <p><?= $new ?> fechas nuevas · <?= $changes ?> con otro nombre · <?= count($preview['before'])-$changes ?> sin cambios</p>
        <div class="table-wrap holiday-preview"><table><thead><tr><th>Fecha</th><th>Nombre en Excel</th><th>Nombre actual</th></tr></thead><tbody>
        <?php foreach($preview['rows'] as $date=>$name): ?>
            <tr><td><?= e(date_label($date)) ?></td><td><?= e($name) ?></td><td><?= e($preview['before'][$date]??'Fecha nueva') ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <form method="post" class="stack"><?= csrf_field() ?>
            <input type="hidden" name="action" value="holiday_confirm">
            <input type="hidden" name="token" value="<?= e($preview['token']) ?>">
            <?php if($changes): ?><label class="check"><input type="checkbox" name="replace">Actualizar también los nombres de las <?= $changes ?> fechas con diferencias</label><?php endif; ?>
            <label>Motivo de la importación<input name="reason" required maxlength="1000"></label>
            <div class="actions"><button class="button primary">Confirmar importación</button><a class="button secondary" href="<?= e(holiday_calendar_url()) ?>">Cancelar</a></div>
        </form>
    </section>
    <?php return; endif; ?>
    <p class="page-description">Los feriados descuentan las horas previstas de la meta. Las horas trabajadas se conservan.</p>
    <div class="two-col">
    <section class="panel"><h2>Importar desde Excel</h2>
        <p class="small muted">En la primera hoja usa las columnas Fecha y Nombre. Puedes usar fechas de Excel, DD/MM/AAAA o AAAA-MM-DD. Hasta 2.000 feriados y 5 MB por archivo.</p>
        <form method="post"><?= csrf_field() ?><button class="button secondary small-button" name="action" value="holiday_template">Descargar plantilla .xlsx</button></form>
        <hr>
        <form method="post" enctype="multipart/form-data" class="stack"><?= csrf_field() ?>
            <input type="hidden" name="action" value="holiday_preview">
            <label>Archivo Excel<input type="file" name="calendar" accept=".xlsx" required></label>
            <button class="button primary">Revisar antes de importar</button>
        </form>
    </section>
    <section class="panel"><h2>Agregar un feriado</h2><?php holiday_form(); ?></section>
    </div>
    <?php
    $year=holiday_year();
    $current=substr(today(),0,4);
    $years=array_column(rows('SELECT DISTINCT SUBSTR(date,1,4) AS yr FROM ch_holidays'),'yr');
    $years=array_unique([...$years,$current,$year]);
    rsort($years,SORT_NUMERIC);
    $holidays=rows('SELECT date,name FROM ch_holidays WHERE date BETWEEN ? AND ? ORDER BY date DESC',
        [$year.'-01-01',$year.'-12-31']);
    ?>
    <section class="panel" id="calendario">
        <div class="panel-heading">
            <h2>Calendario de feriados · <?= e($year) ?></h2>
            <form method="get" action="index.php#calendario" class="inline-form">
                <input type="hidden" name="page" value="settings">
                <input type="hidden" name="tab" value="holidays">
                <label>Año<select name="year">
                    <?php foreach($years as $option): ?>
                    <option value="<?= e($option) ?>" <?= $option===$year?'selected':'' ?>><?= e($option) ?><?= $option===$current?' (actual)':'' ?></option>
                    <?php endforeach; ?>
                </select></label>
                <button class="button secondary">Ver año</button>
            </form>
        </div>
        <p class="small muted">Abre un feriado para editar su nombre, cambiar la fecha o eliminarlo.</p>
        <?php foreach($holidays as $h): ?>
        <details class="holiday-item"><summary><?= e(date_label($h['date']).' · '.$h['name']) ?></summary>
            <?php holiday_form($h); ?>
            <details><summary>Eliminar feriado</summary>
                <form method="post" class="stack"><?= csrf_field() ?>
                    <input type="hidden" name="action" value="remove_holiday">
                    <input type="hidden" name="date" value="<?= e($h['date']) ?>">
                    <label>Motivo de eliminación<input name="reason" maxlength="1000" required></label>
                    <button class="button danger small-button">Eliminar feriado</button>
                </form>
            </details>
        </details>
        <?php endforeach; if(!$holidays) echo '<p class="empty">No hay feriados registrados para '.e($year).'.</p>'; ?>
    </section>
<?php }
