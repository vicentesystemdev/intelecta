<?php

namespace Tests\Feature\Resultados;

use App\Domains\Academico\Models\AsistenciaAcademica;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\SesionAcademica;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\LearningAnalytics\Services\DistractorDescriptivoService;
use App\Domains\LearningAnalytics\Services\PanelAcademicoService;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\DTOs\EnviarEvaluacionData;
use App\Domains\Resultados\Services\EvaluacionAplicadaService;
use App\Models\User;
use Database\Seeders\DemostracionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\TestCase;

class PanelAcademicoTest extends TestCase
{
    use RefreshDatabase {refreshDatabase as private memory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->memory();
    }

    public function test_attendance_denominators_distinguish_physical_justified_and_missing(): void
    {
        $this->seed(DemostracionBaseSeeder::class);
        $admin = User::role('Administrador')->firstOrFail();
        $people = Postulante::whereIn('id_post', [1, 5, 9])->get();
        foreach ([1, 2] as $n) {
            $sessions[] = SesionAcademica::create(['id_grupo' => 1, 'id_mat' => 1, 'titulo' => 'Clase '.$n, 'inicio_at' => now()->subDays($n), 'fin_at' => now()->subDays($n)->addHour(), 'autor_id' => $admin->id]);
        }
        foreach (['presente', 'retraso', 'justificado'] as $n => $state) {
            AsistenciaAcademica::create(['id_grupo' => 1, 'id_prog' => 1, 'id_sesion' => $sessions[0]->id_sesion, 'id_post' => $people[$n]->id_post, 'fecha_asist' => today()->subDay(), 'sesion_asist' => 'S-1', 'estado_asist' => $state]);
        }
        $p = app(PanelAcademicoService::class)->calcular($admin, ['id_grupo' => 1]);
        $this->assertSame(6, $p['asistencia']['oportunidades']);
        $this->assertSame(3, $p['asistencia']['sin_registro']);
        $this->assertEquals(66.67, $p['asistencia']['presencia_pct']);
        $this->assertEquals(100, $p['asistencia']['obs_pct']);
        $this->assertEquals(50, $p['asistencia']['sin_registro_pct']);
        $empty = app(PanelAcademicoService::class)->calcular($admin, ['id_grupo' => 2]);
        $this->assertNull($empty['asistencia']['presencia_pct']);
        $this->actingAs(User::role('Estudiante')->firstOrFail())->get(route('academico.panel'))->assertForbidden();
    }

    public function test_math_distributions_keep_ties_omissions_and_zero_denominators(): void
    {
        $this->seed(DemostracionBaseSeeder::class);
        FijacionIntentoContractTest::epoch();
        $plan = PlantillaEvaluacion::firstOrFail();
        $question = $plan->preguntas()->first();
        $alts = $question->alternativas()->orderByDesc('es_correcta_alt')->orderBy('id_alt')->get();
        $s = app(EvaluacionAplicadaService::class);
        foreach ([1, 5, 9] as $n => $postId) {
            $post = Postulante::findOrFail($postId);
            $i = InscripcionAcademica::where('id_post', $postId)->sole();
            $e = $s->iniciar($post, $plan, inscripcionId: $i->id_insc);
            $s->guardarBorrador($e, $post, ['id_preg' => $question->id_preg, 'id_alt' => $alts[$n]->id_alt, 'version' => 0]);
            $s->enviar($e, $post, new EnviarEvaluacionData([], null));
        }
        $admin = User::role('Administrador')->firstOrFail();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $d = app(DistractorDescriptivoService::class)->calcular($admin);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();
        $this->assertSame(1, $queries->filter(fn ($sql) => str_contains($sql, 'evaluacion_preguntas_asignadas'))->count());
        $this->assertSame(1, $queries->filter(fn ($sql) => str_contains($sql, 'respuestas_evaluacion'))->count());
        $one = collect($d['items'])->firstWhere('id_preg', $question->id_preg);
        $this->assertSame(3, $one['validas']);
        $this->assertTrue($one['empate']);
        $this->assertCount(2, $one['distractores_dominantes']);
        $this->assertSame(3, $one['postulantes_unicos']);
        $this->assertNull($one['presentaciones_verificadas']);
        $omitted = collect($d['items'])->first(fn ($q) => $q['id_preg'] !== $question->id_preg);
        $this->assertSame(0, $omitted['validas']);
        $this->assertSame(3, $omitted['omitidas']);
        $this->assertNull($omitted['alternativas'][0]['porcentaje']);
        $p = app(PanelAcademicoService::class)->calcular($admin);
        $this->assertCount(1, $p['series']);
        $this->assertEquals(300, $p['series'][0]['maximo']);
        $this->assertEquals(25, $p['series'][0]['obtenido']);
        $this->assertEquals(8.33, $p['series'][0]['porcentaje']);
    }
}
