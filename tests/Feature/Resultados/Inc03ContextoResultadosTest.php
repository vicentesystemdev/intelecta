<?php

namespace Tests\Feature\Resultados;

use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Repositories\HabilitacionAcademicaRepository;
use App\Domains\Evaluaciones\DTOs\PlantillaEvaluacionData;
use App\Domains\Evaluaciones\Services\PlantillaEvaluacionService;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\DTOs\EnviarEvaluacionData;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Repositories\EvaluacionAplicadaRepository;
use App\Domains\Resultados\Repositories\ResultadoAcademicoRepository;
use App\Domains\Resultados\Services\EvaluacionAplicadaService;
use App\Models\User;
use Database\Seeders\RolesAndUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\TestCase;

class Inc03ContextoResultadosTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private refreshMemory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->refreshMemory();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15T20:00:00Z');
    }

    private function fixed(): array
    {
        FijacionIntentoContractTest::epoch();
        $f = FijacionIntentoContractTest::fixture();
        $e = app(EvaluacionAplicadaService::class)->iniciar($f['post'], $f['plan'], inscripcionId: $f['i']->id_insc);

        return [$f, $e];
    }

    public function test_t04_t05_t13_template_deactivation_does_not_change_fixed_contract(): void
    {
        [$f,$e] = $this->fixed();
        $repo = app(EvaluacionAplicadaRepository::class);
        $before = $repo->portalEvaluation($e);
        app(PlantillaEvaluacionService::class)->update($f['plan'], PlantillaEvaluacionData::fromArray([
            'nombre_plan' => 'Plantilla para futuros usos', 'duracion_minutos_plan' => 99, 'estado_plan' => 'inactiva', 'preguntas' => []]));
        $f['questions'][0]->update(['estado_preg' => 'inactivo']);
        $after = $repo->portalEvaluation($e->fresh());
        $this->assertEquals($before['preguntas'], $after['preguntas']);
        $this->assertSame($before['fecha_vencimiento'], $after['fecha_vencimiento']);
        $this->assertSame(7, $after['plantilla']['duracion_minutos_plan']);
        $this->assertCount(3, $after['preguntas']);
        $this->assertSame('FIJADA', $e->estado_traza);
        $q = $f['questions'][0];
        $alt = $q->alternativas()->where('es_correcta_alt', true)->first();
        $service = app(EvaluacionAplicadaService::class);
        $service->guardarBorrador($e, $f['post'], ['id_preg' => $q->id_preg, 'id_alt' => $alt->id_alt, 'version' => 0]);
        $closed = $service->enviar($e, $f['post'], new EnviarEvaluacionData([], null));
        $this->assertSame('9.80', $closed->puntaje_maximo_eval_apl);
        $this->assertSame('0.10', $closed->puntaje_total_eval_apl);
    }

    public function test_t10_server_expiry_omissions_recovery_and_single_close(): void
    {
        [$f,$e] = $this->fixed();
        $s = app(EvaluacionAplicadaService::class);
        $q = $f['questions'][1];
        $alt = $q->alternativas()->where('es_correcta_alt', true)->sole();
        $saved = $s->guardarBorrador($e, $f['post'], ['id_preg' => $q->id_preg, 'id_alt' => $alt->id_alt, 'version' => 0]);
        $retry = $s->guardarBorrador($e, $f['post'], ['id_preg' => $q->id_preg, 'id_alt' => $alt->id_alt, 'version' => 0]);
        $this->assertSame($saved['respuesta'], $retry['respuesta']);
        Carbon::setTestNow($e->vence_at);
        try {
            $s->guardarBorrador($e, $f['post'], ['id_preg' => $q->id_preg, 'id_alt' => $alt->id_alt, 'version' => 1]);
            $this->fail('No admite cambios en el límite.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $closed = $s->cerrarVencida($e, $f['post'], true);
        $again = $s->cerrarVencida($e, $f['post'], true);
        $this->assertEquals($closed->fecha_fin_eval_apl, $again->fecha_fin_eval_apl);
        $this->assertSame('0.20', $closed->puntaje_total_eval_apl);
        $this->assertSame('9.80', $closed->puntaje_maximo_eval_apl);
        $this->assertDatabaseCount('respuestas_evaluacion', 3);
    }

    public function test_t14_two_programs_use_explicit_context_and_no_latest_enrollment(): void
    {
        [$f,$e] = $this->fixed();
        $other = ProgramaAcademico::create(['nombre_prog' => 'Programa B', 'codigo_prog' => 'B', 'estado_prog' => 'activo']);
        $i = InscripcionAcademica::create(['id_post' => $f['post']->id_post, 'id_prog' => $other->id_prog, 'fecha_inscripcion' => today(), 'estado_inscripcion' => 'activo']);
        $m = MatriculaAcademica::create(['id_insc' => $i->id_insc, 'id_post' => $f['post']->id_post, 'id_prog' => $other->id_prog, 'fecha_matricula_mat' => today(), 'monto_matricula_mat' => 100, 'estado_matricula_mat' => 'activa']);
        app(HabilitacionAcademicaRepository::class)->syncForMatricula($m);
        $s = app(EvaluacionAplicadaService::class);
        $q = $f['questions'][1];
        $a = $q->alternativas()->where('es_correcta_alt', true)->sole();
        $s->guardarBorrador($e, $f['post'], ['id_preg' => $q->id_preg, 'id_alt' => $a->id_alt, 'version' => 0]);
        $s->enviar($e, $f['post'], new EnviarEvaluacionData([], null));
        $b = $s->iniciar($f['post'], $f['plan'], inscripcionId: $i->id_insc);
        $s->guardarBorrador($b, $f['post'], ['id_preg' => $q->id_preg, 'id_alt' => $a->id_alt, 'version' => 0]);
        $s->enviar($b, $f['post'], new EnviarEvaluacionData([], null));
        $r = app(ResultadoAcademicoRepository::class)->contextualizados($f['post']->id_post);
        $this->assertSame(2, $r['elegibles']);
        $this->assertCount(2, $r['grupos']);
        $this->assertSame([$f['program']->id_prog, $other->id_prog], $r['grupos']->pluck('id_prog')->all());
        $this->assertSame($f['i']->id_insc, $e->id_insc_fijada);
        $this->assertSame($i->id_insc, $b->id_insc_fijada);
        $this->assertSame($f['materia']->id_mat, $r['grupos'][0]['taxonomia'][0]['id_mat_asignada']);
    }

    public function test_t15_legacy_note_is_preserved_and_excluded_not_zero(): void
    {
        $f = FijacionIntentoContractTest::fixture();
        $e = EvaluacionAplicada::create(['id_post' => $f['post']->id_post, 'id_plantilla' => $f['plan']->id_plan, 'estado_eval_apl' => 'finalizada',
            'puntaje_total_eval_apl' => 73, 'puntaje_maximo_eval_apl' => 100, 'porcentaje_eval_apl' => 73]);
        $before = $e->fresh()->getAttributes();
        $r = app(ResultadoAcademicoRepository::class)->contextualizados($f['post']->id_post);
        $this->assertSame(1, $r['candidatos']);
        $this->assertSame(0, $r['elegibles']);
        $this->assertSame(1, $r['excluidos']['CONTEXTO_NO_VERIFICABLE']);
        $this->assertEquals($before, $e->fresh()->getAttributes());
        $this->assertSame('CONTEXTO_NO_VERIFICABLE', app(EvaluacionAplicadaRepository::class)->result($e)['contexto_academico']['estado']);
        $this->assertDatabaseCount('rendimientos_postulante', 0);
    }

    public function test_t11_rollback_and_ack_retry_recover_same_fixed_attempt(): void
    {
        FijacionIntentoContractTest::epoch();
        $f = FijacionIntentoContractTest::fixture();
        $s = app(EvaluacionAplicadaService::class);
        try {
            DB::transaction(function () use ($s, $f) {
                $s->iniciar($f['post'], $f['plan'], inscripcionId: $f['i']->id_insc);
                throw new \RuntimeException('Interrupción controlada.');
            });
        } catch (\RuntimeException) {
        }
        $this->assertDatabaseCount('evaluaciones_aplicadas', 0);
        $this->assertDatabaseCount('evaluacion_preguntas_asignadas', 0);
        $e = $s->iniciar($f['post'], $f['plan'], inscripcionId: $f['i']->id_insc);
        $retry = $s->iniciar($f['post'], $f['plan'], inscripcionId: $f['i']->id_insc);
        $this->assertSame($e->id_eval_apl, $retry->id_eval_apl);
        $this->assertDatabaseCount('evaluaciones_aplicadas', 1);
    }

    public function test_t16_foreign_student_cannot_save_fixed_attempt(): void
    {
        [$f,$e] = $this->fixed();
        $other = Postulante::factory()->create();
        $this->expectException(ValidationException::class);
        app(EvaluacionAplicadaService::class)->guardarBorrador($e, $other, ['id_preg' => $f['questions'][0]->id_preg, 'id_alt' => $f['questions'][0]->alternativas()->first()->id_alt, 'version' => 0]);
    }

    public function test_t16_http_ownership_and_d06_veto_are_preserved(): void
    {
        $this->withoutVite();
        $this->seed(RolesAndUsersSeeder::class);
        [$f,$e] = $this->fixed();
        $student = User::role('Estudiante')->firstOrFail();
        $f['post']->user()->associate($student)->save();
        $q = $f['questions'][0];
        $selection = ['id_preg' => $q->id_preg, 'id_alt' => $q->alternativas()->first()->id_alt, 'version' => 0];
        $this->actingAs($student)->patchJson(route('estudiante.evaluaciones.borrador', $e->id_eval_apl), $selection)->assertOk();
        $f['hab']->update(['procedencia_control_hab' => null, 'habilitado_evaluaciones_hab' => false]);
        $this->actingAs($student)->patchJson(route('estudiante.evaluaciones.borrador', $e->id_eval_apl), [...$selection, 'version' => 1])->assertUnprocessable();
        $other = User::factory()->create();
        $other->assignRole('Estudiante');
        Postulante::factory()->withUser($other)->create();
        $this->actingAs($other)->patchJson(route('estudiante.evaluaciones.borrador',$e->id_eval_apl),$selection)->assertNotFound();
    }
}
