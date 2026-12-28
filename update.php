<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
if(!is_file(__DIR__.'/config.php')) go('install.php');
require __DIR__.'/app/views.php';
$user=current_user();
if(!$user || $user['role']!=='admin' || $user['must_change']) { http_response_code(403); exit('Sólo un administrador con sesión vigente puede actualizar el sistema.'); }
$error=null;
if($_SERVER['REQUEST_METHOD']==='POST') {
    $locked=false; $lock='ch_update_'.substr(hash('sha256',(string)query('SELECT DATABASE()')->fetchColumn()),0,32);
    try {
        check_csrf(); $locked=(int)query('SELECT GET_LOCK(?,10)',[$lock])->fetchColumn()===1;
        if(!$locked) throw new DomainException('Otra actualización está en curso. Intenta nuevamente.');
        foreach(require __DIR__.'/app/feature-schema.php' as $sql) db()->exec($sql);
        $column=row("SHOW COLUMNS FROM ch_absences LIKE 'category'");
        if(!str_contains($column['Type'],'suspension_pm')) {
            db()->exec("ALTER TABLE ch_absences MODIFY category ENUM('medical','legal','administrative','administrative_am','administrative_pm','suspension','suspension_am','suspension_pm') NOT NULL");
        }
        if(!security_ready()) foreach(require __DIR__.'/app/security-schema.php' as $sql) db()->exec($sql);
        if(!geofences_ready()) foreach(require __DIR__.'/app/geofence-schema.php' as $sql) db()->exec($sql);
        if(!row("SHOW COLUMNS FROM ch_absences LIKE 'day_part'")) {
            db()->exec("ALTER TABLE ch_absences ADD COLUMN day_part CHAR(2) GENERATED ALWAYS AS (CASE WHEN RIGHT(category,3)='_am' THEN 'am' WHEN RIGHT(category,3)='_pm' THEN 'pm' ELSE 'fd' END) STORED, DROP INDEX user_date, ADD UNIQUE KEY user_date(user_id,work_date,day_part)");
        }
        [$create,$version]=require __DIR__.'/app/responsible-schema.php';
        db()->exec($create);
        db()->beginTransaction();
        row('SELECT id FROM ch_settings WHERE id=1 FOR UPDATE');
        query("INSERT INTO ch_responsibles(user_id,manager_id) SELECT u.id,? FROM ch_users u LEFT JOIN ch_responsibles r ON r.user_id=u.id WHERE u.role='user' AND r.user_id IS NULL",[$user['id']]);
        db()->exec($version);
        audit((int)$user['id'],'schema_update','system',5,null,['version'=>5,'app_version'=>APP_VERSION],'Asignación inicial de responsables y medias jornadas');
        db()->commit();
        flash('Sistema actualizado. Solicitudes y suspensiones habilitadas.'); go();
    } catch(Throwable $e) {
        if(db()->inTransaction()) db()->rollBack();
        error_log('Actualización control horario: '.$e->getMessage());
        $error=$e instanceof DomainException?$e->getMessage():'No se completó la actualización. Revisa que el usuario MySQL tenga permisos para crear y modificar tablas. Puedes volver a intentarlo sin reinstalar ni borrar datos.';
    } finally { if($locked) query('SELECT RELEASE_LOCK(?)',[$lock]); }
}
head('Actualizar sistema'); ?>
<main class="install-shell"><section class="panel"><div class="eyebrow">ACTUALIZACIÓN <?= e(APP_VERSION) ?></div><h1>Solicitudes y suspensiones</h1><p>Habilita permisos y suspensiones complementarias. Quedarás como responsable inicial de las personas sin asignación. Revisa sus responsables en Personas. Conserva personas, contraseñas, horarios y marcados.</p><p>Antes de continuar, conserva un respaldo de la base desde el panel de tu hosting.</p><?php if($error) echo '<div class="notice error">'.e($error).'</div>'; ?><form method="post"><?= csrf_field() ?><button class="button primary">Actualizar base de datos</button></form><p><a href="index.php">Volver al sistema</a></p></section></main><?php footer(); ?>
