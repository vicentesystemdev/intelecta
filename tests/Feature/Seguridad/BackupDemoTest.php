<?php

namespace Tests\Feature\Seguridad;

use App\Domains\Backups\Models\CopiaSeguridad;
use App\Domains\Backups\Services\BackupService;
use App\Domains\Backups\Services\BetaBackupTarget;
use App\Domains\Backups\Services\PostgresBackup;
use App\Models\User;
use Database\Seeders\RolesAndUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\TestCase;

class BackupDemoTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private memory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->memory();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->seed(RolesAndUsersSeeder::class);
        $this->mock(BetaBackupTarget::class, fn ($m) => $m->shouldReceive('assertApplication')->zeroOrMoreTimes());
    }

    private function super(): User
    {
        return User::role('Super Administrador')->firstOrFail();
    }

    public function test_only_active_super_admin_can_get_and_post(): void
    {
        $this->get('/admin/sistema/copias-seguridad')->assertRedirect('/login');
        foreach (['Administrador', 'Docente', 'Estudiante'] as $role) {
            $this->actingAs(User::role($role)->firstOrFail());
            $this->get('/admin/sistema/copias-seguridad')->assertForbidden();
            $this->post('/admin/sistema/copias-seguridad', ['request_key' => (string) Str::uuid()])->assertForbidden();
        }
        $this->actingAs($this->super())->get('/admin/sistema/copias-seguridad')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Admin/Backups/Index')->has('copias.data', 0)->where('activa', false));
        $this->assertDatabaseCount('copias_seguridad', 0);
    }

    public function test_requests_are_idempotent_and_only_one_is_active(): void
    {
        $this->actingAs($this->super());
        $key = (string) Str::uuid();
        foreach ([1, 2] as $_) {
            $this->post('/admin/sistema/copias-seguridad', ['request_key' => $key])->assertRedirect('/admin/sistema/copias-seguridad');
        }
        $this->postJson('/admin/sistema/copias-seguridad', ['request_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('copias_seguridad', 1);
        $this->assertDatabaseHas('copias_seguridad', ['estado' => 'pendiente', 'active_slot' => 1]);
        $this->assertSame(1, DB::table('bitacora_sistema')->where('accion', 'backup_solicitado')->count());
        $this->get('/admin/sistema/copias-seguridad')->assertInertia(fn (Assert $p) => $p->missing('copias.data.0.request_key')->missing('copias.data.0.cobertura'));
    }

    public function test_browser_cannot_choose_database_paths_or_commands(): void
    {
        $this->actingAs($this->super());
        foreach (['database', 'path', 'command', 'arguments', 'password'] as $key) {
            $this->postJson('/admin/sistema/copias-seguridad', ['request_key' => (string) Str::uuid(), $key => 'prohibido'])->assertUnprocessable();
        }
        $this->postJson('/admin/sistema/copias-seguridad', ['request_key' => 'no-uuid'])->assertUnprocessable();
        $this->assertDatabaseCount('copias_seguridad', 0);
    }

    public function test_success_records_lifecycle_hash_and_audit_without_reexecution(): void
    {
        $service = app(BackupService::class);
        $r = $service->solicitar($this->super(), (string) Str::uuid());
        $engine = $this->mock(PostgresBackup::class);
        $engine->shouldReceive('generar')->once()->andReturnUsing(function () use ($r) {
            $this->assertSame('ejecutando', $r->fresh()->estado);
            $this->assertNotNull($r->fresh()->iniciado_at);
            return ['bytes' => 123, 'sha256' => str_repeat('A', 64), 'cobertura' => ['snapshot' => true, 'restore_tested' => false]];
        });
        $this->assertTrue($service->procesar($r->id, 'ficticia-en-memoria', $engine));
        $this->assertSame('completado', $r->fresh()->estado);
        $this->assertNull($r->fresh()->active_slot);
        $this->assertSame(123, $r->fresh()->bytes);
        $this->assertSame(3, DB::table('bitacora_sistema')->where('entidad_id', $r->id)->count());
        $this->assertSame($r->id, $service->solicitar($this->super(), $r->request_key)->id);
        $this->expectException(ValidationException::class);
        $service->procesar($r->id, 'ficticia-en-memoria', $engine);
    }

    public function test_failure_has_no_usable_artifact_or_secret_and_allows_a_new_request(): void
    {
        $service = app(BackupService::class);
        $r = $service->solicitar($this->super(), (string) Str::uuid());
        $engine = $this->mock(PostgresBackup::class);
        $engine->shouldReceive('generar')->once()->andThrow(new \RuntimeException('SECRETO_DE_PRUEBA no debe publicarse'));
        $this->assertFalse($service->procesar($r->id, 'ficticia-en-memoria', $engine));
        $this->assertSame('fallido', $r->fresh()->estado);
        $this->assertNull($r->fresh()->bytes);
        $this->assertNull($r->fresh()->sha256);
        $this->assertNull($r->fresh()->active_slot);
        $this->assertStringNotContainsString('SECRETO_DE_PRUEBA', json_encode(DB::table('bitacora_sistema')->get()));
        $this->assertSame('pendiente', $service->solicitar($this->super(), (string) Str::uuid())->estado);
    }

    public function test_incomplete_receipt_is_not_success(): void
    {
        $service = app(BackupService::class);
        $r = $service->solicitar($this->super(), (string) Str::uuid());
        $engine = $this->mock(PostgresBackup::class);
        $engine->shouldReceive('generar')->once()->andReturn(['bytes' => 0, 'sha256' => 'incorrecto']);
        $this->assertFalse($service->procesar($r->id, 'ficticia-en-memoria', $engine));
        $this->assertSame('fallido', $r->fresh()->estado);
    }

    public function test_destination_guard_fails_before_any_non_beta_connection(): void
    {
        $this->expectException(\RuntimeException::class);
        (new BetaBackupTarget)->assertApplication();
    }

    public function test_csrf_is_required(): void
    {
        $this->actingAs($this->super());
        // Habilitar el control real de CSRF sin cambiar el destino SQLite de esta prueba.
        $this->app->instance('env', 'local');
        $this->post('/admin/sistema/copias-seguridad', ['request_key' => (string) Str::uuid(), '_token' => 'invalido'])->assertStatus(419);
        $this->assertDatabaseCount('copias_seguridad', 0);
    }

    public function test_hba_connection_wrapping_does_not_accept_ambiguous_failures(): void
    {
        $message = 'pg_hba.conf rejects connection for host "127.0.0.1", user "beta04_backup", database "postgres", no encryption';
        $this->assertTrue(PostgresBackup::isExpectedHbaRejection(new \PDOException('SQLSTATE[08006] [7] '.$message)));
        $this->assertTrue(PostgresBackup::isExpectedHbaRejection(new \PDOException('SQLSTATE[28000] '.$message)));
        $this->assertFalse(PostgresBackup::isExpectedHbaRejection(new \PDOException('SQLSTATE[08006] connection refused')));
        $this->assertFalse(PostgresBackup::isExpectedHbaRejection(new \PDOException('SQLSTATE[28P01] password authentication failed')));
        $this->assertFalse(PostgresBackup::isExpectedHbaRejection(new \PDOException('SQLSTATE[08006] '.str_replace('beta04_backup', 'otro', $message))));
        $this->assertFalse(PostgresBackup::isExpectedHbaRejection(new \PDOException('SQLSTATE[08006] '.str_replace('postgres', 'otra', $message))));
    }
}
