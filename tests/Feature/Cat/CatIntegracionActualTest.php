<?php

namespace Tests\Feature\Cat;

use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Cat\Contracts\MotorCat;
use App\Domains\Cat\Services\IntentoCatService;
use App\Domains\Cat\Services\MotorCatPendiente;
use App\Domains\Cat\Services\PrepararInstrumentoDemo;
use App\Domains\Postulantes\Models\Postulante;
use Database\Seeders\DemostracionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\Support\MotorCatSimulado;
use Tests\TestCase;

class CatIntegracionActualTest extends TestCase
{
    use RefreshDatabase {refreshDatabase as private memory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->memory();
    }

    private function fixture(): array
    {
        $this->seed(DemostracionBaseSeeder::class);
        $this->app->instance(MotorCat::class, new MotorCatSimulado);

        return [Postulante::firstOrFail(), app(PrepararInstrumentoDemo::class)->ejecutar()];
    }

    public function test_cat_preserves_context_selected_alternative_idempotence_and_recovery(): void
    {
        [$post,$instrument] = $this->fixture();
        $s = app(IntentoCatService::class);
        $e = $s->iniciar($post, $instrument->id_instrumento_cat);
        $this->assertSame($post->inscripcionesAcademicas()->first()->id_insc, $e->snapshot['contexto']['id_insc']);
        $this->assertCount(16, $e->snapshot['items']);
        $this->assertSame(1800.0, $e->iniciado_en->diffInSeconds($e->vence_en));
        $item = collect($e->snapshot['items'])->firstWhere('id_preg', $e->id_preg_actual);
        $data = ['id_preg' => $item['id_preg'], 'id_alt' => $item['alternativas'][0]['id_alt'], 'revision' => 0];
        $one = $s->responder($post, $e->id_intento_cat, $data);
        $two = $s->responder($post, $e->id_intento_cat, $data);
        $this->assertSame(1, $two->revision);
        $this->assertDatabaseCount('respuestas_cat', 1);
        $this->assertSame($data['id_alt'], $two->respuestas()->sole()->id_alt);
        $this->assertSame($one->id_preg_actual, $s->recuperar($post, $e->id_intento_cat)->id_preg_actual);
        $this->assertDatabaseCount('evaluaciones_aplicadas', 0); // No duplica modalidad convencional.
    }

    public function test_service_unavailable_preserves_accepted_answer_and_resumes(): void
    {
        [$post,$instrument] = $this->fixture();
        $s = app(IntentoCatService::class);
        $e = $s->iniciar($post, $instrument->id_instrumento_cat);
        $item = collect($e->snapshot['items'])->firstWhere('id_preg', $e->id_preg_actual);
        $this->app->instance(MotorCat::class, new MotorCatPendiente);
        $s = app(IntentoCatService::class);
        $e = $s->responder($post, $e->id_intento_cat, ['id_preg' => $item['id_preg'], 'id_alt' => $item['alternativas'][1]['id_alt'], 'revision' => 0]);
        $this->assertTrue($e->calculo_pendiente);
        $this->assertSame(1, $e->revision);
        $this->assertDatabaseCount('respuestas_cat', 1);
        $this->app->instance(MotorCat::class, new MotorCatSimulado);
        $e = app(IntentoCatService::class)->recuperar($post, $e->id_intento_cat);
        $this->assertFalse($e->calculo_pendiente);
        $this->assertSame(1, $e->revision);
        $this->assertDatabaseCount('respuestas_cat', 1);
    }

    public function test_d06_veto_and_student_isolation_are_not_bypassed(): void
    {
        [$post,$instrument] = $this->fixture();
        HabilitacionAcademica::where('id_post', $post->id_post)->update(['procedencia_control_hab' => null, 'habilitado_evaluaciones_hab' => false]);
        $this->expectException(ValidationException::class);
        app(IntentoCatService::class)->iniciar($post, $instrument->id_instrumento_cat);
    }
}
