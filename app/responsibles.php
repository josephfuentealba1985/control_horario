<?php
declare(strict_types=1);

function assignments_ready(): bool {
    return features_ready() && (bool)query('SELECT 1 FROM ch_schema_versions WHERE version=5')->fetchColumn();
}

function responsible_ids(int $worker): array {
    return array_map('intval',array_column(rows('SELECT manager_id FROM ch_responsibles WHERE user_id=? ORDER BY manager_id',[$worker]),'manager_id'));
}

function responsible_fields(int $id): void {
    if(!assignments_ready()) return;
    $selected=responsible_ids($id);
    echo '<fieldset><legend>Responsables del trabajador</legend><p class="small muted">Para el perfil Usuario elige al menos una persona. Cada responsable recibirá las alertas y solicitudes.</p>';
    foreach(rows("SELECT id,name,role,email FROM ch_users WHERE active=1 AND role IN ('admin','analyst') AND id<>? ORDER BY name",[$id]) as $m) {
        echo '<label class="check"><input type="checkbox" name="managers[]" value="'.(int)$m['id'].'" '.(in_array((int)$m['id'],$selected,true)?'checked':'').'> '.e($m['name'].' · '.role_label($m['role']).($m['email']?'':' · Sin correo')).'</label>';
    }
    echo '</fieldset>';
}

// user_action holds the ch_settings lock throughout role and assignment changes.
function save_responsibles(int $actor,int $id,string $role,int $active): void {
    if(!assignments_ready()) throw new DomainException('Actualiza la base de datos antes de modificar personas.');
    if(!$active || !in_array($role,['admin','analyst'],true)) {
        if(row('SELECT u.name FROM ch_responsibles r JOIN ch_users u ON u.id=r.user_id WHERE r.manager_id=? AND NOT EXISTS (SELECT 1 FROM ch_responsibles s WHERE s.user_id=r.user_id AND s.manager_id<>?) LIMIT 1',[$id,$id]))
            throw new DomainException('Asigna otro responsable a cada trabajador antes de desactivar o cambiar este perfil.');
        query('DELETE FROM ch_responsibles WHERE manager_id=?',[$id]);
    }
    $old=responsible_ids($id);
    $ids=[];
    if($role==='user') {
        $input=$_POST['managers']??[];
        if(!is_array($input) || !$input) throw new DomainException('Selecciona al menos un analista o administrador activo.');
        foreach($input as $value) {
            $manager=filter_var($value,FILTER_VALIDATE_INT);
            if(!$manager || $id===$manager || !row("SELECT id FROM ch_users WHERE id=? AND active=1 AND role IN ('admin','analyst')",[$manager]))
                throw new DomainException('Responsable inválido. Actualiza la página.');
            $ids[$manager]=$manager;
        }
        sort($ids);
    }
    if($old===$ids) return;
    query('DELETE FROM ch_responsibles WHERE user_id=?',[$id]);
    foreach($ids as $manager) query('INSERT INTO ch_responsibles(user_id,manager_id) VALUES(?,?)',[$id,$manager]);
    audit($actor,'responsibles','user',$id,$old,$ids,'Cambio de responsables');
}

function notify_request(array $worker,int $request,string $from,string $to,string $category): bool {
    try {
        $managers=rows("SELECT u.id,u.email FROM ch_responsibles r JOIN ch_users u ON u.id=r.manager_id WHERE r.user_id=? AND u.active=1 AND u.role IN ('admin','analyst')",[$worker['id']]);
        $config=mail_settings();
        $body=$worker['name']." ingresó una solicitud de ".absence_categories()[$category].".\nDesde ".date_label($from)." hasta ".date_label($to).".\nRevisa la bandeja Solicitudes de Control horario.";
        $ok=(bool)$managers;
        $sent=[];
        foreach($managers as $m) {
            $email=strtolower(trim($m['email']));
            $result='failed';
            try {
                if(empty($config['enabled'])) $result='disabled';
                elseif(!filter_var($email,FILTER_VALIDATE_EMAIL)) $result='missing_email';
                else {
                    if(!isset($sent[$email])) mail_send($config,$email,'Nueva solicitud de justificación',$body);
                    $sent[$email]=true;
                    $result='accepted';
                }
            } catch(Throwable $e) { error_log('Fallo SMTP en solicitud '.$request); }
            if($result!=='accepted') $ok=false;
            try { audit((int)$worker['id'],'mail_request','absence',$request,null,['manager'=>$m['id'],'status'=>$result],'Aviso de solicitud'); }
            catch(Throwable $e) { error_log('No se pudo auditar el aviso '.$request); }
        }
        return $ok;
    } catch(Throwable $e) { error_log('No se pudo notificar la solicitud '.$request); return false; }
}

