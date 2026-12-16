<?php

use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Models\SimulacroProgramado;
use App\Domains\Academico\Repositories\HabilitacionAcademicaRepository;
use App\Domains\Evaluaciones\DTOs\PreguntaData;
use App\Domains\Evaluaciones\Services\PreguntaService;
use App\Domains\Resultados\DTOs\EnviarEvaluacionData;
use App\Domains\Resultados\DTOs\FijacionIntentoData;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Repositories\EvaluacionAplicadaRepository;
use App\Domains\Resultados\Repositories\FijacionIntentoRepository;
use App\Domains\Resultados\Repositories\ResultadoAcademicoRepository;
use App\Domains\Resultados\Services\EvaluacionAplicadaService;
use App\Domains\Resultados\Services\FijacionIntentoService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Feature\Evaluaciones\Inc03BancoProtegidoTest as Banco;
use Tests\Feature\Resultados\FijacionIntentoContractTest as Fixture;

$root = getenv('INC03_EVIDENCE_DIR');
$schema = getenv('INC03_TEST_SCHEMA');
$prefix = 'D:/INTELECTA_BETA03/INC03-ACEL02-20261215/PG-';
if (! $root || ! str_starts_with(str_replace('\\', '/', $root), $prefix) || str_contains($root, '..') || ! preg_match('/^inc03_[a-f0-9]{12}$/D', (string) $schema)) {
    throw new RuntimeException('Expediente de prueba incorrecto.');
}
if (realpath(base_path()) !== realpath('C:/Users/vicen/.codex/worktrees/inc-03-acel-02/intelecta') || ! app()->environment('testing')
 || config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== 'intelecta_inc01a_test_20261215_3f9cd69e'
 || config('database.connections.pgsql.host') !== '127.0.0.1' || (string) config('database.connections.pgsql.port') !== '5433' || filled(config('database.connections.pgsql.url'))) {
    throw new RuntimeException('No es el destino PostgreSQL aislado autorizado.');
}
$identity = DB::selectOne('select current_database() as db,session_user as auth,host(inet_server_addr()) as host,inet_server_port() as port,pg_backend_pid() as pid,version() as version');
if ($identity->db !== 'intelecta_inc01a_test_20261215_3f9cd69e' || $identity->auth !== 'beta03_admin' || $identity->host !== '127.0.0.1' || $identity->port !== 5433) {
    throw new RuntimeException('Identidad efectiva de prueba distinta.');
}
DB::statement('SET ROLE beta03_app');
$diagnostico = [];
$previousSchema = getenv('INC03_PREVIOUS_SCHEMA');
if ($previousSchema && preg_match('/^inc03_[a-f0-9]{12}$/D', $previousSchema)) {
    DB::selectOne("select set_config('search_path',?,false)", [$previousSchema]);
    config(['database.connections.pgsql.search_path' => $previousSchema]);
    DB::beginTransaction();
    try {
        Fixture::fixture();
    } catch (PDOException $e) {
        $diagnostico['anterior'] = ['sqlState' => $e->errorInfo[0] ?? $e->getCode(), 'native' => $e->errorInfo[2] ?? $e->getMessage()];
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
    DB::statement('CREATE TEMP TABLE inc03_xid_probe (n integer)');
    DB::beginTransaction();
    DB::transaction(fn () => DB::select('select 1'));
    DB::table('pg_temp.inc03_xid_probe')->insert(['n' => 1]);
    $diagnostico['savepoint'] = DB::selectOne('select xmin::text as row_xid,pg_current_xact_id()::text as top_xid,pg_xact_status(xmin::text::xid8) as status from pg_temp.inc03_xid_probe');
    DB::rollBack();
}
if (! DB::selectOne("select has_database_privilege(current_user,current_database(),'CREATE') as ok")->ok) {
    throw new RuntimeException('Falta CREATE de esquema en la BD de prueba; no se conceden privilegios.');
}
DB::statement('CREATE SCHEMA "'.$schema.'" AUTHORIZATION beta03_app');
DB::selectOne("select set_config('search_path',?,false)", [$schema]);
config(['database.connections.pgsql.search_path' => $schema]);
if (DB::selectOne('select current_schema() as s')->s !== $schema) {
    throw new RuntimeException('Esquema de prueba no aislado.');
}
DB::statement("SET statement_timeout='90s'");
DB::statement("SET lock_timeout='10s'");
$r = ['identity' => $identity, 'schema' => $schema, 'effectiveRole' => 'beta03_app', 'startedUtc' => gmdate('c'), 'checks' => [], 'races' => [], 'diagnosticoFocal' => $diagnostico, 'scope' => 'Esquemas propios de pruebas; public y beta intactos'];
$save = function () use (&$r, $root) {
    file_put_contents($root.'/resultado.json', json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
};
$check = function ($id, $name, $pass, $details = []) use (&$r, $save) {
    $r['checks'][] = ['id' => $id, 'name' => $name, 'pass' => (bool) $pass, ...$details];
    $save();
    if (! $pass) {
        throw new RuntimeException('Comprobación no conforme: '.$id.' '.$name);
    }
};
$workers = [];
$spawn = function ($name, $args) use ($root, $schema, &$workers) {
    $input = $root.'/'.$name.'.input.json';
    $ready = $root.'/'.$name.'.ready.json';
    $result = $root.'/'.$name.'.result.json';
    $p = [...$args, 'schema' => $schema, 'ready' => $ready, 'result' => $result];
    file_put_contents($input, json_encode($p));
    $env = getenv();
    $env['INC03_WORKER_INPUT'] = $input;
    $proc = new Process([PHP_BINARY, '-c', 'D:/INTELECTA_BETA03/INC03-ACEL02-20261215/php-pruebas.ini', 'artisan', 'tinker', "--execute=require '".str_replace('\\', '/', base_path('tests/Postgres/Inc03Worker.php'))."';"], base_path(), $env, null, 90);
    $proc->start();
    $w = ['name' => $name, 'process' => $proc, 'ready' => $ready, 'result' => $result];
    $workers[] = $w;

    return $w;
};
$await = function ($condition, $seconds = 25) {
    $end = microtime(true) + $seconds;
    while (! $condition()) {
        if (microtime(true) > $end) {
            throw new RuntimeException('Timeout de sincronización de prueba, sin reintentos.');
        }usleep(50000);
    }
};
$finish = function ($w) {
    $exit = $w['process']->wait();
    if ($exit !== 0 || ! file_exists($w['result'])) {
        throw new RuntimeException('Worker falló: '.$w['name']);
    }

    return json_decode(file_get_contents($w['result']), true, 512, JSON_THROW_ON_ERROR);
};
$race = function ($id, $op, $f, $extra) use ($spawn, $await, $finish, $check, &$r, $save) {
    DB::beginTransaction();
    DB::table('postulantes')->where('id_post', $f['post']->id_post)->lockForUpdate()->first();
    try {
        $base = ['op' => $op, 'post' => $f['post']->id_post, 'plan' => $f['plan']->id_plan, 'insc' => $f['i']->id_insc];
        $a = $spawn($id.'-A', [...$base, ...$extra[0]]);
        $b = $spawn($id.'-B', [...$base, ...$extra[1]]);
        $await(fn () => file_exists($a['ready']) && file_exists($b['ready']));
        $pids = [json_decode(file_get_contents($a['ready']), true)['pid'], json_decode(file_get_contents($b['ready']), true)['pid']];
        $await(fn () => DB::table('pg_locks')->whereIn('pid', $pids)->where('granted', false)->distinct()->count('pid') === 2);
        $locks = DB::table('pg_locks')->whereIn('pid', $pids)->where('granted', false)->select('pid', 'locktype', 'mode', 'granted')->get();
        $check($id, 'Dos backends independientes solapados y bloqueados antes de liberar el mismo recurso', count(array_unique($pids)) === 2, ['pids' => $pids, 'waitLocks' => $locks]);
        DB::commit();
    } catch (Throwable $e) {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }throw $e;
    }
    $ra = $finish($a);
    $rb = $finish($b);
    $r['races'][$id] = [$ra, $rb];
    $save();

    return [$ra, $rb];
};
$reject = function ($id, $name, $action, $message, $sqlState = '23514') use ($check) {
    $state = null;
    $matches = false;
    DB::beginTransaction();
    try {
        $action();
        DB::commit();
    } catch (PDOException $e) {
        $state = $e->errorInfo[0] ?? $e->getCode();
        $matches = str_contains($e->getMessage(), $message);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
    $check($id, $name, $state === $sqlState && $matches, ['sqlState' => $state, 'expected' => $message]);
};
try {
    $code = Artisan::call('migrate', ['--force' => true]);
    file_put_contents($root.'/migraciones.log', Artisan::output());
    $check('SETUP', 'Migraciones reproducidas exclusivamente en esquema vacío de prueba', $code === 0 && DB::table('migrations')->count() === 48);
    $legacy = Fixture::fixture();
    $legacyId = DB::table('evaluaciones_aplicadas')->insertGetId(['id_post' => $legacy['post']->id_post, 'id_plantilla' => $legacy['plan']->id_plan, 'estado_eval_apl' => 'finalizada', 'puntaje_total_eval_apl' => '73.00', 'puntaje_maximo_eval_apl' => '100.00', 'porcentaje_eval_apl' => '73.00'], 'id_eval_apl');
    $epoch = Fixture::epoch();
    // Sesión adversa RR real: el servicio debe negar A2; el ensayo SQL aislado prueba la defensa contra su elusión.
    $rr = $spawn('T17-RR', ['op' => 'old_rr', 'post' => $legacy['post']->id_post, 'plan' => $legacy['plan']->id_plan, 'gate' => $root.'/T17.gate']);
    $await(fn () => file_exists($rr['ready']));
    DB::beginTransaction();
    foreach (['preguntas', 'evaluaciones_aplicadas', 'pregunta_procedencias', 'evaluacion_preguntas_asignadas'] as $t) {
        DB::statement('LOCK TABLE '.$t.' IN SHARE ROW EXCLUSIVE MODE');
    }
    $denied = false;
    $denialMessage = null;
    try {
        app(FijacionIntentoService::class)->activarEpoca($epoch);
    } catch (LogicException $e) {
        $denialMessage = $e->getMessage();
        $denied = str_contains($e->getMessage(), 'A2');
    }
    $check('T17', 'A2 detecta la sesión anterior, no la termina ni se autoacredita', $denied, ['reason' => $denialMessage]);
    DB::table('trazabilidad_epocas')->where('cobertura_id', $epoch)->lockForUpdate()->first();
    DB::table('trazabilidad_epocas')->where('cobertura_id', $epoch)->update(['estado' => 'ACTIVA', 'activada_at' => now()->utc()->format('Y-m-d H:i:s.uP'),
        'corte_max_id_eval_apl' => (int) DB::table('evaluaciones_aplicadas')->max('id_eval_apl'), 'corte_max_id_preg' => (int) DB::table('preguntas')->max('id_preg')]);
    DB::commit();
    file_put_contents($root.'/T17.gate', 'CORTE_AISLADO_CONFIRMADO');
    $rrr = $finish($rr);
    $r['races']['T17'] = $rrr;
    $check('T17', 'Snapshot RR antiguo no inserta falso legacy después del corte aun eludiendo A2', $rrr['status'] === 'EXPECTED_REJECTION' && $rrr['snapshotBefore'] === $rrr['snapshotAfter'] && $rrr['epochsSeenBefore'] === 0);
    $f = Fixture::fixture();
    $q = $f['questions'][0];
    $payload = Banco::payload($q);
    $ids = array_column($payload['alternativas'], 'id_alt');
    $payload['alternativas'][0]['texto_alt'] = 'Cambio local sin uso';
    $edited = app(PreguntaService::class)->update($q, PreguntaData::fromArray($payload));
    $check('T01', 'Edición incremental prospectiva mantiene identidades', $edited->id_preg === $q->id_preg && $edited->alternativas->pluck('id_alt')->all() === $ids);
    [$a,$b] = $race('T07', 'start', $f, [[], []]);
    $eid = $a['attempt'];
    $check('T07', 'Un solo intento nuevo, ambos inicios recuperan el mismo', $eid === $b['attempt'] && DB::table('evaluaciones_aplicadas')->where('id_post', $f['post']->id_post)->count() === 1);
    $e = EvaluacionAplicada::findOrFail($eid);
    $data = app(FijacionIntentoRepository::class)->leerFijada($eid);
    $check('T05', 'COMMIT FIJADA íntegro: cantidad, orden, suma y contexto', $e->estado_traza === 'FIJADA' && count($data->preguntas) === 3 && array_column($data->preguntas, 'orden') === [1, 2, 3] && $data->maximoCentavos() === 980 && $data->inscripcionId === $f['i']->id_insc);
    $q = $f['questions'][1];
    $alts = $q->alternativas()->orderBy('id_alt')->get();
    [$a,$b] = $race('T08', 'save', $f, [['attempt' => $eid, 'question' => $q->id_preg, 'alternative' => $alts[0]->id_alt, 'version' => 0], ['attempt' => $eid, 'question' => $q->id_preg, 'alternative' => $alts[1]->id_alt, 'version' => 0]]);
    $check('T08', 'Solo una versión rival se confirma; ninguna respuesta duplicada', count(array_filter([$a['saved']['guardada'], $b['saved']['guardada']])) === 1 && DB::table('respuestas_evaluacion')->where('id_eval_apl', $eid)->count() === 1);
    $saved = DB::table('respuestas_evaluacion')->where('id_eval_apl', $eid)->first();
    $ack = app(EvaluacionAplicadaService::class)->guardarBorrador($e, $f['post'], ['id_preg' => $q->id_preg, 'id_alt' => $saved->id_alt, 'version' => 0]);
    $check('T11', 'ACK perdido: reenvío idéntico recupera versión sin nueva escritura', $ack['guardada'] && $ack['respuesta']['version'] === 1);
    foreach (['texto_alt' => 'Texto ajeno', 'es_correcta_alt' => false, 'id_preg' => $f['questions'][0]->id_preg] as $column => $value) {
        $target = $f['questions'][2]->alternativas()->where('es_correcta_alt', true)->first();
        $reject('T02', 'Alternativa no seleccionada también protegida: '.$column, fn () => DB::table('alternativas')->where('id_alt', $target->id_alt)->update([$column => $value]), $column === 'id_preg' ? 'STOP02_PERTENENCIA_INMUTABLE' : 'STOP02_ALTERNATIVA_PROTEGIDA_O_INDETERMINADA');
    }
    $reject('T02', 'Borrado directo de alternativa asignada rechazado', fn () => DB::table('alternativas')->where('id_alt', $f['questions'][2]->alternativas()->first()->id_alt)->delete(), 'STOP02_ALTERNATIVA_PROTEGIDA_O_INDETERMINADA');
    $reject('T02', 'Taxonomía directa protegida', fn () => DB::table('temas')->where('id_tem', $f['tema']->id_tem)->update(['nombre_tem' => 'Cambio inválido']), 'STOP02_TAXONOMIA_PROTEGIDA');
    $old = $f['questions'][0]->fresh();
    $p = Banco::payload($old);
    $p['enunciado_preg'] = 'Versión futura protegida';
    $version = app(PreguntaService::class)->update($old, PreguntaData::fromArray($p));
    $check('T02', 'Se crea versión futura sin alterar pregunta consultable', $version->id_preg !== $old->id_preg && $version->version_de_id === $old->id_preg && $old->fresh()->enunciado_preg !== $p['enunciado_preg']);
    DB::transaction(function () use ($f) {
        DB::table('plantilla_preguntas')->where('id_plan', $f['plan']->id_plan)->delete();
        $f['plan']->update(['duracion_minutos_plan' => 99, 'estado_plan' => 'inactiva']);
        $f['questions'][0]->update(['estado_preg' => 'inactivo']);
    });
    $portal = app(EvaluacionAplicadaRepository::class)->portalEvaluation($e->fresh());
    $check('T04', 'Plantilla editada y banco inactivo no alteran recuperación FIJADA', count($portal['preguntas']) === 3 && $portal['plantilla']['duracion_minutos_plan'] === 7 && $portal['fecha_vencimiento'] === $e->vence_at->toISOString());
    [$a,$b] = $race('T09', 'close', $f, [['attempt' => $eid], ['attempt' => $eid]]);
    $events = DB::table('bitacora_sistema')->where('accion', 'finalizar_evaluacion')->where('entidad_id', (string) $eid)->count();
    $check('T09', 'Cierre concurrente único, evento único, máximo completo', $a['state'] === 'finalizada' && $b['state'] === 'finalizada' && $a['score'] === $b['score'] && $events === 1 && DB::table('respuestas_evaluacion')->where('id_eval_apl', $eid)->count() === 3);
    $check('T03', 'Resultado conserva alternativas originales', $e->fresh()->puntaje_maximo_eval_apl === '9.80' && $old->alternativas()->pluck('id_alt')->all() === $ids);
    $lost = Fixture::fixture();
    $w = $spawn('T11-DISCONNECT', ['op' => 'disconnect', 'post' => $lost['post']->id_post, 'plan' => $lost['plan']->id_plan, 'insc' => $lost['i']->id_insc, 'coverage' => $epoch]);
    $disconnected = $finish($w);
    $check('T11', 'Desconexión real antes de COMMIT no deja padre ni hijas', $disconnected['status'] === 'EXPECTED_DISCONNECT' && ! DB::table('evaluaciones_aplicadas')->where('id_eval_apl', $disconnected['attempt'])->exists() && ! DB::table('evaluacion_preguntas_asignadas')->where('id_eval_apl', $disconnected['attempt'])->exists());
    // Rechazos al COMMIT de contratos nuevos, sin eludir triggers o tocar intentos previos.
    foreach (['incompleto', 'half', 'plazo', 'contexto', 'cobertura'] as $case) {
        $reject('T06/T12', 'COMMIT rechaza '.$case, function () use ($case, $epoch) {
            $g = Fixture::fixture();
            $d = Fixture::capture($g);
            if ($case === 'incompleto') {
                app(FijacionIntentoRepository::class)->prepararNuevo($d, $epoch);

                return;
            }
            $attrs = ['id_post' => $d->postulanteId, 'id_plantilla' => $d->plantillaId, 'estado_eval_apl' => 'en_progreso', 'estado_traza' => 'PREPARANDO', 'codigo_eval_apl' => 'NEG-'.Str::uuid(),
                'protocolo_asignacion_version' => 'H01-B-v0.2.2', 'cobertura_id' => $case === 'cobertura' ? (string) Str::uuid() : $epoch,
                'cantidad_asignada' => 3, 'puntaje_maximo_eval_apl' => '9.80', 'duracion_segundos_fijada' => 420,
                'inicio_fijado_at' => $d->inicio->format('Y-m-d H:i:sP'), 'vence_at' => ($case === 'plazo' ? $d->vence()->addSecond() : $d->vence())->format('Y-m-d H:i:sP'),
                'id_insc_fijada' => $case === 'contexto' ? null : $d->inscripcionId, 'id_mat_fijada' => $d->matriculaId, 'id_prog_fijado' => $d->programaId];
            $new = DB::table('evaluaciones_aplicadas')->insertGetId($attrs, 'id_eval_apl');
            foreach (($case === 'half' ? array_slice($d->preguntas, 0, 1) : $d->preguntas) as $row) {
                DB::table('evaluacion_preguntas_asignadas')->insert(['id_eval_apl' => $new, 'id_preg' => $row['id_preg'], 'orden_asignado' => $row['orden'],
                    'puntaje_maximo_asignado' => FijacionIntentoData::decimal($row['centavos']), 'id_tem_asignado' => $row['id_tem'], 'id_area_asignada' => $row['id_area'], 'id_mat_asignada' => $row['id_mat'],
                    'etiquetas_taxonomia_fijadas' => json_encode($row['etiquetas']), 'registrado_at' => now()->format('Y-m-d H:i:sP')]);
            }
            DB::table('evaluaciones_aplicadas')->where('id_eval_apl', $new)->update(['estado_traza' => 'FIJADA', 'asignacion_fijada_at' => now()->format('Y-m-d H:i:s.uP')]);
        }, match ($case) {
            'incompleto' => 'DB08_PREPARANDO_NO_CONFIRMABLE','half' => 'DB08_COMPOSICION_INCOHERENTE','plazo' => 'DB08_TIEMPO_O_COBERTURA_INVALIDOS','contexto' => 'DB08_CONTEXTO_INCOHERENTE','cobertura' => 'INC03_ALTA_SIN_COBERTURA'
        });
    }
    $legacyNote = DB::table('evaluaciones_aplicadas')->where('id_eval_apl', $legacyId)->first();
    $sum = app(ResultadoAcademicoRepository::class)->contextualizados($legacy['post']->id_post);
    $check('T15', 'Nota histórica 73 conservada y excluida, no cero', (float) $legacyNote->puntaje_total_eval_apl === 73.0 && $sum['elegibles'] === 0 && $sum['excluidos']['CONTEXTO_NO_VERIFICABLE'] === 1);
    // Programa B posterior no captura resultados del programa A; ambos quedan separados.
    $g = Fixture::fixture();
    $other = ProgramaAcademico::create(['nombre_prog' => 'Contexto B PG', 'codigo_prog' => 'B-PG', 'estado_prog' => 'activo']);
    $i = InscripcionAcademica::create(['id_post' => $g['post']->id_post, 'id_prog' => $other->id_prog, 'fecha_inscripcion' => today(), 'estado_inscripcion' => 'activo']);
    $m = MatriculaAcademica::create(['id_insc' => $i->id_insc, 'id_post' => $g['post']->id_post, 'id_prog' => $other->id_prog, 'fecha_matricula_mat' => today(), 'monto_matricula_mat' => 100, 'estado_matricula_mat' => 'activa']);
    app(HabilitacionAcademicaRepository::class)->syncForMatricula($m);
    $s = app(EvaluacionAplicadaService::class);
    foreach ([$g['i']->id_insc, $i->id_insc] as $insc) {
        $ev = $s->iniciar($g['post'], $g['plan'], inscripcionId: $insc);
        $question = $g['questions'][1];
        $s->guardarBorrador($ev, $g['post'], ['id_preg' => $question->id_preg, 'id_alt' => $question->alternativas()->where('es_correcta_alt', true)->sole()->id_alt, 'version' => 0]);
        $s->enviar($ev, $g['post'], new EnviarEvaluacionData([], null));
    }
    $sum = app(ResultadoAcademicoRepository::class)->contextualizados($g['post']->id_post);
    $check('T14', 'Dos programas e inscripciones sin última inscripción ni mezcla', $sum['elegibles'] === 2 && $sum['grupos']->count() === 2 && $sum['grupos']->pluck('id_prog')->unique()->count() === 2);
    $check('T14', 'Taxonomía del agregado proviene de asignaciones', $sum['grupos'][0]['taxonomia'][0]['id_mat_asignada'] === $g['materia']->id_mat);
    $reject('T13', 'FK restrictiva/contexto impide borrar inscripción fijada', fn () => DB::table('inscripciones_academicas')->where('id_insc', $g['i']->id_insc)->delete(), 'DB07_CONTEXTO_FIJADO');
    $reject('T13', 'Contexto no puede reasignarse a otro programa', fn () => DB::table('inscripciones_academicas')->where('id_insc', $g['i']->id_insc)->update(['id_prog' => $other->id_prog]), 'DB07_CONTEXTO_FIJADO');
    $sg = Fixture::fixture();
    $now = now('America/La_Paz');
    $sim = SimulacroProgramado::create(['id_prog' => $sg['program']->id_prog, 'id_plantilla' => $sg['plan']->id_plan,
        'titulo_sim' => 'Fixture relacional PG INC03', 'fecha_sim' => $now->format('Y-m-d'), 'hora_inicio_sim' => $now->copy()->subMinute()->format('H:i:s'),
        'hora_fin_sim' => $now->copy()->addMinutes(10)->format('H:i:s'), 'estado_sim' => 'programado']);
    $simEval = $s->iniciar($sg['post'], $sg['plan'], $sim->id_sim, inscripcionId: $sg['i']->id_insc);
    $check('T13', 'Simulacro fijado conserva FK aditiva sin sustituir la histórica', $simEval->id_sim_fijado === $sim->id_sim);
    $reject('T13', 'Borrado de simulacro fijado rechazado', fn () => DB::table('simulacros_programados')->where('id_sim', $sim->id_sim)->delete(), 'DB07_CONTEXTO_FIJADO');
    $reject('T13', 'Reprogramación directa de simulacro fijado rechazada', fn () => DB::table('simulacros_programados')->where('id_sim', $sim->id_sim)->update(['hora_fin_sim' => '23:59:59']), 'DB07_CONTEXTO_FIJADO');
    $sq = $sg['questions'][0];
    $s->guardarBorrador($simEval, $sg['post'], ['id_preg' => $sq->id_preg, 'id_alt' => $sq->alternativas()->first()->id_alt, 'version' => 0]);
    $s->enviar($simEval, $sg['post'], new EnviarEvaluacionData([], null));
    $tg = Fixture::fixture();
    $tg['plan']->update(['duracion_minutos_plan' => 1]); // Plantilla nueva de prueba, antes de su primer intento.
    $timed = $s->iniciar($tg['post'], $tg['plan'], inscripcionId: $tg['i']->id_insc);
    $tq = $tg['questions'][0];
    $ta = $tq->alternativas()->where('es_correcta_alt', true)->sole();
    $s->guardarBorrador($timed, $tg['post'], ['id_preg' => $tq->id_preg, 'id_alt' => $ta->id_alt, 'version' => 0]);
    $save();
    $waitUntil = $timed->vence_at->getTimestamp() + 0.2;
    while (microtime(true) < $waitUntil) {
        usleep(100000);
    } // Vencimiento natural; sin tocar reloj o fechas del intento.
    $late = false;
    try {
        $s->guardarBorrador($timed, $tg['post'], ['id_preg' => $tq->id_preg, 'id_alt' => $ta->id_alt, 'version' => 1]);
    } catch (ValidationException) {
        $late = true;
    }
    $closed = $s->cerrarVencida($timed, $tg['post'], true);
    $check('T10', 'Vencimiento natural PG: no admite selección tardía, cierre al acceso y omitidas cero', $late && $closed->estado_eval_apl === 'finalizada' && $closed->puntaje_total_eval_apl === '0.10' && $closed->puntaje_maximo_eval_apl === '9.80', ['started' => $timed->inicio_fijado_at->toISOString(), 'deadline' => $timed->vence_at->toISOString(), 'closed' => $closed->fecha_fin_eval_apl->toISOString()]);
    $ctx = Fixture::fixture();
    $group = GrupoAcademico::create(['id_prog' => $ctx['program']->id_prog, 'nombre_grupo' => 'Grupo prueba RR', 'codigo_grupo' => 'RR-'.Str::random(8), 'estado_grupo' => 'activo']);
    $cw = $spawn('T14-RR-CONTEXTO', ['op' => 'old_ctx_rr', 'post' => $ctx['post']->id_post, 'plan' => $ctx['plan']->id_plan, 'insc' => $ctx['i']->id_insc, 'group' => $group->id_grupo, 'gate' => $root.'/T14-contexto.gate']);
    $await(fn () => file_exists($cw['ready']));
    $ce = $s->iniciar($ctx['post'], $ctx['plan'], inscripcionId: $ctx['i']->id_insc);
    file_put_contents($root.'/T14-contexto.gate', 'FIJADA_CONFIRMADA');
    $cr = $finish($cw);
    $r['races']['T14-contexto'] = $cr;
    $check('T14', 'Sesión RR previa no reasigna grupo tras COMMIT FIJADA', $cr['status'] === 'EXPECTED_REJECTION' && $cr['snapshotBefore'] === $cr['snapshotAfter'] && DB::table('inscripciones_academicas')->where('id_insc', $ctx['i']->id_insc)->value('id_grupo') === null, ['sqlState' => $cr['sqlState']]);
    $cq = $ctx['questions'][0];
    $s->guardarBorrador($ce, $ctx['post'], ['id_preg' => $cq->id_preg, 'id_alt' => $cq->alternativas()->first()->id_alt, 'version' => 0]);
    $s->enviar($ce, $ctx['post'], new EnviarEvaluacionData([], null));
    // Segundo corte positivo: trabajadores anteriores cerrados, A3 ordenado y A4 por servicio.
    DB::table('trazabilidad_epocas')->where('cobertura_id', $epoch)->update(['estado' => 'SUSPENDIDA', 'suspendida_at' => now()->format('Y-m-d H:i:s.uP'), 'motivo_cierre' => 'Prueba de barrera irreversible']);
    $reject('T17', 'Suspender no habilita escritor legacy', fn () => DB::table('evaluaciones_aplicadas')->insert(['id_post' => $legacy['post']->id_post, 'id_plantilla' => $legacy['plan']->id_plan]), 'INC03_NUEVO_LEGACY_TRAS_CORTE');
    $second = Fixture::epoch();
    DB::beginTransaction();
    $lockOrder = [];
    foreach (['preguntas', 'evaluaciones_aplicadas', 'pregunta_procedencias', 'evaluacion_preguntas_asignadas'] as $t) {
        DB::statement('LOCK TABLE '.$t.' IN SHARE ROW EXCLUSIVE MODE');
        $lockOrder[] = $t;
    }
    app(FijacionIntentoService::class)->activarEpoca($second);
    DB::commit();
    $check('T17', 'Corte positivo por servicio, sin otras sesiones, relectura durable', DB::table('trazabilidad_epocas')->where('cobertura_id', $second)->value('estado') === 'ACTIVA', ['A3Order' => $lockOrder, 'coverage' => $second]);
    DB::table('trazabilidad_epocas')->where('cobertura_id', $second)->update(['estado' => 'SUSPENDIDA', 'suspendida_at' => now()->format('Y-m-d H:i:s.uP'), 'motivo_cierre' => 'Cierre pruebas aisladas']);
    $check('CIERRE', 'Cero intentos abiertos y frontera conservada', DB::table('evaluaciones_aplicadas')->where('estado_eval_apl', 'en_progreso')->count() === 0 && DB::selectOne('select inc03_hubo_corte() as corte')->corte);
    $r['status'] = 'PASS';
} catch (Throwable $e) {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }$r['status'] = 'FAIL';
    $r['error'] = $e->getMessage();
} finally {
    foreach ($workers as $w) {
        if ($w['process']->isRunning()) {
            $w['process']->wait();
        }
    }
    $r['finishedUtc'] = gmdate('c');
    $save();
}
if ($r['status'] !== 'PASS') {
    throw new RuntimeException('Prueba PG no conforme; conservar esquema/evidencia y corregir focalmente: '.($r['error'] ?? ''));
}
echo 'INC03_PG_PASS';
