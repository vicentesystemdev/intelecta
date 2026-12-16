<?php

namespace Tests\Feature\Resultados;

use App\Domains\Academico\DTOs\DecisionHabilitacionData;
use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Models\RendimientoPostulante;
use App\Domains\Academico\Models\SimulacroProgramado;
use App\Domains\Academico\Repositories\HabilitacionAcademicaRepository;
use App\Domains\Academico\Services\HabilitacionAcademicaService;
use App\Domains\Academico\Services\HabilitacionEfectivaService;
use App\Domains\Evaluaciones\DTOs\PlantillaEvaluacionData;
use App\Domains\Evaluaciones\Models\Alternativa;
use App\Domains\Evaluaciones\Models\AreaConocimiento;
use App\Domains\Evaluaciones\Models\Materia;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Evaluaciones\Models\Tema;
use App\Domains\Evaluaciones\Services\PlantillaEvaluacionService;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Services\EvaluacionAplicadaService;
use App\Models\User;
use Database\Seeders\RolesAndUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ResultadosTrazablesTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private refreshDatabaseEnMemoria;
    }

    public function refreshDatabase(): void
    {
        // Esta guarda se ejecuta ANTES del RefreshDatabase del trait.
        if (realpath(base_path()) !== realpath(dirname(__DIR__, 3))
            || ! app()->environment('testing') || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))) {
            throw new \RuntimeException('DEV-01: pruebas permitidas únicamente en SQLite :memory:.');
        }
        $pdo = DB::connection('sqlite')->getPdo();
        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new \RuntimeException('DEV-01: driver efectivo incorrecto.');
        }
        foreach ($pdo->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC) as $database) {
            if ($database['file'] !== '') {
                throw new \RuntimeException('DEV-01: se detectó una base SQLite de archivo.');
            }
        }
        $this->refreshDatabaseEnMemoria();
    }

    private User $administrator;

    private User $student;

    private Postulante $postulante;

    private PlantillaEvaluacion $plantilla;

    private Pregunta $pregunta;

    private Alternativa $correcta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->seed(RolesAndUsersSeeder::class);
        $this->administrator = User::where('email', RolesAndUsersSeeder::ADMIN_EMAIL)->firstOrFail();
        $this->student = User::where('email', RolesAndUsersSeeder::STUDENT_EMAIL)->firstOrFail();
        $this->postulante = Postulante::create([
            'nombres_post' => 'María Elena',
            'apellidos_post' => 'Quispe Choque',
            'email_post' => 'contacto.evaluaciones@example.com',
            'gestion_post' => 2026,
            'estado_post' => 'activo',
        ]);
        $this->postulante->user()->associate($this->student)->save();
        $programaContexto = ProgramaAcademico::create(['nombre_prog' => 'Contexto DEV-01', 'codigo_prog' => 'CTX-DEV01', 'estado_prog' => 'activo']);
        $inscripcionContexto = InscripcionAcademica::create(['id_post' => $this->postulante->id_post, 'id_prog' => $programaContexto->id_prog, 'fecha_inscripcion' => today(), 'estado_inscripcion' => 'activo']);
        $matriculaContexto = MatriculaAcademica::create(['id_insc' => $inscripcionContexto->id_insc, 'id_post' => $this->postulante->id_post, 'id_prog' => $programaContexto->id_prog, 'fecha_matricula_mat' => today(), 'monto_matricula_mat' => 100, 'estado_matricula_mat' => 'activa']);
        app(HabilitacionAcademicaRepository::class)->syncForMatricula($matriculaContexto);

        $materia = Materia::create([
            'codigo_mat' => 'MAT',
            'nombre_mat' => 'Matemática',
            'estado_mat' => 'activo',
        ]);
        $area = AreaConocimiento::create([
            'id_mat' => $materia->id_mat,
            'nombre_area' => 'Álgebra',
            'estado_area' => 'activo',
        ]);
        $tema = Tema::create([
            'id_area' => $area->id_area,
            'nombre_tem' => 'Ecuaciones',
            'estado_tem' => 'activo',
        ]);
        $this->pregunta = Pregunta::create([
            'id_tem' => $tema->id_tem,
            'enunciado_preg' => '¿Cuál es el valor de x si x + 2 = 5?',
            'tipo_preg' => 'opcion_multiple',
            'puntaje_preg' => 10,
            'estado_preg' => 'activo',
        ]);
        $this->correcta = Alternativa::create([
            'id_preg' => $this->pregunta->id_preg,
            'texto_alt' => '3',
            'letra_alt' => 'A',
            'es_correcta_alt' => true,
            'orden_alt' => 1,
            'estado_alt' => 'activo',
        ]);
        Alternativa::create([
            'id_preg' => $this->pregunta->id_preg,
            'texto_alt' => '4',
            'letra_alt' => 'B',
            'es_correcta_alt' => false,
            'orden_alt' => 2,
            'estado_alt' => 'activo',
        ]);
        foreach ([
            ['C', '5'],
            ['D', '2'],
            ['E', '1'],
        ] as $index => [$letra, $texto]) {
            Alternativa::create([
                'id_preg' => $this->pregunta->id_preg,
                'texto_alt' => $texto,
                'letra_alt' => $letra,
                'es_correcta_alt' => false,
                'orden_alt' => $index + 3,
                'estado_alt' => 'activo',
            ]);
        }
        $this->plantilla = PlantillaEvaluacion::create([
            'nombre_plan' => 'Evaluación trazable de Matemática',
            'duracion_minutos_plan' => 30,
            'estado_plan' => 'activa',
        ]);
        $this->plantilla->preguntas()->attach($this->pregunta->id_preg, [
            'orden_pp' => 1,
            'puntaje_pp' => 100,
        ]);
    }

    public function test_administrator_can_list_real_academic_results(): void
    {
        $evaluacion = $this->createOpenEvaluation();
        $evaluacion->update([
            'estado_eval_apl' => 'finalizada',
            'fecha_fin_eval_apl' => now(),
            'puntaje_total_eval_apl' => 100,
            'porcentaje_eval_apl' => 100,
        ]);

        $this->actingAs($this->administrator)
            ->get(route('admin.evaluaciones.resultados'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Modulos/ResultadosSeguimiento')
                ->has('resultados.data', 1)
                ->where('resultados.data.0.id_eval_apl', $evaluacion->id_eval_apl));
    }

    public function test_enabled_postulante_can_start_an_evaluation(): void
    {
        $this->actingAs($this->student)
            ->post(route('estudiante.evaluaciones.iniciar', $this->plantilla))
            ->assertRedirect();

        $this->assertDatabaseHas('evaluaciones_aplicadas', [
            'id_post' => $this->postulante->id_post,
            'id_plantilla' => $this->plantilla->id_plan,
            'estado_eval_apl' => 'en_progreso',
        ]);
    }

    public function test_finalized_evaluation_persists_answers_and_calculates_score(): void
    {
        $evaluacion = $this->createOpenEvaluation();

        $this->actingAs($this->student)
            ->post(route('estudiante.evaluaciones.enviar', $evaluacion), [
                'respuestas' => [[
                    'id_preg' => $this->pregunta->id_preg,
                    'id_alt' => $this->correcta->id_alt,
                    'tiempo_segundos' => 30,
                ]],
                'tiempo_total_segundos' => 30,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('respuestas_evaluacion', [
            'id_eval_apl' => $evaluacion->id_eval_apl,
            'id_preg' => $this->pregunta->id_preg,
            'es_correcta_resp' => true,
            'puntaje_obtenido_resp' => 100,
        ]);
        $this->assertDatabaseHas('evaluaciones_aplicadas', [
            'id_eval_apl' => $evaluacion->id_eval_apl,
            'estado_eval_apl' => 'finalizada',
            'porcentaje_eval_apl' => 100,
        ]);
    }

    public function test_question_outside_template_is_rejected(): void
    {
        $evaluacion = $this->createOpenEvaluation();
        $otraPregunta = Pregunta::create([
            'enunciado_preg' => 'Pregunta ajena a la plantilla',
            'tipo_preg' => 'opcion_multiple',
            'puntaje_preg' => 10,
            'estado_preg' => 'activo',
        ]);

        $this->actingAs($this->student)
            ->post(route('estudiante.evaluaciones.enviar', $evaluacion), [
                'respuestas' => [[
                    'id_preg' => $otraPregunta->id_preg,
                ]],
            ])
            ->assertSessionHasErrors('respuestas');

        $this->assertSame('en_progreso', $evaluacion->refresh()->estado_eval_apl);
    }

    public function test_alternative_from_another_question_or_inactive_is_rejected(): void
    {
        $evaluacion = $this->createOpenEvaluation();
        $otraPregunta = Pregunta::create([
            'enunciado_preg' => 'Pregunta propietaria de otra alternativa',
            'tipo_preg' => 'opcion_multiple',
            'puntaje_preg' => 10,
            'estado_preg' => 'activo',
        ]);
        $ajena = Alternativa::create([
            'id_preg' => $otraPregunta->id_preg,
            'texto_alt' => 'Alternativa ajena',
            'letra_alt' => 'A',
            'es_correcta_alt' => true,
            'orden_alt' => 1,
            'estado_alt' => 'activo',
        ]);

        $this->actingAs($this->student)->postJson(
            route('estudiante.evaluaciones.enviar', $evaluacion),
            ['respuestas' => [['id_preg' => $this->pregunta->id_preg, 'id_alt' => $ajena->id_alt]]],
        )->assertUnprocessable()->assertJsonValidationErrors('respuestas');

        $this->correcta->update(['estado_alt' => 'inactivo']);
        $this->actingAs($this->student)->postJson(
            route('estudiante.evaluaciones.enviar', $evaluacion),
            ['respuestas' => [['id_preg' => $this->pregunta->id_preg, 'id_alt' => $this->correcta->id_alt]]],
        )->assertUnprocessable()->assertJsonValidationErrors('respuestas');

        $this->assertDatabaseCount('respuestas_evaluacion', 0);
    }

    public function test_student_cannot_read_or_submit_another_students_evaluation(): void
    {
        $otherUser = User::factory()->create()->assignRole('Estudiante');
        $otherPostulante = Postulante::factory()->withUser($otherUser)->create(['email_post' => $this->student->email]);
        $evaluation = $this->createOpenEvaluation();
        $evaluation->update(['id_post' => $otherPostulante->id_post]);

        $this->actingAs($this->student)->get(route('estudiante.evaluaciones', ['evaluacion' => $evaluation->id_eval_apl]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('evaluacionActiva', null)->has('historial', 0));
        $this->postJson(route('estudiante.evaluaciones.enviar', $evaluation), [
            'id_post' => $otherPostulante->id_post,
            'respuestas' => [['id_preg' => $this->pregunta->id_preg, 'id_alt' => $this->correcta->id_alt]],
        ])->assertNotFound();
        $this->assertSame('en_progreso', $evaluation->fresh()->estado_eval_apl);
        $this->assertDatabaseCount('respuestas_evaluacion', 0);
        $evaluation->update(['estado_eval_apl' => 'finalizada', 'fecha_fin_eval_apl' => now()]);
        $this->get(route('estudiante.evaluaciones', ['resultado' => $evaluation->id_eval_apl]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('resultado', null)->has('historial', 0));
    }

    public function test_start_ignores_a_forged_postulante_id(): void
    {
        $other = Postulante::factory()->create(['email_post' => $this->student->email]);
        $this->actingAs($this->student)->postJson(route('estudiante.evaluaciones.iniciar', $this->plantilla), ['id_post' => $other->id_post])
            ->assertRedirect();
        $this->assertDatabaseHas('evaluaciones_aplicadas', ['id_post' => $this->postulante->id_post]);
        $this->assertDatabaseMissing('evaluaciones_aplicadas', ['id_post' => $other->id_post]);
    }

    public function test_simulation_attempt_requires_students_exact_active_context(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15T14:00:00Z'));
        $programa = ProgramaAcademico::create([
            'nombre_prog' => 'Programa de simulacro',
            'codigo_prog' => 'SIM-P',
            'estado_prog' => 'activo',
        ]);
        $grupoPropio = GrupoAcademico::create([
            'id_prog' => $programa->id_prog,
            'nombre_grupo' => 'Grupo propio',
            'codigo_grupo' => 'SIM-A',
            'capacidad_grupo' => 10,
            'estado_grupo' => 'activo',
        ]);
        $grupoAjeno = GrupoAcademico::create([
            'id_prog' => $programa->id_prog,
            'nombre_grupo' => 'Grupo ajeno',
            'codigo_grupo' => 'SIM-B',
            'capacidad_grupo' => 10,
            'estado_grupo' => 'activo',
        ]);
        $inscripcionSimulacro = InscripcionAcademica::create([
            'id_prog' => $programa->id_prog,
            'id_grupo' => $grupoPropio->id_grupo,
            'id_post' => $this->postulante->id_post,
            'fecha_inscripcion' => today(),
            'estado_inscripcion' => 'activo',
        ]);
        $matriculaSimulacro = MatriculaAcademica::create(['id_insc' => $inscripcionSimulacro->id_insc, 'id_post' => $this->postulante->id_post, 'id_prog' => $programa->id_prog, 'id_grupo' => $grupoPropio->id_grupo, 'fecha_matricula_mat' => today(), 'monto_matricula_mat' => 100, 'estado_matricula_mat' => 'activa']);
        app(HabilitacionAcademicaRepository::class)->syncForMatricula($matriculaSimulacro);
        $ajeno = SimulacroProgramado::create([
            'id_prog' => $programa->id_prog,
            'id_grupo' => $grupoAjeno->id_grupo,
            'id_plantilla' => $this->plantilla->id_plan,
            'titulo_sim' => 'Simulacro ajeno',
            'fecha_sim' => '2026-12-15', 'hora_inicio_sim' => '09:00', 'hora_fin_sim' => '11:00',
            'estado_sim' => 'programado',
        ]);

        $this->actingAs($this->student)->postJson(
            route('estudiante.evaluaciones.iniciar', $this->plantilla),
            ['id_sim' => $ajeno->id_sim],
        )->assertUnprocessable()->assertJsonValidationErrors('id_sim');

        $propio = SimulacroProgramado::create([
            'id_prog' => $programa->id_prog,
            'id_grupo' => $grupoPropio->id_grupo,
            'id_plantilla' => $this->plantilla->id_plan,
            'titulo_sim' => 'Simulacro propio',
            'fecha_sim' => '2026-12-15', 'hora_inicio_sim' => '09:00', 'hora_fin_sim' => '11:00',
            'estado_sim' => 'programado',
        ]);

        $this->actingAs($this->student)->postJson(
            route('estudiante.evaluaciones.iniciar', $this->plantilla),
            ['id_sim' => $propio->id_sim],
        )->assertRedirect();

        $this->assertDatabaseHas('evaluaciones_aplicadas', [
            'id_post' => $this->postulante->id_post,
            'id_plantilla' => $this->plantilla->id_plan,
            'id_sim' => $propio->id_sim,
            'estado_eval_apl' => 'en_progreso',
        ]);
    }

    public function test_archived_question_makes_template_unavailable_for_new_attempt(): void
    {
        $segunda = Pregunta::create([
            'enunciado_preg' => 'Pregunta que será archivada antes de iniciar',
            'tipo_preg' => 'respuesta_corta',
            'puntaje_preg' => 1,
            'estado_preg' => 'activo',
        ]);
        $this->plantilla->preguntas()->updateExistingPivot($this->pregunta->id_preg, ['puntaje_pp' => 50]);
        $this->plantilla->preguntas()->attach($segunda->id_preg, [
            'orden_pp' => 2,
            'puntaje_pp' => 50,
        ]);
        $segunda->delete();

        $this->actingAs($this->student)
            ->postJson(route('estudiante.evaluaciones.iniciar', $this->plantilla))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('plantilla');

        $this->assertDatabaseCount('evaluaciones_aplicadas', 0);
        $this->assertDatabaseHas('plantilla_preguntas', [
            'id_plan' => $this->plantilla->id_plan,
            'id_preg' => $segunda->id_preg,
            'puntaje_pp' => 50,
        ]);
    }

    public function test_attempt_cannot_finish_if_a_required_question_was_archived(): void
    {
        $segunda = Pregunta::create([
            'enunciado_preg' => 'Pregunta que será archivada durante el intento',
            'tipo_preg' => 'respuesta_corta',
            'puntaje_preg' => 1,
            'estado_preg' => 'activo',
        ]);
        $this->plantilla->preguntas()->updateExistingPivot($this->pregunta->id_preg, ['puntaje_pp' => 50]);
        $this->plantilla->preguntas()->attach($segunda->id_preg, [
            'orden_pp' => 2,
            'puntaje_pp' => 50,
        ]);
        $evaluacion = $this->createOpenEvaluation();
        $segunda->delete();

        $this->actingAs($this->student)->postJson(
            route('estudiante.evaluaciones.enviar', $evaluacion),
            ['respuestas' => [[
                'id_preg' => $this->pregunta->id_preg,
                'id_alt' => $this->correcta->id_alt,
            ]]],
        )->assertUnprocessable()->assertJsonValidationErrors('evaluacion');

        $this->assertSame('en_progreso', $evaluacion->fresh()->estado_eval_apl);
        $this->assertSame('100.00', $evaluacion->puntaje_maximo_eval_apl);
        $this->assertDatabaseCount('respuestas_evaluacion', 0);
    }

    public function test_ac01_draft_survives_reload_without_another_attempt_or_score(): void
    {
        $this->actingAs($this->student)->post(route('estudiante.evaluaciones.iniciar', $this->plantilla))->assertRedirect();
        $evaluacion = EvaluacionAplicada::firstOrFail();
        $this->guardar($evaluacion)->assertOk()->assertJsonPath('guardada', true)->assertJsonPath('respuesta.version', 1);
        $this->get(route('estudiante.evaluaciones', ['evaluacion' => $evaluacion->id_eval_apl]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('evaluacionActiva.id_eval_apl', $evaluacion->id_eval_apl)
            ->where('evaluacionActiva.borrador.0.id_alt', $this->correcta->id_alt)
            ->missing('evaluacionActiva.borrador.0.es_correcta_resp')
            ->missing('evaluacionActiva.preguntas.0.alternativas.0.es_correcta_alt')
            ->has('historial', 0));
        $this->post(route('estudiante.evaluaciones.iniciar', $this->plantilla))->assertRedirect();
        $this->assertDatabaseCount('evaluaciones_aplicadas', 1);
        $this->assertDatabaseCount('respuestas_evaluacion', 1);
        $this->assertDatabaseHas('respuestas_evaluacion', ['id_eval_apl' => $evaluacion->id_eval_apl, 'puntaje_obtenido_resp' => 0, 'puntaje_maximo_resp' => 0]);
        $this->assertDatabaseCount((new RendimientoPostulante)->getTable(), 0);
        $this->assertSame(1, DB::table('bitacora_sistema')->where('accion', 'iniciar_evaluacion')->count());
        $this->actingAs($this->administrator)->get(route('admin.evaluaciones.resultados'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('metricas.finalizadas', 0)->where('metricas.promedio', fn ($value) => (float) $value === 0.0));
    }

    public function test_ac02_other_account_cannot_save_or_expire_an_attempt(): void
    {
        $evaluacion = $this->createOpenEvaluation();
        $other = User::factory()->create()->assignRole('Estudiante');
        Postulante::factory()->withUser($other)->create();
        $this->actingAs($other);
        $this->guardar($evaluacion)->assertNotFound();
        $this->postJson(route('estudiante.evaluaciones.vencimiento', $evaluacion))->assertNotFound();
        $this->postJson(route('estudiante.evaluaciones.enviar', $evaluacion))->assertNotFound();
        $this->assertDatabaseCount('respuestas_evaluacion', 0);
        $this->assertSame('en_progreso', $evaluacion->fresh()->estado_eval_apl);
    }

    public function test_ac02_invalid_draft_choices_never_leave_partial_rows(): void
    {
        $evaluacion = $this->createOpenEvaluation();
        [$otra, $ajena] = $this->segundaPregunta(false);
        $this->actingAs($this->student)->patchJson(route('estudiante.evaluaciones.borrador', $evaluacion), [
            'id_preg' => $otra->id_preg, 'id_alt' => $ajena->id_alt, 'version' => 0,
        ])->assertUnprocessable();
        $this->guardar($evaluacion, $ajena)->assertUnprocessable();
        $this->correcta->update(['estado_alt' => 'inactivo']);
        $this->guardar($evaluacion)->assertUnprocessable();
        $this->correcta->update(['estado_alt' => 'activo']);
        $this->pregunta->update(['estado_preg' => 'inactivo']);
        $this->guardar($evaluacion)->assertUnprocessable();
        $this->assertDatabaseCount('respuestas_evaluacion', 0);
    }

    public function test_ac01_old_requests_and_aba_changes_cannot_overwrite_confirmed_selections(): void
    {
        $evaluacion = $this->createOpenEvaluation();
        $b = $this->pregunta->alternativas()->where('es_correcta_alt', false)->firstOrFail();
        $this->actingAs($this->student);
        $this->guardar($evaluacion)->assertOk()->assertJsonPath('respuesta.version', 1);
        // Reintento del mismo envío cuya confirmación pudo perderse en la red.
        $this->guardar($evaluacion)->assertOk()->assertJsonPath('respuesta.version', 1);
        $this->guardar($evaluacion, $b, 1)->assertOk()->assertJsonPath('respuesta.version', 2);
        $this->guardar($evaluacion, $this->correcta, 0)->assertStatus(409)->assertJsonPath('respuesta.id_alt', $b->id_alt);
        $this->guardar($evaluacion, $this->correcta, 2)->assertOk()->assertJsonPath('respuesta.version', 3);
        $this->guardar($evaluacion, $b, 1)->assertStatus(409);
        $this->assertDatabaseCount('respuestas_evaluacion', 1);
        $this->assertDatabaseHas('respuestas_evaluacion', ['id_eval_apl' => $evaluacion->id_eval_apl, 'id_alt' => $this->correcta->id_alt, 'intentos_resp' => 3]);
    }

    public function test_ac03_ac05_saved_answers_close_once_and_update_performance_once(): void
    {
        $this->travelTo(now()->startOfSecond());
        $evaluacion = $this->createOpenEvaluation();
        $this->actingAs($this->student);
        $this->guardar($evaluacion)->assertOk();
        $writes = 0;
        RendimientoPostulante::saved(function () use (&$writes) {
            $writes++;
        });
        $this->travel(12)->seconds();
        $this->post(route('estudiante.evaluaciones.enviar', $evaluacion), ['tiempo_total_segundos' => 999999])->assertRedirect();
        $evaluacion->refresh();
        $fin = $evaluacion->fecha_fin_eval_apl->toISOString();
        $this->assertSame('100.00', $evaluacion->porcentaje_eval_apl);
        $this->assertSame(12, $evaluacion->tiempo_total_segundos_eval_apl);
        $this->travel(5)->seconds();
        $this->post(route('estudiante.evaluaciones.enviar', $evaluacion))->assertRedirect();
        $this->assertSame($fin, $evaluacion->fresh()->fecha_fin_eval_apl->toISOString());
        // v0.11: legacy conserva nota pero no se atribuye a la última inscripción.
        $this->assertSame(0, $writes);
        $this->assertDatabaseCount((new RendimientoPostulante)->getTable(), 0);
        $this->assertDatabaseCount('respuestas_evaluacion', 1);
        $this->assertSame(1, DB::table('bitacora_sistema')->where('accion', 'finalizar_evaluacion')->count());
        $this->get(route('estudiante.evaluaciones', ['resultado' => $evaluacion->id_eval_apl]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('resultado.porcentaje', fn ($value) => (float) $value === 100.0)->has('historial', 1));
        $this->guardar($evaluacion, version: 1)->assertUnprocessable();
        $this->actingAs($this->administrator)->get(route('admin.evaluaciones.resultados'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('metricas.finalizadas', 1)->where('resultados.data.0.porcentaje_eval_apl', '100.00'));
    }

    public function test_ac04_omissions_keep_full_denominator_and_late_payload_is_ignored(): void
    {
        [$segunda, $correcta] = $this->segundaPregunta();
        $evaluacion = $this->createOpenEvaluation();
        $this->actingAs($this->student);
        $this->guardar($evaluacion)->assertOk();
        $this->travel(30)->minutes();
        $this->post(route('estudiante.evaluaciones.enviar', $evaluacion), [
            'respuestas' => [['id_preg' => $segunda->id_preg, 'id_alt' => $correcta->id_alt]],
            'tiempo_total_segundos' => 1,
        ])->assertRedirect();
        $this->assertSame('50.00', $evaluacion->fresh()->porcentaje_eval_apl);
        $this->assertSame('200.00', $evaluacion->fresh()->puntaje_maximo_eval_apl);
        $this->assertSame(1800, $evaluacion->fresh()->tiempo_total_segundos_eval_apl);
        $this->assertDatabaseHas('respuestas_evaluacion', ['id_eval_apl' => $evaluacion->id_eval_apl, 'id_preg' => $segunda->id_preg, 'id_alt' => null, 'puntaje_obtenido_resp' => 0, 'puntaje_maximo_resp' => 100]);
        $this->assertDatabaseCount('respuestas_evaluacion', 2);
        $this->post(route('estudiante.evaluaciones.vencimiento', $evaluacion))->assertRedirect();
        $this->assertDatabaseCount('respuestas_evaluacion', 2);
        $this->assertSame(1, DB::table('bitacora_sistema')->where('accion', 'finalizar_evaluacion')->count());
    }

    public function test_ac02_ac04_deadline_rejects_changes_and_timer_cannot_close_early(): void
    {
        $evaluacion = $this->createOpenEvaluation();
        $this->actingAs($this->student);
        $this->postJson(route('estudiante.evaluaciones.vencimiento', $evaluacion))->assertUnprocessable();
        $this->travel(30)->minutes();
        $this->guardar($evaluacion)->assertUnprocessable();
        $this->assertDatabaseCount('respuestas_evaluacion', 0);
        $this->post(route('estudiante.evaluaciones.vencimiento', $evaluacion))->assertRedirect();
        $this->assertSame('finalizada', $evaluacion->fresh()->estado_eval_apl);
        $this->assertSame('0.00', $evaluacion->fresh()->porcentaje_eval_apl);
        $this->assertSame('100.00', $evaluacion->fresh()->puntaje_maximo_eval_apl);
    }

    public function test_ac04_closed_browser_is_finalized_at_next_access_with_actual_finish_time(): void
    {
        $evaluacion = $this->createOpenEvaluation();
        $this->actingAs($this->student);
        $this->guardar($evaluacion)->assertOk();
        $this->travel(35)->minutes();
        $this->get(route('estudiante.evaluaciones', ['evaluacion' => $evaluacion->id_eval_apl]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('evaluacionActiva', null)->where('resultado.id_eval_apl', $evaluacion->id_eval_apl));
        $evaluacion->refresh();
        $this->assertTrue($evaluacion->fecha_fin_eval_apl->isSameSecond(now()));
        $this->assertSame(1800, $evaluacion->tiempo_total_segundos_eval_apl);
        $this->assertStringContainsString('acceso diferido', $evaluacion->observacion_eval_apl);
        $this->get(route('estudiante.evaluaciones', ['evaluacion' => $evaluacion->id_eval_apl]))->assertOk();
        $this->assertSame(1, DB::table('bitacora_sistema')->where('accion', 'finalizar_evaluacion')->count());
    }

    public function test_ac04_old_tab_cannot_replace_the_saved_draft_when_finishing(): void
    {
        $evaluacion = $this->createOpenEvaluation();
        $otra = $this->pregunta->alternativas()->where('es_correcta_alt', false)->firstOrFail();
        $this->actingAs($this->student);
        $this->guardar($evaluacion)->assertOk();
        $this->postJson(route('estudiante.evaluaciones.enviar', $evaluacion), [
            'respuestas' => [['id_preg' => $this->pregunta->id_preg, 'id_alt' => $otra->id_alt]],
        ])->assertUnprocessable();
        $this->assertSame('en_progreso', $evaluacion->fresh()->estado_eval_apl);
        $this->assertDatabaseHas('respuestas_evaluacion', ['id_eval_apl' => $evaluacion->id_eval_apl, 'id_alt' => $this->correcta->id_alt]);
    }

    public function test_duration_cannot_be_edited_until_open_attempt_is_closed(): void
    {
        $evaluacion = $this->createOpenEvaluation();
        $data = PlantillaEvaluacionData::fromArray([
            'nombre_plan' => $this->plantilla->nombre_plan,
            'duracion_minutos_plan' => 45, 'estado_plan' => 'activa',
            'preguntas' => [['id_preg' => $this->pregunta->id_preg, 'orden_pp' => 1, 'puntaje_pp' => 100]],
        ]);
        try {
            app(PlantillaEvaluacionService::class)->update($this->plantilla, $data);
            $this->fail('No debe cambiarse la duración de un intento abierto.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('duracion_minutos_plan', $exception->errors());
        }
        $this->assertSame(30, (int) $this->plantilla->fresh()->duracion_minutos_plan);
        $this->actingAs($this->student);
        $this->guardar($evaluacion)->assertOk();
        $this->post(route('estudiante.evaluaciones.enviar', $evaluacion))->assertRedirect();
        app(PlantillaEvaluacionService::class)->update($this->plantilla, $data);
        $this->assertSame(45, (int) $this->plantilla->fresh()->duracion_minutos_plan);
    }

    public function test_inc01a_ac15_pt02_pt03_new_restriction_blocks_writes_but_not_expiry_closure(): void
    {
        $evaluation = $this->createOpenEvaluation();
        $this->actingAs($this->student);
        $this->guardar($evaluation)->assertOk();
        $hab = HabilitacionAcademica::where('id_post', $this->postulante->id_post)->sole();
        app(HabilitacionAcademicaService::class)->decidir($hab,
            DecisionHabilitacionData::fromArray([
                'operacion' => 'restriccion', 'operacion_uuid' => (string) Str::uuid(),
                'actividad' => 'evaluaciones', 'motivo' => 'Restricción posterior al borrador',
                'vigente_desde_utc' => now()->addSecond()->toIso8601String(),
            ]), $this->administrator);
        $this->travel(2)->seconds();
        // Acceso comprobado dentro del servicio aun sin pasar por el controlador.
        try {
            app(EvaluacionAplicadaService::class)->guardarBorrador($evaluation, $this->postulante,
                ['id_preg' => $this->pregunta->id_preg, 'id_alt' => $this->correcta->id_alt, 'version' => 1]);
            $this->fail('Se admitió una escritura restringida.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('habilitacion', $exception->errors());
        }
        $this->postJson(route('estudiante.evaluaciones.enviar', $evaluation))->assertUnprocessable();
        $this->assertDatabaseHas('respuestas_evaluacion', ['id_eval_apl' => $evaluation->id_eval_apl, 'id_alt' => $this->correcta->id_alt, 'intentos_resp' => 1]);
        $this->travel(31)->minutes();
        $this->postJson(route('estudiante.evaluaciones.vencimiento', $evaluation))->assertOk();
        $this->postJson(route('estudiante.evaluaciones.vencimiento', $evaluation))->assertOk();
        $this->assertSame('finalizada', $evaluation->fresh()->estado_eval_apl);
        $this->assertDatabaseCount('respuestas_evaluacion', 1);
        $this->assertSame(1, DB::table('bitacora_sistema')->where('accion', 'finalizar_evaluacion')->count());
        $this->assertFalse(app(HabilitacionEfectivaService::class)->resolver($hab->fresh())['efectivo']['evaluaciones']);
    }

    private function guardar(EvaluacionAplicada $evaluacion, ?Alternativa $alternativa = null, int $version = 0): TestResponse
    {
        return $this->patchJson(route('estudiante.evaluaciones.borrador', $evaluacion), [
            'id_preg' => $this->pregunta->id_preg,
            'id_alt' => ($alternativa ?? $this->correcta)->id_alt,
            'version' => $version,
        ]);
    }

    private function segundaPregunta(bool $incluir = true): array
    {
        $pregunta = Pregunta::create([
            'id_tem' => $this->pregunta->id_tem, 'enunciado_preg' => 'Segunda pregunta DEV-01',
            'tipo_preg' => 'opcion_multiple', 'puntaje_preg' => 100, 'estado_preg' => 'activo',
        ]);
        $correcta = null;
        foreach (['A', 'B', 'C', 'D', 'E'] as $index => $letra) {
            $alternativa = Alternativa::create([
                'id_preg' => $pregunta->id_preg, 'letra_alt' => $letra, 'texto_alt' => $letra,
                'es_correcta_alt' => $index === 0, 'orden_alt' => $index + 1, 'estado_alt' => 'activo',
            ]);
            $correcta ??= $alternativa;
        }
        if ($incluir) {
            $this->plantilla->preguntas()->attach($pregunta->id_preg, ['orden_pp' => 2, 'puntaje_pp' => 100]);
        }

        return [$pregunta, $correcta];
    }

    private function createOpenEvaluation(): EvaluacionAplicada
    {
        return EvaluacionAplicada::create([
            'id_post' => $this->postulante->id_post,
            'id_plantilla' => $this->plantilla->id_plan,
            'codigo_eval_apl' => 'EVA-TEST-'.$this->postulante->id_post,
            'fecha_inicio_eval_apl' => now(),
            'estado_eval_apl' => 'en_progreso',
            'puntaje_maximo_eval_apl' => $this->plantilla->preguntas()->get()->sum(fn ($pregunta) => $pregunta->pivot->puntaje_pp),
        ]);
    }
}
