<?php

namespace Tests\Feature\Analisis;

use App\Domains\Academico\Models\AsignacionTutor;
use App\Domains\Academico\Models\AsistenciaAcademica;
use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Models\TutorAcademico;
use App\Domains\Evaluaciones\Models\AreaConocimiento;
use App\Domains\Evaluaciones\Models\Materia;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Evaluaciones\Models\Tema;
use App\Domains\Institucional\Models\PersonalInstitucional;
use App\Domains\LearningAnalytics\Services\IndicadorSeguimientoService;
use App\Domains\LearningAnalytics\Services\RendimientoMateriaService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\ObservatorioTestCase;

class ObservatorioAmbitoDocenteTest extends ObservatorioTestCase
{
    private User $teacher;

    private AsignacionTutor $assignment;

    private GrupoAcademico $otherGroup;

    private Materia $otherSubject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->active()->create(['name' => 'SINTETICO Docente', 'email' => 'obs-teacher@example.test'])->assignRole('Docente');
        $person = PersonalInstitucional::create(['nombres' => 'SINTETICO', 'apellidos' => 'Docente']);
        $person->user()->associate($this->teacher)->save();
        $tutor = TutorAcademico::create(['personal_id' => $person->id_personal, 'estado_tutor' => 'activo']);
        $this->assignment = AsignacionTutor::create(['id_tutor' => $tutor->id_tutor, 'id_prog' => $this->program->id_prog, 'id_grupo' => $this->group->id_grupo, 'estado_asig' => 'activo']);
        $otherProgram = ProgramaAcademico::create(['nombre_prog' => 'SINTETICO Ajeno']);
        $this->otherGroup = GrupoAcademico::create(['id_prog' => $otherProgram->id_prog, 'nombre_grupo' => 'SINTETICO Ajeno']);
        $sim = $this->simulation->replicate();
        $sim->fill(['id_prog' => $otherProgram->id_prog, 'id_grupo' => $this->otherGroup->id_grupo])->save();
        $this->otherSubject = Materia::create(['nombre_mat' => 'SINTETICO Materia ajena', 'codigo_mat' => 'OBS-AJ']);
        $area = AreaConocimiento::create(['id_mat' => $this->otherSubject->id_mat, 'nombre_area' => 'SINTETICO Área ajena']);
        $topic = Tema::create(['id_area' => $area->id_area, 'nombre_tem' => 'SINTETICO Tema ajeno']);
        $question = Pregunta::create(['id_tem' => $topic->id_tem, 'enunciado_preg' => 'SINTETICO Pregunta ajena']);
        $this->answer(0, 0, ['id_sim' => $sim->id_sim], ['id_preg' => $question->id_preg]);
        AsistenciaAcademica::create(['id_prog' => $otherProgram->id_prog, 'id_grupo' => $this->otherGroup->id_grupo, 'id_post' => $this->student->id_post, 'fecha_asist' => '2026-12-12', 'estado_asist' => 'ausente']);
        $this->attendance();
        $this->answer(13, 20);
        $this->actingAs($this->teacher);
    }

    public function test_teacher_only_sees_authorized_metrics_options_and_exclusion_counts(): void
    {
        $this->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('secciones.asistencia.valor', 80)->where('secciones.asistencia.candidatos', 5)
            ->where('secciones.rendimiento.materias.0.valor', 65)
            ->where('secciones.rendimiento.candidatos', 1)->where('secciones.rendimiento.excluidos', 0)
            ->has('opciones.programas', 1)->where('opciones.programas.0.id_prog', $this->program->id_prog)
            ->has('opciones.grupos', 1)->where('opciones.grupos.0.id_grupo', $this->group->id_grupo)
            ->has('opciones.materias', 1)->where('opciones.materias.0.id_mat', $this->subject->id_mat));
    }

    public function test_teacher_foreign_group_returns_403(): void
    {
        $this->get($this->url(['id_grupo' => $this->otherGroup->id_grupo]))->assertForbidden();
    }

    public function test_teacher_foreign_program_returns_403(): void
    {
        $this->get($this->url(['id_prog' => $this->otherGroup->id_prog]))->assertForbidden();
    }

    public function test_teacher_foreign_subject_returns_403(): void
    {
        $this->get($this->url(['id_mat' => $this->otherSubject->id_mat]))->assertForbidden();
    }

    public function test_teacher_role_alone_never_grants_global_access(): void
    {
        $this->assignment->delete();
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('secciones.asistencia.candidatos', 0)->where('secciones.rendimiento.candidatos', 0)
            ->has('opciones.grupos', 0)->has('opciones.programas', 0)->has('opciones.materias', 0));
    }

    public function test_archived_group_and_inactive_assignment_revoke_filter_access(): void
    {
        $this->assignment->update(['estado_asig' => 'inactivo']);
        $this->get($this->url(['id_grupo' => $this->group->id_grupo]))->assertForbidden();
    }

    public function test_additional_enrollment_does_not_multiply_teacher_attendance(): void
    {
        InscripcionAcademica::create(['id_prog' => $this->otherGroup->id_prog, 'id_grupo' => $this->otherGroup->id_grupo, 'id_post' => $this->student->id_post, 'estado_inscripcion' => 'activo']);
        $this->get($this->url(['id_grupo' => $this->group->id_grupo]))->assertInertia(fn (Assert $page) => $page
            ->where('secciones.asistencia.elegibles', 5)->where('secciones.asistencia.valor', 80));
    }

    public function test_mixed_role_global_results_do_not_expand_attendance_or_common_filters(): void
    {
        Role::findByName('Administrador')->syncPermissions(['resultados.ver']);
        $this->teacher->assignRole('Administrador');
        $this->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('secciones.asistencia.candidatos', 5)
            ->where('secciones.rendimiento.candidatos', 2)
            ->has('opciones.grupos', 1));
        $this->get($this->url(['id_grupo' => $this->otherGroup->id_grupo]))->assertForbidden();
    }

    public static function b01Actors(): array
    {
        return [
            'administrador' => ['admin', true, true, true],
            'super administrador' => ['super', true, true, true],
            'administrador solo asistencia' => ['admin-attendance', true, false, true],
            'administrador solo resultados' => ['admin-results', false, true, true],
            'docente' => ['teacher', true, true, false],
            'docente solo asistencia' => ['teacher-attendance', true, false, false],
            'docente solo resultados' => ['teacher-results', false, true, false],
            'mixto resultados globales' => ['mixed-results', true, true, false],
            'mixto asistencia global' => ['mixed-attendance', true, true, false],
        ];
    }

    private function b01Actor(string $mode): void
    {
        $actor = str_starts_with($mode, 'admin') ? $this->admin : $this->teacher;
        if ($mode === 'super') {
            $actor = User::factory()->active()->create()->assignRole('Super Administrador');
        }
        if (str_contains($mode, '-')) {
            [$role, $section] = explode('-', $mode);
            Role::findByName($role === 'teacher' ? 'Docente' : 'Administrador')
                ->syncPermissions([$section === 'attendance' ? 'asistencia.ver' : 'resultados.ver']);
            if ($role === 'mixed') {
                $actor->assignRole('Administrador');
            }
        }
        $actor->unsetRelation('roles')->unsetRelation('permissions');
        $this->actingAs($actor);
    }

    #[DataProvider('b01Actors')]
    public function test_obs_b01_denials_have_identical_status_body_and_no_resource_props(
        string $mode, bool $attendance, bool $results, bool $global,
    ): void {
        $this->b01Actor($mode);
        $archivedProgram = ProgramaAcademico::create(['nombre_prog' => 'SINTETICO Archivado B01']);
        $archivedGroup = GrupoAcademico::create(['id_prog' => $archivedProgram->id_prog, 'nombre_grupo' => 'SINTETICO Archivado B01']);
        $assignment = $this->assignment->replicate();
        $assignment->fill(['id_prog' => $archivedProgram->id_prog, 'id_grupo' => $archivedGroup->id_grupo])->save();
        $archivedGroup->delete();
        $archivedProgram->delete();
        $denied = [
            ['id_prog' => 999999], ['id_grupo' => 999999],
            ['id_prog' => $archivedProgram->id_prog], ['id_grupo' => $archivedGroup->id_grupo],
            ['id_prog' => 999999, 'id_grupo' => $this->group->id_grupo],
            ['id_prog' => $this->program->id_prog, 'id_grupo' => 999999],
        ];
        if (! $global) {
            $denied[] = ['id_prog' => $this->otherGroup->id_prog];
            $denied[] = ['id_grupo' => $this->otherGroup->id_grupo];
            // An unauthorized pair must not reach compatibility validation.
            $denied[] = ['id_prog' => $this->otherGroup->id_prog, 'id_grupo' => $this->group->id_grupo];
        }
        // A current Inertia client sends the asset version; omitting it tests
        // the framework's 409 reload protocol instead of resource authorization.
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request()) ?? '';
        foreach ([[], ['Accept' => 'application/json'], ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Requested-With' => 'XMLHttpRequest']] as $headers) {
            $body = null;
            foreach ($denied as $filters) {
                $response = $this->observedGet($filters, $headers)->assertForbidden();
                $body ??= $response->getContent();
                $this->assertSame($body, $response->getContent());
                foreach (['Archivado B01', $this->otherGroup->nombre_grupo, '"errors"', '"props"', '"secciones"', '"opciones"'] as $value) {
                    $this->assertStringNotContainsString($value, $response->getContent());
                }
                $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
                foreach (['respuestas_evaluacion', 'evaluaciones_aplicadas', 'asistencias_academicas', 'simulacros_programados', 'materias'] as $table) {
                    $this->assertStringNotContainsString($table, $sql);
                }
                $this->assertDoesNotMatchRegularExpression('/\b(insert into|update |delete from)\b/i', $sql);
            }
        }
    }

    #[DataProvider('b01Actors')]
    public function test_obs_b01_formats_valid_scope_and_authorized_incompatibility_contract(
        string $mode, bool $attendance, bool $results, bool $global,
    ): void {
        $this->b01Actor($mode);
        foreach (['id_prog', 'id_grupo'] as $key) {
            foreach (['texto', ['1'], 0, -1, 1.5] as $value) {
                $this->observedGet([$key => $value])->assertStatus(422)->assertJsonValidationErrors($key);
                $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
                foreach (['programas_academicos', 'grupos_academicos', 'respuestas_evaluacion', 'asistencias_academicas'] as $table) {
                    $this->assertStringNotContainsString($table, $sql);
                }
            }
        }
        $this->observedGet(['id_prog' => $this->program->id_prog, 'id_grupo' => $this->group->id_grupo])
            ->assertOk()->assertInertia(function (Assert $page) use ($attendance, $results, $global) {
                $page->where('permisos.asistencia', $attendance)->where('permisos.rendimiento', $results)
                    ->where('publicacion.permitida', false)
                    ->has('opciones.grupos', 1)->where('opciones.grupos.0.id_grupo', $this->group->id_grupo);
                if (! $global) {
                    $page->has('opciones.programas', 1)->where('opciones.programas.0.id_prog', $this->program->id_prog);
                }
                if ($attendance) {
                    $page->where('secciones.asistencia.valor', 80);
                } else {
                    $page->missing('secciones.asistencia');
                }
                if ($results) {
                    $page->where('secciones.rendimiento.materias.0.valor', 65);
                } else {
                    $page->missing('secciones.rendimiento')->missing('opciones.materias');
                }
            });
        // Accredit the second pair for restricted sections before testing mismatch.
        $assignment = $this->assignment->replicate();
        $assignment->fill(['id_prog' => $this->otherGroup->id_prog, 'id_grupo' => $this->otherGroup->id_grupo])->save();
        $this->observedGet(['id_prog' => $this->otherGroup->id_prog])->assertOk();
        $this->observedGet(['id_grupo' => $this->group->id_grupo])->assertOk();
        $this->observedGet(['id_prog' => $this->otherGroup->id_prog, 'id_grupo' => $this->group->id_grupo])
            ->assertStatus(422)->assertExactJson([
                'message' => 'Filtros del Observatorio inválidos.',
                'errors' => ['id_grupo' => ['El grupo no corresponde al programa seleccionado.']],
            ]);
    }

    public static function blockedRoles(): array
    {
        return ['administrador' => ['admin'], 'docente' => ['teacher'], 'mixto' => ['mixed'], 'solo asistencia' => ['attendance'], 'solo resultados' => ['results']];
    }

    private function restrictedActor(string $mode): void
    {
        $actor = $mode === 'admin' ? $this->admin : $this->teacher;
        if ($mode === 'mixed') {
            Role::findByName('Administrador')->syncPermissions(['resultados.ver']);
            $actor->assignRole('Administrador');
        }
        if (in_array($mode, ['attendance', 'results'], true)) {
            Role::findByName('Docente')->syncPermissions([$mode === 'attendance' ? 'asistencia.ver' : 'resultados.ver']);
        }
        $actor->unsetRelation('roles')->unsetRelation('permissions');
        $this->actingAs($actor);
        config(['observatorio.fixtures_sinteticos' => false]);
    }

    #[DataProvider('blockedRoles')]
    public function test_obs_r01_blocked_roles_never_query_or_expose_academic_sources(string $mode): void
    {
        $this->restrictedActor($mode);
        $this->assertNoAcademicSourceQueries()->assertOk()->assertInertia(function (Assert $page) use ($mode) {
            $page->where('publicacion.prueba_sintetica', false)->where('publicacion.permitida', false);
            if ($mode !== 'attendance') {
                $page->where('secciones.rendimiento.estado', 'PUBLICACION_RESTRINGIDA')
                    ->where('secciones.rendimiento.valor', null)->has('secciones.rendimiento.materias', 0)
                    ->missing('secciones.rendimiento.candidatos')->missing('secciones.rendimiento.excluidos')
                    ->has('opciones.materias', 0);
            } else {
                $page->missing('secciones.rendimiento')->missing('opciones.materias');
            }
            if ($mode !== 'results') {
                $page->where('secciones.asistencia.estado', 'PUBLICACION_RESTRINGIDA')
                    ->where('secciones.asistencia.valor', null)->missing('secciones.asistencia.candidatos');
            } else {
                $page->missing('secciones.asistencia');
            }
        });
    }

    #[DataProvider('blockedRoles')]
    public function test_obs_r01_subject_filters_do_not_reveal_existing_foreign_ineligible_or_missing_results(string $mode): void
    {
        [$ineligibleSubject, $question] = $this->syntheticQuestion('OBS-INELIGIBLE');
        $this->answer(1, 2, ['estado_eval_apl' => 'en_progreso'], ['id_preg' => $question->id_preg]);
        $this->restrictedActor($mode);
        $body = null;
        foreach ([$this->subject->id_mat, $this->otherSubject->id_mat, $ineligibleSubject->id_mat, 999999] as $subjectId) {
            $response = $this->assertNoAcademicSourceQueries(['id_mat' => $subjectId])->assertForbidden();
            $body ??= $response->getContent();
            $this->assertSame($body, $response->getContent());
            $this->assertStringNotContainsString($ineligibleSubject->nombre_mat, $response->getContent());
            $this->assertStringNotContainsString($this->otherSubject->nombre_mat, $response->getContent());
        }
    }

    public function test_obs_r01_invalid_subject_format_returns_422_without_prohibited_queries(): void
    {
        $this->restrictedActor('teacher');
        foreach (['texto', ['1'], -1] as $subjectId) {
            $this->assertNoAcademicSourceQueries(['id_mat' => $subjectId])->assertStatus(422)->assertJsonValidationErrors('id_mat');
        }
    }

    public static function syntheticActors(): array
    {
        return ['administrador' => [true], 'docente' => [false]];
    }

    #[DataProvider('syntheticActors')]
    public function test_obs_r01_subject_options_only_use_finalized_eligible_scoped_responses(bool $administrator): void
    {
        foreach ([
            'OBS-UNFIN' => [1, 2, ['estado_eval_apl' => 'en_progreso']],
            'OBS-ZERO' => [0, 0, []],
            'OBS-NOCTX' => [1, 2, ['id_sim' => null]],
            'OBS-SCORE' => [3, 2, []],
            'OBS-LATE' => [1, 2, ['fecha_fin_eval_apl' => '2026-12-13 04:00:00']],
        ] as $code => [$score, $max, $evaluation]) {
            [, $question] = $this->syntheticQuestion($code);
            $this->answer($score, $max, $evaluation, ['id_preg' => $question->id_preg]);
        }
        [$unclassified, $question] = $this->syntheticQuestion('OBS-NOTAX');
        $this->answer(1, 2, [], ['id_preg' => $question->id_preg]);
        AreaConocimiento::where('id_mat', $unclassified->id_mat)->update(['id_mat' => null]);
        $this->actingAs($administrator ? $this->admin : $this->teacher);
        $this->observedGet(['id_grupo' => $this->group->id_grupo, 'fecha_inicio' => '2026-12-12', 'fecha_fin' => '2026-12-12'])->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('opciones.materias', 1)->where('opciones.materias.0.id_mat', $this->subject->id_mat));
    }

    public function test_obs_r01_direct_services_fail_closed_before_academic_queries(): void
    {
        $this->restrictedActor('teacher');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $service = app(RendimientoMateriaService::class);
        $this->assertCount(0, $service->materiasDisponibles($this->teacher, []));
        $this->assertSame('PUBLICACION_RESTRINGIDA', $service->calcular($this->teacher, [])['estado']);
        $this->assertSame('PUBLICACION_RESTRINGIDA', app(IndicadorSeguimientoService::class)->calcular($this->teacher, [])['estado']);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $sql = implode(' ', array_column($queries, 'query'));
        foreach (['respuestas_evaluacion', 'evaluaciones_aplicadas', 'asistencias_academicas', 'materias'] as $table) {
            $this->assertStringNotContainsString($table, $sql);
        }
    }

    public function test_obs_r02_teacher_program_only_evaluation_never_enters_group_counts_or_options(): void
    {
        [$programSubject, $question] = $this->syntheticQuestion('OBS-TEACH-PROG');
        $sim = $this->simulation->replicate();
        $sim->fill(['id_grupo' => null])->save();
        $this->answer(1, 2, ['id_sim' => $sim->id_sim], ['id_preg' => $question->id_preg]);
        $this->observedGet(['id_grupo' => $this->group->id_grupo])->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.candidatos', 1)->where('secciones.rendimiento.elegibles', 1)
            ->where('secciones.rendimiento.excluidos', 0)->has('secciones.rendimiento.motivos_exclusion', 0)
            ->where('secciones.rendimiento.evaluaciones_distintas', 1)->has('opciones.materias', 1)
            ->where('opciones.materias.0.id_mat', $this->subject->id_mat));
        $this->observedGet(['id_prog' => $this->program->id_prog])->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('secciones.rendimiento.candidatos', 2)->where('secciones.rendimiento.elegibles', 2)
            ->where('secciones.rendimiento.excluidos', 0)->where('secciones.rendimiento.evaluaciones_distintas', 2)->has('opciones.materias', 2));
        $this->observedGet(['id_grupo' => $this->otherGroup->id_grupo])->assertForbidden();
    }
}
