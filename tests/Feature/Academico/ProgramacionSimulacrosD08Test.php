<?php

namespace Tests\Feature\Academico;

use App\Domains\Academico\DTOs\SimulacroProgramadoData;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Models\ProgramacionSimulacro;
use App\Domains\Academico\Models\SimulacroProgramado;
use App\Domains\Academico\Services\AcademicoService;
use App\Domains\Academico\Services\ContextoAcademicoService;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Models\User;
use App\Support\Validation\AcademicDatePolicy;
use Database\Seeders\RolesAndUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProgramacionSimulacrosD08Test extends TestCase
{
    use RefreshDatabase { refreshDatabase as private refreshMemory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->refreshMemory();
    }

    private User $admin;

    private User $super;

    private ProgramaAcademico $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-15T14:00:00Z'));
        $this->seed(RolesAndUsersSeeder::class);
        $this->admin = User::role('Administrador')->firstOrFail();
        $this->super = User::role('Super Administrador')->firstOrFail();
        $this->program = ProgramaAcademico::create(['nombre_prog' => 'Programa ficticio D08', 'codigo_prog' => 'D08', 'estado_prog' => 'activo']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function payload(array $changes = []): array
    {
        return [...['id_prog' => $this->program->id_prog, 'id_grupo' => null, 'id_plantilla' => null, 'titulo_sim' => 'Simulacro ficticio D08', 'fecha_sim' => '2026-12-16', 'hora_inicio_sim' => '11:00', 'hora_fin_sim' => '12:00', 'estado_sim' => 'programado', 'motivo_programacion' => 'Programación ficticia auditada', 'excepcion_hoy' => false], ...$changes];
    }

    private function save(array $changes = [], ?SimulacroProgramado $sim = null, ?User $actor = null): SimulacroProgramado
    {
        return app(AcademicoService::class)->saveSimulacro(SimulacroProgramadoData::fromArray($this->payload($changes)), $sim, $actor ?? $this->admin);
    }

    public function test_ordinary_tomorrow_and_future_are_persisted_with_audit(): void
    {
        foreach (['2026-12-16', '2026-12-20'] as $date) {
            $s = $this->save(['fecha_sim' => $date]);
            $a = $s->programaciones()->firstOrFail();
            $this->assertSame('creacion', $a->operacion);
            $this->assertSame($this->admin->id, $a->actor_user_id);
            $this->assertSame('Programación ficticia auditada', $a->motivo);
            $this->assertFalse($a->excepcion_hoy);
            $this->assertTrue($a->registrada_en_utc->equalTo(now()));
        }
    }

    public function test_super_explicit_today_exception_is_required_and_audited(): void
    {
        $this->actingAs($this->super)->postJson(route('admin.institucional.simulacros.store'), $this->payload(['fecha_sim' => '2026-12-15']))->assertUnprocessable();
        $s = $this->save(['fecha_sim' => '2026-12-15', 'excepcion_hoy' => true], null, $this->super);
        $this->assertTrue($s->programaciones()->sole()->excepcion_hoy);
        $this->assertSame($this->super->id, $s->programaciones()->sole()->actor_user_id);
    }

    public function test_today_exception_without_authority_permission_or_motive_is_rejected(): void
    {
        $d = $this->payload(['fecha_sim' => '2026-12-15', 'excepcion_hoy' => true]);
        $this->actingAs($this->admin)->postJson(route('admin.institucional.simulacros.store'), $d)->assertUnprocessable();
        $this->actingAs($this->super)->postJson(route('admin.institucional.simulacros.store'), [...$d, 'motivo_programacion' => ' '])->assertUnprocessable();
        $student = User::role('Estudiante')->firstOrFail();
        $this->actingAs($student)->postJson(route('admin.institucional.simulacros.store'), $d)->assertForbidden();
        $this->assertDatabaseCount('programaciones_simulacro', 0);
        $this->assertDatabaseCount('simulacros_programados', 0);
    }

    public function test_past_equal_start_and_invalid_end_never_write(): void
    {
        foreach ([['fecha_sim' => '2026-12-14'], ['hora_inicio_sim' => '10:00'], ['hora_inicio_sim' => '09:59'], ['hora_fin_sim' => '11:00'], ['hora_fin_sim' => '10:59']] as $bad) {
            $this->actingAs($this->super)->postJson(route('admin.institucional.simulacros.store'), $this->payload(['fecha_sim' => '2026-12-15', 'excepcion_hoy' => true, ...$bad]))->assertUnprocessable();
        }
        $this->assertDatabaseCount('simulacros_programados', 0);
    }

    public function test_direct_service_call_cannot_bypass_today_authority(): void
    {
        $this->expectException(HttpException::class);
        $this->save(['fecha_sim' => '2026-12-15', 'excepcion_hoy' => true]);
    }

    public function test_bolivian_midnight_boundaries_and_exclusive_end(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15T03:57:30Z'));
        $this->assertSame('2026-12-14', AcademicDatePolicy::todayString());
        $this->save(['fecha_sim' => '2026-12-15']);
        $this->save(['fecha_sim' => '2026-12-14', 'hora_inicio_sim' => '23:58', 'hora_fin_sim' => '23:59', 'excepcion_hoy' => true], null, $this->super);
        Carbon::setTestNow(Carbon::parse('2026-12-15T04:00:00Z'));
        $this->assertSame('2026-12-15', AcademicDatePolicy::todayString());
        $this->assertTrue(AcademicDatePolicy::withinSimulationWindow('2026-12-15', '00:00', '00:01'));
        Carbon::setTestNow(Carbon::parse('2026-12-15T04:01:00Z'));
        $this->assertFalse(AcademicDatePolicy::withinSimulationWindow('2026-12-15', '00:00', '00:01'));
    }

    public function test_future_reprogramming_preserves_both_audit_snapshots(): void
    {
        $s = $this->save();
        $this->save(['fecha_sim' => '2026-12-18', 'motivo_programacion' => 'Reprogramación ficticia'], $s);
        $a = $s->programaciones()->firstOrFail();
        $this->assertSame('reprogramacion', $a->operacion);
        $this->assertStringStartsWith('2026-12-16', $a->antes['fecha_sim']);
        $this->assertStringStartsWith('2026-12-18', $a->despues['fecha_sim']);
        $this->assertDatabaseCount('programaciones_simulacro', 2);
    }

    public function test_same_payload_does_not_duplicate_audit(): void
    {
        $s = $this->save();
        $this->save([], $s);
        $this->assertDatabaseCount('programaciones_simulacro', 1);
    }

    private function attempt(SimulacroProgramado $sim, string $state): EvaluacionAplicada
    {
        $p = Postulante::factory()->create();
        $template = PlantillaEvaluacion::create(['nombre_plan' => 'Plantilla de fixture histórico', 'duracion_minutos_plan' => 75]);

        return EvaluacionAplicada::create(['id_post' => $p->id_post, 'id_plantilla' => $template->id_plan, 'id_sim' => $sim->id_sim, 'estado_eval_apl' => $state]);
    }

    public function test_existing_attempt_even_soft_deleted_protects_window_and_context(): void
    {
        $s = $this->save();
        $attempt = $this->attempt($s, 'finalizada');
        $attempt->delete(); // Solo fixture aislado en memoria; no eliminación física.
        $before = $s->fresh()->getAttributes();
        try {
            $this->save(['fecha_sim' => '2026-12-17'], $s);
            $this->fail('No reprogramar con intento histórico.');
        } catch (ValidationException) {
            $this->assertSame($before, $s->fresh()->getAttributes());
            $this->assertDatabaseCount('programaciones_simulacro', 1);
        }
    }

    public function test_active_attempt_rejects_state_change_but_keeps_descriptive_edit(): void
    {
        $s = $this->save();
        $this->attempt($s, 'en_progreso');
        $this->actingAs($this->admin)->putJson(route('admin.institucional.simulacros.update', $s), $this->payload(['estado_sim' => 'cerrado']))->assertUnprocessable();
        $this->save(['titulo_sim' => 'Título descriptivo legítimo'], $s);
        $this->assertSame('Título descriptivo legítimo', $s->fresh()->titulo_sim);
        $this->assertSame('en_progreso', EvaluacionAplicada::sole()->estado_eval_apl);
    }

    public function test_historical_description_keeps_original_temporal_seconds(): void
    {
        $s = SimulacroProgramado::create([...$this->payload(), 'fecha_sim' => '2026-12-14', 'hora_inicio_sim' => '09:00:17', 'hora_fin_sim' => '11:00:49', 'estado_sim' => 'cerrado']);
        $this->save(['fecha_sim' => '2026-12-14', 'hora_inicio_sim' => '09:00', 'hora_fin_sim' => '11:00', 'estado_sim' => 'cerrado', 'titulo_sim' => 'Descripción corregida'], $s);
        $this->assertSame('09:00:17', $s->fresh()->hora_inicio_sim);
        $this->assertSame('11:00:49', $s->fresh()->hora_fin_sim);
        $this->assertSame('edicion_descriptiva', $s->programaciones()->sole()->operacion);
        $this->actingAs($this->admin)->putJson(route('admin.institucional.simulacros.update', $s), $this->payload())->assertUnprocessable();
    }

    public function test_time_is_revalidated_after_context_validation_before_write(): void
    {
        $program = $this->program;
        $context = \Mockery::mock(ContextoAcademicoService::class)->makePartial();
        $context->shouldReceive('programaOperativo')->once()->andReturnUsing(function () use ($program) {
            Carbon::setTestNow(Carbon::parse('2026-12-15T15:00:00Z'));

            return $program;
        });
        $this->app->instance(ContextoAcademicoService::class, $context);
        try {
            $this->save(['fecha_sim' => '2026-12-15', 'excepcion_hoy' => true], null, $this->super);
            $this->fail('No escribir cuando el inicio ya llegó durante la validación.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('simulacros_programados', 0);
            $this->assertDatabaseCount('programaciones_simulacro', 0);
        }
    }

    public function test_audit_failure_rolls_back_simulation_and_cannot_forge_actor(): void
    {
        $this->actingAs($this->super)->postJson(route('admin.institucional.simulacros.store'), $this->payload(['actor_id' => $this->admin->id]))->assertUnprocessable();
        ProgramacionSimulacro::creating(fn () => throw new \RuntimeException('Fallo de auditoría simulado solo en SQLite.'));
        try {
            $this->save();
            $this->fail('No persistir sin auditoría.');
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('simulacros_programados', 0);
            $this->assertDatabaseCount('programaciones_simulacro', 0);
        } finally {
            ProgramacionSimulacro::flushEventListeners();
        }
    }
}
