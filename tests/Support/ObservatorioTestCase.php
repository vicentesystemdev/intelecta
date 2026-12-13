<?php

namespace Tests\Support;

use App\Domains\Academico\Models\AsistenciaAcademica;
use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Models\SimulacroProgramado;
use App\Domains\Evaluaciones\Models\AreaConocimiento;
use App\Domains\Evaluaciones\Models\Materia;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Evaluaciones\Models\Tema;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Models\RespuestaEvaluacion;
use App\Domains\Seguridad\Support\MatrizRbac;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

abstract class ObservatorioTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected ProgramaAcademico $program;

    protected GrupoAcademico $group;

    protected Postulante $student;

    protected Materia $subject;

    protected Pregunta $question;

    protected PlantillaEvaluacion $template;

    protected SimulacroProgramado $simulation;

    public function createApplication()
    {
        if (getenv('DB_DATABASE') !== ':memory:' || \PDO::getAvailableDrivers() !== ['sqlite']) {
            throw new \RuntimeException('STOP: usar RunObservatorio.ps1.');
        }
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
            $config = $app['config'];
            $config->set('database.default', 'sqlite');
            $config->set('database.connections', ['sqlite' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'url' => null,
                'prefix' => '', 'foreign_key_constraints' => true,
            ]]);
            $config->set('database.redis', []);
            $config->set('observatorio.fixtures_sinteticos', true);
            $config->set('services', []);
            $config->set('cache.default', 'array');
            $config->set('session.driver', 'array');
            $config->set('mail.default', 'array');
            $config->set('queue.default', 'sync');
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        foreach (MatrizRbac::CATALOG as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (MatrizRbac::ROLES as $name) {
            Role::findOrCreate($name, 'web')->syncPermissions(MatrizRbac::forRole($name));
        }
        $this->admin = User::factory()->active()->create(['name' => 'SINTETICO Administración', 'email' => 'obs-admin@example.test'])->assignRole('Administrador');
        $this->program = ProgramaAcademico::create(['nombre_prog' => 'SINTETICO Programa', 'codigo_prog' => 'OBS-SYN']);
        $this->group = GrupoAcademico::create(['id_prog' => $this->program->id_prog, 'nombre_grupo' => 'SINTETICO Grupo']);
        $this->student = Postulante::create(['nombres_post' => 'SINTETICO', 'apellidos_post' => 'Fixture', 'gestion_post' => 2026]);
        InscripcionAcademica::create(['id_prog' => $this->program->id_prog, 'id_grupo' => $this->group->id_grupo, 'id_post' => $this->student->id_post, 'estado_inscripcion' => 'activo']);
        $this->subject = Materia::create(['codigo_mat' => 'OBS-M', 'nombre_mat' => 'SINTETICO Materia']);
        $area = AreaConocimiento::create(['id_mat' => $this->subject->id_mat, 'nombre_area' => 'SINTETICO Área']);
        $topic = Tema::create(['id_area' => $area->id_area, 'nombre_tem' => 'SINTETICO Tema']);
        $this->question = Pregunta::create(['id_tem' => $topic->id_tem, 'enunciado_preg' => 'SINTETICO Pregunta', 'tipo_preg' => 'respuesta_corta']);
        $this->template = PlantillaEvaluacion::create(['nombre_plan' => 'SINTETICO Plantilla']);
        $this->simulation = SimulacroProgramado::create(['id_prog' => $this->program->id_prog, 'id_grupo' => $this->group->id_grupo, 'id_plantilla' => $this->template->id_plan, 'titulo_sim' => 'SINTETICO Simulacro']);
        $this->actingAs($this->admin);
        $this->withoutVite();
    }

    protected function attendance(): void
    {
        foreach (['presente', 'presente', 'retraso', 'justificado', 'ausente'] as $index => $state) {
            AsistenciaAcademica::create(['id_prog' => $this->program->id_prog, 'id_grupo' => $this->group->id_grupo, 'id_post' => $this->student->id_post,
                'fecha_asist' => '2026-12-12', 'sesion_asist' => 'SINTETICO '.$index, 'estado_asist' => $state]);
        }
    }

    protected function answer(float $score = 3, float $max = 5, array $evaluation = [], array $response = []): RespuestaEvaluacion
    {
        $e = EvaluacionAplicada::create([...[
            'id_post' => $this->student->id_post, 'id_plantilla' => $this->template->id_plan, 'id_sim' => $this->simulation->id_sim,
            'estado_eval_apl' => 'finalizada', 'fecha_fin_eval_apl' => '2026-12-12 12:00:00',
        ], ...$evaluation]);

        return RespuestaEvaluacion::create([...[
            'id_eval_apl' => $e->id_eval_apl, 'id_preg' => $this->question->id_preg,
            'puntaje_obtenido_resp' => $score, 'puntaje_maximo_resp' => $max,
        ], ...$response]);
    }

    protected function url(array $filters = []): string
    {
        return route('admin.analisis.observatorio', $filters);
    }

    protected function observedGet(array $filters = [], array $headers = []): TestResponse
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $response = $this->get($this->url($filters), $headers);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $page = $response->original instanceof View
            ? ($response->original->getData()['page'] ?? null) : null;
        $record = [
            'test' => static::class.'::'.$this->name(), 'status' => $response->status(),
            'request_filters' => $filters, 'request_headers' => $headers, 'sql' => $queries,
            // Auth/session data are unrelated to this audit and intentionally omitted.
            'http' => $response->status() === 422 ? $response->json() : ($page ? [
                'component' => $page['component'] ?? null,
                'props' => array_intersect_key($page['props'] ?? [], array_flip(['secciones', 'opciones', 'permisos', 'filtros', 'publicacion'])),
            ] : ['body' => $response->getContent()]),
        ];
        if ($directory = getenv('OBS_EVIDENCE_DIR')) {
            $directory = realpath($directory);
            $allowed = realpath(storage_path('logs/observatorio-v02'));
            if (! $directory || ! $allowed || ! str_starts_with($directory, $allowed.DIRECTORY_SEPARATOR)) {
                throw new \RuntimeException('STOP: destino de evidencia fuera del directorio de pruebas.');
            }
            file_put_contents($directory.'/sql-http.jsonl', json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        }

        return $response;
    }

    protected function assertNoAcademicSourceQueries(array $filters = []): TestResponse
    {
        $response = $this->observedGet($filters);
        $sql = strtolower(implode(' ', array_column(DB::getQueryLog(), 'query')));
        foreach (['respuestas_evaluacion', 'evaluaciones_aplicadas', 'rendimientos_postulante', 'asistencias_academicas', 'simulacros_programados', 'preguntas', 'temas', 'areas_conocimiento'] as $table) {
            $this->assertStringNotContainsString($table, $sql, 'Fuente académica consultada con publicación bloqueada: '.$table);
        }

        return $response;
    }

    protected function syntheticQuestion(string $code): array
    {
        $subject = Materia::create(['codigo_mat' => $code, 'nombre_mat' => 'SINTETICO '.$code]);
        $area = AreaConocimiento::create(['id_mat' => $subject->id_mat, 'nombre_area' => 'SINTETICO Área '.$code]);
        $topic = Tema::create(['id_area' => $area->id_area, 'nombre_tem' => 'SINTETICO Tema '.$code]);
        $question = Pregunta::create(['id_tem' => $topic->id_tem, 'enunciado_preg' => 'SINTETICO Pregunta '.$code]);

        return [$subject, $question];
    }
}
