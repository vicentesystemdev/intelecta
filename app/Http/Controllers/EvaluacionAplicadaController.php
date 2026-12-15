<?php

namespace App\Http\Controllers;

use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\Actions\EnviarRespuestasEvaluacionAction;
use App\Domains\Resultados\Actions\IniciarEvaluacionAplicadaAction;
use App\Domains\Resultados\DTOs\EnviarEvaluacionData;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Repositories\EvaluacionAplicadaRepository;
use App\Domains\Resultados\Services\EvaluacionAplicadaService;
use App\Domains\Seguridad\Services\BitacoraService;
use App\Http\Requests\Resultados\EnviarRespuestasEvaluacionRequest;
use App\Http\Requests\Resultados\GuardarBorradorEvaluacionRequest;
use App\Http\Requests\Resultados\IniciarEvaluacionAplicadaRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EvaluacionAplicadaController extends Controller
{
    public function index(
        Request $request,
        EvaluacionAplicadaRepository $repository,
        EvaluacionAplicadaService $service,
    ): Response {
        $postulante = $request->user()->postulante;
        $habilitacion = $this->habilitacion($postulante);
        $schemaReady = Schema::hasTable('evaluaciones_aplicadas')
            && Schema::hasTable('respuestas_evaluacion');
        $evaluacion = null;
        $resultado = null;
        $historial = collect();
        $cierrePendiente = null;

        if ($schemaReady && $postulante) {
            $evaluacion = EvaluacionAplicada::query()
                ->where('id_post', $postulante->id_post)
                ->where('estado_eval_apl', 'en_progreso')
                ->when(
                    $request->integer('evaluacion'),
                    fn ($query, int $id) => $query->where('id_eval_apl', $id),
                )
                ->latest('id_eval_apl')
                ->first();

            $resultadoModel = null;
            if ($evaluacion && ! $request->integer('resultado')) {
                try {
                    if ($service->estaVencida($evaluacion)) {
                        $resultadoModel = $this->finalizar($evaluacion, $postulante, null, true, true);
                        $evaluacion = null;
                    }
                } catch (ValidationException $exception) {
                    $cierrePendiente = collect($exception->errors())->flatten()->first();
                }
            }
            $resultadoId = $request->integer('resultado')
                ?: (! $evaluacion ? $request->integer('evaluacion') : 0);
            $resultadoModel ??= EvaluacionAplicada::query()
                ->where('id_post', $postulante->id_post)
                ->where('estado_eval_apl', 'finalizada')
                ->when(
                    $resultadoId,
                    fn ($query, int $id) => $query->where('id_eval_apl', $id),
                    fn ($query) => $query->whereRaw('1 = 0'),
                )
                ->first();

            $historial = $repository->recentForPostulante($postulante->id_post);
            $evaluacion = $evaluacion
                ? $repository->portalEvaluation($evaluacion)
                : null;
            $resultado = $resultadoModel
                ? $repository->result($resultadoModel)
                : null;
        }

        return Inertia::render('Estudiante/Evaluaciones', [
            'postulanteVinculado' => (bool) $postulante,
            'habilitacionAcademica' => $habilitacion,
            'estructuraResultadosDisponible' => $schemaReady,
            'plantillas' => $repository->availableTemplates(),
            'evaluacionActiva' => $evaluacion,
            'resultado' => $resultado,
            'historial' => $historial,
            'cierrePendiente' => $cierrePendiente,
        ]);
    }

    public function iniciar(
        IniciarEvaluacionAplicadaRequest $request,
        PlantillaEvaluacion $plantilla,
        IniciarEvaluacionAplicadaAction $action,
        BitacoraService $bitacora,
    ): RedirectResponse {
        $this->ensureResultsSchema();
        $postulante = $request->user()->postulante;
        $this->ensureEnabled($postulante, $request->filled('id_sim'));
        $evaluacion = $action->execute(
            postulante: $postulante,
            plantilla: $plantilla,
            simulacroId: $request->validated('id_sim'),
            tipo: $request->validated('tipo_eval_apl'),
        );

        if ($evaluacion->wasRecentlyCreated) {
            $bitacora->registrar([
                'accion' => 'iniciar_evaluacion',
                'modulo' => 'Evaluaciones Aplicadas',
                'entidad' => 'evaluaciones_aplicadas',
                'entidad_id' => $evaluacion->id_eval_apl,
                'descripcion' => 'Un postulante inició una evaluación aplicada.',
                'valores_nuevos' => [
                    'id_post' => $postulante->id_post,
                    'id_plantilla' => $plantilla->id_plan,
                    'estado_eval_apl' => $evaluacion->estado_eval_apl,
                ],
            ]);
        }

        return to_route('estudiante.evaluaciones', [
            'evaluacion' => $evaluacion->id_eval_apl,
        ]);
    }

    public function enviar(
        Request $request,
        int $evaluacion,
    ): RedirectResponse {
        $this->ensureResultsSchema();
        abort_unless($request->user()?->hasRole('Estudiante'), 403);
        $postulante = $request->user()->postulante;
        if (! $postulante) {
            $this->ensureEnabled(null);
        }
        $evaluacion = $postulante->evaluacionesAplicadas()->findOrFail($evaluacion);
        $this->ensureEnabled($postulante, filled($evaluacion->id_sim));
        // Compatibilidad con el envío convencional anterior. El nuevo portal
        // finaliza el borrador confirmado sin reenviar selecciones locales.
        $validated = [];
        if ($request->has('respuestas')) {
            $rules = new EnviarRespuestasEvaluacionRequest;
            $validated = $request->validate($rules->rules(), $rules->messages());
        }
        $evaluacion = $this->finalizar($evaluacion, $postulante, EnviarEvaluacionData::fromArray($validated));

        return to_route('estudiante.evaluaciones', [
            'resultado' => $evaluacion->id_eval_apl,
        ])->with('success', 'La evaluación fue finalizada y calificada correctamente.');
    }

    public function guardarBorrador(
        GuardarBorradorEvaluacionRequest $request,
        int $evaluacion,
        EvaluacionAplicadaService $service,
    ): JsonResponse {
        $this->ensureResultsSchema();
        $postulante = $request->user()->postulante;
        $this->ensureEnabled($postulante);
        $evaluacion = $postulante->evaluacionesAplicadas()->findOrFail($evaluacion);
        $this->ensureEnabled($postulante, filled($evaluacion->id_sim));
        $resultado = $service->guardarBorrador($evaluacion, $postulante, $request->validated());

        return response()->json($resultado, $resultado['guardada'] ? 200 : 409);
    }

    public function cerrarVencida(Request $request, int $evaluacion): RedirectResponse|JsonResponse
    {
        $this->ensureResultsSchema();
        abort_unless($request->user()?->hasRole('Estudiante'), 403);
        $postulante = $request->user()->postulante;
        abort_unless($postulante, 404);
        $evaluacion = $postulante->evaluacionesAplicadas()->findOrFail($evaluacion);
        try {
            $evaluacion = $this->finalizar($evaluacion, $postulante, null, true);
        } catch (ValidationException $exception) {
            if (! $request->expectsJson()) {
                throw $exception;
            }
            $tiempo = null;
            try {
                $tiempo = app(EvaluacionAplicadaRepository::class)->tiempo($evaluacion->fresh());
            } catch (ValidationException) {
                // No inventar un plazo cuando ya no puede determinarse.
            }

            return response()->json(['errors' => $exception->errors(), 'tiempo' => $tiempo], 422);
        }
        if ($request->expectsJson()) {
            return response()->json(['id_eval_apl' => $evaluacion->id_eval_apl]);
        }

        return to_route('estudiante.evaluaciones', ['resultado' => $evaluacion->id_eval_apl])
            ->with('success', 'El plazo terminó. Se calificaron las respuestas guardadas.');
    }

    private function finalizar(
        EvaluacionAplicada $evaluacion,
        Postulante $postulante,
        ?EnviarEvaluacionData $data,
        bool $porVencimiento = false,
        bool $alAcceder = false,
    ): EvaluacionAplicada {
        return DB::transaction(function () use ($evaluacion, $postulante, $data, $porVencimiento, $alAcceder) {
            $bloqueada = app(EvaluacionAplicadaRepository::class)->lock($evaluacion);
            $anterior = $bloqueada->estado_eval_apl;
            $evaluacion = $porVencimiento
                ? app(EvaluacionAplicadaService::class)->cerrarVencida($bloqueada, $postulante, $alAcceder)
                : app(EnviarRespuestasEvaluacionAction::class)->execute($bloqueada, $postulante, $data);

            if ($anterior === 'en_progreso' && $evaluacion->estado_eval_apl === 'finalizada') {
                app(BitacoraService::class)->registrar([
                    'accion' => 'finalizar_evaluacion',
                    'modulo' => 'Evaluaciones Aplicadas',
                    'entidad' => 'evaluaciones_aplicadas',
                    'entidad_id' => $evaluacion->id_eval_apl,
                    'descripcion' => $porVencimiento
                        ? 'Evaluación finalizada por vencimiento'.($alAcceder ? ' detectado al siguiente acceso.' : '.')
                        : 'Un postulante finalizó y envió respuestas de una evaluación aplicada.',
                    'valores_nuevos' => [
                        'id_post' => $postulante->id_post,
                        'estado_eval_apl' => $evaluacion->estado_eval_apl,
                        'puntaje_total_eval_apl' => $evaluacion->puntaje_total_eval_apl,
                        'puntaje_maximo_eval_apl' => $evaluacion->puntaje_maximo_eval_apl,
                        'porcentaje_eval_apl' => $evaluacion->porcentaje_eval_apl,
                    ],
                ]);
            }

            return $evaluacion;
        });
    }

    private function habilitacion(?Postulante $postulante): ?HabilitacionAcademica
    {
        if (! $postulante || ! Schema::hasTable('habilitaciones_academicas')) {
            return null;
        }

        return HabilitacionAcademica::query()
            ->where('id_post', $postulante->id_post)
            ->latest('id_hab')
            ->first([
                'estado_hab',
                'motivo_hab',
                'habilitado_evaluaciones_hab',
                'habilitado_simulacros_hab',
                'habilitado_reportes_hab',
            ]);
    }

    private function ensureEnabled(?Postulante $postulante, bool $simulacro = false): void
    {
        if (! $postulante || $postulante->estado_post !== 'activo') {
            throw ValidationException::withMessages([
                'postulante' => 'Tu cuenta no está vinculada a un postulante académico activo.',
            ]);
        }

        $habilitacion = $this->habilitacion($postulante);

        if ($habilitacion?->habilitado_evaluaciones_hab === false) {
            throw ValidationException::withMessages([
                'habilitacion' => 'Tu acceso a evaluaciones se encuentra temporalmente restringido. Consulta con administración académica.',
            ]);
        }

        if ($simulacro && $habilitacion?->habilitado_simulacros_hab === false) {
            throw ValidationException::withMessages([
                'habilitacion' => 'Tu acceso a simulacros se encuentra temporalmente restringido. Consulta con administración académica.',
            ]);
        }
    }

    private function ensureResultsSchema(): void
    {
        if (
            ! Schema::hasTable('evaluaciones_aplicadas')
            || ! Schema::hasTable('respuestas_evaluacion')
        ) {
            throw ValidationException::withMessages([
                'evaluacion' => 'La estructura de resultados académicos todavía no está habilitada.',
            ]);
        }
    }
}
