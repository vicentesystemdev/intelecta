<?php
// Operación administrativa focal, solo consola. No carga Laravel ni configura otro clúster.
if (PHP_SAPI !== 'cli') { exit(1); }
$phase = $argv[1] ?? '';
$root = 'D:/INTELECTA_BETA04_BACKUPS';
try {
    $p = new PDO('pgsql:host=127.0.0.1;port=5433;dbname=intelecta_beta04_trabajo;connect_timeout=5', 'beta03_admin', getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $i = $p->query("select current_database() db,current_user rol,host(inet_server_addr()) host,inet_server_port() port,current_setting('data_directory') pgdata,current_setting('hba_file') hba,current_setting('server_version_num') version")->fetch(PDO::FETCH_ASSOC);
    if ($i['db'] !== 'intelecta_beta04_trabajo' || $i['rol'] !== 'beta03_admin' || $i['host'] !== '127.0.0.1' || (int)$i['port'] !== 5433 || str_replace('\\','/',$i['pgdata']) !== 'D:/INTELECTA_BETA03/pgdata' || str_replace('\\','/',$i['hba']) !== 'D:/INTELECTA_BETA03/pgdata/pg_hba.conf' || (int)$i['version'] !== 170002) { throw new RuntimeException('BK_IDENTIDAD'); }
    if ($phase === 'antes') {
        $roles = $p->query("select rolname,rolsuper,rolcreaterole,rolcreatedb,rolreplication,rolbypassrls from pg_roles where rolname='beta04_backup'")->fetchAll(PDO::FETCH_ASSOC);
        if ($roles) { throw new RuntimeException('BK_ROL_EXISTENTE'); }
        if (!$p->query("select to_regclass('public.copias_seguridad') is not null")->fetchColumn()) { throw new RuntimeException('BK_MIGRACION_PENDIENTE'); }
        $r=['phase'=>$phase,'identity'=>$i,'dedicatedRoleExists'=>false,'utc'=>gmdate('c')];
    } elseif ($phase === 'despues') {
        $rules=$p->query('select rule_number,type,database,user_name,address,auth_method,error from pg_hba_file_rules order by rule_number')->fetchAll(PDO::FETCH_ASSOC);
        foreach($rules as $r){if($r['error']!==null){throw new RuntimeException('BK_HBA_INVALIDO');}}
        if (!isset($rules[2]) || $rules[0]['user_name'] !== '{beta04_backup}' || $rules[0]['database'] !== '{intelecta_beta04_trabajo}' || $rules[0]['auth_method'] !== 'scram-sha-256' || $rules[1]['auth_method'] !== 'reject' || $rules[2]['auth_method'] !== 'reject') {throw new RuntimeException('BK_HBA_ORDEN');}
        if (!$p->query('select pg_reload_conf()')->fetchColumn()) {throw new RuntimeException('BK_RELOAD');}
        $role=$p->query("select rolname,rolcanlogin,rolsuper,rolcreaterole,rolcreatedb,rolreplication,rolbypassrls from pg_roles where rolname='beta04_backup'")->fetch(PDO::FETCH_ASSOC);
        if (!$role || !$role['rolcanlogin'] || $role['rolsuper'] || $role['rolcreaterole'] || $role['rolcreatedb'] || $role['rolreplication'] || $role['rolbypassrls']) {throw new RuntimeException('BK_ROL');}
        $connect=$p->query("select datname,has_database_privilege('beta04_backup',oid,'CONNECT') connect_acl from pg_database order by datname")->fetchAll(PDO::FETCH_ASSOC);
        $r=['phase'=>$phase,'identity'=>$i,'role'=>$role,'hbaFirstRules'=>array_slice($rules,0,3),'hbaSHA256'=>strtoupper(hash_file('sha256',$i['hba'])),'connectAcl'=>$connect,'note'=>'PUBLIC puede dar CONNECT/TEMP; aislamiento de otras bases mediante rechazo HBA focal, no mediante una ausencia de GRANT explicito.','utc'=>gmdate('c')];
    } else {throw new RuntimeException('BK_FASE');}
    $file=$root.'/administracion-'.$phase.'.json';
    if(file_exists($file)){throw new RuntimeException('BK_EVIDENCIA_EXISTENTE');}
    file_put_contents($file,json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    echo "Comprobación administrativa $phase conforme.\n";
} catch(Throwable $e) {
    $code=str_starts_with($e->getMessage(),'BK_')?$e->getMessage():'BK_ERROR_ADMINISTRATIVO';
    fwrite(STDERR,"STOP $code; no reintentar sin diagnosticar.\n");exit(1);
}
