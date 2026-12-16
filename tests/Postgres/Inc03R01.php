<?php

// Prueba focal con COMMIT real. Nunca se conecta a la base operativa.
use App\Domains\Resultados\DTOs\EnviarEvaluacionData;
use App\Domains\Resultados\Services\EvaluacionAplicadaService as S;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Resultados\FijacionIntentoContractTest as F;

if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'intelecta_inc01a_test_20261215_3f9cd69e'
    || config('database.connections.pgsql.host') !== '127.0.0.1' || (string) config('database.connections.pgsql.port') !== '5433') {
    throw new RuntimeException('Destino de pruebas incorrecto');
}
$root = getenv('R01_EVIDENCE');
if (! is_dir($root) || ! str_starts_with($root, 'D:/INTELECTA_BETA03/DEV-ACEL04-20261216/')) {
    throw new RuntimeException('Evidencia fuera de alcance');
}
$id = DB::selectOne('select current_database() as db,host(inet_server_addr()) as host,inet_server_port() as port,session_user as auth');
if ($id->auth !== 'beta03_admin' || $id->host !== '127.0.0.1' || $id->port !== 5433) {
    throw new RuntimeException('Identidad incorrecta');
}
DB::statement('SET ROLE beta03_app');
$schema = 'r01_'.bin2hex(random_bytes(6));
DB::statement('CREATE SCHEMA '.$schema.' AUTHORIZATION beta03_app');
DB::selectOne("select set_config('search_path',?,false)", [$schema]);
config(['database.connections.pgsql.search_path' => $schema]);
DB::statement("SET statement_timeout='30s'");
DB::statement("SET lock_timeout='5s'");
$r = ['identity' => $id, 'schema' => $schema, 'started' => gmdate('c'), 'checks' => []];
$save = function () use (&$r, $root) {
    file_put_contents($root.'/resultado.json', json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
};
$check = function ($name, $pass, $detail = []) use (&$r, $root) {
    $r['checks'][] = compact('name', 'pass', 'detail');
    file_put_contents($root.'/resultado.json', json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    if (! $pass) {
        throw new RuntimeException($name);
    }
};
$paths = array_filter(glob(database_path('migrations/*.php')), fn ($p) => ! str_contains(basename($p), '050400'));
$code = Artisan::call('migrate', ['--path' => $paths, '--realpath' => true, '--force' => true]);
file_put_contents($root.'/migraciones-iniciales.log', Artisan::output());
$check('48 migraciones de referencia', $code === 0 && DB::table('migrations')->count() === 48);
$legacy = F::fixture();
$targets = [];
foreach (['en_progreso', 'finalizada'] as $state) {
    $targets[$state] = DB::table('evaluaciones_aplicadas')->insertGetId(['id_post' => $legacy['post']->id_post, 'id_plantilla' => $legacy['plan']->id_plan, 'estado_eval_apl' => $state], 'id_eval_apl');
}
// La guarda del corte exige ausencia de abiertos; estos destinos son fixtures legacy finalizados inicialmente.
DB::table('evaluaciones_aplicadas')->where('id_eval_apl', $targets['en_progreso'])->update(['estado_eval_apl' => 'finalizada']);
$epoch = F::epoch();
DB::transaction(function () use ($epoch) {
    foreach (['preguntas', 'evaluaciones_aplicadas', 'pregunta_procedencias', 'evaluacion_preguntas_asignadas'] as $t) {
        DB::statement('LOCK TABLE '.$t.' IN SHARE ROW EXCLUSIVE MODE');
    }
    // Corte de un esquema aislado: otras sesiones de la misma BD no participan en este namespace.
    DB::table('trazabilidad_epocas')->where('cobertura_id', $epoch)->update(['estado' => 'ACTIVA', 'activada_at' => now()->utc()->format('Y-m-d H:i:s.uP'), 'corte_max_id_eval_apl' => DB::table('evaluaciones_aplicadas')->max('id_eval_apl'), 'corte_max_id_preg' => DB::table('preguntas')->max('id_preg')]);
});
DB::table('evaluaciones_aplicadas')->where('id_eval_apl', $targets['en_progreso'])->update(['estado_eval_apl' => 'en_progreso']);
$service = app(S::class);
$make = function () use ($service) {
    $f = F::fixture();
    DB::beginTransaction();
    $e = $service->iniciar($f['post'], $f['plan'], inscripcionId: $f['i']->id_insc);
    file_put_contents(getenv('R01_EVIDENCE').'/tiempo-'.$e->id_eval_apl.'.json', json_encode(DB::selectOne('select e.inicio_fijado_at,e.vence_at,e.asignacion_fijada_at,ep.activada_at,e.duracion_segundos_fijada,e.id_sim,e.id_sim_fijado,e.id_eval_apl,ep.corte_max_id_eval_apl from evaluaciones_aplicadas e join trazabilidad_epocas ep using(cobertura_id) where e.id_eval_apl=?', [$e->id_eval_apl])));
    DB::commit();
    $q = $f['questions'][0];
    $alt = $q->alternativas()->where('es_correcta_alt', true)->sole();
    $ack = $service->guardarBorrador($e, $f['post'], ['id_preg' => $q->id_preg, 'id_alt' => $alt->id_alt, 'version' => 0]);

    return [$f, $e, $q, $alt, $ack];
};
[$f,$e,$q] = $make();
$response = DB::table('respuestas_evaluacion')->where('id_eval_apl', $e->id_eval_apl)->sole();
DB::beginTransaction();
DB::table('respuestas_evaluacion')->where('id_resp_eval', $response->id_resp_eval)->update(['id_eval_apl' => $targets['en_progreso']]);
DB::commit();
$check('Reproducción: traslado FIJADA abierta a legacy confirmado indebidamente', ! DB::table('respuestas_evaluacion')->where('id_eval_apl', $e->id_eval_apl)->exists() && DB::table('respuestas_evaluacion')->where('id_eval_apl', $targets['en_progreso'])->where('id_resp_eval', $response->id_resp_eval)->exists(), ['source' => $e->id_eval_apl, 'destination' => $targets['en_progreso'], 'commit' => true]);
file_put_contents($root.'/REPRODUCIDO', gmdate('c'));
$file = database_path('migrations/2026_12_16_050400_protect_inc03_response_identity.php');
$until = microtime(true) + 600;
while (! is_file($file)) {
    if (microtime(true) > $until) {
        throw new RuntimeException('Esperando corrección focal; no reintento');
    }usleep(250000);
}
$code = Artisan::call('migrate', ['--path' => [$file], '--realpath' => true, '--force' => true]);
file_put_contents($root.'/migracion-correctiva.log', Artisan::output());
$check('Migración 49 focal aplicada', $code === 0 && DB::table('migrations')->count() === 49);
[$f,$e,$q,$alt,$ack] = $make();
[$g,$other] = $make();
$rid = DB::table('respuestas_evaluacion')->where('id_eval_apl', $e->id_eval_apl)->value('id_resp_eval');
$fingerprint = fn () => hash('sha256', json_encode(array_map(fn ($t) => DB::table($t)->orderByRaw('1')->get()->all(), ['evaluaciones_aplicadas', 'evaluacion_preguntas_asignadas', 'respuestas_evaluacion'])));
$reject = function ($name, $action) use ($check, $fingerprint) {
    $before = $fingerprint();
    $sqlstate = null;
    DB::beginTransaction();
    try {
        $action();
        DB::commit();
    } catch (PDOException$x) {
        $sqlstate = $x->errorInfo[0] ?? $x->getCode();
    } finally {
        while (DB::transactionLevel()) {
            DB::rollBack();
        }
    }$check($name, $sqlstate === '23514' && $before === $fingerprint(), ['sqlstate' => $sqlstate, 'preserved' => $before === $fingerprint()]);
};
foreach (['abierto', 'finalizado'] as $sourceState) {
    if ($sourceState === 'finalizado') {
        $service->enviar($e, $f['post'], new EnviarEvaluacionData([], null));
    }
    foreach ($targets as $state => $dest) {
        $reject('FIJADA '.$sourceState.' a legacy '.$state, fn () => DB::table('respuestas_evaluacion')->where('id_resp_eval', $rid)->update(['id_eval_apl' => $dest]));
    }
    $reject('FIJADA '.$sourceState.' a FIJADA', fn () => DB::table('respuestas_evaluacion')->where('id_resp_eval', $rid)->update(['id_eval_apl' => $other->id_eval_apl]));
    $reject('Identidad pregunta '.$sourceState, fn () => DB::table('respuestas_evaluacion')->where('id_resp_eval', $rid)->update(['id_preg' => $f['questions'][1]->id_preg]));
    $reject('Identidad respuesta '.$sourceState, fn () => DB::table('respuestas_evaluacion')->where('id_resp_eval', $rid)->update(['id_resp_eval' => $rid + 100000]));
    $reject('DELETE '.$sourceState, fn () => DB::table('respuestas_evaluacion')->where('id_resp_eval', $rid)->delete());
    $reject('Soft delete '.$sourceState, fn () => DB::table('respuestas_evaluacion')->where('id_resp_eval', $rid)->update(['deleted_at' => now()]));
}
$legacyRid = $response->id_resp_eval;
$reject('legacy a FIJADA', fn () => DB::table('respuestas_evaluacion')->where('id_resp_eval', $legacyRid)->update(['id_eval_apl' => $other->id_eval_apl]));
$repeat = $service->guardarBorrador($other, $g['post'], ['id_preg' => $g['questions'][0]->id_preg, 'id_alt' => $g['questions'][0]->alternativas()->where('es_correcta_alt', true)->sole()->id_alt, 'version' => 0]);
$check('ACK idéntico sin duplicación', $repeat['guardada'] && $repeat['respuesta']['version'] === 1 && DB::table('respuestas_evaluacion')->where('id_eval_apl', $other->id_eval_apl)->count() === 1);
$service->enviar($other, $g['post'], new EnviarEvaluacionData([], null));
$first = $other->fresh();
$service->enviar($first, $g['post'], new EnviarEvaluacionData([], null));
$check('Cierre idempotente, omisiones cero y denominador completo', $first->puntaje_maximo_eval_apl === '9.80' && $first->puntaje_total_eval_apl === '0.10' && DB::table('respuestas_evaluacion')->where('id_eval_apl', $other->id_eval_apl)->count() === 3);
$timed = F::fixture();
$timed['plan']->update(['duracion_minutos_plan' => 1]);
$te = $service->iniciar($timed['post'], $timed['plan'], inscripcionId: $timed['i']->id_insc);
$until = $te->vence_at->getTimestamp() + 0.2;
while (microtime(true) < $until) {
    usleep(200000);
}
$reject('Selección tardía rechazada por servidor', fn () => DB::table('respuestas_evaluacion')->insert(['id_eval_apl' => $te->id_eval_apl, 'id_preg' => $timed['questions'][0]->id_preg, 'id_alt' => $timed['questions'][0]->alternativas()->first()->id_alt]));
$service->cerrarVencida($te, $timed['post'], true);
$check('Vencimiento natural cierra con cero y máximo completo', $te->fresh()->estado_eval_apl === 'finalizada' && $te->fresh()->puntaje_total_eval_apl === '0.00' && $te->fresh()->puntaje_maximo_eval_apl === '9.80');
$r['finished'] = gmdate('c');
$save();
echo 'R01 PASS'.PHP_EOL;
