<?php

namespace App\Domains\Resultados\Repositories;

use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use Illuminate\Support\Facades\DB;

class ResultadoAcademicoRepository
{
    /** Publicación por consulta: no reescribe rendimientos históricos ni usa última inscripción. */
    public function updatePerformance(Postulante $postulante): array
    {
        return $this->contextualizados($postulante->id_post);
    }

    public function contextualizados(int $postulanteId): array
    {
        $all = EvaluacionAplicada::where('id_post', $postulanteId)->where('estado_eval_apl', 'finalizada')->get();
        $eligible = $all->filter(fn ($e) => $e->esFijada() && $e->id_insc_fijada && $e->id_mat_fijada && $e->id_prog_fijado);
        $groups = $eligible->groupBy(fn ($e) => $e->id_prog_fijado.':'.($e->id_grupo_fijado ?? 'NULL'))->map(function ($evaluaciones) {
            $first = $evaluaciones->first();
            $promedio = round((float) $evaluaciones->avg('porcentaje_eval_apl'), 2);
            $taxonomia = DB::table('evaluacion_preguntas_asignadas as a')
                ->join('respuestas_evaluacion as r', fn ($j) => $j->on('r.id_eval_apl', '=', 'a.id_eval_apl')->on('r.id_preg', '=', 'a.id_preg'))
                ->whereIn('a.id_eval_apl', $evaluaciones->modelKeys())
                ->select(['a.id_mat_asignada', 'a.id_area_asignada', 'a.id_tem_asignado'])
                ->selectRaw('COUNT(*) as preguntas, SUM(r.puntaje_obtenido_resp) as obtenido, SUM(a.puntaje_maximo_asignado) as maximo')
                ->groupBy('a.id_mat_asignada', 'a.id_area_asignada', 'a.id_tem_asignado')->get()
                ->map(fn ($r) => [...(array) $r, 'porcentaje' => (float) $r->maximo > 0 ? round((float) $r->obtenido * 100 / (float) $r->maximo, 2) : null]);

            return ['id_prog' => $first->id_prog_fijado, 'id_grupo' => $first->id_grupo_fijado,
                'inscripciones' => $evaluaciones->pluck('id_insc_fijada')->unique()->values(),
                'evaluaciones' => $evaluaciones->count(), 'promedio' => $promedio,
                'puntaje_obtenido' => round((float) $evaluaciones->sum('puntaje_total_eval_apl'), 2),
                'puntaje_maximo' => round((float) $evaluaciones->sum('puntaje_maximo_eval_apl'), 2),
                'nivel' => match (true) {
                    $promedio >= 80 => 'Alto rendimiento',$promedio >= 65 => 'Seguimiento regular',default => 'Atención prioritaria'
                },
                'taxonomia' => $taxonomia];
        })->values();

        return ['universo' => 'FIJADA_FINALIZADA_CONTEXTO_VERIFICABLE', 'candidatos' => $all->count(), 'elegibles' => $eligible->count(),
            'excluidos' => ['CONTEXTO_NO_VERIFICABLE' => $all->count() - $eligible->count()],
            'grupos' => $groups, 'notas_historicas' => 'CONSERVADAS_SIN_RECALCULO'];
    }
}
