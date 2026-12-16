<?php

use App\Domains\Cat\Contracts\MotorCat;
use Database\Seeders\Demo1000OperativaSeeder;
use Database\Seeders\DemostracionBaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Resultados\FijacionIntentoContractTest as F;
use Tests\Support\MotorCatSimulado;

if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'intelecta_beta04_trabajo' || config('database.connections.pgsql.host') !== '127.0.0.1' || (string) config('database.connections.pgsql.port') !== '5433') {
    throw new RuntimeException('Destino incorrecto');
}
$root = getenv('DEV04_PG_EVIDENCE');
if (! $root || ! is_dir($root)) {
    throw new RuntimeException('Evidencia ausente');
}
$i = DB::selectOne('select current_database() as db,current_user as role,host(inet_server_addr()) as host,inet_server_port() as port');
if ($i->role !== 'beta04_app' || $i->db !== 'intelecta_beta04_trabajo' || $i->host !== '127.0.0.1' || $i->port !== 5433) {
    throw new RuntimeException('Identidad incorrecta');
}
$schema = 'dev04demo_'.bin2hex(random_bytes(6));
DB::statement('CREATE SCHEMA '.$schema.' AUTHORIZATION beta04_app');
DB::selectOne("select set_config('search_path',?,false)", [$schema]);
config(['database.connections.pgsql.search_path' => $schema]);
DB::statement("SET statement_timeout='30s'");
DB::statement("SET lock_timeout='5s'");
file_put_contents($root.'/resultado.json', json_encode(['schema' => $schema, 'identity' => $i, 'state' => 'INICIADO', 'utc' => gmdate('c')]));
$code = Artisan::call('migrate', ['--force' => true]);
file_put_contents($root.'/migraciones.log', Artisan::output());
if ($code || DB::table('migrations')->count() !== 55) {
    throw new RuntimeException('Instalación limpia no conforme');
}
Artisan::call('db:seed', ['--class' => DemostracionBaseSeeder::class, '--force' => true]);
$epoch = F::epoch();
DB::transaction(function () use ($epoch) {
    foreach (['preguntas', 'evaluaciones_aplicadas', 'pregunta_procedencias', 'evaluacion_preguntas_asignadas'] as $t) {
        DB::statement('LOCK TABLE '.$t.' IN SHARE ROW EXCLUSIVE MODE');
    }DB::table('trazabilidad_epocas')->where('cobertura_id', $epoch)->update(['estado' => 'ACTIVA', 'activada_at' => now()->utc()->format('Y-m-d H:i:s.uP'), 'corte_max_id_eval_apl' => 0, 'corte_max_id_preg' => DB::table('preguntas')->max('id_preg')]);
});
app()->instance(MotorCat::class, new MotorCatSimulado);
$code = Artisan::call('db:seed', ['--class' => Demo1000OperativaSeeder::class, '--force' => true]);
file_put_contents($root.'/seed.log', Artisan::output());
if ($code) {
    throw new RuntimeException('Seeder no conforme');
}
$counts = [];
foreach (['postulantes', 'inscripciones_academicas', 'matriculas_academicas', 'habilitaciones_academicas', 'cuotas_academicas', 'sesiones_academicas', 'asistencias_academicas', 'evaluaciones_aplicadas', 'respuestas_evaluacion', 'intentos_cat', 'respuestas_cat'] as $t) {
    $counts[$t] = DB::table($t)->count();
}
$open = DB::table('evaluaciones_aplicadas')->where('estado_eval_apl', 'en_progreso')->count() + DB::table('intentos_cat')->where('estado', 'en_progreso')->count();
$fixed = DB::table('evaluaciones_aplicadas')->where('estado_traza', 'FIJADA')->count();
$pass = $counts['postulantes'] === 1000 && $counts['evaluaciones_aplicadas'] === 998 && $counts['respuestas_evaluacion'] === 3992 && $counts['sesiones_academicas'] === 96 && $counts['asistencias_academicas'] === 21600 && $counts['respuestas_cat'] === 30 && $fixed === 998 && $open === 0;
file_put_contents($root.'/resultado.json', json_encode(['schema' => $schema, 'identity' => $i, 'state' => $pass ? 'PASS' : 'FAIL', 'counts' => $counts, 'fixed' => $fixed, 'open' => $open, 'scope' => 'Namespace nuevo sin fallback public; 1000 fixtures operativas independientes. CAT simulado solo en test de persistencia, no acreditación psicométrica.', 'utc' => gmdate('c')], JSON_PRETTY_PRINT));
if (! $pass) {
    throw new RuntimeException('Conteos no conformes');
}echo 'P4 PG PASS'.PHP_EOL;
