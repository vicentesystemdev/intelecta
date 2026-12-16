<?php

namespace App\Domains\Resultados\Services;

use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Services\HabilitacionEfectivaService;
use App\Domains\Evaluaciones\Models\Alternativa;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Evaluaciones\Services\ConsistenciaEvaluacionService;
use App\Domains\Resultados\DTOs\FijacionIntentoData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CapturaFijacionIntentoService
{
    public function capturar(int $postulanteId, int $plantillaId, int $inscripcionId, ?int $simulacroId = null): FijacionIntentoData
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('La captura preparatoria requiere una transacción explícita.');
        }
        $resolver = app(HabilitacionEfectivaService::class);
        $i = InscripcionAcademica::with('postulante')->findOrFail($inscripcionId);
        if ($i->id_post !== $postulanteId || ! $i->postulante) {
            throw ValidationException::withMessages(['contexto' => 'La inscripción explícita no corresponde al postulante.']);
        }
        $hab = $resolver->contextual($i->postulante, $simulacroId, true, $inscripcionId);
        $actividad = $simulacroId === null ? 'evaluaciones' : 'simulacros';
        if (! $hab || $hab->id_insc !== $inscripcionId || ! ($resolver->resolver($hab)['efectivo'][$actividad] ?? false)) {
            throw ValidationException::withMessages(['contexto' => 'Contexto ambiguo o actividad no habilitada por D06.']);
        }
        $plan = PlantillaEvaluacion::lockForUpdate()->findOrFail($plantillaId);
        $questions = $plan->preguntas()->reorder('preguntas.id_preg')->lockForUpdate()->get();
        Alternativa::whereIn('id_preg', $questions->modelKeys())->orderBy('id_preg')->orderBy('id_alt')->lockForUpdate()->get();
        $questions->load('tema.area.materia', 'alternativas');
        $plan->setRelation('preguntas', $questions);
        app(ConsistenciaEvaluacionService::class)->validarPlantillaAplicable($plan);
        $minutes = filter_var($plan->duracion_minutos_plan, FILTER_VALIDATE_INT);
        if (! $minutes || $minutes < 1 || $minutes > intdiv(2147483647, 60)) {
            throw ValidationException::withMessages(['duracion' => 'Duración no verificable, sin valor de sustitución.']);
        }
        $questions = $questions->sort(function ($a, $b) {
            $aOrder = $a->pivot->orden_pp;
            $bOrder = $b->pivot->orden_pp;

            return ($aOrder === null) <=> ($bOrder === null) ?: ($aOrder <=> $bOrder) ?: ($a->id_preg <=> $b->id_preg);
        })->values();
        $rows = $questions->map(function ($q, $index) {
            $t = $q->tema;
            $a = $t?->area;
            $m = $a?->materia;
            if ($q->id_tem !== null && (! $t || ! $a || ! $m)) {
                throw ValidationException::withMessages(['taxonomia' => 'Referencia taxonómica incompleta.']);
            }

            return ['id_preg' => (int) $q->id_preg, 'orden' => $index + 1,
                'centavos' => FijacionIntentoData::centavos((string) ($q->pivot->puntaje_pp ?? $q->puntaje_preg)),
                'id_tem' => $t ? (int) $t->id_tem : null, 'id_area' => $a ? (int) $a->id_area : null, 'id_mat' => $m ? (int) $m->id_mat : null,
                'etiquetas' => ['tema' => $t?->nombre_tem, 'area' => $a?->nombre_area, 'materia' => $m?->nombre_mat]];
        })->all();

        return new FijacionIntentoData($postulanteId, $plantillaId, $simulacroId, $inscripcionId, $hab->id_mat,
            $i->id_prog, $i->id_grupo, CarbonImmutable::now('UTC')->startOfSecond(), $minutes * 60, $rows);
    }
}
