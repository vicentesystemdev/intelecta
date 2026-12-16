<?php

namespace App\Http\Controllers;

use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\SesionAcademica;
use App\Domains\Academico\Services\AmbitoDocenteService;
use App\Domains\Evaluaciones\Models\Materia;
use App\Domains\LearningAnalytics\Services\DistractorDescriptivoService;
use App\Domains\LearningAnalytics\Services\PanelAcademicoService;
use App\Exports\PanelAcademicoExport;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class PanelAcademicoController extends Controller
{
    private function filters(Request $r): array
    {
        return $r->validate(['id_prog' => 'nullable|integer|exists:programas_academicos,id_prog', 'id_grupo' => 'nullable|integer|exists:grupos_academicos,id_grupo', 'id_mat' => 'nullable|integer|exists:materias,id_mat', 'desde' => 'nullable|date_format:Y-m-d', 'hasta' => ['nullable', 'date_format:Y-m-d', ...($r->filled('desde') ? ['after_or_equal:desde'] : [])]]);
    }

    public function index(Request $r, PanelAcademicoService $service, DistractorDescriptivoService $d, AmbitoDocenteService $ambito)
    {
        $f = $this->filters($r);
        $groups = $service->grupos($r->user(), $f);
        if (! empty($f['id_grupo'])) {
            abort_unless(in_array((int) $f['id_grupo'], $groups, true), 403);
        }
        $options = $ambito->grupos(GrupoAcademico::query(), $r->user(), 'resultados.ver')->with('programa:id_prog,nombre_prog')->get(['id_grupo', 'id_prog', 'nombre_grupo']);

        return Inertia::render('Academico/Panel', [
            'panel' => $service->calcular($r->user(), $f), 'distractores' => $d->calcular($r->user(), $f), 'filtros' => $f,
            'grupos' => $options, 'materias' => Materia::get(['id_mat', 'codigo_mat', 'nombre_mat']),
            'sesiones' => SesionAcademica::whereIn('id_grupo', $groups)->latest('inicio_at')->limit(80)->get(),
            'postulantes' => ! empty($f['id_grupo']) ? InscripcionAcademica::with('postulante')->where('id_grupo', $f['id_grupo'])->where('estado_inscripcion', 'activo')->get()->map(fn ($i) => ['id_post' => $i->id_post, 'nombre' => trim($i->postulante?->nombres_post.' '.$i->postulante?->apellidos_post)]) : [],
            'puedeRegistrar' => $r->user()->can('asistencia.crear'),
        ]);
    }

    public function sesion(Request $r, AmbitoDocenteService $ambito)
    {
        $d = $r->validate(['id_grupo' => 'required|integer|exists:grupos_academicos,id_grupo', 'id_mat' => 'required|integer|exists:materias,id_mat', 'titulo' => 'required|string|max:120', 'inicio_at' => 'required|date', 'fin_at' => 'required|date']);
        abort_unless($ambito->puedeVerGrupo($r->user(), (int) $d['id_grupo'], 'asistencia.crear'), 403);
        $start = CarbonImmutable::parse($d['inicio_at'], 'America/La_Paz')->utc();
        $end = CarbonImmutable::parse($d['fin_at'], 'America/La_Paz')->utc();
        if ($end <= $start) {
            throw ValidationException::withMessages(['fin_at' => 'La finalización debe ser posterior al inicio.']);
        }
        SesionAcademica::create([...$d, 'inicio_at' => $start, 'fin_at' => $end, 'autor_id' => $r->user()->id]);

        return back()->with('success', 'Sesión académica registrada. Su fecha no equivale a fecha de carga de asistencia.');
    }

    public function export(Request $r, PanelAcademicoService $service, string $format)
    {
        abort_unless(in_array($format, ['xlsx', 'pdf'], true), 404);
        $data = $service->calcular($r->user(), $this->filters($r));
        if ($format === 'pdf') {
            return Pdf::loadView('reportes.panel-academico', ['panel' => $data])->download('seguimiento-academico.pdf');
        }

        return Excel::download(new PanelAcademicoExport($data['series']->all()), 'seguimiento-academico.xlsx');
    }
}
