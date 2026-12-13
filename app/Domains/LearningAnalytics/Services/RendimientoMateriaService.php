<?php

namespace App\Domains\LearningAnalytics\Services;

use App\Domains\Academico\Services\AmbitoDocenteService;
use App\Domains\LearningAnalytics\DTOs\IndicadorData;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RendimientoMateriaService
{
    public function __construct(private AmbitoDocenteService $ambito) {}

    private function candidatos(User $user, array $filters): Builder
    {
        abort_unless($user->can('resultados.ver') && ($this->ambito->esGlobal($user, 'resultados.ver')
            || $this->ambito->esDocenteRestringido($user, 'resultados.ver')), 403);
        $evaluations = $this->ambito->evaluaciones(EvaluacionAplicada::query(), $user)->select('id_eval_apl');
        // Every join targets a primary key. No join to enrollments, alternatives or template pivots.
        $q = DB::table('respuestas_evaluacion as r')
            ->join('evaluaciones_aplicadas as e', 'e.id_eval_apl', '=', 'r.id_eval_apl')
            ->whereIn('e.id_eval_apl', $evaluations)->whereNull('r.deleted_at')
            ->leftJoin('simulacros_programados as s', function ($join) {
                $join->on('s.id_sim', '=', 'e.id_sim')->whereNull('s.deleted_at');
            })
            ->leftJoin('programas_academicos as pr', function ($join) {
                $join->on('pr.id_prog', '=', 's.id_prog')->whereNull('pr.deleted_at');
            })
            ->leftJoin('grupos_academicos as g', function ($join) {
                $join->on('g.id_grupo', '=', 's.id_grupo')->whereNull('g.deleted_at');
            })
            ->leftJoin('preguntas as p', 'p.id_preg', '=', 'r.id_preg')
            ->leftJoin('temas as t', 't.id_tem', '=', 'p.id_tem')
            ->leftJoin('areas_conocimiento as a', 'a.id_area', '=', 't.id_area')
            ->leftJoin('materias as m', 'm.id_mat', '=', 'a.id_mat');
        if (! empty($filters['id_prog'])) {
            $q->where('s.id_prog', $filters['id_prog']);
        }
        if (! empty($filters['id_grupo'])) {
            // Membership belongs to the initial universe, including exclusions/options.
            // A program-wide evaluation cannot be attributed to a particular group.
            $q->where('s.id_grupo', $filters['id_grupo'])
                ->whereNotNull('g.id_grupo')->whereNotNull('pr.id_prog')
                ->whereColumn('g.id_prog', 's.id_prog');
        }
        // Laravel persists application timestamps in UTC. Civil days are half-open UTC intervals.
        if (! empty($filters['fecha_inicio'])) {
            $q->where('e.fecha_fin_eval_apl', '>=', CarbonImmutable::parse($filters['fecha_inicio'], 'America/La_Paz')->startOfDay()->utc()->format('Y-m-d H:i:s'));
        }
        if (! empty($filters['fecha_fin'])) {
            $q->where('e.fecha_fin_eval_apl', '<', CarbonImmutable::parse($filters['fecha_fin'], 'America/La_Paz')->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s'));
        }
        if (! empty($filters['id_mat'])) {
            $q->where('m.id_mat', $filters['id_mat']);
        }

        return $q;
    }

    public function materiasDisponibles(User $user, array $filters): Collection
    {
        abort_unless($user->can('resultados.ver') && ($this->ambito->esGlobal($user, 'resultados.ver')
            || $this->ambito->esDocenteRestringido($user, 'resultados.ver')), 403);
        if (! IndicadorData::permiteFixtures()) {
            return collect();
        }
        unset($filters['id_mat']);

        return DB::query()->fromSub($this->clasificados($user, $filters), 'c')
            ->where('motivo', 'ELEGIBLE')->select('id_mat', 'nombre_mat')
            ->distinct()->orderBy('nombre_mat')->get();
    }

    public function calcular(User $user, array $filters): array
    {
        abort_unless($user->can('resultados.ver') && ($this->ambito->esGlobal($user, 'resultados.ver')
            || $this->ambito->esDocenteRestringido($user, 'resultados.ver')), 403);
        $source = 'respuestas_evaluacion → evaluaciones_aplicadas; preguntas → temas → áreas → materias';
        $formula = '100 × SUM(puntaje_obtenido_resp) / SUM(puntaje_maximo_resp)';
        $warnings = [
            'H01/H04: la materia procede de relaciones actuales del banco; no acredita reconstrucción histórica certificada.',
            'Solo se atribuye contexto mediante el simulacro vinculado; no se infiere desde inscripciones.',
            'Los filtros solo cuentan candidatos atribuibles al ámbito y período solicitados. Un filtro de grupo exige grupo explícito, no archivado y coherente con el programa; las evaluaciones programáticas sin grupo quedan fuera de todos sus recuentos y opciones.',
        ];
        if (! IndicadorData::permiteFixtures()) {
            return (new IndicadorData(null, 'PUBLICACION_RESTRINGIDA', 0, $source, $formula, $filters,
                ['materias' => []], $warnings))->toArray();
        }
        $classified = $this->clasificados($user, $filters);
        // One mutually exclusive reason per response makes candidate = eligible + excluded auditable.
        $rows = DB::query()->fromSub($classified, 'c')
            ->select('id_mat', 'nombre_mat', 'motivo')
            ->selectRaw('COUNT(DISTINCT id_resp_eval) AS respuestas, COUNT(DISTINCT id_eval_apl) AS evaluaciones')
            ->selectRaw('SUM(puntaje_obtenido_resp) AS obtenido, SUM(puntaje_maximo_resp) AS maximo')
            ->groupBy('id_mat', 'nombre_mat', 'motivo')->orderBy('nombre_mat')->get();
        $eligibleIds = DB::query()->fromSub(clone $classified, 'c')->where('motivo', 'ELEGIBLE');
        $evaluationCount = (clone $eligibleIds)->distinct()->count('id_eval_apl');
        $candidates = (int) $rows->sum('respuestas');
        $eligible = (int) $rows->where('motivo', 'ELEGIBLE')->sum('respuestas');
        $reasons = $rows->where('motivo', '!=', 'ELEGIBLE')->groupBy('motivo')
            ->map(fn ($group) => (int) $group->sum('respuestas'))->all();
        $bySubject = $rows->whereNotNull('id_mat')->groupBy('id_mat')->map(function ($group) use ($source, $formula, $filters, $warnings) {
            $valid = $group->where('motivo', 'ELEGIBLE');
            $n = (int) $valid->sum('respuestas');
            $max = (float) $valid->sum('maximo');
            $score = (float) $valid->sum('obtenido');
            $excluded = $group->where('motivo', '!=', 'ELEGIBLE');
            $state = $n > 0 ? 'CALCULABLE' : ($excluded->contains('motivo', 'DENOMINADOR_INVALIDO') ? 'DENOMINADOR_INVALIDO' : 'RELACION_NO_VERIFICABLE');

            return (new IndicadorData(IndicadorData::porcentaje($score, $max), $state, $n, $source, $formula, $filters, [
                'id_mat' => (int) $group->first()->id_mat, 'materia' => $group->first()->nombre_mat,
                'puntaje_obtenido' => $score, 'puntaje_maximo' => $max,
                'numerador' => $score, 'denominador' => $max,
                'evaluaciones_distintas' => (int) $valid->sum('evaluaciones'),
                'candidatos' => (int) $group->sum('respuestas'), 'elegibles' => $n,
                'excluidos' => (int) $excluded->sum('respuestas'),
                'motivos_exclusion' => $excluded->mapWithKeys(fn ($row) => [$row->motivo => (int) $row->respuestas])->all(),
                'cobertura' => 'Respuestas elegibles, ponderadas por puntajes; no es promedio de porcentajes.',
            ], $warnings))->toArray();
        })->values()->all();
        $state = $eligible > 0 ? 'CALCULABLE' : ($candidates === 0 ? 'SIN_REGISTROS'
            : (isset($reasons['DENOMINADOR_INVALIDO']) ? 'DENOMINADOR_INVALIDO' : 'RELACION_NO_VERIFICABLE'));

        return (new IndicadorData(null, $state, $eligible, $source, $formula, $filters, [
            'materias' => $bySubject, 'candidatos' => $candidates, 'elegibles' => $eligible,
            'excluidos' => $candidates - $eligible, 'motivos_exclusion' => $reasons,
            'evaluaciones_distintas' => $evaluationCount,
            'cobertura' => 'Universo de respuestas dentro del ámbito autorizado. Una evaluación puede aportar a varias materias; sus recuentos no se suman entre materias.',
        ], $warnings))->toArray();
    }

    private function clasificados(User $user, array $filters): Builder
    {
        $reason = "CASE
            WHEN e.estado_eval_apl <> 'finalizada' THEN 'EVALUACION_NO_FINALIZADA'
            WHEN e.fecha_fin_eval_apl IS NULL THEN 'FECHA_FINALIZACION_AUSENTE'
            WHEN s.id_sim IS NULL OR pr.id_prog IS NULL
                OR (s.id_grupo IS NOT NULL AND (g.id_grupo IS NULL OR g.id_prog <> s.id_prog))
                THEN 'CONTEXTO_NO_VERIFICABLE'
            WHEN m.id_mat IS NULL THEN 'RELACION_NO_VERIFICABLE'
            WHEN r.puntaje_maximo_resp IS NULL OR r.puntaje_maximo_resp <= 0 THEN 'DENOMINADOR_INVALIDO'
            WHEN r.puntaje_obtenido_resp IS NULL OR r.puntaje_obtenido_resp < 0
                OR r.puntaje_obtenido_resp > r.puntaje_maximo_resp THEN 'PUNTAJE_INVALIDO'
            ELSE 'ELEGIBLE' END";

        return $this->candidatos($user, $filters)->select([
            'r.id_resp_eval', 'r.id_eval_apl', 'r.puntaje_obtenido_resp', 'r.puntaje_maximo_resp', 'm.id_mat', 'm.nombre_mat',
        ])->selectRaw("$reason AS motivo");
    }
}
