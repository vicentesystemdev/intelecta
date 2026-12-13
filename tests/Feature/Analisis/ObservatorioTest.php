<?php

namespace Tests\Feature\Analisis;

use App\Domains\Academico\Models\AsistenciaAcademica;
use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Evaluaciones\Models\AreaConocimiento;
use App\Domains\Evaluaciones\Models\Materia;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Evaluaciones\Models\Tema;
use App\Domains\LearningAnalytics\Services\RendimientoMateriaService;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Models\RespuestaEvaluacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\ObservatorioTestCase;

class ObservatorioTest extends ObservatorioTestCase
{
    public function test_effective_isolation_is_memory_only_before_academic_queries(): void
    {
        $this->assertSame(['sqlite'], \PDO::getAvailableDrivers());
        $this->assertSame(['sqlite'], array_keys(config('database.connections')));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame('array', config('cache.default'));
        $this->assertSame('array', config('session.driver'));
        $this->assertSame([], config('services'));
    }

    public function test_attendance_counts_four_of_five_as_eighty_percent(): void
    {
        $this->attendance();
        $this->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Analisis/Observatorio/Index')
            ->where('secciones.asistencia.valor', 80)
            ->where('secciones.asistencia.n', 5)->where('secciones.asistencia.numerador', 4)
            ->where('secciones.asistencia.denominador', 5)
            ->where('secciones.asistencia.estados.presente', 2)
            ->where('secciones.asistencia.estados.retraso', 1)
            ->where('secciones.asistencia.estados.justificado', 1)
            ->where('secciones.asistencia.estados.ausente', 1)
            ->where('secciones.asistencia.procedencia', 'SINTÉTICA / ENTORNO AISLADO'));
    }

    public function test_performance_uses_thirteen_of_twenty_and_distinct_evaluations(): void
    {
        $this->answer(3, 5);
        $this->answer(10, 15);
        $this->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.materias.0.valor', 65)
            ->where('secciones.rendimiento.materias.0.puntaje_obtenido', 13)
            ->where('secciones.rendimiento.materias.0.puntaje_maximo', 20)
            ->where('secciones.rendimiento.materias.0.evaluaciones_distintas', 2)
            ->where('secciones.rendimiento.materias.0.elegibles', 2)
            ->where('secciones.rendimiento.evaluaciones_distintas', 2));
    }

    public function test_multiple_enrollments_and_template_links_do_not_multiply_rows(): void
    {
        $this->attendance();
        $response = $this->answer(13, 20);
        $secondProgram = ProgramaAcademico::create(['nombre_prog' => 'SINTETICO Segunda inscripción']);
        $secondGroup = GrupoAcademico::create(['id_prog' => $secondProgram->id_prog, 'nombre_grupo' => 'SINTETICO Segundo grupo']);
        InscripcionAcademica::create(['id_prog' => $secondProgram->id_prog, 'id_grupo' => $secondGroup->id_grupo, 'id_post' => $this->student->id_post]);
        $other = PlantillaEvaluacion::create(['nombre_plan' => 'SINTETICO Otra']);
        $other->preguntas()->attach($this->question->id_preg, ['orden_pp' => 1, 'puntaje_pp' => 20]);
        $this->template->preguntas()->attach($this->question->id_preg, ['orden_pp' => 1, 'puntaje_pp' => 20]);
        $question = $this->question->replicate();
        $question->save();
        RespuestaEvaluacion::create(['id_eval_apl' => $response->id_eval_apl, 'id_preg' => $question->id_preg, 'puntaje_obtenido_resp' => 0, 'puntaje_maximo_resp' => 5]);
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('secciones.asistencia.elegibles', 5)
            ->where('secciones.rendimiento.elegibles', 2)
            ->where('secciones.rendimiento.evaluaciones_distintas', 1)
            ->where('secciones.rendimiento.materias.0.evaluaciones_distintas', 1)
            ->where('secciones.rendimiento.materias.0.valor', 52));
    }

    public function test_exclusions_have_distinct_reasons_and_reconcile_with_candidates(): void
    {
        $this->answer(13, 20);
        $this->answer(0, 0);
        $this->answer(1, 2, ['id_sim' => null]);
        $this->answer(1, 2, ['estado_eval_apl' => 'en_progreso']);
        $this->answer(1, 2, ['fecha_fin_eval_apl' => null]);
        $this->answer(3, 2);
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.candidatos', 6)->where('secciones.rendimiento.elegibles', 1)
            ->where('secciones.rendimiento.excluidos', 5)
            ->where('secciones.rendimiento.motivos_exclusion.DENOMINADOR_INVALIDO', 1)
            ->where('secciones.rendimiento.motivos_exclusion.CONTEXTO_NO_VERIFICABLE', 1)
            ->where('secciones.rendimiento.motivos_exclusion.EVALUACION_NO_FINALIZADA', 1)
            ->where('secciones.rendimiento.motivos_exclusion.FECHA_FINALIZACION_AUSENTE', 1)
            ->where('secciones.rendimiento.motivos_exclusion.PUNTAJE_INVALIDO', 1)
            ->where('secciones.rendimiento.materias.0.valor', 65));
    }

    public function test_zero_denominator_is_not_zero_percent(): void
    {
        $this->answer(0, 0);
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.estado', 'DENOMINADOR_INVALIDO')
            ->where('secciones.rendimiento.materias.0.estado', 'DENOMINADOR_INVALIDO')
            ->where('secciones.rendimiento.materias.0.valor', null));
    }

    public function test_missing_current_subject_is_excluded_with_reason(): void
    {
        $this->answer();
        AreaConocimiento::where('id_mat', $this->subject->id_mat)->update(['id_mat' => null]);
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.estado', 'RELACION_NO_VERIFICABLE')
            ->where('secciones.rendimiento.motivos_exclusion.RELACION_NO_VERIFICABLE', 1)
            ->has('secciones.rendimiento.materias', 0));
    }

    public function test_empty_indicators_are_null_and_have_no_records_state(): void
    {
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('secciones.asistencia.estado', 'SIN_REGISTROS')->where('secciones.asistencia.valor', null)
            ->where('secciones.rendimiento.estado', 'SIN_REGISTROS')->where('secciones.rendimiento.valor', null));
    }

    public function test_unknown_attendance_state_is_excluded_without_invented_equivalence(): void
    {
        $this->attendance();
        AsistenciaAcademica::query()->first()->update(['estado_asist' => 'legacy_desconocido']);
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('secciones.asistencia.candidatos', 5)->where('secciones.asistencia.elegibles', 4)
            ->where('secciones.asistencia.excluidos', 1)->where('secciones.asistencia.valor', 75));
    }

    public function test_program_and_group_filters_select_only_verified_context(): void
    {
        $this->attendance();
        $this->answer();
        $program = ProgramaAcademico::create(['nombre_prog' => 'SINTETICO Programa ajeno']);
        $group = GrupoAcademico::create(['id_prog' => $program->id_prog, 'nombre_grupo' => 'SINTETICO Grupo ajeno']);
        $simulation = $this->simulation->replicate();
        $simulation->fill(['id_prog' => $program->id_prog, 'id_grupo' => $group->id_grupo])->save();
        $this->answer(0, 100, ['id_sim' => $simulation->id_sim]);
        $this->get($this->url(['id_prog' => $this->program->id_prog, 'id_grupo' => $this->group->id_grupo]))->assertInertia(fn (Assert $page) => $page
            ->where('secciones.asistencia.elegibles', 5)->where('secciones.rendimiento.elegibles', 1)
            ->where('secciones.rendimiento.materias.0.valor', 60));
    }

    public function test_program_only_simulation_cannot_be_attributed_to_a_group(): void
    {
        $this->simulation->update(['id_grupo' => null]);
        $this->answer();
        $this->observedGet(['id_grupo' => $this->group->id_grupo])->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.candidatos', 0)->where('secciones.rendimiento.elegibles', 0)
            ->where('secciones.rendimiento.excluidos', 0)->where('secciones.rendimiento.evaluaciones_distintas', 0)
            ->has('secciones.rendimiento.motivos_exclusion', 0)->has('secciones.rendimiento.materias', 0)
            ->has('opciones.materias', 0));
        $this->observedGet(['id_prog' => $this->program->id_prog])->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.candidatos', 1)->where('secciones.rendimiento.elegibles', 1)
            ->where('secciones.rendimiento.excluidos', 0)->where('secciones.rendimiento.evaluaciones_distintas', 1)
            ->has('opciones.materias', 1));
    }

    public function test_missing_simulation_is_never_inferred_from_latest_enrollment(): void
    {
        $this->answer(3, 5, ['id_sim' => null]);
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.elegibles', 0)
            ->where('secciones.rendimiento.motivos_exclusion.CONTEXTO_NO_VERIFICABLE', 1));
    }

    public function test_civil_day_bounds_are_inclusive_and_converted_to_utc(): void
    {
        $this->attendance();
        foreach (['2026-12-12 03:59:59', '2026-12-12 04:00:00', '2026-12-13 03:59:59', '2026-12-13 04:00:00'] as $time) {
            $this->answer(1, 2, ['fecha_fin_eval_apl' => $time]);
        }
        $this->get($this->url(['fecha_inicio' => '2026-12-12', 'fecha_fin' => '2026-12-12']))->assertInertia(fn (Assert $page) => $page
            ->where('secciones.asistencia.elegibles', 5)->where('secciones.rendimiento.elegibles', 2)
            ->where('zona_horaria', 'America/La_Paz'));
    }

    public function test_subject_filter_only_affects_performance(): void
    {
        $this->attendance();
        $this->answer(13, 20);
        $subject = Materia::create(['nombre_mat' => 'SINTETICO Otra materia', 'codigo_mat' => 'OBS-X']);
        $area = AreaConocimiento::create(['nombre_area' => 'SINTETICO Otra área', 'id_mat' => $subject->id_mat]);
        $topic = Tema::create(['id_area' => $area->id_area, 'nombre_tem' => 'SINTETICO Otro tema']);
        $q = Pregunta::create(['id_tem' => $topic->id_tem, 'enunciado_preg' => 'SINTETICO Otra pregunta']);
        $this->answer(0, 2, [], ['id_preg' => $q->id_preg]);
        $this->get($this->url(['id_mat' => $this->subject->id_mat]))->assertInertia(fn (Assert $page) => $page
            ->where('secciones.asistencia.valor', 80)->missing('secciones.asistencia.filtros.id_mat')
            ->has('secciones.rendimiento.materias', 1)->where('secciones.rendimiento.materias.0.valor', 65));
    }

    public static function invalidFilters(): array
    {
        return [
            'invalid integer' => [['id_prog' => 'abc']], 'unknown program' => [['id_prog' => 99999]],
            'invalid date' => [['fecha_inicio' => '12/12/2026']], 'impossible date' => [['fecha_inicio' => '2026-02-30']],
            'inverted period' => [['fecha_inicio' => '2026-12-13', 'fecha_fin' => '2026-12-12']],
            'array value' => [['id_grupo' => [1]]], 'unknown filter' => [['publicar' => '1']],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_always_return_422(array $filters): void
    {
        $this->get($this->url($filters))->assertStatus(422)->assertJsonStructure(['message', 'errors']);
    }

    public function test_incompatible_program_group_returns_422(): void
    {
        $other = ProgramaAcademico::create(['nombre_prog' => 'SINTETICO Incompatible']);
        $this->get($this->url(['id_prog' => $other->id_prog, 'id_grupo' => $this->group->id_grupo]))->assertStatus(422);
    }

    public function test_only_attendance_does_not_query_or_send_performance(): void
    {
        Role::findByName('Administrador')->syncPermissions(['asistencia.ver']);
        $this->admin->unsetRelation('roles')->unsetRelation('permissions');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('permisos.asistencia', true)->where('permisos.rendimiento', false)
            ->missing('secciones.rendimiento')->missing('opciones.materias'));
        $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertStringNotContainsString('respuestas_evaluacion', $sql);
        $this->assertStringNotContainsString('evaluaciones_aplicadas', $sql);
        $this->get($this->url(['id_mat' => $this->subject->id_mat]))->assertForbidden();
    }

    public function test_only_results_does_not_query_or_send_attendance(): void
    {
        Role::findByName('Administrador')->syncPermissions(['resultados.ver']);
        $this->admin->unsetRelation('roles')->unsetRelation('permissions');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('permisos.asistencia', false)->where('permisos.rendimiento', true)->missing('secciones.asistencia'));
        $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertStringNotContainsString('asistencias_academicas', $sql);
    }

    public function test_learning_analytics_and_indicators_permissions_do_not_grant_sections(): void
    {
        Role::findByName('Administrador')->syncPermissions(['learning_analytics.ver', 'indicadores.ver']);
        $this->get($this->url())->assertForbidden();
    }

    public function test_student_is_denied_even_with_section_permissions(): void
    {
        $student = User::factory()->active()->create()->assignRole('Estudiante')->givePermissionTo(['asistencia.ver', 'resultados.ver']);
        $this->actingAs($student)->get($this->url())->assertForbidden();
    }

    public function test_user_with_no_permissions_is_denied(): void
    {
        $user = User::factory()->active()->create();
        $this->actingAs($user)->get($this->url())->assertForbidden();
    }

    public function test_super_administrator_uses_existing_capacity_rules(): void
    {
        $user = User::factory()->active()->create()->assignRole('Super Administrador');
        $this->actingAs($user)->get($this->url())->assertOk();
    }

    public function test_publication_is_blocked_and_fixture_label_is_never_assigned_to_other_data(): void
    {
        $this->attendance();
        $this->answer(13, 20);
        config(['observatorio.fixtures_sinteticos' => false]);
        $this->assertNoAcademicSourceQueries()->assertInertia(fn (Assert $page) => $page
            ->where('publicacion.permitida', false)->where('publicacion.prueba_sintetica', false)
            ->where('secciones.asistencia.estado', 'PUBLICACION_RESTRINGIDA')
            ->where('secciones.asistencia.valor', null)
            ->where('secciones.asistencia.procedencia', 'PUBLICACION_RESTRINGIDA')
            ->where('secciones.rendimiento.estado', 'PUBLICACION_RESTRINGIDA')
            ->has('secciones.rendimiento.materias', 0)->has('opciones.materias', 0));
    }

    public function test_get_produces_no_business_writes_and_no_external_requests(): void
    {
        $this->attendance();
        $this->answer();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get($this->url())->assertOk();
        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace|create|drop|alter)\b/i', $query['query']);
        }
        DB::disableQueryLog();
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_previous_route_contracts_remain_and_observatory_has_no_write_route(): void
    {
        foreach ([
            'admin.analisis.learning-analytics' => '/admin/analisis/learning-analytics',
            'admin.analisis.riesgo-academico' => '/admin/analisis/riesgo-academico',
            'reportes-academicos.index' => '/reportes-academicos',
            'admin.evaluaciones.resultados' => '/admin/evaluaciones/resultados',
            'admin.institucional.asistencia.index' => '/admin/institucional/asistencia',
        ] as $name => $path) {
            $this->assertSame($path, route($name, [], false));
        }
        $this->post($this->url())->assertStatus(405);
        $this->patch($this->url())->assertStatus(405);
    }

    public function test_archived_evaluations_and_responses_are_outside_coverage(): void
    {
        $r = $this->answer();
        $r->delete();
        $r = $this->answer();
        EvaluacionAplicada::findOrFail($r->id_eval_apl)->delete();
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('secciones.rendimiento.candidatos', 0));
    }

    public function test_single_date_bounds_and_empty_subject_are_valid_filters(): void
    {
        $this->attendance();
        $this->get($this->url(['fecha_fin' => '2026-12-12', 'id_mat' => $this->subject->id_mat]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('secciones.asistencia.elegibles', 5)->where('secciones.rendimiento.estado', 'SIN_REGISTROS'));
        $this->get($this->url(['fecha_inicio' => '2026-12-13']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('secciones.asistencia.elegibles', 0));
    }

    public function test_fixture_switch_cannot_enable_metrics_in_production(): void
    {
        $this->attendance();
        $this->app->instance('env', 'production');
        $this->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('publicacion.permitida', false)->where('publicacion.prueba_sintetica', false)
            ->where('secciones.asistencia.estado', 'PUBLICACION_RESTRINGIDA')
            ->where('secciones.asistencia.valor', null)->where('secciones.rendimiento.estado', 'PUBLICACION_RESTRINGIDA'));
    }

    public function test_obs_r02_group_universe_reconciles_without_program_only_foreign_or_incoherent_rows(): void
    {
        $this->answer(13, 20);
        $this->answer(0, 0);
        [$programSubject, $programQuestion] = $this->syntheticQuestion('OBS-PROG');
        $programSim = $this->simulation->replicate();
        $programSim->fill(['id_grupo' => null])->save();
        $this->answer(1, 2, ['id_sim' => $programSim->id_sim], ['id_preg' => $programQuestion->id_preg]);
        $foreignGroup = GrupoAcademico::create(['id_prog' => $this->program->id_prog, 'nombre_grupo' => 'SINTETICO Otro grupo']);
        $foreignSim = $this->simulation->replicate();
        $foreignSim->fill(['id_grupo' => $foreignGroup->id_grupo])->save();
        [$foreignSubject, $foreignQuestion] = $this->syntheticQuestion('OBS-FOREIGN');
        $this->answer(2, 2, ['id_sim' => $foreignSim->id_sim], ['id_preg' => $foreignQuestion->id_preg]);
        $otherProgram = ProgramaAcademico::create(['nombre_prog' => 'SINTETICO Otro programa']);
        $incoherentSim = $this->simulation->replicate();
        $incoherentSim->fill(['id_prog' => $otherProgram->id_prog])->save();
        $this->answer(2, 2, ['id_sim' => $incoherentSim->id_sim], ['id_preg' => $foreignQuestion->id_preg]);
        $this->observedGet(['id_grupo' => $this->group->id_grupo])->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.candidatos', 2)->where('secciones.rendimiento.elegibles', 1)
            ->where('secciones.rendimiento.excluidos', 1)->where('secciones.rendimiento.motivos_exclusion.DENOMINADOR_INVALIDO', 1)
            ->missing('secciones.rendimiento.motivos_exclusion.CONTEXTO_NO_VERIFICABLE')
            ->where('secciones.rendimiento.evaluaciones_distintas', 1)->where('secciones.rendimiento.materias.0.valor', 65)
            ->has('opciones.materias', 1)->where('opciones.materias.0.id_mat', $this->subject->id_mat));
        $this->observedGet(['id_prog' => $this->program->id_prog])->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.candidatos', 4)->where('secciones.rendimiento.elegibles', 3)
            ->where('secciones.rendimiento.excluidos', 1)->where('secciones.rendimiento.evaluaciones_distintas', 3)
            ->has('opciones.materias', 3));
    }

    public function test_obs_r02_archived_or_incoherent_group_is_not_a_group_universe(): void
    {
        $this->answer();
        $this->group->delete();
        $this->observedGet(['id_grupo' => $this->group->id_grupo])->assertStatus(422);
        $service = app(RendimientoMateriaService::class);
        $this->assertSame(0, $service->calcular($this->admin, ['id_grupo' => $this->group->id_grupo])['candidatos']);
        $this->assertCount(0, $service->materiasDisponibles($this->admin, ['id_grupo' => $this->group->id_grupo]));
        $this->observedGet(['id_prog' => $this->program->id_prog])->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.candidatos', 1)->where('secciones.rendimiento.excluidos', 1)
            ->where('secciones.rendimiento.motivos_exclusion.CONTEXTO_NO_VERIFICABLE', 1)->has('opciones.materias', 0));
    }

    public function test_obs_r02_incompatible_filters_and_zero_denominator_do_not_expand_scope(): void
    {
        $this->answer(0, 0);
        $this->observedGet(['id_grupo' => $this->group->id_grupo])->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.candidatos', 1)->where('secciones.rendimiento.elegibles', 0)
            ->where('secciones.rendimiento.excluidos', 1)->where('secciones.rendimiento.estado', 'DENOMINADOR_INVALIDO')
            ->where('secciones.rendimiento.evaluaciones_distintas', 0)->has('opciones.materias', 0));
        $otherProgram = ProgramaAcademico::create(['nombre_prog' => 'SINTETICO Incompatible grupo']);
        $this->observedGet(['id_prog' => $otherProgram->id_prog, 'id_grupo' => $this->group->id_grupo])->assertStatus(422);
    }
}
