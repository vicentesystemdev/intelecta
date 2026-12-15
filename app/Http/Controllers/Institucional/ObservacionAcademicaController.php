<?php

namespace App\Http\Controllers\Institucional;

use App\Domains\Academico\Models\DecisionHabilitacion;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\ObservacionAcademica;
use App\Domains\Academico\Services\ObservacionAcademicaService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Institucional\ObservacionAcademicaRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ObservacionAcademicaController extends Controller
{
    public function index(Request $request, HabilitacionAcademica $habilitacion, ObservacionAcademicaService $service): Response
    {
        abort_unless($service->autorizado($request->user(), 'habilitacion-academica.ver'), 403);

        return Inertia::render('Institucional/ObservacionesAcademicas/Index', [
            'habilitacion' => $habilitacion->load(['postulante:id_post,nombres_post,apellidos_post', 'inscripcion.programa', 'inscripcion.grupo'])->only(['id_hab', 'postulante', 'inscripcion']),
            'observaciones' => ObservacionAcademica::where('id_hab', $habilitacion->id_hab)->orderByDesc('id_obs_acad')->paginate(15)->withQueryString(),
            'restricciones' => DecisionHabilitacion::where('id_hab', $habilitacion->id_hab)->where('tipo_decision', 'restriccion')->whereNull('revocada_en_utc')
                ->where(fn ($q) => $q->whereNull('vigente_hasta_utc')->orWhere('vigente_hasta_utc', '>', now()))
                ->when(! $request->user()->hasRole('Super Administrador'), fn ($q) => $q->where('emitida_por_user_id', $request->user()->id))
                ->get(['id_dec_hab', 'actividad', 'motivo', 'vigente_desde_utc', 'vigente_hasta_utc']),
            'puedeEditar' => $service->autorizado($request->user(), 'habilitacion-academica.editar'),
        ]);
    }

    public function store(ObservacionAcademicaRequest $request, HabilitacionAcademica $habilitacion, ObservacionAcademicaService $service): RedirectResponse
    {
        $service->crear($habilitacion, $request->validated(), $request->user());

        return back()->with('success', 'Observación registrada. La gravedad no genera restricciones automáticas.');
    }

    public function resolver(ObservacionAcademicaRequest $request, HabilitacionAcademica $habilitacion, ObservacionAcademica $observacion, ObservacionAcademicaService $service): RedirectResponse
    {
        $service->resolver($habilitacion, $observacion, $request->validated(), $request->user());

        return back()->with('success', 'Resolución registrada. Las decisiones D06 y las cuotas permanecen independientes.');
    }
}