function attendance_issues(array $d,string $today,int $now): array {
    $a=$d['record'];
    $past=$d['date']<$today;
    $issues=[];
    if($a && $a['voided']) $issues[]='Marcado anulado';
    if($a && trim(attendance_comment($a))!=='') $issues[]='Observación en el marcado';
    if(!$a || $a['voided']) {
        if($d['expected']>$d['credited'] && ($past || $now>=$d['due'])) $issues[]='Sin ingreso';
    } else {
        if(!$d['expected']) $issues[]='Marcado fuera de jornada programada';
        if($d['late']) $issues[]='Atraso de '.hours($d['late']);
        if(!$a['clock_out'] && ($past || ($d['expected'] && $now>=$d['until']))) $issues[]='Sin salida';
        if($a['clock_out'] && $d['credited']<$d['expected']) $issues[]='Faltan '.hours($d['expected']-$d['credited']).' h';
        if($a['clock_out'] && $d['minutes']===0) $issues[]='Duración nula';
    }
    return $issues;
}

function attendance_alerts(array $actor,array $details): void {
    $ids=array_flip(array_column(rows('SELECT user_id FROM ch_responsibles WHERE manager_id=?',[$actor['id']]),'user_id'));
    if(!$ids) return;
    if(empty(mail_settings()['enabled']) || !filter_var($actor['email']??'',FILTER_VALIDATE_EMAIL))
        echo '<div class="notice warning">Los avisos por correo requieren SMTP habilitado y un correo válido en tu perfil. Las solicitudes siguen disponibles en pantalla.</div>';
    $today=today();
    $now=clock_minutes(local_time(utc_now()));
    $alerts=[];
    $pending=rows("SELECT a.user_id,u.name,MIN(a.work_date) work_date,COUNT(*) n
        FROM ch_absences a JOIN ch_responsibles r ON r.user_id=a.user_id JOIN ch_users u ON u.id=a.user_id
        WHERE r.manager_id=? AND a.status='pending' GROUP BY a.user_id,u.name ORDER BY MIN(a.created_at)",[$actor['id']]);
    foreach($pending as $p) $alerts[]=[$p['name'],$p['work_date'],'Solicitudes pendientes ('.$p['n'].')','index.php?page=requests&status=pending&worker='.(int)$p['user_id']];
    $punches=[];
    foreach($details as $d) {
        if(!$d['active'] || !isset($ids[$d['user_id']])) continue;
        $issues=attendance_issues($d,$today,$now);
        if($issues) $punches[]=[$d['name'],$d['date'],implode(' · ',$issues),'index.php?page=edit&user_id='.(int)$d['user_id'].'&date='.$d['date']];
    }
    usort($punches,static fn($a,$b)=>strcmp($b[1],$a[1]));
    $alerts=array_merge($alerts,$punches);
    ?><section class="panel" id="alertas"><h2>Alertas de mis trabajadores (<?= count($alerts) ?>)</h2>
    <p class="small muted">Solicitudes pendientes de cualquier fecha y marcados de los últimos 7 días. Se actualizan al abrir esta vista.</p>
    <?php if(!$alerts): ?><p>Sin alertas para revisar.</p><?php else: ?>
    <div class="notice warning" role="status"><?= count($pending) ?> personas con solicitudes pendientes · <?= count($punches) ?> jornadas con incidencias</div>
    <?php foreach(array_chunk($alerts,10) as $i=>$group): ?>
    <?php if($i): ?><details><summary>Ver alertas <?= $i*10+1 ?> a <?= $i*10+count($group) ?></summary><?php endif; ?>
    <div class="table-wrap"><table><thead><tr><th>Persona</th><th>Fecha</th><th>Situación</th><th></th></tr></thead><tbody>
    <?php foreach($group as [$name,$date,$issue,$url]): ?><tr><td><?= e($name) ?></td><td><?= e(date_label($date)) ?></td><td><?= e($issue) ?></td><td><a href="<?= e($url) ?>">Revisar</a></td></tr><?php endforeach; ?>
    </tbody></table></div><?php if($i) echo '</details>'; endforeach; endif; ?></section><?php
}
