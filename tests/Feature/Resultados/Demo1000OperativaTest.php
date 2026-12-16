<?php

namespace Tests\Feature\Resultados;

use App\Domains\Cat\Contracts\MotorCat;
use Database\Seeders\Demo1000OperativaSeeder;
use Database\Seeders\DemostracionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\Support\MotorCatSimulado;
use Tests\TestCase;

class Demo1000OperativaTest extends TestCase
{
    use RefreshDatabase {refreshDatabase as private memory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->memory();
    }

    public function test_clean_demo_generates_one_thousand_contextual_people_and_protects_partial_retry(): void
    {
        $this->seed(DemostracionBaseSeeder::class);
        FijacionIntentoContractTest::epoch();
        $this->app->instance(MotorCat::class, new MotorCatSimulado);
        $this->seed(Demo1000OperativaSeeder::class);
        foreach (['postulantes', 'inscripciones_academicas', 'matriculas_academicas', 'habilitaciones_academicas', 'cuotas_academicas'] as $table) {
            $this->assertDatabaseCount($table, 1000);
        }
        $this->assertDatabaseCount('sesiones_academicas', 96);
        $this->assertDatabaseCount('asistencias_academicas', 21600);
        $this->assertDatabaseCount('demo_evaluaciones', 998);
        $this->assertDatabaseCount('evaluaciones_aplicadas', 998);
        $this->assertDatabaseCount('respuestas_evaluacion', 3992);
        $this->assertSame(0, DB::table('evaluaciones_aplicadas')->where('estado_eval_apl', 'en_progreso')->count());
        $this->assertSame(998, DB::table('evaluaciones_aplicadas')->where('estado_traza', 'FIJADA')->count());
        $this->assertDatabaseCount('intentos_cat', 3);
        $this->assertDatabaseCount('respuestas_cat', 30);
        $this->assertSame('COMPLETADA', DB::table('demo_ejecuciones')->value('estado'));
        $this->assertDatabaseCount('programaciones_simulacro', 4);
        foreach ([987, 994] as $postId) {
            $hab = \App\Domains\Academico\Models\HabilitacionAcademica::where('id_post', $postId)->sole();
            $effective = app(\App\Domains\Academico\Services\HabilitacionEfectivaService::class)->resolver($hab);
            $this->assertFalse($effective['efectivo']['evaluaciones']);
            $this->assertContains('CUOTA_VENCIDA', $effective['automatico']['causas']);
        }
        try {
            $this->seed(Demo1000OperativaSeeder::class);
            $this->fail('No repetir seeder');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no repetir', $e->getMessage());
        }
        $this->assertDatabaseCount('postulantes', 1000);
        $this->assertDatabaseCount('demo_evaluaciones',998);
    }
}
