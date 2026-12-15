<?php

namespace App\Domains\Academico\Repositories;

use App\Domains\Academico\DTOs\HabilitacionAcademicaData;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Services\HabilitacionEfectivaService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HabilitacionAcademicaRepository
{
    public function paginate(array $filters, int $perPage = 12): LengthAwarePaginator
    {
        return HabilitacionAcademica::query()
            ->with([
                'postulante:id_post,nombres_post,apellidos_post,id_col,id_car',
                'postulante.colegio:id_col,nombre_col',
                'inscripcion.programa:id_prog,nombre_prog,codigo_prog',
                'inscripcion.grupo:id_grupo,nombre_grupo,codigo_grupo',
                'matricula:id_mat,codigo_mat,estado_matricula_mat',
            ])
            ->when($filters['id_prog'] ?? null, fn (Builder $query, int|string $value) => $query
                ->whereHas('inscripcion', fn (Builder $query) => $query->where('id_prog', $value)))
            ->when($filters['id_grupo'] ?? null, fn (Builder $query, int|string $value) => $query
                ->whereHas('inscripcion', fn (Builder $query) => $query->where('id_grupo', $value)))
            ->when($filters['buscar'] ?? null, function (Builder $query, string $search) {
                $pattern = '%'.mb_strtolower($search).'%';
                $query->whereHas('postulante', fn (Builder $query) => $query
                    ->whereRaw('LOWER(nombres_post) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(apellidos_post) LIKE ?', [$pattern]));
            })
            ->orderByRaw("CASE estado_hab WHEN 'restringido' THEN 0 WHEN 'observado' THEN 1 WHEN 'temporal' THEN 2 ELSE 3 END")
            ->latest('id_hab')
            ->get()
            ->map(fn ($hab) => app(HabilitacionEfectivaService::class)->presentar($hab))
            ->when($filters['estado_hab'] ?? null, fn ($rows, $estado) => $rows->where('estado_hab', $estado))
            ->values()
            ->pipe(function ($rows) use ($perPage) {
                $page = \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPage();

                return (new \Illuminate\Pagination\LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page,
                    ['path' => request()->url(), 'query' => request()->query()]))->withQueryString();
            });
    }

    public function update(HabilitacionAcademica $habilitacion, HabilitacionAcademicaData $data): HabilitacionAcademica
    {
        throw ValidationException::withMessages(['operacion' => 'Se requiere una decisión explícita.']);
    }

    public function syncForMatricula(MatriculaAcademica $matricula): HabilitacionAcademica
    {
        return DB::transaction(function () use ($matricula) {
            $matricula = MatriculaAcademica::whereKey($matricula->id_mat)->lockForUpdate()->firstOrFail();
            $hab = HabilitacionAcademica::withTrashed()->where('id_insc', $matricula->id_insc)->lockForUpdate()->first();
            if ($hab && ($hab->trashed() || $hab->id_mat !== $matricula->id_mat || $hab->id_post !== $matricula->id_post)) {
                throw ValidationException::withMessages(['habilitacion' => 'Contexto histórico incoherente; conservar y conciliar individualmente.']);
            }
            if ($hab) {
                app(DecisionHabilitacionRepository::class)->para($hab, true);
            }
            $matricula->cuotas()->orderBy('id_cuota')->lockForUpdate()->get();
            $resolver = app(HabilitacionEfectivaService::class);
            if (! $hab) {
                $auto = $resolver->automatico($matricula);
                $hab = HabilitacionAcademica::create([
                    'id_insc' => $matricula->id_insc, 'id_post' => $matricula->id_post, 'id_mat' => $matricula->id_mat,
                    'procedencia_control_hab' => 'inc01a', 'estado_hab' => $auto['estado'],
                    'habilitado_evaluaciones_hab' => $auto['actividades']['evaluaciones'],
                    'habilitado_simulacros_hab' => $auto['actividades']['simulacros'], 'habilitado_reportes_hab' => true,
                    'fecha_inicio_hab' => $matricula->fecha_matricula_mat,
                ]);
            }

            return $resolver->proyectar($hab);
        });
    }

    public function metrics(): array
    {
        $counts = HabilitacionAcademica::get()->map(fn ($h) => app(HabilitacionEfectivaService::class)->resolver($h)['estado_hab'])->countBy();

        return [
            'habilitados' => $counts->get('habilitado', 0),
            'observados' => $counts->get('observado', 0),
            'restringidos' => $counts->get('restringido', 0),
            'temporales' => $counts->get('temporal', 0),
        ];
    }
}
