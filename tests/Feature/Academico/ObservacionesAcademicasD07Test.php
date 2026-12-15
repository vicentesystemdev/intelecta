<?php

namespace Tests\Feature\Academico;

use App\Domains\Academico\DTOs\CuotaAcademicaData;
use App\Domains\Academico\DTOs\DecisionHabilitacionData;
use App\Domains\Academico\Models\DecisionHabilitacion;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Repositories\HabilitacionAcademicaRepository;
use App\Domains\Academico\Services\HabilitacionAcademicaService;
use App\Domains\Academico\Services\HabilitacionEfectivaService;
use App\Domains\Academico\Services\MatriculaCuotaService;
use App\Domains\Academico\Services\ObservacionAcademicaService;
use App\Domains\Postulantes\Models\Postulante;
use App\Models\User;
use Database\Seeders\RolesAndUsersSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ObservacionesAcademicasD07Test extends TestCase
{
    use RefreshDatabase { refreshDatabase as private refreshMemory; }

    public function refreshDatabase(): void
    {
        if (realpath(base_path()) !== realpath(dirname(__DIR__, 3)) || ! app()->environment('testing')
            || config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))) {
            throw new \RuntimeException('INC-01B: exclusivamente SQLite :memory: antes de RefreshDatabase.');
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
        $this->refreshMemory();
    }

    private User $admin;

    private User $super;

    private ObservacionAcademicaService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-15T15:00:00Z'));
        $this->seed(RolesAndUsersSeeder::class);
        $this->admin = User::role('Administrador')->firstOrFail();
        $this->super = User::role('Super Administrador')->firstOrFail();
        $this->service = app(ObservacionAcademicaService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hab(?User $user = null): HabilitacionAcademica
    {
        $p = Postulante::factory()->create(['estado_post' => 'activo', 'user_id' => $user?->id]);
        $program = ProgramaAcademico::create(['nombre_prog' => 'Programa ficticio D07', 'codigo_prog' => 'D07-'.Str::random(8), 'estado_prog' => 'activo']);
        $i = InscripcionAcademica::create(['id_post' => $p->id_post, 'id_prog' => $program->id_prog, 'fecha_inscripcion' => today(), 'estado_inscripcion' => 'activo']);
        $m = MatriculaAcademica::create(['id_insc' => $i->id_insc, 'id_post' => $p->id_post, 'id_prog' => $program->id_prog, 'fecha_matricula_mat' => today(), 'monto_matricula_mat' => 100, 'estado_matricula_mat' => 'activa']);

        return app(HabilitacionAcademicaRepository::class)->syncForMatricula($m);
    }

    private function data(string $gravedad = 'informativa'): array
    {
        return ['operacion_uuid' => (string) Str::uuid(), 'causa' => 'Atención académica', 'gravedad' => $gravedad, 'motivo' => 'Detalle privado no publicable', 'mensaje_estudiante' => 'Revise su atención académica.'];
    }

    private function restrict(HabilitacionAcademica $h, ?User $actor = null): DecisionHabilitacion
    {
        $d = ['operacion' => 'restriccion', 'operacion_uuid' => (string) Str::uuid(), 'actividad' => 'evaluaciones', 'motivo' => 'Decisión explícita D06 de prueba', 'vigente_desde_utc' => now()->addSecond()->toIso8601String()];
        app(HabilitacionAcademicaService::class)->decidir($h, DecisionHabilitacionData::fromArray($d), $actor ?? $this->admin);
        $this->travel(2)->seconds();

        return DecisionHabilitacion::where('operacion_uuid', $d['operacion_uuid'])->firstOrFail();
    }

    public function test_three_gravities_preserve_cause_author_dates_and_resolution_state(): void
    {
        $h = $this->hab();
        foreach (['informativa', 'preventiva'] as $g) {
            $o = $this->service->crear($h, $this->data($g), $this->admin);
            $this->assertSame($g, $o->gravedad);
            $this->assertSame('abierta', $o->estado);
            $this->assertSame($this->admin->id, $o->emitida_por_user_id);
            $this->assertTrue($o->emitida_en_utc->equalTo(now()));
        }
        $d = $this->restrict($h);
        $o = $this->service->crear($h, [...$this->data('restrictiva'), 'decision_restriccion_id' => $d->id_dec_hab], $this->admin);
        $this->assertSame($d->id_dec_hab, $o->decision_restriccion_id);
        $this->assertSame('Atención académica', $o->causa);
        $this->assertDatabaseCount('observaciones_academicas', 3);
    }

    public function test_informative_and_preventive_never_create_sanctions_or_modify_existing_state(): void
    {
        $h = $this->hab();
        $prior = $h->getAttributes();
        foreach (['informativa', 'preventiva'] as $g) {
            $this->service->crear($h, $this->data($g), $this->admin);
        }
        $this->assertSame($prior, $h->fresh()->getAttributes());
        $this->assertDatabaseCount('decisiones_habilitacion', 0);
        $this->assertNotContains(false, app(HabilitacionEfectivaService::class)->resolver($h)['efectivo']);
    }

    public function test_restrictive_without_explicit_d06_decision_is_rejected(): void
    {
        $h = $this->hab();
        $this->actingAs($this->admin)->postJson(route('admin.institucional.observaciones.store', $h), $this->data('restrictiva'))->assertUnprocessable();
        $this->assertDatabaseCount('observaciones_academicas', 0);
        $this->assertDatabaseCount('decisiones_habilitacion', 0);
    }

    public function test_wrong_context_revoked_expired_or_exception_cannot_be_linked(): void
    {
        $h = $this->hab();
        $other = $this->hab();
        $d = $this->restrict($other);
        $url = route('admin.institucional.observaciones.store', $h);
        $this->actingAs($this->admin)->postJson($url, [...$this->data('restrictiva'), 'decision_restriccion_id' => $d->id_dec_hab])->assertUnprocessable();
        $d = $this->restrict($h);
        $d->update(['revocada_en_utc' => now(), 'revocada_por_user_id' => $this->admin->id, 'motivo_revocacion' => 'Prueba']);
        $this->postJson($url, [...$this->data('restrictiva'), 'decision_restriccion_id' => $d->id_dec_hab])->assertUnprocessable();
        $d = $this->restrict($h);
        $d->update(['vigente_hasta_utc' => now()]);
        $this->postJson($url, [...$this->data('restrictiva'), 'decision_restriccion_id' => $d->id_dec_hab])->assertUnprocessable();
        $d->update(['tipo_decision' => 'excepcion', 'causa_codigo' => 'CUOTA_VENCIDA', 'vigente_hasta_utc' => now()->addHour()]);
        $this->postJson($url, [...$this->data('restrictiva'), 'decision_restriccion_id' => $d->id_dec_hab])->assertUnprocessable();
        $this->assertDatabaseCount('observaciones_academicas', 0);
    }

    public function test_resolving_preserves_d06_debt_and_other_activity_restrictions(): void
    {
        $h = $this->hab();
        $q = app(MatriculaCuotaService::class)->saveCuota(CuotaAcademicaData::fromArray(['id_mat' => $h->id_mat, 'nro_cuota' => 1, 'monto_cuota' => 100, 'estado_cuota' => 'vencida']));
        $d = $this->restrict($h);
        $o = $this->service->crear($h, [...$this->data('restrictiva'), 'decision_restriccion_id' => $d->id_dec_hab], $this->admin);
        $decisionBefore = $d->fresh()->getAttributes();
        $quotaBefore = $q->fresh()->getAttributes();
        $this->service->resolver($h, $o, ['motivo_resolucion' => 'Atención terminada sin revocar D06'], $this->admin);
        $this->assertSame($decisionBefore, $d->fresh()->getAttributes());
        $this->assertSame($quotaBefore, $q->fresh()->getAttributes());
        $r = app(HabilitacionEfectivaService::class)->resolver($h->fresh());
        $this->assertFalse($r['efectivo']['evaluaciones']);
        $this->assertFalse($r['efectivo']['simulacros']);
        $this->assertTrue($r['efectivo']['reportes']);
        $this->assertSame('resuelta', $o->fresh()->estado);
        $this->assertSame($this->admin->id, $o->fresh()->resuelta_por_user_id);
    }

    public function test_create_and_resolve_replays_are_idempotent_and_cannot_overwrite_history(): void
    {
        $h = $this->hab();
        $payload = $this->data();
        $o = $this->service->crear($h, $payload, $this->admin);
        $this->assertSame($o->id_obs_acad, $this->service->crear($h, $payload, $this->admin)->id_obs_acad);
        $resolution = ['motivo_resolucion' => 'Resuelto privadamente', 'mensaje_resolucion_estudiante' => 'Atención concluida.'];
        $this->service->resolver($h, $o, $resolution, $this->admin);
        $snapshot = $o->fresh()->getAttributes();
        $this->travel(10)->seconds();
        $this->service->resolver($h, $o, $resolution, $this->admin);
        $this->assertSame($snapshot, $o->fresh()->getAttributes());
        $this->assertSame('resuelta', $this->service->crear($h, $payload, $this->admin)->estado);
        $this->actingAs($this->admin)->postJson(route('admin.institucional.observaciones.store', $h), [...$payload, 'causa' => 'Cambio prohibido'])->assertUnprocessable();
        $this->patchJson(route('admin.institucional.observaciones.resolver', [$h, $o]), ['motivo_resolucion' => 'No sobrescribir'])->assertUnprocessable();
        $this->assertSame($snapshot, $o->fresh()->getAttributes());
        $this->assertDatabaseCount('observaciones_academicas', 1);
    }

    public function test_server_owns_authorship_state_and_timestamps(): void
    {
        $h = $this->hab();
        foreach (['emitida_por_user_id' => $this->super->id, 'id_post' => 100, 'estado' => 'resuelta', 'emitida_en_utc' => '2001-01-01'] as $k => $v) {
            $this->actingAs($this->admin)->postJson(route('admin.institucional.observaciones.store', $h), [...$this->data(), $k => $v])->assertUnprocessable();
        }
        $this->postJson(route('admin.institucional.observaciones.store', $h), [...$this->data(), 'causa' => '   '])->assertUnprocessable();
        $this->assertDatabaseCount('observaciones_academicas', 0);
    }

    public function test_read_write_permissions_and_teacher_scope_are_not_expanded(): void
    {
        $h = $this->hab();
        $teacher = User::role('Docente')->firstOrFail();
        $teacher->givePermissionTo(['habilitacion-academica.ver', 'habilitacion-academica.editar']);
        $this->actingAs($teacher)->get(route('admin.institucional.observaciones.index', $h))->assertForbidden();
        $this->postJson(route('admin.institucional.observaciones.store', $h), $this->data())->assertForbidden();
        $this->admin->roles()->detach();
        $this->admin->unsetRelation('roles');
        $this->actingAs($this->admin)->postJson(route('admin.institucional.observaciones.store', $h), $this->data())->assertForbidden();
        $this->assertDatabaseCount('observaciones_academicas', 0);
    }

    public function test_admin_cannot_link_or_resolve_other_authority_and_super_can(): void
    {
        $h = $this->hab();
        $d = $this->restrict($h, $this->super);
        $payload = [...$this->data('restrictiva'), 'decision_restriccion_id' => $d->id_dec_hab];
        $this->actingAs($this->admin)->postJson(route('admin.institucional.observaciones.store', $h), $payload)->assertForbidden();
        $o = $this->service->crear($h, $payload, $this->super);
        $this->patchJson(route('admin.institucional.observaciones.resolver', [$h, $o]), ['motivo_resolucion' => 'Sin autoridad'])->assertForbidden();
        $this->assertSame('abierta', $o->fresh()->estado);
        $this->service->resolver($h, $o, ['motivo_resolucion' => 'Atención autorizada'], $this->super);
        $this->assertSame('resuelta', $o->fresh()->estado);
    }

    public function test_student_only_receives_own_explicit_public_messages(): void
    {
        $student = User::role('Estudiante')->firstOrFail();
        $h = $this->hab($student);
        $other = $this->hab();
        $public = $this->service->crear($h, $this->data(), $this->admin);
        $this->service->crear($h, [...$this->data('preventiva'), 'mensaje_estudiante' => null], $this->admin);
        $this->service->crear($other, [...$this->data(), 'mensaje_estudiante' => 'Mensaje ajeno'], $this->admin);
        $this->service->resolver($h, $public, ['motivo_resolucion' => 'Privado resolución', 'mensaje_resolucion_estudiante' => 'Finalizado'], $this->admin);
        $this->actingAs($student)->get(route('estudiante.evaluaciones'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('observacionesAcademicas', 1)->where('observacionesAcademicas.0.mensaje_estudiante', 'Revise su atención académica.')
            ->where('observacionesAcademicas.0.estado', 'resuelta')->where('observacionesAcademicas.0.mensaje_resolucion_estudiante', 'Finalizado')
            ->missing('observacionesAcademicas.0.motivo')->missing('observacionesAcademicas.0.causa')
            ->missing('observacionesAcademicas.0.emitida_por_user_id')->missing('observacionesAcademicas.0.motivo_resolucion')
            ->missing('observacionesAcademicas.0.operacion_uuid')->missing('observacionesAcademicas.0.decision_restriccion_id'));
        $this->get(route('admin.institucional.observaciones.index', $other))->assertForbidden();
    }

    public function test_nested_resolution_cannot_change_a_different_inscriptions_observation(): void
    {
        $h = $this->hab();
        $other = $this->hab();
        $o = $this->service->crear($other, $this->data(), $this->admin);
        $this->actingAs($this->admin)->patchJson(route('admin.institucional.observaciones.resolver', [$h, $o]), ['motivo_resolucion' => 'Contexto cruzado'])->assertNotFound();
        $this->assertSame('abierta', $o->fresh()->estado);
    }

    public function test_native_constraints_reject_invalid_or_partial_rows(): void
    {
        $h = $this->hab();
        $o = $this->service->crear($h, $this->data(), $this->admin);
        $row = $o->getAttributes();
        unset($row['id_obs_acad']);
        foreach ([['gravedad' => 'otra'], ['estado' => 'resuelta'], ['id_hab' => 999999], ['emitida_por_user_id' => 999999], ['gravedad' => 'restrictiva'], ['causa' => ' ']] as $invalid) {
            try {
                DB::table('observaciones_academicas')->insert([...$row, 'operacion_uuid' => (string) Str::uuid(), ...$invalid]);
                $this->fail('No debe aceptar registro inválido');
            } catch (QueryException) {
                $this->assertDatabaseCount('observaciones_academicas', 1);
            }
        }
    }
}
