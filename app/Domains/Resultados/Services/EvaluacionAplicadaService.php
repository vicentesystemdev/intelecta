<?php

namespace App\Domains\Resultados\Services;

use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\SimulacroProgramado;
use App\Domains\Academico\Services\ContextoAcademicoService;
use App\Domains\Academico\Services\HabilitacionEfectivaService;
use App\Domains\Evaluaciones\Models\Alternativa;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Evaluaciones\Services\ConsistenciaEvaluacionService;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\DTOs\EnviarEvaluacionData;
use App\Domains\Resultados\DTOs\EvaluacionAplicadaData;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Repositories\EvaluacionAplicadaRepository;
use App\Domains\Resultados\Repositories\RespuestaEvaluacionRepository;
use App\Support\Validation\AcademicDatePolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EvaluacionAplicadaService
{
    public function __construct(
        private readonly EvaluacionAplicadaRepository $evaluaciones,
        private readonly RespuestaEvaluacionRepository $respuestas,
        private readonly ResultadoAcademicoService $resultados,
        private readonly ContextoAcademicoService $contexto,
        private readonly ConsistenciaEvaluacionService $consistencia,
    ) {}

    public function iniciar(
        Postulante $postulante,
        PlantillaEvaluacion $plantilla,
        ?int $simulacroId = null,
        ?string $tipo = null,
        bool $historica = false,
        ?int $inscripcionId = null,
    ): EvaluacionAplicada {
        return DB::transaction(function () use ($postulante, $plantilla, $simulacroId, $tipo, $historica, $inscripcionId) {
            $cobertura = app(FijacionIntentoService::class)->bloquearEscritor();
            // Orden global del contexto compartido: Simulacro -> Grupo -> Programa ->
            // Postulante -> Plantilla. Dentro de cada tipo se bloquea por PK ascendente.
            // Las operaciones sin alguno de estos recursos conservan el orden relativo.
            $simulacro = $simulacroId
                ? $this->bloquearContextoSimulacro($simulacroId, $plantilla, $historica)
                : null;

            $postulante = Postulante::query()
                ->whereKey($postulante->getKey())
                ->lockForUpdate()
                ->first();

            if (! $postulante || $postulante->estado_post !== 'activo') {
                throw ValidationException::withMessages([
                    'postulante' => 'El postulante no está habilitado para iniciar una evaluación.',
                ]);
            }

            $plantilla = PlantillaEvaluacion::query()
                ->whereKey($plantilla->getKey())
                ->lockForUpdate()
                ->first();

            if (! $plantilla) {
                throw ValidationException::withMessages([
                    'plantilla' => 'La plantilla seleccionada no está disponible para aplicación.',
                ]);
            }

            if ($simulacro) {
                $this->validarInscripcionSimulacro($simulacro, $postulante);
            }
            if (! $historica) {
                app(HabilitacionEfectivaService::class)->autorizar($postulante, $simulacroId ? 'simulacros' : 'evaluaciones', $simulacroId, $inscripcionId);
            }

            $open = $this->evaluaciones->findOpen(
                $postulante->id_post,
                $plantilla->id_plan,
                $simulacroId,
                $inscripcionId,
            );
            if ($open) {
                if ($inscripcionId && $open->esFijada() && $open->id_insc_fijada !== $inscripcionId) {
                    throw ValidationException::withMessages(['evaluacion' => 'El intento abierto pertenece a otro contexto; no se crea un circuito paralelo.']);
                }

                return $open;
            }

            $preguntas = $this->consistencia->validarPlantillaAplicable($plantilla);
            if ($cobertura) {
                if ($historica) {
                    throw ValidationException::withMessages(['evaluacion' => 'No se crean históricos tras el corte.']);
                }
                $hab = app(HabilitacionEfectivaService::class)->contextual($postulante, $simulacroId, true, $inscripcionId);
                if (! $hab) {
                    throw ValidationException::withMessages(['contexto' => 'Debe seleccionarse una inscripción verificable.']);
                }
                if ($simulacro && ! AcademicDatePolicy::withinSimulationWindow($simulacro->fecha_sim?->format('Y-m-d'), $simulacro->hora_inicio_sim, $simulacro->hora_fin_sim)) {
                    throw ValidationException::withMessages(['id_sim' => 'El simulacro está fuera de su ventana.']);
                }

                return app(FijacionIntentoService::class)->fijar($postulante->id_post, $plantilla->id_plan, $hab->id_insc, $cobertura, $simulacroId);
            }

            $maximo = round((float) $preguntas->sum(
                fn ($pregunta) => (float) ($pregunta->pivot?->puntaje_pp ?: $pregunta->puntaje_preg),
            ), 2);
            if (! $historica) {
                app(HabilitacionEfectivaService::class)->autorizar($postulante, $simulacroId ? 'simulacros' : 'evaluaciones', $simulacroId, $inscripcionId);
            }

            if ($simulacro && ! $historica && ! AcademicDatePolicy::withinSimulationWindow($simulacro->fecha_sim?->format('Y-m-d'), $simulacro->hora_inicio_sim, $simulacro->hora_fin_sim)) {
                throw ValidationException::withMessages(['id_sim' => 'El simulacro está fuera de su ventana de rendición.']);
            }

            return $this->evaluaciones->create(new EvaluacionAplicadaData(
                postulanteId: $postulante->id_post,
                plantillaId: $plantilla->id_plan,
                simulacroId: $simulacroId,
                tipo: $tipo ?: $plantilla->dificultad_plan,
                puntajeMaximo: $maximo > 0 ? $maximo : 100,
            ));
        }, 3);
    }

    public function guardarBorrador(
        EvaluacionAplicada $evaluacion,
        Postulante $postulante,
        array $seleccion,
    ): array {
        return DB::transaction(function () use ($evaluacion, $postulante, $seleccion) {
            $evaluacion = $this->bloquearOperacion($evaluacion);
            $this->asegurarPropietario($evaluacion, $postulante);
            if ($evaluacion->estado_eval_apl !== 'en_progreso') {
                throw ValidationException::withMessages(['evaluacion' => 'La evaluación ya no admite respuestas.']);
            }
            $plantilla = $this->bloquearPlantilla($evaluacion);
            if ($this->estaVencida($evaluacion)) {
                throw ValidationException::withMessages(['evaluacion' => 'El plazo terminó. No se admiten más cambios.']);
            }
            app(HabilitacionEfectivaService::class)->autorizar($postulante, $evaluacion->id_sim ? 'simulacros' : 'evaluaciones', $evaluacion->id_sim, $evaluacion->esFijada() ? $evaluacion->id_insc_fijada : null);
            $preguntas = $this->preguntasVigentes($evaluacion, $plantilla);
            $pregunta = $preguntas->get((int) $seleccion['id_preg']);
            $alternativa = $pregunta?->alternativas->firstWhere('id_alt', (int) $seleccion['id_alt']);
            if (! $pregunta || ! $alternativa || $alternativa->estado_alt !== 'activo') {
                throw ValidationException::withMessages(['respuestas' => 'La pregunta o alternativa no pertenece a la evaluación o no está activa.']);
            }
            $this->validarSemantica($preguntas, $evaluacion->esFijada());
            if ($this->estaVencida($evaluacion)) {
                throw ValidationException::withMessages(['evaluacion' => 'El plazo terminó. No se admiten más cambios.']);
            }

            app(HabilitacionEfectivaService::class)->autorizar($postulante, $evaluacion->id_sim ? 'simulacros' : 'evaluaciones', $evaluacion->id_sim, $evaluacion->esFijada() ? $evaluacion->id_insc_fijada : null);

            return [
                ...$this->respuestas->guardarBorrador(
                    $evaluacion, $pregunta->id_preg, $alternativa->id_alt, (int) $seleccion['version'],
                ),
                'tiempo' => $this->evaluaciones->tiempo($evaluacion),
            ];
        });
    }

    public function estaVencida(EvaluacionAplicada $evaluacion): bool
    {
        return now()->greaterThanOrEqualTo($this->evaluaciones->vencimiento($evaluacion));
    }

    public function cerrarVencida(
        EvaluacionAplicada $evaluacion,
        Postulante $postulante,
        bool $alAcceder = false,
    ): EvaluacionAplicada {
        return DB::transaction(function () use ($evaluacion, $postulante, $alAcceder) {
            $evaluacion = $this->bloquearOperacion($evaluacion);
            $this->asegurarPropietario($evaluacion, $postulante);
            if ($evaluacion->estado_eval_apl === 'finalizada') {
                return $evaluacion;
            }
            $this->bloquearPlantilla($evaluacion);
            if (! $this->estaVencida($evaluacion)) {
                throw ValidationException::withMessages(['evaluacion' => 'El plazo de la evaluación aún no terminó.']);
            }

            return $this->enviar(
                $evaluacion, $postulante, new EnviarEvaluacionData([], null),
                $alAcceder ? 'acceso diferido' : 'temporizador',
            );
        });
    }

    public function enviar(
        EvaluacionAplicada $evaluacion,
        Postulante $postulante,
        EnviarEvaluacionData $data,
        string $deteccion = 'envío',
    ): EvaluacionAplicada {
        return DB::transaction(function () use ($evaluacion, $postulante, $data, $deteccion) {
            $evaluacion = $this->bloquearOperacion($evaluacion);
            $this->asegurarPropietario($evaluacion, $postulante);
            if ($evaluacion->estado_eval_apl === 'finalizada') {
                return $evaluacion;
            }
            if ($evaluacion->estado_eval_apl !== 'en_progreso') {
                throw ValidationException::withMessages(['evaluacion' => 'La evaluación no admite nuevas respuestas.']);
            }

            $plantilla = $this->bloquearPlantilla($evaluacion);
            $preguntas = $this->preguntasVigentes($evaluacion, $plantilla);
            $vencida = $this->estaVencida($evaluacion);
            // PT02: cerrar un intento vencido no concede acceso ni admite respuestas nuevas.
            if (! $vencida) {
                app(HabilitacionEfectivaService::class)->autorizar($postulante, $evaluacion->id_sim ? 'simulacros' : 'evaluaciones', $evaluacion->id_sim, $evaluacion->esFijada() ? $evaluacion->id_insc_fijada : null);
            }
            $persistidas = $evaluacion->respuestas()->withTrashed()->get()->keyBy('id_preg');
            if ($persistidas->contains(fn ($respuesta) => $respuesta->trashed())
                || $persistidas->keys()->diff($preguntas->keys())->isNotEmpty()) {
                throw ValidationException::withMessages(['evaluacion' => 'La evaluación cambió y no puede finalizarse de forma consistente.']);
            }
            // Después del plazo solo se califican las selecciones ya confirmadas.
            $enviadas = collect($vencida ? [] : $data->respuestas)->keyBy('preguntaId');
            if ($enviadas->keys()->diff($preguntas->keys())->isNotEmpty()) {
                throw ValidationException::withMessages(['respuestas' => 'Una o más preguntas no pertenecen a la plantilla aplicada.']);
            }
            if (! $vencida && $persistidas->isEmpty() && $enviadas->isEmpty()) {
                throw ValidationException::withMessages(['respuestas' => 'Debe guardar al menos una respuesta antes de finalizar.']);
            }
            if ($persistidas->isNotEmpty()) {
                foreach ($enviadas as $id => $enviada) {
                    $guardada = $persistidas->get($id);
                    if (! $guardada || $guardada->id_alt !== $enviada->alternativaId
                        || $guardada->respuesta_texto_resp !== $enviada->respuestaTexto) {
                        throw ValidationException::withMessages(['respuestas' => 'Las respuestas guardadas cambiaron. Recargue antes de finalizar.']);
                    }
                }
            }

            $selecciones = [];
            foreach ($preguntas as $pregunta) {
                $guardada = $persistidas->get($pregunta->id_preg);
                $enviada = $enviadas->get($pregunta->id_preg);
                $alternativaId = $guardada?->id_alt
                    ?? ($persistidas->isEmpty() ? $enviada?->alternativaId : null);
                $alternativa = $alternativaId
                    ? $pregunta->alternativas->firstWhere('id_alt', $alternativaId)
                    : null;
                if ($alternativaId && (! $alternativa || $alternativa->estado_alt !== 'activo')) {
                    throw ValidationException::withMessages(['respuestas' => 'Una alternativa seleccionada no pertenece a su pregunta o ya no está activa.']);
                }
                $selecciones[$pregunta->id_preg] = [$guardada, $enviada, $alternativa];
            }
            $this->validarSemantica($preguntas, $evaluacion->esFijada());

            if (! $vencida && $this->estaVencida($evaluacion)) {
                return $this->enviar($evaluacion, $postulante, new EnviarEvaluacionData([], null), $deteccion);
            }
            if (! $vencida) {
                app(HabilitacionEfectivaService::class)->autorizar($postulante, $evaluacion->id_sim ? 'simulacros' : 'evaluaciones', $evaluacion->id_sim, $evaluacion->esFijada() ? $evaluacion->id_insc_fijada : null);
            }

            foreach ($preguntas as $pregunta) {
                [$guardada, $enviada, $alternativa] = $selecciones[$pregunta->id_preg];
                $maximo = round((float) ($pregunta->pivot?->puntaje_pp ?: $pregunta->puntaje_preg), 2);
                $correcta = (bool) ($alternativa?->es_correcta_alt ?? false);
                $this->respuestas->save($evaluacion, [
                    'id_preg' => $pregunta->id_preg,
                    'id_alt' => $alternativa?->id_alt,
                    'respuesta_texto_resp' => $guardada?->respuesta_texto_resp ?? $enviada?->respuestaTexto,
                    'es_correcta_resp' => $correcta,
                    'puntaje_obtenido_resp' => $correcta ? $maximo : 0,
                    'puntaje_maximo_resp' => $maximo,
                    'tiempo_segundos_resp' => $guardada?->tiempo_segundos_resp ?? $enviada?->tiempoSegundos,
                    'intentos_resp' => $guardada?->intentos_resp ?? $enviada?->intentos ?? 1,
                    'orden_resp' => $pregunta->pivot?->orden_pp,
                ]);
            }

            $evaluacion = $this->resultados->recalculate($evaluacion);
            $ahora = now();
            $limite = $evaluacion->esFijada() ? $evaluacion->duracion_segundos_fijada : (int) ($plantilla->duracion_minutos_plan ?: 60) * 60;
            $evaluacion->update([
                'estado_eval_apl' => 'finalizada',
                // El cierre diferido conserva su instante real, no una fecha pasada simulada.
                'fecha_fin_eval_apl' => $ahora,
                'tiempo_total_segundos_eval_apl' => min(
                    $limite, max(0, (int) $evaluacion->fecha_inicio_eval_apl->diffInSeconds($ahora)),
                ),
                'observacion_eval_apl' => $vencida
                    ? trim(($evaluacion->observacion_eval_apl ?? '')."\nCierre por vencimiento detectado por {$deteccion}; cierre efectivo ".$ahora->toISOString())
                    : $evaluacion->observacion_eval_apl,
            ]);
            $evaluacion = $evaluacion->refresh();
            $this->resultados->updatePerformance($evaluacion);

            return $evaluacion;
        });
    }

    private function asegurarPropietario(EvaluacionAplicada $evaluacion, Postulante $postulante): void
    {
        if ($evaluacion->id_post !== $postulante->id_post) {
            throw ValidationException::withMessages(['evaluacion' => 'La evaluación no pertenece al postulante autenticado.']);
        }
    }

    private function bloquearPlantilla(EvaluacionAplicada $evaluacion): PlantillaEvaluacion
    {
        $plantilla = PlantillaEvaluacion::withTrashed()->whereKey($evaluacion->id_plantilla)->lockForUpdate()->firstOrFail();
        $evaluacion->setRelation('plantilla', $plantilla);

        return $plantilla;
    }

    private function preguntasVigentes(EvaluacionAplicada $evaluacion, PlantillaEvaluacion $plantilla): Collection
    {
        if ($evaluacion->esFijada()) {
            return $this->evaluaciones->preguntasFijadas($evaluacion);
        }
        $preguntas = $plantilla->preguntas()->withTrashed()
            ->with(['tema.area.materia', 'alternativas'])->lockForUpdate()->get()->keyBy('id_preg');
        if ($plantilla->estado_plan !== 'activa' || $plantilla->trashed()
            || $preguntas->isEmpty()
            || $preguntas->contains(fn ($pregunta) => $pregunta->estado_preg !== 'activo' || $pregunta->trashed())) {
            throw ValidationException::withMessages(['evaluacion' => 'La evaluación cambió y no puede finalizarse de forma consistente.']);
        }
        $maximo = round((float) $preguntas->sum(
            fn ($pregunta) => (float) ($pregunta->pivot?->puntaje_pp ?: $pregunta->puntaje_preg),
        ), 2);
        if (abs($maximo - (float) $evaluacion->puntaje_maximo_eval_apl) > 0.001) {
            throw ValidationException::withMessages(['evaluacion' => 'La evaluación cambió y no puede finalizarse de forma consistente.']);
        }

        return $preguntas;
    }

    private function validarSemantica(Collection $preguntas, bool $fijada = false): void
    {
        if ($fijada) {
            return;
        } // STOP-02 protege semántica; baja del banco no invalida el contrato.
        try {
            foreach ($preguntas as $pregunta) {
                $this->consistencia->validarPreguntaAplicable($pregunta);
            }
        } catch (ValidationException) {
            throw ValidationException::withMessages(['evaluacion' => 'La evaluación cambió y no puede finalizarse de forma consistente.']);
        }

    }

    /** Mismo orden para borrador/cierre y controlador: época, contexto, plantilla, preguntas, alternativas, intento. */
    public function bloquearOperacion(EvaluacionAplicada $e): EvaluacionAplicada
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Operación fuera de TX.');
        }
        app(FijacionIntentoService::class)->bloquearLectura($e);
        if ($e->id_sim) {
            $sim = SimulacroProgramado::whereKey($e->id_sim)->lockForUpdate()->firstOrFail();
            if ($sim->id_grupo) {
                DB::table('grupos_academicos')->where('id_grupo', $sim->id_grupo)->lockForUpdate()->first();
            }
            DB::table('programas_academicos')->where('id_prog', $sim->id_prog)->lockForUpdate()->first();
        }
        $p = Postulante::whereKey($e->id_post)->lockForUpdate()->firstOrFail();
        app(HabilitacionEfectivaService::class)->contextual($p, $e->id_sim, true, $e->esFijada() ? $e->id_insc_fijada : null);
        $plan = PlantillaEvaluacion::withTrashed()->whereKey($e->id_plantilla)->lockForUpdate()->firstOrFail();
        $ids = $e->esFijada()
            ? DB::table('evaluacion_preguntas_asignadas')->where('id_eval_apl', $e->id_eval_apl)->pluck('id_preg')
            : $plan->preguntas()->withTrashed()->pluck('preguntas.id_preg');
        Pregunta::withTrashed()->whereIn('id_preg', $ids)->orderBy('id_preg')->lockForUpdate()->get();
        Alternativa::whereIn('id_preg', $ids)->orderBy('id_preg')->orderBy('id_alt')->lockForUpdate()->get();

        return $this->evaluaciones->lock($e);
    }

    private function bloquearContextoSimulacro(
        int $simulacroId,
        PlantillaEvaluacion $plantilla,
        bool $historica,
    ): SimulacroProgramado {
        $simulacro = SimulacroProgramado::query()
            ->whereKey($simulacroId)
            ->lockForUpdate()
            ->first();

        if (! $simulacro || (! $historica && $simulacro->estado_sim !== 'programado')) {
            throw ValidationException::withMessages([
                'id_sim' => 'El simulacro no está disponible para iniciar un nuevo intento.',
            ]);
        }

        if (! $historica && ! AcademicDatePolicy::withinSimulationWindow($simulacro->fecha_sim?->format('Y-m-d'), $simulacro->hora_inicio_sim, $simulacro->hora_fin_sim)) {
            throw ValidationException::withMessages(['id_sim' => 'El simulacro está fuera de su ventana de rendición.']);
        }

        if ($simulacro->id_plantilla !== $plantilla->id_plan) {
            throw ValidationException::withMessages([
                'id_sim' => 'El simulacro no corresponde a la plantilla seleccionada.',
            ]);
        }

        if ($simulacro->id_grupo) {
            $this->contexto->grupoOperativo($simulacro->id_grupo, $simulacro->id_prog, true);
        }

        $this->contexto->programaOperativo($simulacro->id_prog, true);

        return $simulacro;
    }

    private function validarInscripcionSimulacro(
        SimulacroProgramado $simulacro,
        Postulante $postulante,
    ): void {

        $inscrito = InscripcionAcademica::query()
            ->where('id_post', $postulante->id_post)
            ->where('id_prog', $simulacro->id_prog)
            ->where('estado_inscripcion', 'activo')
            ->when(
                $simulacro->id_grupo,
                fn ($query, int $grupoId) => $query->where('id_grupo', $grupoId),
            )
            ->exists();

        if (! $inscrito) {
            throw ValidationException::withMessages([
                'id_sim' => 'El simulacro no pertenece al contexto académico activo del postulante.',
            ]);
        }
    }
}
