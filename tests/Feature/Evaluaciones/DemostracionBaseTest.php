<?php

namespace Tests\Feature\Evaluaciones;

use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use Carbon\CarbonImmutable;
use Database\Seeders\DemostracionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\TestCase;

class DemostracionBaseTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private memory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->memory();
    }

    public function test_new_demo_population_is_isolated_contextual_and_append_only(): void
    {
        $this->seed(DemostracionBaseSeeder::class);
        $this->assertDatabaseCount('postulantes', 12);
        $this->assertDatabaseCount('inscripciones_academicas', 12);
        $this->assertDatabaseCount('matriculas_academicas', 12);
        $this->assertDatabaseCount('habilitaciones_academicas', 12);
        $this->assertDatabaseCount('plantillas_evaluacion', 4);
        DemostracionBaseSeeder::agregarPersonas(14);
        DemostracionBaseSeeder::agregarPersonas(14);
        $this->assertDatabaseCount('postulantes', 14);
        $this->assertDatabaseCount('evaluaciones_aplicadas', 0);
    }

    public function test_academic_dates_use_la_paz_day_before_utc_midnight_rollover(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-16T01:00:00Z'));
        $this->seed(DemostracionBaseSeeder::class);
        $row = InscripcionAcademica::firstOrFail();
        $this->assertSame('2026-11-03', $row->fecha_inscripcion->format('Y-m-d'));
        $this->assertSame('2026-11-03', MatriculaAcademica::firstOrFail()->fecha_matricula_mat->format('Y-m-d'));
    }
}
