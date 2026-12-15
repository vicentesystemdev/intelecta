<?php

namespace Tests\Feature\Academico;

use App\Domains\Academico\DTOs\CuotaAcademicaData;
use App\Domains\Academico\DTOs\DecisionHabilitacionData;
use App\Domains\Academico\Models\CuotaAcademica;
use App\Domains\Academico\Models\DecisionHabilitacion;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Repositories\HabilitacionAcademicaRepository;
use App\Domains\Academico\Services\HabilitacionAcademicaService;
use App\Domains\Academico\Services\HabilitacionEfectivaService;
use App\Domains\Academico\Services\MatriculaCuotaService;
use App\Domains\Postulantes\Models\Postulante;
use App\Models\User;
use Database\Seeders\RolesAndUsersSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class HabilitacionPrecedenciasD06Test extends TestCase
{
    use RefreshDatabase { refreshDatabase as private refreshMemory; }

    public static function guardMemory(): void
    {
        if (realpath(base_path()) !== realpath(dirname(__DIR__, 3)) || ! app()->environment('testing')
            || config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))) {
            throw new \RuntimeException('INC-01A: solo SQLite :memory: antes de RefreshDatabase.');
        }
        $pdo = DB::connection()->getPdo();
        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new \RuntimeException('Driver incorrecto.');
        }
        foreach ($pdo->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC) as $db) {
            if ($db['file'] !== '') {
                throw new \RuntimeException('No se permiten bases de archivo.');
            }
        }
    }

    public function refreshDatabase(): void
    {
        self::guardMemory();
        $this->refreshMemory();
    }

    private User $admin;

    private User $super;

    private HabilitacionEfectivaService $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-15T14:00:00+00:00'));
        $this->seed(RolesAndUsersSeeder::class);
        $this->admin = User::role('Administrador')->firstOrFail();
        $this->super = User::role('Super Administrador')->firstOrFail();
        $this->resolver = app(HabilitacionEfectivaService::class);
    }

    private function habilitacion(string $estado = 'activa'): HabilitacionAcademica
    {
        $p = Postulante::factory()->create(['estado_post' => 'activo']);
        $program = ProgramaAcademico::create(['nombre_prog' => 'Programa de prueba', 'codigo_prog' => 'P-'.Str::random(8), 'estado_prog' => 'activo']);
        $i = InscripcionAcademica::create(['id_post' => $p->id_post, 'id_prog' => $program->id_prog, 'fecha_inscripcion' => today(), 'estado_inscripcion' => 'activo']);
        $m = MatriculaAcademica::create(['id_insc' => $i->id_insc, 'id_post' => $p->id_post, 'id_prog' => $program->id_prog, 'fecha_matricula_mat' => today(), 'monto_matricula_mat' => 100, 'estado_matricula_mat' => $estado]);

        return app(HabilitacionAcademicaRepository::class)->syncForMatricula($m);
    }

    private function cuota(HabilitacionAcademica $h, string $state): CuotaAcademica
    {
        return app(MatriculaCuotaService::class)->saveCuota(CuotaAcademicaData::fromArray(['id_mat' => $h->id_mat, 'nro_cuota' => 1, 'monto_cuota' => 100, 'estado_cuota' => $state]));
    }

    private function payload(string $op = 'restriccion', string $activity = 'evaluaciones'): array
    {
        return ['operacion' => $op, 'actividad' => $activity, 'operacion_uuid' => (string) Str::uuid(), 'motivo' => 'Motivo ficticio verificable',
            'vigente_desde_utc' => now()->addSecond()->toIso8601String(), 'vigente_hasta_utc' => $op === 'excepcion' ? now()->addHour()->toIso8601String() : null,
            ...($op === 'excepcion' ? ['causa_codigo' => 'CUOTA_VENCIDA'] : [])];
    }

    private function issue(HabilitacionAcademica $h, array $d, ?User $actor = null): HabilitacionAcademica
    {
        return app(HabilitacionAcademicaService::class)->decidir($h, DecisionHabilitacionData::fromArray($d), $actor ?? $this->admin);
    }

    private function effective(HabilitacionAcademica $h): array
    {
        return $this->resolver->resolver($h->fresh())['efectivo'];
    }

    public function test_ac01_payment_restores_automatic_without_manual_veto(): void
    {
        $h = $this->habilitacion();
        $q = $this->cuota($h, 'vencida');
        $this->assertFalse($this->effective($h)['evaluaciones']);
        app(MatriculaCuotaService::class)->saveCuota(CuotaAcademicaData::fromArray(['id_mat' => $h->id_mat, 'nro_cuota' => 1, 'monto_cuota' => 100, 'estado_cuota' => 'pagada']), $q);
        $this->assertSame(['evaluaciones' => true, 'simulacros' => true, 'reportes' => true], $this->effective($h));
    }

    public function test_ac02_manual_restriction_survives_payment_and_benefits(): void
    {
        $h = $this->habilitacion();
        $q = $this->cuota($h, 'vencida');
        $d = $this->payload();
        $this->issue($h, $d);
        $this->travel(2)->seconds();
        $before = DecisionHabilitacion::first()->getAttributes();
        app(MatriculaCuotaService::class)->saveCuota(CuotaAcademicaData::fromArray(['id_mat' => $h->id_mat, 'monto_cuota' => 100, 'estado_cuota' => 'pagada']), $q);
        foreach (['becada', 'exenta'] as $benefit) {
            $h->matricula->update(['estado_matricula_mat' => $benefit]);
            app(HabilitacionAcademicaRepository::class)->syncForMatricula($h->matricula);
            $this->assertFalse($this->effective($h)['evaluaciones']);
            $this->assertTrue($this->effective($h)['simulacros']);
        }
        $this->assertSame($before, DecisionHabilitacion::first()->getAttributes());
    }

    public function test_ac03_inactive_matricula_cannot_be_excepted(): void
    {
        $h = $this->habilitacion('inactiva');
        $this->cuota($h, 'vencida');
        try {
            $this->issue($h, $this->payload('excepcion'), $this->super);
            $this->fail('No debe exceptuarse');
        } catch (ValidationException) {
            $this->assertDatabaseCount('decisiones_habilitacion', 0);
        }
        $this->assertFalse($this->effective($h)['simulacros']);
    }

    public function test_ac04_pending_or_observed_is_preventive_not_a_new_veto(): void
    {
        $h = $this->habilitacion('observada');
        $this->cuota($h, 'pendiente');
        $r = $this->resolver->resolver($h->fresh());
        $this->assertSame('observado', $r['automatico']['estado']);
        $this->assertNotContains(false, $r['efectivo']);
    }

    public function test_ac05_benefits_keep_their_priority_over_overdue(): void
    {
        foreach (['becada', 'exenta'] as $b) {
            $h = $this->habilitacion($b);
            $this->cuota($h, 'vencida');
            $this->assertTrue($this->effective($h)['evaluaciones']);
        }
    }

    public function test_ac06_exception_is_only_for_its_activity_and_actual_cause(): void
    {
        $h = $this->habilitacion();
        $this->cuota($h, 'vencida');
        $this->issue($h, $this->payload('excepcion'), $this->super);
        $this->travel(2)->seconds();
        $this->assertSame(['evaluaciones' => true, 'simulacros' => false, 'reportes' => true], $this->effective($h));
        $this->expectException(ValidationException::class);
        $this->issue($h, $this->payload('excepcion', 'reportes'), $this->super);
    }

    public function test_ac07_ac13_exact_expiry_and_revocation_are_idempotent(): void
    {
        $h = $this->habilitacion();
        $this->cuota($h, 'vencida');
        $d = $this->payload('excepcion');
        $this->issue($h, $d, $this->super);
        $this->travel(2)->seconds();
        $this->assertTrue($this->effective($h)['evaluaciones']);
        Carbon::setTestNow(Carbon::parse($d['vigente_hasta_utc']));
        $this->assertFalse($this->effective($h)['evaluaciones']);
        $e = DecisionHabilitacion::first();
        $revoke = ['operacion' => 'revocar', 'operacion_uuid' => $e->operacion_uuid, 'decision_id' => $e->id_dec_hab, 'motivo' => 'Revocación autorizada'];
        $this->issue($h, $revoke, $this->super);
        $saved = $e->fresh()->getAttributes();
        $this->issue($h, $revoke, $this->super);
        $this->assertSame($saved, $e->fresh()->getAttributes());
        $this->assertDatabaseCount('decisiones_habilitacion', 1);
    }

    public function test_ac08_multiple_manual_restrictions_prevail_over_exception(): void
    {
        $h = $this->habilitacion();
        $this->cuota($h, 'vencida');
        $this->issue($h, $this->payload());
        $this->issue($h, $this->payload());
        $this->issue($h, $this->payload('excepcion'), $this->super);
        $this->travel(2)->seconds();
        $e = DecisionHabilitacion::where('tipo_decision', 'restriccion')->first();
        $this->issue($h, ['operacion' => 'revocar', 'operacion_uuid' => $e->operacion_uuid, 'decision_id' => $e->id_dec_hab, 'motivo' => 'Revocar solo una']);
        $this->assertFalse($this->effective($h)['evaluaciones']);
        $this->assertSame(1, DecisionHabilitacion::where('tipo_decision', 'restriccion')->whereNull('revocada_en_utc')->count());
    }

    public function test_ac09_pt04_ambiguous_context_or_inactive_enrollment_is_denied(): void
    {
        $h = $this->habilitacion();
        $other = $this->habilitacion();
        $other->inscripcion->update(['id_post' => $h->id_post]);
        $this->assertNull($this->resolver->contextual($h->postulante));
        $h->inscripcion->update(['estado_inscripcion' => 'inactivo']);
        $this->assertFalse($this->effective($h)['reportes']);
        $other->inscripcion->update(['id_post' => $other->id_post]);
        $this->assertNull($this->resolver->contextual($h->postulante));
    }

    public function test_ac10_authority_actor_spoofing_and_legacy_form_are_rejected(): void
    {
        $h = $this->habilitacion();
        $this->cuota($h, 'vencida');
        $this->actingAs($this->admin)->postJson(route('admin.institucional.habilitacion.decisiones', $h), $this->payload('excepcion'))->assertForbidden();
        $this->postJson(route('admin.institucional.habilitacion.decisiones', $h), [...$this->payload(), 'emitida_por_user_id' => $this->super->id])->assertUnprocessable();
        $this->patchJson(route('admin.institucional.habilitacion.update', $h), ['estado_hab' => 'habilitado', 'habilitado_evaluaciones_hab' => true])->assertUnprocessable();
        $this->assertDatabaseCount('decisiones_habilitacion', 0);
    }

    public function test_ac11_pt01_unknown_history_is_never_overwritten_by_sync(): void
    {
        $h = $this->habilitacion();
        $h->update(['procedencia_control_hab' => null, 'habilitado_evaluaciones_hab' => false, 'motivo_hab' => 'Origen desconocido', 'estado_hab' => 'restringido']);
        $before = $h->fresh()->getAttributes();
        $this->cuota($h, 'pagada');
        $this->assertSame($before, $h->fresh()->getAttributes());
        $this->assertFalse($this->effective($h)['evaluaciones']);
        $h->update(['habilitado_evaluaciones_hab' => true]);
        $q = $h->matricula->cuotas->first();
        $q->update(['estado_cuota' => 'vencida']);
        $this->assertFalse($this->effective($h)['evaluaciones']);
    }

    public function test_ac12_explicit_individual_conciliation_records_three_prior_values(): void
    {
        $h = $this->habilitacion();
        $h->update(['procedencia_control_hab' => null, 'habilitado_evaluaciones_hab' => false]);
        $d = ['operacion' => 'conciliar', 'operacion_uuid' => (string) Str::uuid(), 'motivo' => 'Revisión individual documentada', 'conciliacion' => ['evaluaciones' => true, 'simulacros' => false, 'reportes' => true]];
        $this->issue($h, $d, $this->super);
        $this->issue($h, $d, $this->super);
        $this->assertDatabaseCount('decisiones_habilitacion', 3);
        $this->assertSame('inc01a', $h->fresh()->procedencia_control_hab);
        $this->assertFalse(DecisionHabilitacion::where('actividad', 'evaluaciones')->first()->legacy_valor_previo);
        $this->assertSame(['evaluaciones' => true, 'simulacros' => false, 'reportes' => true], $this->effective($h));
    }

    public function test_ac13_same_uuid_with_changed_payload_is_not_another_decision(): void
    {
        $h = $this->habilitacion();
        $d = $this->payload();
        $this->issue($h, $d);
        $this->travel(2)->seconds();
        $this->issue($h, $d);
        $this->assertDatabaseCount('decisiones_habilitacion', 1);
        try {
            $this->issue($h, [...$d, 'motivo' => 'Contenido distinto']);
            $this->fail('UUID reutilizado');
        } catch (ValidationException) {
            $this->assertDatabaseCount('decisiones_habilitacion', 1);
        }
        $this->assertSame($this->admin->id, DecisionHabilitacion::first()->emitida_por_user_id);
    }

    public function test_ac14_missing_or_ambiguous_habilitation_is_never_reported_enabled(): void
    {
        $h = $this->habilitacion();
        $this->issue($h, $this->payload('restriccion', 'reportes'));
        $this->travel(2)->seconds();
        $view = $this->resolver->presentar($h->fresh());
        $this->assertTrue($view->habilitado_evaluaciones_hab);
        $this->assertFalse($view->habilitado_reportes_hab);
        $this->assertSame(['evaluaciones' => false, 'simulacros' => false, 'reportes' => false], $this->resolver->resolver(null)['efectivo']);
    }

    public function test_database_fk_and_check_constraints_reject_partial_invalid_decisions(): void
    {
        $h = $this->habilitacion();
        $this->issue($h, $this->payload());
        $row = DecisionHabilitacion::first()->getAttributes();
        unset($row['id_dec_hab']);
        foreach ([['actividad' => 'ajena'], ['id_hab' => 999999], ['emitida_por_user_id' => 999999], ['vigente_hasta_utc' => '2020-01-01'], ['motivo' => ' '], ['revocada_en_utc' => now()->toDateTimeString(), 'revocada_por_user_id' => $this->super->id, 'motivo_revocacion' => null]] as $bad) {
            try {
                DB::transaction(fn () => DB::table('decisiones_habilitacion')->insert([...$row, ...$bad, 'operacion_uuid' => (string) Str::uuid()]));
                $this->fail('Se aceptó fila inválida');
            } catch (QueryException) {
                $this->assertDatabaseCount('decisiones_habilitacion', 1);
            }
        }
    }

    public function test_authorities_foreign_revocation_and_no_duplicate_audit_on_replay(): void
    {
        $h = $this->habilitacion();
        $d = $this->payload();
        $this->actingAs($this->admin)->postJson(route('admin.institucional.habilitacion.decisiones', $h), $d)->assertRedirect();
        $this->postJson(route('admin.institucional.habilitacion.decisiones', $h), $d)->assertRedirect();
        $this->assertSame(1, DB::table('bitacora_sistema')->where('accion', 'actualizar_habilitacion')->count());
        $other = User::factory()->create()->assignRole('Administrador');
        $e = DecisionHabilitacion::sole();
        $r = ['operacion' => 'revocar', 'operacion_uuid' => $e->operacion_uuid, 'decision_id' => $e->id_dec_hab, 'motivo' => 'Revocación revisada'];
        $this->actingAs($other)->postJson(route('admin.institucional.habilitacion.decisiones', $h), $r)->assertForbidden();
        $this->assertNull($e->fresh()->revocada_en_utc);
        $this->actingAs($this->super)->postJson(route('admin.institucional.habilitacion.decisiones', $h), $r)->assertRedirect();
        $this->postJson(route('admin.institucional.habilitacion.decisiones', $h), $r)->assertRedirect();
        $this->assertSame(2, DB::table('bitacora_sistema')->where('accion', 'actualizar_habilitacion')->count());
    }

    public function test_utc_instants_are_preserved_when_request_uses_bolivian_offset(): void
    {
        $h = $this->habilitacion();
        $this->cuota($h, 'vencida');
        $d = $this->payload('excepcion');
        $d['vigente_desde_utc'] = Carbon::parse($d['vigente_desde_utc'])->setTimezone('America/La_Paz')->toIso8601String();
        $d['vigente_hasta_utc'] = Carbon::parse($d['vigente_hasta_utc'])->setTimezone('America/La_Paz')->toIso8601String();
        $this->issue($h, $d, $this->super);
        $saved = DecisionHabilitacion::sole();
        $this->assertSame(Carbon::parse($d['vigente_desde_utc'])->getTimestamp(), $saved->vigente_desde_utc->getTimestamp());
        Carbon::setTestNow(Carbon::parse($d['vigente_hasta_utc']));
        $this->assertFalse($this->effective($h)['evaluaciones']);
    }

    public function test_retroactive_exception_or_wrong_context_never_leaves_partial_rows(): void
    {
        $h = $this->habilitacion();
        $this->cuota($h, 'vencida');
        $d = $this->payload('excepcion');
        $this->actingAs($this->super)->postJson(route('admin.institucional.habilitacion.decisiones', $h), [...$d, 'vigente_desde_utc' => now()->subSecond()->toIso8601String()])->assertUnprocessable();
        $h->inscripcion->update(['estado_inscripcion' => 'inactivo']);
        $this->postJson(route('admin.institucional.habilitacion.decisiones', $h), $d)->assertUnprocessable();
        $this->assertDatabaseCount('decisiones_habilitacion', 0);
    }
}
