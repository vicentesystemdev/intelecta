<?php

namespace App\Domains\LearningAnalytics\Services;

use App\Domains\Cat\Models\IntentoCat;
use App\Domains\Evaluaciones\Models\Materia;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class DistractorDescriptivoService
{
    public function __construct(private PanelAcademicoService $panel) {}

    public function calcular(User $user, array $filters = []): array
    {
        abort_unless($user->can('resultados.ver'), 403);
        $groups = $this->panel->grupos($user, $filters);
        if (! empty($filters['id_mat']) && Materia::whereKey($filters['id_mat'])->value('codigo_mat') !== 'MAT') {
            return ['materia' => 'MAT', 'naturaleza' => 'DESCRIPTIVO EXPERIMENTAL · solo Matemática',
                'denominador' => 'El filtro seleccionado corresponde a otra materia. Los distractores se analizan exclusivamente para Matemática.',
                'items' => [], 'patrones_por_tema' => [], 'limites' => ['No se muestran respuestas de Matemática como si pertenecieran a la materia seleccionada.']];
        }
        $buckets = [];
        $from = isset($filters['desde']) ? CarbonImmutable::parse($filters['desde'], 'America/La_Paz')->utc()->format('Y-m-d H:i:s.u') : null;
        $until = isset($filters['hasta']) ? CarbonImmutable::parse($filters['hasta'], 'America/La_Paz')->addDay()->utc()->format('Y-m-d H:i:s.u') : null;
        $evals = EvaluacionAplicada::where('estado_traza', 'FIJADA')->where('estado_eval_apl', 'finalizada')->whereIn('id_grupo_fijado', $groups)
            ->when($from, fn ($q) => $q->where('fecha_fin_eval_apl', '>=', $from))->when($until, fn ($q) => $q->where('fecha_fin_eval_apl', '<', $until))->get();
        // Lecturas por lote: el número de consultas no crece por cada intento.
        // La versión sigue incluyendo la composición completa, también en instrumentos mixtos.
        $allAssignments = DB::table('evaluacion_preguntas_asignadas as a')->join('materias as m', 'm.id_mat', '=', 'a.id_mat_asignada')
            ->whereIn('a.id_eval_apl', $evals->modelKeys())->orderBy('a.orden_asignado')->select('a.*', 'm.codigo_mat')->get();
        $byEvaluation = $allAssignments->groupBy('id_eval_apl');
        $responsesByEvaluation = DB::table('respuestas_evaluacion')->whereIn('id_eval_apl', $evals->modelKeys())->whereNull('deleted_at')->get()->groupBy('id_eval_apl');
        $alternatives = DB::table('alternativas')->whereIn('id_preg', $allAssignments->where('codigo_mat', 'MAT')->pluck('id_preg')->unique())
            ->orderBy('id_alt')->get()->groupBy('id_preg')->map(fn ($rows) => $rows->map(fn ($x) => (array) $x)->all());
        foreach ($evals as $e) {
            $composition = $byEvaluation->get($e->id_eval_apl, collect());
            $assignments = $composition->where('codigo_mat', 'MAT');
            $responses = $responsesByEvaluation->get($e->id_eval_apl, collect())->keyBy('id_preg');
            // Huella exacta de asignación, independiente de ediciones posteriores de plantilla.
            $version = hash('sha256', json_encode($composition->map(fn ($a) => (object) ['id_preg' => $a->id_preg, 'orden_asignado' => $a->orden_asignado, 'puntaje_maximo_asignado' => $a->puntaje_maximo_asignado])->values()->all()));
            foreach ($assignments as $a) {
                $alts = $alternatives->get($a->id_preg, []);
                $key = 'convencional:'.$e->id_prog_fijado.':'.$e->id_grupo_fijado.':'.$e->id_plantilla.':'.$version.':'.$a->id_preg;
                $this->add($buckets, $key, 'convencional', 'Plantilla '.$e->id_plantilla.' · programa '.$e->id_prog_fijado.' / grupo '.$e->id_grupo_fijado, $version, $a->id_preg, $a->id_tem_asignado, $alts, $responses[$a->id_preg]->id_alt ?? null, $e->id_post, true);
            }
        }
        $cat = IntentoCat::with('respuestas')->whereIn('estado', ['finalizada', 'vencida'])->when($from, fn ($q) => $q->where('finalizado_en', '>=', $from))->when($until, fn ($q) => $q->where('finalizado_en', '<', $until))->get();
        foreach ($cat as $e) {
            if (! in_array($e->snapshot['contexto']['id_grupo'] ?? null, $groups, true)) {
                continue;
            }
            $items = collect($e->snapshot['items'])->keyBy('id_preg');
            foreach ($e->respuestas as $response) {
                $item = $items[$response->id_preg] ?? null;
                if (! $item) {
                    continue;
                }
                $version = ($e->snapshot['version'] ?? '?').':'.$e->snapshot['version_parametros'].':'.hash('sha256', json_encode($e->snapshot['items']));
                $key = 'adaptativa:'.($e->snapshot['contexto']['id_prog'] ?? '?').':'.($e->snapshot['contexto']['id_grupo'] ?? '?').':'.$e->id_instrumento_cat.':'.$version.':'.$response->id_preg;
                $alts = array_map(fn ($a) => ['id_alt' => $a['id_alt'], 'letra_alt' => $a['letra'], 'texto_alt' => $a['texto'], 'es_correcta_alt' => $a['correcta']], $item['alternativas']);
                $this->add($buckets, $key, 'adaptativa', 'CAT '.$e->id_instrumento_cat.' · programa '.($e->snapshot['contexto']['id_prog'] ?? '?').' / grupo '.($e->snapshot['contexto']['id_grupo'] ?? '?'), $version, $response->id_preg, $item['id_tem'], $alts, $response->id_alt, $e->id_post, false);
            }
        }
        $criteria = DB::table('distractor_clasificaciones')->get()->keyBy('id_alt');
        $patterns = [];
        foreach ($buckets as &$b) {
            $b['postulantes_unicos'] = count($b['personas']);
            unset($b['personas']);
            $incorrect = [];
            $unclassified = 0;
            foreach ($b['alternativas'] as &$a) {
                $a['porcentaje'] = $b['validas'] ? round(100 * $a['selecciones'] / $b['validas'], 2) : null;
                $a['criterio'] = $criteria[$a['id_alt']] ?? null;
                if (! $a['correcta'] && $a['criterio'] && $a['selecciones'] > 0) {
                    $k = implode('|', [$b['modalidad'], $b['instrumento'], $b['version'], $b['id_tem'], $a['criterio']->categoria]);
                    $patterns[$k] ??= ['modalidad' => $b['modalidad'], 'instrumento' => $b['instrumento'], 'version' => $b['version'], 'id_tem' => $b['id_tem'], 'categoria' => $a['criterio']->categoria, 'selecciones' => 0, 'preguntas' => [], 'personas' => []];
                    $patterns[$k]['selecciones'] += $a['selecciones'];
                    $patterns[$k]['preguntas'][$b['id_preg']] = true;
                    $patterns[$k]['personas'] += ($a['personas'] ?? []);
                }
                $a['postulantes_unicos'] = count($a['personas'] ?? []);
                unset($a['personas']);
                if (! $a['correcta']) {
                    $incorrect[$a['id_alt']] = $a['selecciones'];
                    if (! $a['criterio']) {
                        $unclassified += $a['selecciones'];
                    }
                }
            }unset($a);
            $top = $incorrect ? max($incorrect) : 0;
            $b['distractores_dominantes'] = $top > 0 ? array_keys(array_filter($incorrect, fn ($n) => $n === $top)) : [];
            $b['empate'] = count($b['distractores_dominantes']) > 1;
            $b['poco_seleccionados'] = array_keys(array_filter($incorrect, fn ($n) => $n === 0));
            $b['selecciones_sin_clasificar'] = $unclassified;
            $b['presentaciones_verificadas'] = null;
            $b['limite_exposicion'] = 'No se registra visualización efectiva. Asignación convencional y respuesta CAT no se convierten en exposición.';
        }unset($b);

        return ['materia' => 'MAT', 'naturaleza' => 'DESCRIPTIVO EXPERIMENTAL · no diagnóstico cognitivo ni calibración', 'denominador' => 'Respuestas válidas con alternativa seleccionada por pregunta, modalidad y versión. Omisiones separadas.', 'items' => array_values($buckets), 'patrones_por_tema' => array_values(array_map(function ($p) {
            $p['preguntas_distintas'] = count($p['preguntas']);
            $p['postulantes_unicos'] = count($p['personas']);
            unset($p['preguntas'],$p['personas']);

            return $p;
        }, $patterns)), 'limites' => ['Poco seleccionado significa cero selecciones observadas, sin umbral institucional inventado.', 'No se mezclan instrumentos/versiones ni modalidades. Solo intentos cerrados; reenvíos técnicos no añaden respuestas.', 'CAT: el pool completo no equivale a preguntas presentadas; omisiones sin evidencia de presentación no se cuantifican.']];
    }

    private function add(array &$b, string $key, string $mode, string $instrument, string $version, int $question, ?int $topic, array $alts, ?int $selected, int $post, bool $assigned): void
    {
        if (! isset($b[$key])) {
            $b[$key] = ['modalidad' => $mode, 'instrumento' => $instrument, 'version' => $version, 'id_preg' => $question, 'id_tem' => $topic, 'validas' => 0, 'omitidas' => $assigned ? 0 : null, 'asignaciones' => $assigned ? 0 : null, 'personas' => [],
                'alternativas' => array_map(fn ($a) => ['personas' => [], 'id_alt' => $a['id_alt'], 'letra' => $a['letra_alt'], 'texto' => $a['texto_alt'], 'correcta' => (bool) $a['es_correcta_alt'], 'selecciones' => 0], $alts)];
        }
        $row = &$b[$key];
        $row['personas'][$post] = true;
        if ($assigned) {
            $row['asignaciones']++;
        }
        if ($selected === null) {
            if ($assigned) {
                $row['omitidas']++;
            }

            return;
        }
        foreach ($row['alternativas'] as &$a) {
            if ($a['id_alt'] === $selected) {
                $a['selecciones']++;
                $a['personas'][$post] = true;
                $row['validas']++;

                return;
            }
        }
        throw new \LogicException('Respuesta no pertenece a la versión del ítem; no publicar distribución.');
    }
}
