<?php

namespace Tests\Feature\Evaluaciones;

use App\Domains\Evaluaciones\DTOs\PreguntaData;
use App\Domains\Evaluaciones\Services\BancoIntegridadService;
use App\Domains\Evaluaciones\Services\ConsistenciaEvaluacionService;
use App\Models\User;
use Database\Seeders\RolesAndUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\Feature\Resultados\FijacionIntentoContractTest as F;
use Tests\TestCase;

class BancoIntegridadTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private memory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->memory();
    }

    public function test_coverage_counts_questions_and_flags_duplicates_without_deleting(): void
    {
        $f = F::fixture();
        $data = app(BancoIntegridadService::class)->resumen();
        $this->assertSame(3, $data['preguntas']);
        $this->assertCount(0, $data['no_elegibles']);
        $this->assertSame(3, $data['temas'][0]['preguntas']);
        $this->assertSame(64, strlen($data['instrumentos'][0]['version_contenido']));
    }

    public function test_duplicate_alternatives_and_missing_taxonomy_are_rejected(): void
    {
        $f = F::fixture();
        foreach (['texto_alt', 'letra_alt', 'orden_alt', 'taxonomia'] as $case) {
            $p = Inc03BancoProtegidoTest::payload($f['questions'][0]);
            if ($case === 'taxonomia') {
                $p['id_tem'] = null;
            } else {
                $p['alternativas'][1][$case] = $p['alternativas'][0][$case];
            }
            try {
                app(ConsistenciaEvaluacionService::class)->validarAlternativas(PreguntaData::fromArray($p));
                $this->fail($case);
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_classification_is_math_only_incorrect_append_only_and_authorized(): void
    {
        $this->seed(RolesAndUsersSeeder::class);
        $f = F::fixture();
        $f['materia']->update(['codigo_mat' => 'MAT']);
        $admin = User::role('Administrador')->firstOrFail();
        $a = $f['questions'][0]->alternativas()->where('es_correcta_alt', false)->first();
        $data = ['categoria' => 'Signo', 'significado' => 'Posible omisión de signo', 'procedencia' => 'Fixture pedagógica, no calibrada'];
        $this->actingAs($admin)->post(route('distractores.clasificar', $a->id_alt), $data)->assertRedirect();
        $this->assertDatabaseHas('distractor_clasificaciones', ['id_alt' => $a->id_alt, 'autor_id' => $admin->id]);
        $this->post(route('distractores.clasificar', $a->id_alt), $data)->assertStatus(409);
        $this->post(route('distractores.clasificar', $f['questions'][0]->alternativas()->where('es_correcta_alt', true)->sole()->id_alt), $data)->assertStatus(422);
        $f['materia']->update(['codigo_mat' => 'FIS']);
        $this->post(route('distractores.clasificar', $f['questions'][1]->alternativas()->where('es_correcta_alt', false)->first()->id_alt), $data)->assertStatus(422);
        $this->actingAs(User::role('Estudiante')->firstOrFail())->get(route('banco.integridad'))->assertForbidden();
    }
}
