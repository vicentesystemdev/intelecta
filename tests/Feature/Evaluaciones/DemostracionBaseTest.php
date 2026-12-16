<?php

namespace Tests\Feature\Evaluaciones;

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
}
