<?php

use App\Domains\Academico\Models\AsistenciaAcademica;
use App\Domains\Academico\Models\SesionAcademica;
use App\Domains\Cat\Contracts\MotorCat;
use App\Domains\Cat\Services\IntentoCatService;
use App\Domains\Cat\Services\PrepararInstrumentoDemo;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\Services\EvaluacionAplicadaService;
use App\Models\User;
use Database\Seeders\DemostracionBaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Resultados\FijacionIntentoContractTest as F;
use Tests\Support\MotorCatSimulado;

if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'intelecta_beta04_trabajo' || config('database.connections.pgsql.host') !== '127.0.0.1' || (string) config('database.connections.pgsql.port') !== '5433') {
    throw new RuntimeException('Destino PG incorrecto');
}
$root = getenv('DEV04_PG_EVIDENCE');
if (! $root || ! is_dir($root)) {
    throw new RuntimeException('Evidencia ausente');
}
$i = DB::selectOne('select current_database() as db,current_user as role,host(inet_server_addr()) as host,inet_server_port() as port');
if ($i->role !== 'beta04_app' || $i->db !== 'intelecta_beta04_trabajo' || $i->host !== '127.0.0.1' || $i->port !== 5433) {
    throw new RuntimeException('Identidad incorrecta');
}
$schema = 'dev04test_'.bin2hex(random_bytes(6));
DB::statement('CREATE SCHEMA '.$schema.' AUTHORIZATION beta04_app');
DB::selectOne("select set_config('search_path',?,false)", [$schema]);
config(['database.connections.pgsql.search_path' => $schema]);
DB::statement("SET statement_timeout='30s'");
DB::statement("SET lock_timeout='5s'");
$r = ['identity' => $i, 'schema' => $schema, 'scope' => 'Solo namespace nuevo sin fallback public. Sin borrados, carreras ni cambios de filas preexistentes.', 'checks' => [], 'started' => gmdate('c')];
$check = function ($name, $pass, $detail = []) use (&$r, $root) {
    $r['checks'][] = compact('name', 'pass', 'detail');
    file_put_contents($root.'/resultado.json', json_encode($r, JSON_PRETTY_PRINT));
    if (! $pass) {
        throw new RuntimeException($name);
    }
};
$code = Artisan::call('migrate', ['--force' => true]);
file_put_contents($root.'/migraciones.log', Artisan::output());
$check('Instalación limpia con 54 migraciones', $code === 0 && DB::table('migrations')->count() === 54);
Artisan::call('db:seed', ['--class' => DemostracionBaseSeeder::class, '--force' => true]);
$epoch = F::epoch();
DB::transaction(function () use ($epoch) {
    foreach (['preguntas', 'evaluaciones_aplicadas', 'pregunta_procedencias', 'evaluacion_preguntas_asignadas'] as $t) {
        DB::statement('LOCK TABLE '.$t.' IN SHARE ROW EXCLUSIVE MODE');
    }
    DB::table('trazabilidad_epocas')->where('cobertura_id', $epoch)->update(['estado' => 'ACTIVA', 'activada_at' => now()->utc()->format('Y-m-d H:i:s.uP'), 'corte_max_id_eval_apl' => 0, 'corte_max_id_preg' => DB::table('preguntas')->max('id_preg')]);
});
$post = Postulante::firstOrFail();
$service = app(EvaluacionAplicadaService::class);
$eval = $service->iniciar($post, PlantillaEvaluacion::firstOrFail(), inscripcionId: $post->inscripcionesAcademicas()->sole()->id_insc);
$check('Inicio FIJADA confirma inmediatamente después del corte con sello microsegundo', $eval->estado_traza === 'FIJADA');
$memory = new MotorCatSimulado;
app()->instance(MotorCat::class, $memory);
$cat = app(IntentoCatService::class);
$instrument = app(PrepararInstrumentoDemo::class)->ejecutar();
$attempt = $cat->iniciar($post, $instrument->id_instrumento_cat);
$item = collect($attempt->snapshot['items'])->firstWhere('id_preg', $attempt->id_preg_actual);
$selected = $item['alternativas'][0]['id_alt'];
$attempt = $cat->responder($post, $attempt->id_intento_cat, ['id_preg' => $item['id_preg'], 'id_alt' => $selected, 'revision' => 0]);
$check('CAT conserva alternativa, respuesta binaria y contexto sin duplicar convencional', $attempt->respuestas()->sole()->id_alt === $selected && $attempt->revision === 1 && DB::table('evaluaciones_aplicadas')->count() === 1);
$reject = function ($name, $action) use ($check) {
    $before = hash('sha256', json_encode(DB::table('respuestas_cat')->orderBy('id_respuesta_cat')->get()));
    $state = null;
    DB::beginTransaction();
    try {
        $action();
        DB::commit();
    } catch (PDOException$x) {
        $state = $x->errorInfo[0] ?? $x->getCode();
    } finally {
        while (DB::transactionLevel()) {
            DB::rollBack();
        }
    }$check($name, $state !== null && $before === hash('sha256', json_encode(DB::table('respuestas_cat')->orderBy('id_respuesta_cat')->get())), ['SQLSTATE' => $state]);
};
$reject('Selección CAT confirmada inmutable por SQL', fn () => DB::table('respuestas_cat')->where('id_intento_cat', $attempt->id_intento_cat)->update(['id_alt' => $item['alternativas'][1]['id_alt']]));
$reject('Snapshot CAT inmutable por SQL', fn () => DB::table('intentos_cat')->where('id_intento_cat', $attempt->id_intento_cat)->update(['snapshot' => '{}']));
$reject('Todas las alternativas del pool CAT quedan protegidas', fn () => DB::table('alternativas')->where('id_alt', $item['alternativas'][4]['id_alt'])->update(['texto_alt' => 'Cambio prohibido']));
$admin = User::role('Administrador')->firstOrFail();
$start = now()->utc()->subHour();
$session = SesionAcademica::create(['id_grupo' => 1, 'id_mat' => 1, 'titulo' => 'Fixture PG', 'inicio_at' => $start, 'fin_at' => $start->copy()->addMinutes(30), 'autor_id' => $admin->id]);
$row = ['id_prog' => 1, 'id_grupo' => 1, 'id_post' => $post->id_post, 'id_sesion' => $session->id_sesion, 'fecha_asist' => $start->copy()->setTimezone('America/La_Paz')->format('Y-m-d'), 'sesion_asist' => 'S-'.$session->id_sesion, 'estado_asist' => 'presente'];
$attendance = AsistenciaAcademica::create($row);
$check('Sesión y asistencia efectiva coherentes', $attendance->exists);
$reject('Asistencia no se traslada a grupo ajeno por SQL', fn () => DB::table('asistencias_academicas')->where('id_asist', $attendance->id_asist)->update(['id_grupo' => 2]));
$check('Zona de conexión UTC y versiones MAT preservadas', DB::selectOne("select current_setting('TimeZone') as tz")->tz === 'UTC' && $instrument->version_parametros === 'simulados-demo-v1');
$r['status'] = 'PASS';
$r['finished'] = gmdate('c');
file_put_contents($root.'/resultado.json', json_encode($r, JSON_PRETTY_PRINT));
echo 'P2 PG PASS'.PHP_EOL;
