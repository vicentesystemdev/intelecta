<?php

namespace App\Http\Controllers\Analisis;

use App\Domains\LearningAnalytics\DTOs\IndicadorData;
use App\Domains\LearningAnalytics\Services\IndicadorSeguimientoService;
use App\Domains\LearningAnalytics\Services\RendimientoMateriaService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Analisis\FiltroObservatorioRequest;
use Inertia\Inertia;
use Inertia\Response;

class ObservatorioController extends Controller
{
    public function __invoke(FiltroObservatorioRequest $request, IndicadorSeguimientoService $asistencia, RendimientoMateriaService $rendimiento): Response
    {
        $access = $request->secciones();
        $fixtures = IndicadorData::permiteFixtures();
        $filters = array_filter($request->validated(), fn ($value) => $value !== null && $value !== '');
        $sections = [];
        if ($access['asistencia']) {
            $sections['asistencia'] = $asistencia->calcular($request->user(), $filters);
        }
        if ($access['rendimiento']) {
            $sections['rendimiento'] = $rendimiento->calcular($request->user(), $filters);
        }

        return Inertia::render('Analisis/Observatorio/Index', [
            'secciones' => $sections, 'permisos' => $access, 'filtros' => $filters,
            'opciones' => [
                ...$request->opcionesAcademicas(),
                ...($access['rendimiento'] ? ['materias' => $fixtures ? $rendimiento->materiasDisponibles($request->user(), $filters) : []] : []),
            ],
            'publicacion' => [
                'estado' => 'PUBLICACION_RESTRINGIDA', 'permitida' => false,
                'mensaje' => 'Publicación institucional bloqueada: Dirección 00 debe aprobar el umbral y la política estadística.',
                'prueba_sintetica' => $fixtures,
            ],
            'zona_horaria' => 'America/La_Paz',
        ]);
    }
}
