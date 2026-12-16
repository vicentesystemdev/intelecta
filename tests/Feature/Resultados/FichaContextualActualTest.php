<?php

namespace Tests\Feature\Resultados;

use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\DTOs\EnviarEvaluacionData;
use App\Domains\Resultados\Services\EvaluacionAplicadaService;
use Database\Seeders\DemostracionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\TestCase;

class FichaContextualActualTest extends TestCase
{
    use RefreshDatabase {refreshDatabase as private memory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->memory();
    }

    public function test_student_sheet_exposes_only_own_finalized_frozen_context_and_real_zero(): void
    {
        $this->seed(DemostracionBaseSeeder::class);
        FijacionIntentoContractTest::epoch();
        $p = Postulante::firstOrFail();
        $s = app(EvaluacionAplicadaService::class);
        $e = $s->iniciar($p, PlantillaEvaluacion::firstOrFail(), inscripcionId: $p->inscripcionesAcademicas()->sole()->id_insc);
        $q = PlantillaEvaluacion::firstOrFail()->preguntas()->first();
        $a = $q->alternativas()->where('es_correcta_alt', false)->first();
        $s->guardarBorrador($e, $p, ['id_preg' => $q->id_preg, 'id_alt' => $a->id_alt, 'version' => 0]);
        $s->enviar($e, $p, new EnviarEvaluacionData([], null));
        $this->actingAs($p->user)->get(route('estudiante.ficha'))->assertInertia(fn (Assert $page) => $page->has('resultadosContextualizados.grupos', 1)->where('resultadosContextualizados.grupos.0.id_prog', 1)->where('resultadosContextualizados.grupos.0.promedio', 0)->where('resultadosContextualizados.grupos.0.evaluaciones', 1));
        $this->actingAs(Postulante::findOrFail(2)->user)->get(route('estudiante.ficha'))->assertInertia(fn (Assert $page) => $page->has('resultadosContextualizados.grupos',0));
    }
}
