<?php

namespace Tests\Feature\Resultados;

use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\LearningAnalytics\Services\DistractorDescriptivoService;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\DTOs\EnviarEvaluacionData;
use App\Domains\Resultados\Services\EvaluacionAplicadaService;
use App\Models\User;
use Database\Seeders\DemostracionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\TestCase;

class RevDef01Test extends TestCase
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
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->seed(DemostracionBaseSeeder::class);
    }

    public function test_dashboard_distinguishes_absent_historical_aggregate(): void
    {
        $this->actingAs(User::role('Administrador')->firstOrFail())->get('/dashboard')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Admin/Dashboard')
                ->where('gestionInstitucional.referenciasHistoricas', 0)->where('metricas.postulantes', 12));
    }

    public function test_other_subject_filter_does_not_present_math_distributions(): void
    {
        FijacionIntentoContractTest::epoch();
        $post = Postulante::findOrFail(1);
        $s = app(EvaluacionAplicadaService::class);
        $e = $s->iniciar($post, PlantillaEvaluacion::firstOrFail(), inscripcionId: $post->inscripcionesAcademicas()->sole()->id_insc);
        $question = PlantillaEvaluacion::firstOrFail()->preguntas()->firstOrFail();
        $s->guardarBorrador($e, $post, ['id_preg' => $question->id_preg, 'id_alt' => $question->alternativas()->firstOrFail()->id_alt, 'version' => 0]);
        $s->enviar($e, $post, new EnviarEvaluacionData([], null));
        $admin = User::role('Administrador')->firstOrFail();
        $service = app(DistractorDescriptivoService::class);
        $this->assertNotEmpty($service->calcular($admin)['items']);
        $other = $service->calcular($admin, ['id_mat' => 2]);
        $this->assertSame([], $other['items']);
        $this->assertStringContainsString('otra materia', $other['denominador']);
        $this->actingAs($admin)->get('/academico/seguimiento?id_mat=2')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('distractores.items', 0)->where('grupos.0.programa.nombre_prog', 'Programa académico ficticio 1'));
    }

    public function test_unassigned_teacher_group_is_denied_on_page_and_both_exports(): void
    {
        $teacher = User::role('Docente')->firstOrFail();
        // La capacidad de crear preguntas ya existe en la matriz; no se amplía ni se revoca.
        $this->assertTrue($teacher->can('preguntas.crear'));
        $this->actingAs($teacher)->get('/preguntas')->assertInertia(fn (Assert $p) => $p->where('permisos.crear', true));
        foreach (['/academico/seguimiento', '/academico/seguimiento/exportar/xlsx', '/academico/seguimiento/exportar/pdf'] as $url) {
            $this->get($url.'?id_grupo=1')->assertForbidden()->assertInertia(fn (Assert $p) => $p->component('Errors/Forbidden'));
        }
        $this->getJson('/academico/seguimiento/exportar/xlsx?id_grupo=1')->assertForbidden();
    }

    public function test_invalid_administrative_forms_fail_without_creating_rows(): void
    {
        $this->actingAs(User::role('Super Administrador')->firstOrFail());
        $tables = ['users', 'postulantes', 'programas_academicos', 'grupos_academicos', 'inscripciones_academicas', 'matriculas_academicas', 'cuotas_academicas', 'preguntas', 'plantillas_evaluacion', 'observaciones_academicas'];
        $before = [];foreach ($tables as $table) {$before[$table] = DB::table($table)->count();}
        $cases = [
            '/admin/sistema/usuarios' => ['name' => '   ', 'email' => 'correo-invalido'],
            '/postulantes' => [],
            '/admin/institucional/personal' => [],
            '/admin/institucional/tutores' => [],
            '/admin/institucional/programas' => ['nombre_prog' => '   ', 'fecha_inicio_prog' => '2026-02-30'],
            '/admin/institucional/grupos' => ['id_prog' => 999999, 'capacidad_grupo' => -1],
            '/admin/institucional/inscripciones' => ['id_post' => 999999, 'id_grupo' => 999999],
            '/admin/institucional/matriculas-cuotas' => ['id_insc' => 999999, 'monto_matricula_mat' => -1],
            '/admin/institucional/cuotas' => ['id_mat' => 1, 'monto_cuota' => -1, 'estado_cuota' => 'pendiente', 'fecha_vencimiento_cuota' => 'fecha'],
            '/admin/institucional/habilitacion-academica/1/observaciones' => [],
            '/admin/institucional/asistencia/grupo' => ['id_grupo' => 1],
            '/admin/institucional/simulacros' => [],
            '/preguntas' => ['enunciado_preg' => '   ', 'puntaje_preg' => -1],
            '/plantillas-evaluacion' => [],
            '/areas-conocimiento' => [],
            '/temas' => [],
        ];
        foreach ($cases as $url => $data) {$this->postJson($url, $data)->assertUnprocessable();}
        foreach ($before as $table => $count) {$this->assertDatabaseCount($table, $count);}
    }
}
