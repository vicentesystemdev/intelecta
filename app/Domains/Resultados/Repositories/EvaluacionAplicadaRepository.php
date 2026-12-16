<?php

namespace App\Domains\Resultados\Repositories;

use App\Domains\Academico\Models\SimulacroProgramado;
use App\Domains\Academico\Services\AmbitoDocenteService;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\DTOs\EvaluacionAplicadaData;
use App\Domains\Resultados\DTOs\FijacionIntentoData;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Models\User;
use App\Support\Validation\AcademicDatePolicy;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class EvaluacionAplicadaRepository
{
    public function __construct(private readonly AmbitoDocenteService $ambito) {}

    public function simulacrosPara(?Postulante $postulante): Collection
    {
        if (! $postulante) {
            return collect();
        }

        return SimulacroProgramado::query()->where('estado_sim', 'programado')->whereNotNull('id_plantilla')
            ->whereDate('fecha_sim', '>=', AcademicDatePolicy::todayString())
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('inscripciones_academicas as insc')
                ->where('insc.id_post', $postulante->id_post)->where('insc.estado_inscripcion', 'activo')
                ->whereColumn('insc.id_prog', 'simulacros_programados.id_prog')
                ->where(fn ($group) => $group->whereNull('simulacros_programados.id_grupo')->orWhereColumn('insc.id_grupo', 'simulacros_programados.id_grupo')))
            ->orderBy('fecha_sim')->orderBy('hora_inicio_sim')->get()
            ->map(fn ($s) => [...$s->only(['id_sim', 'id_plantilla', 'titulo_sim', 'hora_inicio_sim', 'hora_fin_sim']),
                'fecha_sim' => $s->fecha_sim->format('Y-m-d'),
                'disponible_ahora' => AcademicDatePolicy::withinSimulationWindow($s->fecha_sim->format('Y-m-d'), $s->hora_inicio_sim, $s->hora_fin_sim)]);
    }

    public function findOpen(
        int $postulanteId,
        int $plantillaId,
        ?int $simulacroId = null,
        ?int $inscripcionId = null,
    ): ?EvaluacionAplicada {
        return EvaluacionAplicada::query()
            ->where('id_post', $postulanteId)
            ->where('id_plantilla', $plantillaId)
            ->where('id_sim', $simulacroId)
            ->where('estado_eval_apl', 'en_progreso')
            ->when($inscripcionId !== null, fn ($q) => $q->where(fn ($scope) => $scope->whereNull('estado_traza')->orWhere('id_insc_fijada', $inscripcionId)))
            ->latest('id_eval_apl')
            ->lockForUpdate()
            ->first();
    }

    public function create(EvaluacionAplicadaData $data): EvaluacionAplicada
    {
        $evaluacion = EvaluacionAplicada::create($data->toArray());
        $evaluacion->update([
            'codigo_eval_apl' => sprintf(
                'EVA-%s-%06d',
                now()->format('Y'),
                $evaluacion->id_eval_apl,
            ),
        ]);

        return $evaluacion->refresh();
    }

    public function lock(EvaluacionAplicada $evaluacion): EvaluacionAplicada
    {
        return EvaluacionAplicada::query()
            ->whereKey($evaluacion->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function availableTemplates(): Collection
    {
        return PlantillaEvaluacion::query()
            ->where('estado_plan', 'activa')
            ->whereHas('preguntas', fn (Builder $query) => $query->where('estado_preg', 'activo'))
            ->whereDoesntHave('preguntas', fn (Builder $query) => $query->where('estado_preg', '<>', 'activo'))
            ->withCount('preguntas')
            ->withSum('preguntas as puntaje_maximo', 'plantilla_preguntas.puntaje_pp')
            ->with('preguntas.tema.area.materia:id_mat,codigo_mat,nombre_mat')
            ->orderBy('nombre_plan')
            ->get()
            ->map(fn (PlantillaEvaluacion $plantilla) => [
                'id_plan' => $plantilla->id_plan,
                'nombre_plan' => $plantilla->nombre_plan,
                'descripcion_plan' => $plantilla->descripcion_plan,
                'objetivo_plan' => $plantilla->objetivo_plan,
                'duracion_minutos_plan' => $plantilla->duracion_minutos_plan,
                'dificultad_plan' => $plantilla->dificultad_plan,
                'preguntas_count' => $plantilla->preguntas_count,
                'puntaje_maximo' => round((float) ($plantilla->puntaje_maximo ?: 100), 2),
                'materias' => $plantilla->preguntas
                    ->pluck('tema.area.materia.nombre_mat')
                    ->filter()
                    ->unique()
                    ->values(),
            ]);
    }

    public function portalEvaluation(EvaluacionAplicada $evaluacion): array
    {
        $evaluacion->load([
            'plantilla.preguntas.tema.area.materia',
            'plantilla.preguntas.alternativas' => fn ($query) => $query
                ->where('estado_alt', 'activo')
                ->orderBy('orden_alt'),
            'respuestas',
        ]);

        if ($evaluacion->esFijada()) {
            $evaluacion->setRelation('plantilla', PlantillaEvaluacion::withTrashed()->findOrFail($evaluacion->id_plantilla));
            $evaluacion->plantilla->setRelation('preguntas', $this->preguntasFijadas($evaluacion));
        }

        return [
            'id_eval_apl' => $evaluacion->id_eval_apl,
            'codigo_eval_apl' => $evaluacion->codigo_eval_apl,
            'fecha_inicio_eval_apl' => $evaluacion->fecha_inicio_eval_apl,
            'estado_eval_apl' => $evaluacion->estado_eval_apl,
            'estado_traza' => $evaluacion->estado_traza,
            'contexto_academico' => $this->contexto($evaluacion),
            ...$this->tiempo($evaluacion),
            'borrador' => $evaluacion->respuestas->map(
                fn ($respuesta) => app(RespuestaEvaluacionRepository::class)->borradorPublico($respuesta),
            )->values(),
            'plantilla' => [
                'id_plan' => $evaluacion->plantilla->id_plan,
                'nombre_plan' => $evaluacion->plantilla->nombre_plan,
                'descripcion_plan' => $evaluacion->plantilla->descripcion_plan,
                'duracion_minutos_plan' => $evaluacion->esFijada() ? $evaluacion->duracion_segundos_fijada / 60 : $evaluacion->plantilla->duracion_minutos_plan,
            ],
            'preguntas' => $evaluacion->plantilla->preguntas->map(
                fn ($pregunta) => [
                    'id_preg' => $pregunta->id_preg,
                    'enunciado_preg' => $pregunta->enunciado_preg,
                    'tipo_preg' => $pregunta->tipo_preg,
                    'dificultad_preg' => $pregunta->dificultad_preg,
                    'materia' => $evaluacion->esFijada() ? ($pregunta->taxonomia_fijada['materia'] ?? 'Sin materia') : ($pregunta->tema?->area?->materia?->nombre_mat ?? 'Sin materia'),
                    'area' => $evaluacion->esFijada() ? ($pregunta->taxonomia_fijada['area'] ?? 'Sin área') : ($pregunta->tema?->area?->nombre_area ?? 'Sin área'),
                    'tema' => $evaluacion->esFijada() ? ($pregunta->taxonomia_fijada['tema'] ?? 'Sin clasificación') : ($pregunta->tema?->nombre_tem ?? 'Sin clasificación'),
                    'orden' => $pregunta->pivot?->orden_pp,
                    'puntaje' => (float) ($pregunta->pivot?->puntaje_pp ?: $pregunta->puntaje_preg),
                    'alternativas' => $pregunta->alternativas->map(fn ($alternativa) => [
                        'id_alt' => $alternativa->id_alt,
                        'letra_alt' => $alternativa->letra_alt,
                        'texto_alt' => $alternativa->texto_alt,
                    ])->values(),
                ],
            )->values(),
        ];
    }

    public function vencimiento(EvaluacionAplicada $evaluacion): Carbon
    {
        if ($evaluacion->esFijada()) {
            if (! $evaluacion->vence_at) {
                throw ValidationException::withMessages(['evaluacion' => 'Plazo FIJADA no verificable.']);
            }

            return $evaluacion->vence_at->copy();
        }
        $evaluacion->loadMissing('plantilla');
        if (! $evaluacion->plantilla || ! $evaluacion->fecha_inicio_eval_apl) {
            throw ValidationException::withMessages(['evaluacion' => 'No se puede determinar el plazo de la evaluación.']);
        }

        return $evaluacion->fecha_inicio_eval_apl->copy()
            ->addMinutes((int) ($evaluacion->plantilla->duracion_minutos_plan ?: 60));
    }

    public function tiempo(EvaluacionAplicada $evaluacion): array
    {
        $ahora = now();
        $vence = $this->vencimiento($evaluacion);

        return [
            'fecha_vencimiento' => $vence->toISOString(),
            'servidor_ahora' => $ahora->toISOString(),
            'segundos_restantes' => max(0, (int) ceil($ahora->diffInSeconds($vence, false))),
        ];
    }

    public function result(EvaluacionAplicada $evaluacion): array
    {
        $evaluacion->load([
            'plantilla:id_plan,nombre_plan',
            'respuestas.alternativa:id_alt,letra_alt,texto_alt',
            'respuestas.pregunta:id_preg,enunciado_preg,explicacion_preg,id_tem',
            'respuestas.pregunta.tema.area.materia',
        ]);
        $fijadas = $evaluacion->esFijada() ? collect(app(FijacionIntentoRepository::class)->leerFijada($evaluacion->id_eval_apl)->preguntas)->keyBy('id_preg') : collect();

        return [
            'id_eval_apl' => $evaluacion->id_eval_apl,
            'codigo_eval_apl' => $evaluacion->codigo_eval_apl,
            'contexto_academico' => $this->contexto($evaluacion),
            'plantilla' => $evaluacion->plantilla,
            'puntaje_total' => (float) $evaluacion->puntaje_total_eval_apl,
            'puntaje_maximo' => (float) $evaluacion->puntaje_maximo_eval_apl,
            'porcentaje' => (float) $evaluacion->porcentaje_eval_apl,
            'fecha_fin' => $evaluacion->fecha_fin_eval_apl,
            'tiempo_total_segundos' => $evaluacion->tiempo_total_segundos_eval_apl,
            'correctas' => $evaluacion->respuestas->where('es_correcta_resp', true)->count(),
            'total_preguntas' => $evaluacion->respuestas->count(),
            'respuestas' => $evaluacion->respuestas->map(fn ($respuesta) => [
                'id_resp_eval' => $respuesta->id_resp_eval,
                'enunciado' => $respuesta->pregunta?->enunciado_preg,
                'explicacion' => $respuesta->pregunta?->explicacion_preg,
                'materia' => $evaluacion->esFijada() ? ($fijadas[$respuesta->id_preg]['etiquetas']['materia'] ?? 'Sin materia') : ($respuesta->pregunta?->tema?->area?->materia?->nombre_mat ?? 'Sin materia'),
                'area' => $evaluacion->esFijada() ? ($fijadas[$respuesta->id_preg]['etiquetas']['area'] ?? 'Sin área') : ($respuesta->pregunta?->tema?->area?->nombre_area ?? 'Sin área'),
                'id_mat_asignada' => $fijadas[$respuesta->id_preg]['id_mat'] ?? null,
                'id_area_asignada' => $fijadas[$respuesta->id_preg]['id_area'] ?? null,
                'id_tem_asignado' => $fijadas[$respuesta->id_preg]['id_tem'] ?? null,
                'alternativa' => $respuesta->alternativa,
                'es_correcta' => $respuesta->es_correcta_resp,
                'puntaje_obtenido' => (float) $respuesta->puntaje_obtenido_resp,
                'puntaje_maximo' => (float) $respuesta->puntaje_maximo_resp,
            ])->values(),
        ];
    }

    public function contexto(EvaluacionAplicada $e): array
    {
        return $e->esFijada() ? ['estado' => 'VERIFICABLE_FIJADA', 'id_post' => $e->id_post, 'id_insc' => $e->id_insc_fijada,
            'id_mat' => $e->id_mat_fijada, 'id_prog' => $e->id_prog_fijado, 'id_grupo' => $e->id_grupo_fijado, 'id_sim' => $e->id_sim_fijado]
            : ['estado' => 'CONTEXTO_NO_VERIFICABLE'];
    }

    public function preguntasFijadas(EvaluacionAplicada $e): Collection
    {
        $d = app(FijacionIntentoRepository::class)->leerFijada($e->id_eval_apl);
        $models = Pregunta::withTrashed()->with(['alternativas', 'tema.area.materia'])->whereIn('id_preg', array_column($d->preguntas, 'id_preg'))->get()->keyBy('id_preg');

        return collect($d->preguntas)->mapWithKeys(function ($row) use ($models) {
            $q = $models->get($row['id_preg']);
            if (! $q) {
                throw ValidationException::withMessages(['evaluacion' => 'Pregunta fijada no recuperable.']);
            }
            $q->setRelation('pivot', new Pivot(['orden_pp' => $row['orden'], 'puntaje_pp' => FijacionIntentoData::decimal($row['centavos'])]));
            $q->setAttribute('taxonomia_fijada', $row['etiquetas']);

            return [$q->id_preg => $q];
        });
    }

    public function recentForPostulante(int $postulanteId, int $limit = 8): Collection
    {
        return EvaluacionAplicada::query()
            ->with('plantilla:id_plan,nombre_plan')
            ->where('id_post', $postulanteId)
            ->where('estado_eval_apl', 'finalizada')
            ->latest('fecha_fin_eval_apl')
            ->limit($limit)
            ->get();
    }

    public function paginateResults(array $filters, User $user, int $perPage = 15): LengthAwarePaginator
    {
        $teacher = $this->ambito->esDocenteRestringido($user, 'resultados.ver');

        $query = $this->ambito->evaluaciones(EvaluacionAplicada::query(), $user);
        if ($teacher) {
            $query->select([
                'id_eval_apl',
                'id_post',
                'id_plantilla',
                'id_sim',
                'codigo_eval_apl',
                'tipo_eval_apl',
                'fecha_inicio_eval_apl',
                'fecha_fin_eval_apl',
                'estado_eval_apl',
                'puntaje_total_eval_apl',
                'puntaje_maximo_eval_apl',
                'porcentaje_eval_apl',
                'tiempo_total_segundos_eval_apl',
                'intentos_eval_apl',
            ]);
        }

        return $query
            ->with([
                'postulante:id_post,nombres_post,apellidos_post',
                'plantilla:id_plan,nombre_plan',
                'simulacro:id_sim,titulo_sim',
            ])
            ->withCount([
                'respuestas',
                'respuestas as respuestas_correctas_count' => fn (Builder $query) => $query
                    ->where('es_correcta_resp', true),
            ])
            ->when($filters['buscar'] ?? null, function (Builder $query, string $search) use ($teacher) {
                $pattern = '%'.mb_strtolower(trim($search)).'%';
                $query->whereHas('postulante', fn (Builder $query) => $query
                    ->whereRaw("LOWER(CONCAT_WS(' ', nombres_post, apellidos_post)) LIKE ?", [$pattern])
                    ->when(! $teacher, fn (Builder $query) => $query
                        ->orWhereRaw("LOWER(COALESCE(ci_post, '')) LIKE ?", [$pattern])));
            })
            ->when(
                $filters['id_plantilla'] ?? null,
                fn (Builder $query, int|string $value) => $query->where('id_plantilla', $value),
            )
            ->when(
                $filters['estado_eval_apl'] ?? null,
                fn (Builder $query, string $value) => $query->where('estado_eval_apl', $value),
            )
            ->when(
                $filters['fecha_desde'] ?? null,
                fn (Builder $query, string $value) => $query->whereDate('fecha_fin_eval_apl', '>=', $value),
            )
            ->when(
                $filters['fecha_hasta'] ?? null,
                fn (Builder $query, string $value) => $query->whereDate('fecha_fin_eval_apl', '<=', $value),
            )
            ->latest('fecha_fin_eval_apl')
            ->latest('id_eval_apl')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function resultMetrics(User $user): array
    {
        $metrics = $this->ambito->evaluaciones(EvaluacionAplicada::query(), $user)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN estado_eval_apl = 'finalizada' THEN 1 ELSE 0 END) AS finalizadas")
            ->selectRaw("SUM(CASE WHEN estado_eval_apl = 'en_progreso' THEN 1 ELSE 0 END) AS en_progreso")
            ->selectRaw("AVG(CASE WHEN estado_eval_apl = 'finalizada' THEN porcentaje_eval_apl ELSE NULL END) AS promedio")
            ->first();

        return [
            'total' => (int) ($metrics?->total ?? 0),
            'finalizadas' => (int) ($metrics?->finalizadas ?? 0),
            'enProgreso' => (int) ($metrics?->en_progreso ?? 0),
            'promedio' => round((float) ($metrics?->promedio ?? 0), 2),
        ];
    }

    public function plantillasResultsOptions(User $user): Collection
    {
        return PlantillaEvaluacion::query()
            ->whereHas('evaluacionesAplicadas', fn (Builder $query) => $this->ambito->evaluaciones($query, $user))
            ->orderBy('nombre_plan')
            ->get(['id_plan', 'nombre_plan']);
    }

    public function plantillaPerteneceAlAmbito(User $user, int $plantillaId): bool
    {
        return $this->ambito->evaluaciones(EvaluacionAplicada::query(), $user)
            ->where('id_plantilla', $plantillaId)
            ->exists();
    }
}
