<?php

namespace App\Domains\LearningAnalytics\Services;

use App\Domains\Academico\Models\AsistenciaAcademica;
use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\SesionAcademica;
use App\Domains\Academico\Services\AmbitoDocenteService;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Descriptivos operativos locales. No publica OBS ni altera sus puertas. */
final class PanelAcademicoService
{
    public function __construct(private AmbitoDocenteService $ambito) {}

    public function grupos(User $user, array $filters): array
    {
        abort_unless($user->can('resultados.ver') || $user->can('asistencia.ver'), 403);
        $cap = $user->can('resultados.ver') ? 'resultados.ver' : 'asistencia.ver';
        $q = $this->ambito->grupos(GrupoAcademico::query(), $user, $cap);
        if (! empty($filters['id_prog'])) {
            $q->where('id_prog', $filters['id_prog']);
        }
        if (! empty($filters['id_grupo'])) {
            $q->whereKey($filters['id_grupo']);
        }

        $groups = $q->orderBy('id_grupo')->pluck('id_grupo')->all();
        if (! empty($filters['id_grupo'])) {
            abort_unless(in_array((int) $filters['id_grupo'], $groups, true), 403, 'El grupo solicitado no pertenece a tu ámbito académico autorizado.');
        }

        return $groups;
    }

    public function calcular(User $user, array $filters = []): array
    {
        abort_unless($user->can('resultados.ver') && $user->can('asistencia.ver'), 403);
        $groups = $this->grupos($user, $filters);
        $cut = isset($filters['hasta']) ? CarbonImmutable::parse($filters['hasta'], 'America/La_Paz')->addDay()->utc() : CarbonImmutable::now('UTC');
        if ($cut->isFuture()) {
            $cut = CarbonImmutable::now('UTC');
        }
        $from = isset($filters['desde']) ? CarbonImmutable::parse($filters['desde'], 'America/La_Paz')->utc() : null;
        $cutSql = $cut->format('Y-m-d H:i:s.u');
        $fromSql = $from?->format('Y-m-d H:i:s.u');
        $sessions = SesionAcademica::whereIn('id_grupo', $groups)->where('inicio_at', '<', $cutSql)->where('created_at', '<', $cutSql)
            ->when($from, fn ($q) => $q->where('inicio_at', '>=', $fromSql))->when($filters['id_mat'] ?? null, fn ($q, $m) => $q->where('id_mat', $m))->get();
        // Mantiene los scopes (incluido soft-delete) sin hidratar 21600 modelos completos.
        $attendance = AsistenciaAcademica::whereIn('id_grupo', $groups)->whereIn('id_sesion', $sessions->modelKeys())->where('created_at', '<', $cutSql)->where('updated_at', '<', $cutSql)
            ->toBase()->get(['id_sesion', 'id_post', 'estado_asist'])->keyBy(fn ($r) => $r->id_sesion.':'.$r->id_post);
        $enrollments = InscripcionAcademica::whereIn('id_grupo', $groups)->where('estado_inscripcion', 'activo')->where('created_at', '<', $cutSql)
            ->get(['id_post', 'id_grupo', 'fecha_inscripcion'])->map(fn ($i) => ['id_post' => $i->id_post, 'id_grupo' => $i->id_grupo, 'fecha' => $i->fecha_inscripcion->format('Y-m-d')])->groupBy('id_grupo');
        $presence = ['presente' => 0, 'retraso' => 0, 'justificado' => 0, 'ausente' => 0];
        $opportunities = 0;
        $missing = 0;
        foreach ($sessions as $s) {
            $day = $s->inicio_at->setTimezone('America/La_Paz')->format('Y-m-d');
            foreach ($enrollments->get($s->id_grupo, collect())->filter(fn ($i) => $i['fecha'] <= $day)->unique('id_post') as $i) {
                $opportunities++;
                $a = $attendance->get($s->id_sesion.':'.$i['id_post']);
                if (! $a || ! array_key_exists($a->estado_asist, $presence)) {
                    $missing++;

                    continue;
                }$presence[$a->estado_asist]++;
            }
        }
        $registered = array_sum($presence);
        $physical = $presence['presente'] + $presence['retraso'];
        $obs = $physical + $presence['justificado'];
        $e = EvaluacionAplicada::where('estado_traza', 'FIJADA')->where('estado_eval_apl', 'finalizada')->whereIn('id_grupo_fijado', $groups)
            ->where('fecha_fin_eval_apl', '<', $cutSql)->where('updated_at', '<', $cutSql)->when($from, fn ($q) => $q->where('fecha_fin_eval_apl', '>=', $fromSql))->get(['id_eval_apl', 'id_post', 'id_prog_fijado', 'id_grupo_fijado', 'fecha_fin_eval_apl']);
        $rows = DB::table('evaluacion_preguntas_asignadas as a')->join('respuestas_evaluacion as r', fn ($j) => $j->on('r.id_eval_apl', '=', 'a.id_eval_apl')->on('r.id_preg', '=', 'a.id_preg'))
            ->join('materias as m', 'm.id_mat', '=', 'a.id_mat_asignada')->whereIn('a.id_eval_apl', $e->modelKeys())
            ->whereNull('r.deleted_at')->when($filters['id_mat'] ?? null, fn ($q, $m) => $q->where('a.id_mat_asignada', $m))
            ->select('a.id_eval_apl', 'a.id_preg', 'a.id_mat_asignada', 'a.id_tem_asignado', 'm.codigo_mat', 'm.nombre_mat', 'r.puntaje_obtenido_resp', 'a.puntaje_maximo_asignado')->get();
        $evals = $e->keyBy('id_eval_apl');
        $weeks = $e->mapWithKeys(fn ($v) => [$v->id_eval_apl => CarbonImmutable::parse($v->fecha_fin_eval_apl)->setTimezone('America/La_Paz')->startOfWeek()->format('Y-m-d')]);
        $series = $rows->groupBy(function ($r) use ($evals, $weeks) {
            $v = $evals[$r->id_eval_apl];

            return implode('|', [$v->id_prog_fijado, $v->id_grupo_fijado, $r->codigo_mat, $weeks[$v->id_eval_apl]]);
        })->map(function ($g, $key) use ($evals) {
            [$program,$group,$subject,$week] = explode('|', $key);
            $obtained = (float) $g->sum('puntaje_obtenido_resp');
            $maximum = (float) $g->sum('puntaje_maximo_asignado');
            $means = $g->groupBy('id_eval_apl')->map(fn ($items) => 100 * $items->sum('puntaje_obtenido_resp') / $items->sum('puntaje_maximo_asignado'));

            return ['id_prog' => (int) $program, 'id_grupo' => (int) $group, 'materia' => $subject, 'semana' => $week, 'respuestas' => $g->count(), 'evaluaciones' => $g->pluck('id_eval_apl')->unique()->count(), 'postulantes' => $g->pluck('id_eval_apl')->map(fn ($id) => $evals[$id]->id_post)->unique()->count(),
                'obtenido' => $obtained, 'maximo' => $maximum, 'porcentaje' => $maximum > 0 ? round(100 * $obtained / $maximum, 2) : null, 'promedio_evaluaciones' => round($means->avg(), 2), 'preguntas_distintas' => $g->pluck('id_preg')->unique()->count(), 'temas_distintos' => $g->pluck('id_tem_asignado')->filter()->unique()->count()];
        })->values();

        return ['naturaleza' => 'DESCRIPTIVO ACADÉMICO LOCAL · DATOS FICTICIOS', 'corte' => $cut->toISOString(), 'unidad_rendimiento' => '% de puntos (0–100)', 'series' => $series,
            'asistencia' => ['estados' => $presence, 'oportunidades' => $opportunities, 'registrados' => $registered, 'sin_registro' => $missing, 'presencia_n' => $physical, 'obs_n' => $obs, 'presencia_pct' => $registered ? round(100 * $physical / $registered, 2) : null, 'obs_pct' => $registered ? round(100 * $obs / $registered, 2) : null, 'sin_registro_pct' => $opportunities ? round(100 * $missing / $opportunities, 2) : null, 'sesiones' => $sessions->count()],
            'excluidos' => ['evaluaciones_legacy_o_abiertas' => 'No se atribuyen por última inscripción.', 'asistencias_sin_sesion' => AsistenciaAcademica::whereIn('id_grupo', $groups)->whereNull('id_sesion')->count()],
            'limites' => ['Presencia física = presente + retraso. OBS incluye justificados. Ausencia de registro no es ausencia física.', 'Asistencia: denominador de porcentajes de estados = registros válidos; falta de registro = oportunidades programadas verificables.', 'Universo de sesiones con inscripciones activas y fecha de alta anterior a la sesión; cambios de membresía no versionados limitan reconstrucción retrospectiva.', 'Cobertura mostrada = temas/preguntas distintos con respuestas; no equivale a dominio curricular completo.', 'Disponibilidad conservadora por created_at/updated_at; no hay versión retrospectiva de registros editados después del corte.']];
    }
}
