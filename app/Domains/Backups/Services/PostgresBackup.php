<?php

namespace App\Domains\Backups\Services;

use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class PostgresBackup
{
    public function __construct(private readonly BetaBackupTarget $target) {}

    public function generar(string $id, string $password): array
    {
        $this->target->assertApplication();
        $custody = $this->target->assertCustody();
        if (! Str::isUuid($id)) {
            throw new RuntimeException('BK_ID');
        }
        $dir = BetaBackupTarget::ROOT.'/'.$id;
        if (file_exists($dir) || ! mkdir($dir, 0700)) {
            throw new RuntimeException('BK_DEPOSITO');
        }
        $stage = 'conexion';
        $db = null;
        $started = microtime(true);
        try {
            $db = new PDO('pgsql:host=127.0.0.1;port=5433;dbname='.BetaBackupTarget::DATABASE.';connect_timeout=5', BetaBackupTarget::ROLE, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $identity = $db->query("select current_database() db,current_user rol,host(inet_server_addr()) host,inet_server_port() port,current_setting('server_version_num')::int version")->fetch(PDO::FETCH_ASSOC);
            if ($identity['db'] !== BetaBackupTarget::DATABASE || $identity['rol'] !== BetaBackupTarget::ROLE || $identity['host'] !== '127.0.0.1' || (int) $identity['port'] !== 5433 || (int) $identity['version'] !== 170002) {
                throw new RuntimeException('BK_IDENTIDAD');
            }
            $stage = 'aislamiento';
            try {
                $other = new PDO('pgsql:host=127.0.0.1;port=5433;dbname=postgres;connect_timeout=5', BetaBackupTarget::ROLE, $password);
                unset($other);
                throw new RuntimeException('BK_AISLAMIENTO');
            } catch (\PDOException $denied) {
                if (! self::isExpectedHbaRejection($denied)) {
                    throw new RuntimeException('BK_AISLAMIENTO_INDETERMINADO');
                }
            }
            $stage = 'permisos';
            $db->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $db->exec("SET LOCAL statement_timeout='10s'");
            $badRole = $db->query("select count(*) from pg_roles where rolname=current_user and (not rolcanlogin or rolsuper or rolcreaterole or rolcreatedb or rolreplication or rolbypassrls)")->fetchColumn();
            $memberships = $db->query('select count(*) from pg_auth_members where member=current_user::regrole')->fetchColumn();
            $badSchemas = $db->query("select count(*) from pg_namespace where nspname !~ '^pg_' and nspname <> 'information_schema' and (not has_schema_privilege(oid,'USAGE') or has_schema_privilege(oid,'CREATE'))")->fetchColumn();
            $badFunctions = $db->query("select count(*) from pg_proc p join pg_namespace n on n.oid=p.pronamespace where n.nspname !~ '^pg_' and n.nspname<>'information_schema' and p.prosecdef and p.prorettype not in ('trigger'::regtype,'event_trigger'::regtype) and has_function_privilege(p.oid,'EXECUTE')")->fetchColumn();
            if ($badRole || $memberships || $badSchemas || $badFunctions) {
                throw new RuntimeException('BK_PERMISOS');
            }
            $relations = $db->query("select c.oid,n.nspname,c.relname,c.relkind,c.relrowsecurity,c.relispopulated,
                has_table_privilege(c.oid,'SELECT') readable,
                has_table_privilege(c.oid,'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') writable
                from pg_class c join pg_namespace n on n.oid=c.relnamespace where n.nspname !~ '^pg_' and n.nspname<>'information_schema' and c.relkind in ('r','p','m','v','f') order by n.nspname,c.relname")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($relations as $r) {
                if (! $r['readable'] || $r['writable'] || $r['relrowsecurity'] || $r['relkind'] === 'f'
                    || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $r['nspname']) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $r['relname'])) {
                    throw new RuntimeException('BK_COBERTURA');
                }
            }
            $sequences = $db->query("select n.nspname,c.relname,has_sequence_privilege(c.oid,'SELECT') readable,has_sequence_privilege(c.oid,'USAGE,UPDATE') writable from pg_class c join pg_namespace n on n.oid=c.relnamespace where c.relkind='S' and n.nspname !~ '^pg_' and n.nspname<>'information_schema' order by n.nspname,c.relname")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($sequences as $r) {
                if (! $r['readable'] || $r['writable']) {
                    throw new RuntimeException('BK_SECUENCIAS');
                }
            }
            $badLo = $db->query("select count(*) from pg_largeobject_metadata m where not exists (select 1 from aclexplode(coalesce(m.lomacl,acldefault('L',m.lomowner))) a where a.grantee in (0,current_user::regrole::oid) and a.privilege_type='SELECT') or exists (select 1 from aclexplode(coalesce(m.lomacl,acldefault('L',m.lomowner))) a where a.grantee in (0,current_user::regrole::oid) and a.privilege_type='UPDATE')")->fetchColumn();
            $extensionTables = $db->query("select count(*) from pg_depend d join pg_class c on c.oid=d.objid where d.classid='pg_class'::regclass and d.deptype='e' and c.relkind in ('r','p','m','f')")->fetchColumn();
            if ($badLo || $extensionTables) {
                throw new RuntimeException('BK_OBJETOS_ESPECIALES');
            }
            $size = (int) $db->query('select pg_database_size(current_database())')->fetchColumn();
            if (disk_free_space($dir) < max(2 * 1024 ** 3, $size * 2)) {
                throw new RuntimeException('BK_ESPACIO');
            }
            $stage = 'snapshot';
            $snapshot = $db->query('select pg_export_snapshot()')->fetchColumn();
            if (! preg_match('/^[0-9A-F-]+$/D', $snapshot)) {
                throw new RuntimeException('BK_SNAPSHOT');
            }
            $inventory = [];
            foreach ($relations as $r) {
                $name = $r['nspname'].'.'.$r['relname'];
                $rows = in_array($r['relkind'], ['r', 'p', 'm']) && ($r['relkind'] !== 'm' || $r['relispopulated'])
                    ? (int) $db->query('select count(*) from "'.$r['nspname'].'"."'.$r['relname'].'"')->fetchColumn() : null;
                $inventory[] = ['schema' => $r['nspname'], 'name' => $r['relname'], 'kind' => $r['relkind'], 'rows' => $rows];
            }
            $env = $this->environment($password, $dir, $id);
            foreach (['pg_dump', 'pg_restore'] as $tool) {
                $version = new Process([BetaBackupTarget::BIN.'/'.$tool.'.exe', '--version'], $dir, $env, timeout: 10);
                $version->run();
                if (! $version->isSuccessful() || ! preg_match('/\(PostgreSQL\) 17\.2\s*$/', $version->getOutput())) {
                    throw new RuntimeException('BK_VERSION_CLIENTE');
                }
            }
            $stage = 'pg_dump';
            $partial = $dir.'/base.dump.partial';
            $dump = new Process([BetaBackupTarget::BIN.'/pg_dump.exe', '--host=127.0.0.1', '--port=5433', '--username='.BetaBackupTarget::ROLE,
                '--dbname='.BetaBackupTarget::DATABASE, '--format=custom', '--no-password', '--lock-wait-timeout=5s', '--snapshot='.$snapshot, '--file='.$partial], $dir, $env, timeout: 300);
            $dump->run();
            if (! $dump->isSuccessful() || ! is_file($partial) || filesize($partial) === 0) {
                throw new RuntimeException('BK_DUMP');
            }
            $db->commit();
            unset($password, $env);
            $stage = 'pg_restore_list';
            $list = new Process([BetaBackupTarget::BIN.'/pg_restore.exe', '--list', $partial], $dir, $this->environment(null, $dir, $id), timeout: 60);
            $list->run();
            if (! $list->isSuccessful() || ! str_contains($list->getOutput(), 'Format: CUSTOM') || ! str_contains($list->getOutput(), 'dbname: '.BetaBackupTarget::DATABASE)) {
                throw new RuntimeException('BK_LISTADO');
            }
            $toc = $list->getOutput();
            foreach ($inventory as $r) {
                $type = match ($r['kind']) { 'm' => 'MATERIALIZED VIEW', 'v' => 'VIEW', default => 'TABLE' };
                $pattern = preg_quote($r['schema'].' '.$r['name'], '/');
                if (! preg_match('/^\d+; \d+ \d+ '.$type.' '.$pattern.' /m', $toc)
                    || ($r['kind'] === 'r' && ! preg_match('/^\d+; \d+ \d+ TABLE DATA '.$pattern.' /m', $toc))) {
                    throw new RuntimeException('BK_TOC_COBERTURA');
                }
            }
            foreach ($sequences as $r) {
                if (! preg_match('/^\d+; \d+ \d+ SEQUENCE SET '.preg_quote($r['nspname'].' '.$r['relname'], '/').' /m', $toc)) {
                    throw new RuntimeException('BK_TOC_SECUENCIAS');
                }
            }
            $stage = 'integridad';
            $hash = strtoupper(hash_file('sha256', $partial));
            $file = $dir.'/base.dump';
            if (! rename($partial, $file) || $hash !== strtoupper(hash_file('sha256', $file))) {
                throw new RuntimeException('BK_HASH');
            }
            file_put_contents($dir.'/contenido.list', $toc, LOCK_EX);
            $result = ['bytes' => filesize($file), 'sha256' => $hash, 'cobertura' => ['relations' => count($inventory), 'sequences' => count($sequences), 'snapshot' => true, 'restore_tested' => false]];
            file_put_contents($dir.'/recibo.json', json_encode(['id' => $id, 'estado' => 'completado', 'utc' => gmdate('c'),
                'identity' => $identity, 'result' => $result, 'inventory' => $inventory, 'seconds' => round(microtime(true) - $started, 2),
                'custodyUtc' => $custody['utc'], 'permissions' => ['readCoverage' => true, 'businessWrites' => false, 'memberships' => 0, 'rlsBypass' => false, 'otherDatabaseHbaDenied' => true],
                'pg_dump_exit' => $dump->getExitCode(), 'pg_restore_list_exit' => $list->getExitCode()], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX);
            return $result;
        } catch (Throwable $e) {
            if ($db?->inTransaction()) {
                $db->rollBack();
            }
            $code = str_starts_with($e->getMessage(), 'BK_') ? $e->getMessage() : 'BK_FALLO_CONTROLADO';
            file_put_contents($dir.'/fallo.json', json_encode(['id' => $id, 'estado' => 'fallido', 'stage' => $stage, 'code' => $code, 'utc' => gmdate('c')], JSON_PRETTY_PRINT));
            throw new RuntimeException($code);
        }
    }

    public static function isExpectedHbaRejection(\PDOException $e): bool
    {
        // PDO puede envolver el FATAL 28000 de HBA como fallo de conexión 08006.
        // Exigir además el rechazo literal y el triple host/rol/base; no aceptar timeouts ni fallos de contraseña.
        $state = $e->errorInfo[0] ?? (string) $e->getCode();
        if (preg_match('/SQLSTATE\[([A-Z0-9]{5})\]/', $e->getMessage(), $m)) {
            $state = $m[1];
        }
        return in_array($state, ['28000', '08006'], true)
            && str_contains($e->getMessage(), 'pg_hba.conf rejects connection for host "127.0.0.1", user "beta04_backup", database "postgres"');
    }

    private function environment(?string $password, string $dir, string $id): array
    {
        $env = [];
        foreach (array_unique([...array_keys(getenv()), ...array_keys($_ENV)]) as $key) {
            if (preg_match('/^(PG|DB_|APP_|MAIL_|AWS_|BK_)/', $key)) {
                $env[$key] = false;
            }
        }
        return [...$env, 'PGPASSWORD' => $password ?? false, 'PGAPPNAME' => 'BK-DEMO01/'.$id, 'PGCONNECT_TIMEOUT' => '5',
            'PGCLIENTENCODING' => 'UTF8', 'TEMP' => $dir, 'TMP' => $dir];
    }
}
