<?php

namespace Tests\Feature\Resultados;

use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Repositories\HabilitacionAcademicaRepository;
use App\Domains\Evaluaciones\Models\AreaConocimiento;
use App\Domains\Evaluaciones\Models\Materia;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Evaluaciones\Models\Tema;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\DTOs\FijacionIntentoData;
use App\Domains\Resultados\Repositories\FijacionIntentoRepository;
use App\Domains\Resultados\Services\CapturaFijacionIntentoService;
use App\Domains\Resultados\Services\CorreccionFijacionIntentoService;
use App\Domains\Resultados\Services\FijacionIntentoService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\TestCase;

class FijacionIntentoContractTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private refreshMemory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->refreshMemory();
    }

    /** Solo registros ficticios; reutilizable dentro de TX de la prueba PG aislada. */
    public static function fixture(): array
    {
        $tag = DB::getDriverName() === 'pgsql' ? ' '.Str::random(12) : '';
        $post = Postulante::factory()->create();
        $program = ProgramaAcademico::create(['nombre_prog' => 'Prueba INC03A', 'codigo_prog' => 'I3A-'.Str::random(8), 'estado_prog' => 'activo']);
        $i = InscripcionAcademica::create(['id_post' => $post->id_post, 'id_prog' => $program->id_prog, 'fecha_inscripcion' => today(), 'estado_inscripcion' => 'activo']);
        $m = MatriculaAcademica::create(['id_insc' => $i->id_insc, 'id_post' => $post->id_post, 'id_prog' => $program->id_prog,
            'fecha_matricula_mat' => today(), 'monto_matricula_mat' => 100, 'estado_matricula_mat' => 'activa']);
        $hab = app(HabilitacionAcademicaRepository::class)->syncForMatricula($m);
        $materia = Materia::create(['nombre_mat' => 'Materia original'.$tag, 'codigo_mat' => 'M-'.Str::random(8), 'estado_mat' => 'activo']);
        $area = AreaConocimiento::create(['nombre_area' => 'Área original'.$tag, 'id_mat' => $materia->id_mat, 'estado_area' => 'activo']);
        $tema = Tema::create(['nombre_tem' => 'Tema original'.$tag, 'id_area' => $area->id_area, 'estado_tem' => 'activo']);
        $plan = PlantillaEvaluacion::create(['nombre_plan' => 'Plantilla ficticia INC03A', 'duracion_minutos_plan' => 7, 'estado_plan' => 'activa']);
        $questions = [];
        foreach ([30, 10, null] as $index => $order) {
            $q = Pregunta::create(['id_tem' => $tema->id_tem, 'enunciado_preg' => 'Pregunta ficticia '.($index + 1), 'tipo_preg' => 'opcion_multiple',
                'dificultad_preg' => 'media', 'puntaje_preg' => '9.50', 'estado_preg' => 'activo']);
            for ($j = 1; $j <= 5; $j++) {
                $q->alternativas()->create(['texto_alt' => 'Opción '.$j, 'letra_alt' => chr(64 + $j), 'orden_alt' => $j, 'es_correcta_alt' => $j === 1, 'estado_alt' => 'activo']);
            }
            $plan->preguntas()->attach($q->id_preg, ['orden_pp' => $order, 'puntaje_pp' => $index === 2 ? null : ($index === 0 ? '0.10' : '0.20')]);
            $questions[] = $q;
        }

        return compact('post', 'program', 'i', 'm', 'hab', 'materia', 'area', 'tema', 'plan', 'questions');
    }

    public static function epoch(): string
    {
        $id = (string) Str::uuid();
        DB::table('trazabilidad_epocas')->insert(['cobertura_id' => $id, 'ambito' => 'evaluacion_convencional', 'estado' => 'PREPARADA',
            'protocolo_version' => FijacionIntentoData::PROTOCOLO, 'huella_perimetro' => str_repeat('0', 64), 'revision_esquema' => 'fixture-no-certificado', 'registrada_at' => now()->utc()]);
        if (DB::getDriverName() === 'sqlite') {
            DB::table('trazabilidad_epocas')->where('cobertura_id', $id)->update(['estado' => 'ACTIVA', 'activada_at' => now()->utc()]);
        }

        return $id;
    }

    public static function capture(array $f): FijacionIntentoData
    {
        return app(CapturaFijacionIntentoService::class)->capturar($f['post']->id_post, $f['plan']->id_plan, $f['i']->id_insc);
    }

    public function test_capture_order_taxonomy_exact_maximum_and_deadline(): void
    {
        $f = self::fixture();
        $d = self::capture($f);
        $this->assertSame([$f['questions'][1]->id_preg, $f['questions'][0]->id_preg, $f['questions'][2]->id_preg], array_column($d->preguntas, 'id_preg'));
        $this->assertSame([1, 2, 3], array_column($d->preguntas, 'orden'));
        $this->assertSame([20, 10, 950], array_column($d->preguntas, 'centavos'));
        $this->assertSame(980, $d->maximoCentavos());
        $this->assertSame('9.80', FijacionIntentoData::decimal($d->maximoCentavos()));
        $this->assertSame($f['tema']->id_tem, $d->preguntas[0]['id_tem']);
        $this->assertSame(['tema' => 'Tema original', 'area' => 'Área original', 'materia' => 'Materia original'], $d->preguntas[0]['etiquetas']);
        $this->assertSame(420, $d->duracionSegundos);
        $this->assertSame(420, $d->vence()->getTimestamp() - $d->inicio->getTimestamp());
        $this->assertTrue($d->admiteRespuesta($d->vence()->subSecond()));
        $this->assertFalse($d->admiteRespuesta($d->vence()));
        $this->assertFalse($d->admiteRespuesta($d->inicio->subSecond()));
        $this->assertSame($f['i']->id_insc, $d->inscripcionId);
        $this->assertSame($f['m']->id_mat, $d->matriculaId);
    }

    public function test_preparation_recovers_without_live_pivot_duration_or_taxonomy(): void
    {
        $f = self::fixture();
        $d = self::capture($f);
        $repo = app(FijacionIntentoRepository::class);
        $id = $repo->prepararNuevo($d, self::epoch());
        $f['plan']->preguntas()->detach();
        $f['plan']->update(['estado_plan' => 'inactiva', 'duracion_minutos_plan' => 99]);
        $f['tema']->update(['nombre_tem' => 'Etiqueta cambiada']);
        $read = $repo->leerPreparacion($id);
        $this->assertEquals($d, $read);
        $this->assertDatabaseCount('evaluacion_preguntas_asignadas', 3);
        $this->assertDatabaseCount('pregunta_procedencias', 0);
        $this->assertDatabaseMissing('evaluaciones_aplicadas', ['estado_traza' => 'FIJADA']);
        $this->assertNull(DB::table('evaluaciones_aplicadas')->where('id_eval_apl', $id)->value('asignacion_fijada_at'));
    }

    public function test_correction_omissions_zero_full_denominator_and_no_published_result(): void
    {
        $f = self::fixture();
        $d = self::capture($f);
        $q = $f['questions'][1];
        $r = app(CorreccionFijacionIntentoService::class)->calcularPreparacion($d, [$q->id_preg => $q->alternativas()->where('es_correcta_alt', true)->sole()->id_alt]);
        $this->assertSame('PREVIA_NO_PUBLICADA', $r['estado']);
        $this->assertSame('0.20', $r['puntaje']);
        $this->assertSame('9.80', $r['maximo']);
        $this->assertSame('2.04', $r['porcentaje']);
        $this->assertSame(['0.20', '0.00', '0.00'], array_column($r['respuestas'], 'puntaje'));
        $this->assertDatabaseCount('evaluaciones_aplicadas', 0);
        $this->assertDatabaseCount('respuestas_evaluacion', 0);
    }

    public function test_foreign_alternative_is_rejected(): void
    {
        $f = self::fixture();
        $this->expectException(\InvalidArgumentException::class);
        app(CorreccionFijacionIntentoService::class)->calcularPreparacion(self::capture($f), [$f['questions'][0]->id_preg => $f['questions'][1]->alternativas()->first()->id_alt]);
    }

    public function test_zero_pivot_never_falls_back_to_question_score(): void
    {
        $f = self::fixture();
        $f['plan']->preguntas()->updateExistingPivot($f['questions'][0]->id_preg, ['puntaje_pp' => '0.00']);
        $this->expectException(\InvalidArgumentException::class);
        self::capture($f);
    }

    public function test_explicit_context_cannot_use_another_students_inscription(): void
    {
        $f = self::fixture();
        $other = Postulante::factory()->create();
        $this->expectException(ValidationException::class);
        app(CapturaFijacionIntentoService::class)->capturar($other->id_post, $f['plan']->id_plan, $f['i']->id_insc);
    }

    public function test_manual_d06_veto_is_preserved(): void
    {
        $f = self::fixture();
        $f['hab']->update(['procedencia_control_hab' => null, 'habilitado_evaluaciones_hab' => false]);
        $this->expectException(ValidationException::class);
        self::capture($f);
    }

    public function test_later_enrollment_is_not_implicitly_chosen(): void
    {
        $f = self::fixture();
        $otherProgram = ProgramaAcademico::create(['nombre_prog' => 'Otro programa', 'codigo_prog' => 'OTRO', 'estado_prog' => 'activo']);
        InscripcionAcademica::create(['id_post' => $f['post']->id_post, 'id_prog' => $otherProgram->id_prog, 'fecha_inscripcion' => today(), 'estado_inscripcion' => 'activo']);
        $captured = self::capture($f);
        $this->assertSame($f['i']->id_insc, $captured->inscripcionId);
        $this->assertSame($f['program']->id_prog, $captured->programaId);
    }

    public function test_child_failure_rolls_back_new_parent_atomically(): void
    {
        $f = self::fixture();
        $data = self::capture($f);
        $rows = $data->preguntas;
        $rows[0]['id_preg'] = 999999999;
        $bad = new FijacionIntentoData($data->postulanteId, $data->plantillaId, null, $data->inscripcionId, $data->matriculaId,
            $data->programaId, null, $data->inicio, $data->duracionSegundos, $rows);
        try {
            app(FijacionIntentoRepository::class)->prepararNuevo($bad, self::epoch());
            $this->fail('Debe fallar la FK hija.');
        } catch (QueryException) {
            $this->assertDatabaseCount('evaluaciones_aplicadas', 0);
            $this->assertDatabaseCount('evaluacion_preguntas_asignadas', 0);
        }
    }

    public function test_tampered_persisted_maximum_is_rejected_on_read(): void
    {
        $f = self::fixture();
        $id = app(FijacionIntentoRepository::class)->prepararNuevo(self::capture($f), self::epoch());
        DB::table('evaluaciones_aplicadas')->where('id_eval_apl', $id)->update(['puntaje_maximo_eval_apl' => '1.00']); // SQLite no sustituye PG.
        $this->expectException(\LogicException::class);
        app(FijacionIntentoRepository::class)->leerPreparacion($id);
    }

    public function test_cut_requires_postgresql_and_explicit_a3_transaction(): void
    {
        $this->expectException(\LogicException::class);
        app(FijacionIntentoService::class)->activarEpoca((string) Str::uuid());
    }

    public static function invalidAmounts(): array
    {
        return [['-1'], ['1.001'], ['1e2'], ['NaN'], ['1000000.00'], [''], ['01.00']];
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_decimal_amount_is_rejected(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FijacionIntentoData::centavos($value);
    }

    public function test_duplicate_question_or_sparse_order_is_rejected(): void
    {
        $f = self::fixture();
        $d = self::capture($f);
        foreach (['duplicate', 'order', 'label'] as $case) {
            $rows = $d->preguntas;
            if ($case === 'duplicate') {
                $rows[1]['id_preg'] = $rows[0]['id_preg'];
            } elseif ($case === 'order') {
                $rows[0]['orden'] = 4;
            } else {
                $rows[0]['etiquetas']['tema'] = null;
            }
            try {
                new FijacionIntentoData($d->postulanteId, $d->plantillaId, null, $d->inscripcionId, $d->matriculaId,
                    $d->programaId, null, CarbonImmutable::now('UTC')->startOfSecond(), 420, $rows);
                $this->fail('No debe aceptar incoherencia '.$case);
            } catch (\InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }
}
