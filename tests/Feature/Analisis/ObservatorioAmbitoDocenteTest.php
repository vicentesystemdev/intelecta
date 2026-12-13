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
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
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
}
