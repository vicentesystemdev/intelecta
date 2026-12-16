<?php

// Invocado exclusivamente mediante Artisan/tinker en la BD de pruebas y esquema de ejecución único.
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\DTOs\EnviarEvaluacionData;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Repositories\FijacionIntentoRepository;
use App\Domains\Resultados\Services\CapturaFijacionIntentoService;
use App\Domains\Resultados\Services\EvaluacionAplicadaService;
use App\Http\Controllers\EvaluacionAplicadaController;
use Illuminate\Support\Facades\DB;

$input = getenv('INC03_WORKER_INPUT');
$root = 'D:/INTELECTA_BETA03/INC03-ACEL02-20261215/';
if (! $input || ! str_starts_with(str_replace('\\', '/', $input), $root.'PG-') || str_contains($input, '..')) {
    throw new RuntimeException('Entrada de worker fuera de prueba.');
}
$p = json_decode(file_get_contents($input), true, 512, JSON_THROW_ON_ERROR);
if (! preg_match('/^inc03_[a-f0-9]{12}$/D', $p['schema']) || ! str_starts_with($p['ready'], dirname($input).'/') || ! str_starts_with($p['result'], dirname($input).'/')) {
    throw new RuntimeException('Rutas o esquema no aislados.');
}
if (! app()->environment('testing') || config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== 'intelecta_inc01a_test_20261215_3f9cd69e'
 || config('database.connections.pgsql.host') !== '127.0.0.1' || (string) config('database.connections.pgsql.port') !== '5433' || filled(config('database.connections.pgsql.url'))) {
    throw new RuntimeException('Destino worker incorrecto.');
}
config(['database.connections.pgsql.search_path' => $p['schema']]);
DB::purge('pgsql');
$identity = DB::selectOne('select current_database() as db,session_user as auth,host(inet_server_addr()) as host,inet_server_port() as port,pg_backend_pid() as pid,current_schema() as schema');
if ($identity->auth !== 'beta03_admin' || $identity->db !== 'intelecta_inc01a_test_20261215_3f9cd69e' || $identity->host !== '127.0.0.1' || $identity->port !== 5433 || $identity->schema !== $p['schema']) {
    throw new RuntimeException('Identidad worker no conforme.');
}
DB::statement('SET ROLE beta03_app');
DB::selectOne("select set_config('application_name',?,false)", ['inc03_'.$p['op'].'_'.$identity->pid]);
DB::statement("SET statement_timeout='60s'");
DB::statement("SET lock_timeout='30s'");
$r = ['identity' => $identity, 'op' => $p['op'], 'startedUtc' => gmdate('c')];
try {
    DB::beginTransaction();
    if (in_array($p['op'], ['old_rr', 'old_ctx_rr'], true)) {
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $r['snapshotBefore'] = DB::selectOne('select pg_current_snapshot()::text as snapshot,txid_current() as tx')->snapshot;
        $r['epochsSeenBefore'] = DB::table('trazabilidad_epocas')->whereNotNull('activada_at')->count();
    }
    file_put_contents($p['ready'], json_encode(['pid' => $identity->pid, 'utc' => gmdate('c'), 'op' => $p['op']]));
    if (in_array($p['op'], ['old_rr', 'old_ctx_rr'], true)) {
        $until = microtime(true) + 45;
        while (! file_exists($p['gate'])) {
            if (microtime(true) > $until) {
                throw new RuntimeException('Barrera RR no liberada.');
            }usleep(50000);
        }
        $r['snapshotAfter'] = DB::selectOne('select pg_current_snapshot()::text as snapshot')->snapshot;
        if ($p['op'] === 'old_ctx_rr') {
            DB::table('inscripciones_academicas')->where('id_insc', $p['insc'])->update(['id_grupo' => $p['group']]);
        } else {
            DB::table('evaluaciones_aplicadas')->insert(['id_post' => $p['post'], 'id_plantilla' => $p['plan'], 'estado_eval_apl' => 'en_progreso']);
        }
    } else {
        $s = app(EvaluacionAplicadaService::class);
        $post = Postulante::findOrFail($p['post']);
        if ($p['op'] === 'start') {
            $e = $s->iniciar($post, PlantillaEvaluacion::findOrFail($p['plan']), inscripcionId: $p['insc']);
            $r['attempt'] = $e->id_eval_apl;
        } elseif ($p['op'] === 'save') {
            $r['saved'] = $s->guardarBorrador(EvaluacionAplicada::findOrFail($p['attempt']), $post, ['id_preg' => $p['question'], 'id_alt' => $p['alternative'], 'version' => $p['version']]);
        } elseif ($p['op'] === 'close') {
            $method = new ReflectionMethod(EvaluacionAplicadaController::class, 'finalizar');
            $e = $method->invoke(app(EvaluacionAplicadaController::class), EvaluacionAplicada::findOrFail($p['attempt']), $post, new EnviarEvaluacionData([], null), false, false);
            $r['attempt'] = $e->id_eval_apl;
            $r['state'] = $e->estado_eval_apl;
            $r['score'] = $e->puntaje_total_eval_apl;
        } elseif ($p['op'] === 'disconnect') {
            $data = app(CapturaFijacionIntentoService::class)->capturar($p['post'], $p['plan'], $p['insc']);
            $id = app(FijacionIntentoRepository::class)->prepararNuevo($data, $p['coverage']);
            file_put_contents($p['result'], json_encode(['status' => 'EXPECTED_DISCONNECT', 'attempt' => $id, 'pid' => $identity->pid, 'utc' => gmdate('c')]));
            // Cierre real de esta conexión aislada sin COMMIT; PostgreSQL debe revertirla.
            exit(0);
        } else {
            throw new RuntimeException('Operación no autorizada en worker.');
        }
    }
    DB::commit();
    $r['status'] = 'PASS';
} catch (PDOException $e) {
    $r['sqlState'] = $e->errorInfo[0] ?? $e->getCode();
    $r['reason'] = str_contains($e->getMessage(), 'INC03_NUEVO_LEGACY_TRAS_CORTE') ? 'INC03_NUEVO_LEGACY_TRAS_CORTE' : 'ERROR_SQL';
    $r['status'] = $p['op'] === 'old_rr' && $r['sqlState'] === '23514' && $r['reason'] === 'INC03_NUEVO_LEGACY_TRAS_CORTE' ? 'EXPECTED_REJECTION' : 'FAIL';
    if ($p['op'] === 'old_ctx_rr' && in_array($r['sqlState'], ['23503', '40001'], true)) {
        $r['status'] = 'EXPECTED_REJECTION';
        $r['reason'] = 'CONTEXTO_RR_PROTEGIDO';
    }
} catch (Throwable $e) {
    $r['status'] = 'FAIL';
    $r['reason'] = $e->getMessage();
} finally {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }$r['finishedUtc'] = gmdate('c');
    file_put_contents($p['result'], json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
if ($r['status'] === 'FAIL') {
    throw new RuntimeException('Worker no conforme: '.$p['op']);
}
echo 'INC03_WORKER_'.$r['status'];
