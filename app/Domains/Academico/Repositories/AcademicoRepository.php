<?php

namespace App\Domains\Academico\Repositories;

use App\Domains\Academico\DTOs\GrupoAcademicoData;
use App\Domains\Academico\DTOs\InscripcionAcademicaData;
use App\Domains\Academico\DTOs\ProgramaAcademicoData;
use App\Domains\Academico\DTOs\SimulacroProgramadoData;
use App\Domains\Academico\Models\AsignacionTutor;
use App\Domains\Academico\Models\AsistenciaAcademica;
use App\Domains\Academico\Models\CuotaAcademica;
use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Models\RendimientoPostulante;
use App\Domains\Academico\Models\SimulacroProgramado;
use App\Domains\Academico\Models\TutorAcademico;
use App\Domains\Academico\Services\AmbitoDocenteService;
use App\Domains\Academico\Services\HabilitacionEfectivaService;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Pagination\Paginator as PaginatorResolver;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class AcademicoRepository
{
    public function __construct(private readonly AmbitoDocenteService $ambito) {}

    public function paginateProgramas(array $filters, int $perPage = 12): LengthAwarePaginator
    {
        return ProgramaAcademico::query()
            ->withCount([
                'grupos',
                'inscripciones as inscritos_count' => fn (Builder $query) => $query->where('estado_inscripcion', 'activo'),
                'simulacros',
            ])
            ->when($filters['buscar'] ?? null, function (Builder $query, string $search) {
                $pattern = '%'.mb_strtolower($search).'%';
                $query->where(function (Builder $query) use ($pattern) {
                    $query->whereRaw('LOWER(nombre_prog) LIKE ?', [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(codigo_prog, '')) LIKE ?", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(carrera_area_prog, '')) LIKE ?", [$pattern]);
                });
            })
            ->when($filters['estado_prog'] ?? null, fn (Builder $query, string $value) => $query->where('estado_prog', $value))
            ->when($filters['universidad_objetivo_prog'] ?? null, fn (Builder $query, string $value) => $query->where('universidad_objetivo_prog', $value))
            ->when($filters['modalidad_prog'] ?? null, fn (Builder $query, string $value) => $query->where('modalidad_prog', $value))
            ->orderByDesc('fecha_inicio_prog')
            ->orderBy('nombre_prog')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function paginateGrupos(array $filters, User $user, int $perPage = 12): LengthAwarePaginator
    {
        $query = $this->ambito->grupos(GrupoAcademico::query(), $user)
            ->with([
                'programa:id_prog,nombre_prog,codigo_prog',
                'tutorResponsable:id_tutor,personal_id,especialidad_tutor,estado_tutor',
            ])
            ->withCount([
                'inscripciones as inscritos_count' => fn (Builder $query) => $query->where('estado_inscripcion', 'activo'),
                'simulacros',
            ]);

        if (Schema::hasTable('asignaciones_tutores') && ! $this->ambito->esDocenteRestringido($user, 'grupos.ver')) {
            $query->with('asignacionTutorActiva.tutor:id_tutor,personal_id,especialidad_tutor');
        }

        return $query
            ->when($filters['id_prog'] ?? null, fn (Builder $query, int|string $value) => $query->where('id_prog', $value))
            ->when($filters['turno_grupo'] ?? null, fn (Builder $query, string $value) => $query->where('turno_grupo', $value))
            ->when($filters['nivel_grupo'] ?? null, fn (Builder $query, string $value) => $query->where('nivel_grupo', $value))
            ->when($filters['estado_grupo'] ?? null, fn (Builder $query, string $value) => $query->where('estado_grupo', $value))
            ->orderBy('nombre_grupo')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function paginateInscripciones(array $filters, int $perPage = 12): LengthAwarePaginator
    {
        return InscripcionAcademica::query()
            ->with([
                'programa:id_prog,nombre_prog,codigo_prog',
                'grupo:id_grupo,nombre_grupo,codigo_grupo,capacidad_grupo,tutor_responsable_grupo',
                'postulante:id_post,nombres_post,apellidos_post,id_col,id_car,estado_post',
                'postulante.colegio:id_col,nombre_col',
                'postulante.carrera:id_car,nombre_car',
            ])
            ->when($filters['id_prog'] ?? null, fn (Builder $query, int|string $value) => $query->where('id_prog', $value))
            ->when($filters['id_grupo'] ?? null, fn (Builder $query, int|string $value) => $query->where('id_grupo', $value))
            ->when($filters['estado_inscripcion'] ?? null, fn (Builder $query, string $value) => $query->where('estado_inscripcion', $value))
            ->when($filters['buscar'] ?? null, function (Builder $query, string $search) {
                $pattern = '%'.mb_strtolower($search).'%';
                $query->whereHas('postulante', fn (Builder $query) => $query
                    ->whereRaw('LOWER(nombres_post) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(apellidos_post) LIKE ?', [$pattern]));
            })
            ->latest('id_insc')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function paginateSimulacros(array $filters, int $perPage = 12): LengthAwarePaginator
    {
        return SimulacroProgramado::query()
            ->with([
                'programa:id_prog,nombre_prog,codigo_prog',
                'grupo:id_grupo,nombre_grupo,codigo_grupo',
                'plantilla:id_plan,nombre_plan,duracion_minutos_plan',
                'programaciones',
            ])
            ->when($filters['id_prog'] ?? null, fn (Builder $query, int|string $value) => $query->where('id_prog', $value))
            ->when($filters['id_grupo'] ?? null, fn (Builder $query, int|string $value) => $query->where('id_grupo', $value))
            ->when($filters['estado_sim'] ?? null, fn (Builder $query, string $value) => $query->where('estado_sim', $value))
            ->when($filters['fecha_desde'] ?? null, fn (Builder $query, string $value) => $query->whereDate('fecha_sim', '>=', $value))
            ->when($filters['fecha_hasta'] ?? null, fn (Builder $query, string $value) => $query->whereDate('fecha_sim', '<=', $value))
            ->orderByRaw('fecha_sim IS NULL')
            ->orderBy('fecha_sim')
            ->orderBy('hora_inicio_sim')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function createPrograma(ProgramaAcademicoData $data): ProgramaAcademico
    {
        return ProgramaAcademico::create($data->toArray());
    }

    public function updatePrograma(ProgramaAcademico $programa, ProgramaAcademicoData $data): ProgramaAcademico
    {
        $programa->update($data->toArray());

        return $programa->refresh();
    }

    public function createGrupo(GrupoAcademicoData $data): GrupoAcademico
    {
        return GrupoAcademico::create($data->toArray());
    }

    public function updateGrupo(GrupoAcademico $grupo, GrupoAcademicoData $data): GrupoAcademico
    {
        $grupo->update($data->toArray());

        return $grupo->refresh();
    }

    public function createInscripcion(InscripcionAcademicaData $data): InscripcionAcademica
    {
        return InscripcionAcademica::create($data->toArray());
    }

    public function updateInscripcion(InscripcionAcademica $inscripcion, InscripcionAcademicaData $data): InscripcionAcademica
    {
        $inscripcion->update($data->toArray());

        return $inscripcion->refresh();
    }

    public function createSimulacro(SimulacroProgramadoData $data): SimulacroProgramado
    {
        return SimulacroProgramado::create($data->toArray());
    }

    public function updateSimulacro(SimulacroProgramado $simulacro, SimulacroProgramadoData $data): SimulacroProgramado
    {
        $simulacro->update($data->toArray());

        return $simulacro->refresh();
    }

    public function programasOptions(bool $onlyActive = false): Collection
    {
        return ProgramaAcademico::query()
            ->when($onlyActive, fn (Builder $query) => $query->where('estado_prog', 'activo'))
            ->orderBy('nombre_prog')
            ->get(['id_prog', 'nombre_prog', 'codigo_prog', 'universidad_objetivo_prog', 'modalidad_prog', 'estado_prog']);
    }

    public function programasOptionsPara(
        User $user,
        string $capacidad,
        bool $onlyActive = false,
    ): Collection {
        return $this->ambito->programas(ProgramaAcademico::query(), $user, $capacidad)
            ->when($onlyActive, fn (Builder $query) => $query->where('estado_prog', 'activo'))
            ->orderBy('nombre_prog')
            ->get(['id_prog', 'nombre_prog', 'codigo_prog', 'universidad_objetivo_prog', 'modalidad_prog', 'estado_prog']);
    }

    public function gruposOptionsPara(
        User $user,
        string $capacidad,
        ?int $programaId = null,
        bool $onlyActive = false,
    ): Collection {
        return $this->ambito->grupos(GrupoAcademico::query(), $user, $capacidad)
            ->when($programaId, fn (Builder $query, int $value) => $query->where('id_prog', $value))
            ->when($onlyActive, fn (Builder $query) => $query->where('estado_grupo', 'activo'))
            ->orderBy('nombre_grupo')
            ->get(['id_grupo', 'id_prog', 'nombre_grupo', 'codigo_grupo', 'estado_grupo']);
    }

    public function gruposOptions(?int $programaId = null, bool $onlyActive = false): Collection
    {
        return GrupoAcademico::query()
            ->withCount(['inscripciones as inscritos_count' => fn (Builder $query) => $query->where('estado_inscripcion', 'activo')])
            ->when($programaId, fn (Builder $query) => $query->where('id_prog', $programaId))
            ->when($onlyActive, fn (Builder $query) => $query->where('estado_grupo', 'activo'))
            ->orderBy('nombre_grupo')
            ->get(['id_grupo', 'id_prog', 'nombre_grupo', 'codigo_grupo', 'capacidad_grupo', 'turno_grupo', 'estado_grupo']);
    }

    public function postulantesOptions(): Collection
    {
        return Postulante::query()
            ->with(['colegio:id_col,nombre_col', 'carrera:id_car,nombre_car'])
            ->where('estado_post', 'activo')
            ->orderBy('apellidos_post')
            ->orderBy('nombres_post')
            ->get(['id_post', 'nombres_post', 'apellidos_post', 'id_col', 'id_car']);
    }

    public function tutoresResponsablesOptions(): Collection
    {
        return TutorAcademico::query()
            ->where('estado_tutor', 'activo')
            ->whereHas('personal')
            ->orderBy('id_tutor')
            ->get(['id_tutor', 'personal_id', 'especialidad_tutor', 'estado_tutor']);
    }

    public function plantillasOptions(): Collection
    {
        return PlantillaEvaluacion::query()
            ->where('estado_plan', 'activa')
            ->orderBy('nombre_plan')
            ->get(['id_plan', 'nombre_plan', 'duracion_minutos_plan']);
    }

    public function universidadesPrograma(): Collection
    {
        return ProgramaAcademico::query()
            ->whereNotNull('universidad_objetivo_prog')
            ->distinct()
            ->orderBy('universidad_objetivo_prog')
            ->pluck('universidad_objetivo_prog');
    }

    public function modalidadesPrograma(): Collection
    {
        return ProgramaAcademico::query()
            ->whereNotNull('modalidad_prog')
            ->distinct()
            ->orderBy('modalidad_prog')
            ->pluck('modalidad_prog');
    }

    public function ranking(array $filters, int $perPage = 12): array
    {
        $collection = RendimientoPostulante::query()
            ->with([
                'postulante:id_post,nombres_post,apellidos_post,id_col,id_car',
                'postulante.colegio:id_col,nombre_col',
                'postulante.carrera:id_car,id_uni,nombre_car',
                'postulante.carrera.universidad:id_uni,nombre_uni,sigla_uni',
                'programa:id_prog,nombre_prog,codigo_prog',
                'grupo:id_grupo,nombre_grupo,codigo_grupo',
            ])
            ->when($filters['id_prog'] ?? null, fn (Builder $query, int|string $value) => $query->where('id_prog', $value))
            ->when($filters['id_grupo'] ?? null, fn (Builder $query, int|string $value) => $query->where('id_grupo', $value))
            ->when($filters['nivel_riesgo_rend'] ?? null, fn (Builder $query, string $value) => $query->where('nivel_riesgo_rend', $value))
            ->orderByDesc('promedio_general_rend')
            ->orderBy('id_rend')
            ->get();

        $total = $collection->count();
        $ranked = $collection->values()->map(function (RendimientoPostulante $rendimiento, int $index) use ($total) {
            $position = $index + 1;
            $rendimiento->setAttribute('posicion', $position);
            $rendimiento->setAttribute(
                'percentil',
                $total <= 1 ? 100 : round((($total - $position) / ($total - 1)) * 100),
            );
            $rendimiento->setAttribute('recomendacion', $this->recommendation($rendimiento->nivel_riesgo_rend));

            return $rendimiento;
        });

        $currentPage = PaginatorResolver::resolveCurrentPage();
        $paginator = new Paginator(
            $ranked->forPage($currentPage, $perPage)->values(),
            $total,
            $perPage,
            $currentPage,
            ['path' => request()->url(), 'query' => request()->query()],
        );

        $group = $collection
            ->filter(fn (RendimientoPostulante $item) => $item->grupo)
            ->groupBy('id_grupo')
            ->map(fn (Collection $items) => [
                'nombre' => $items->first()->grupo->nombre_grupo,
                'promedio' => round((float) $items->avg('promedio_general_rend'), 2),
            ])
            ->sortByDesc('promedio')
            ->first();

        return [
            'ranking' => $paginator,
            'metricas' => [
                'promedioInstitucional' => round((float) $collection->avg('promedio_general_rend'), 2),
                'altoRendimiento' => $collection->where('nivel_riesgo_rend', 'Alto rendimiento')->count(),
                'seguimiento' => $collection->where('nivel_riesgo_rend', 'Seguimiento regular')->count(),
                'atencionPrioritaria' => $collection->where('nivel_riesgo_rend', 'Atención prioritaria')->count(),
                'asistenciaPromedio' => round((float) $collection->avg('asistencia_porcentaje_rend'), 2),
                'mejorPromedio' => round((float) ($collection->max('promedio_general_rend') ?? 0), 2),
                'grupoDestacado' => $group,
            ],
        ];
    }

    public function rankingPortal(Postulante $postulante, int $perPage = 15): array
    {
        $resolver = app(HabilitacionEfectivaService::class);
        abort_unless($resolver->resolver($resolver->contextual($postulante))['efectivo']['reportes'], 403, 'Consulta de reportes restringida para este contexto.');
        $payload = $this->ranking([], $perPage);
        $ranking = $payload['ranking'];
        $positions = RendimientoPostulante::query()
            ->orderByDesc('promedio_general_rend')
            ->orderBy('id_rend')
            ->pluck('id_post')
            ->values();
        $currentIndex = $positions->search($postulante->id_post);

        $ranking->setCollection(
            $ranking->getCollection()->map(
                function (RendimientoPostulante $item) use ($postulante): array {
                    $isCurrent = $item->id_post === $postulante->id_post;
                    $firstName = str($item->postulante?->nombres_post)->before(' ')->toString();
                    $surnameInitials = collect(
                        preg_split('/\s+/', trim((string) $item->postulante?->apellidos_post)),
                    )
                        ->filter()
                        ->map(fn (string $surname) => mb_strtoupper(mb_substr($surname, 0, 1)).'.')
                        ->implode(' ');

                    return [
                        'id_rend' => $item->id_rend,
                        'posicion' => $item->posicion,
                        'percentil' => $item->percentil,
                        'es_actual' => $isCurrent,
                        'nombre' => $isCurrent
                            ? trim("{$item->postulante?->nombres_post} {$item->postulante?->apellidos_post}")
                            : trim("{$firstName} {$surnameInitials}"),
                        'carrera' => $item->postulante?->carrera?->nombre_car,
                        'programa' => $item->programa?->nombre_prog,
                        'grupo' => $item->grupo?->codigo_grupo ?: $item->grupo?->nombre_grupo,
                        'promedio' => (float) $item->promedio_general_rend,
                        'estado' => $item->nivel_riesgo_rend,
                    ];
                },
            ),
        );

        $myPerformance = RendimientoPostulante::query()
            ->where('id_post', $postulante->id_post)
            ->latest('created_at')
            ->first();

        return [
            'ranking' => $ranking,
            'metricas' => $payload['metricas'],
            'miPosicion' => $currentIndex === false ? null : $currentIndex + 1,
            'miRendimiento' => $myPerformance
                ? [
                    'promedio' => (float) $myPerformance->promedio_general_rend,
                    'estado' => $myPerformance->nivel_riesgo_rend,
                ]
                : null,
        ];
    }

    public function paginateFichas(array $filters, User $user, int $perPage = 12): LengthAwarePaginator
    {
        $teacher = $this->ambito->esDocenteRestringido($user, 'ficha-academica.ver');
        $query = $this->ambito->postulantes(Postulante::query(), $user, 'ficha-academica.ver');

        if ($teacher) {
            $query->select([
                'id_post',
                'nombres_post',
                'apellidos_post',
                'estado_post',
                'gestion_post',
                'turno_post',
                'id_col',
                'id_car',
            ]);
        }

        $paginator = $query
            ->with([
                'colegio:id_col,nombre_col',
                'carrera:id_car,id_uni,nombre_car',
                'carrera.universidad:id_uni,nombre_uni,sigla_uni',
                'inscripcionesAcademicas' => fn ($relation) => $this->ambito
                    ->inscripciones($relation->getQuery(), $user, 'ficha-academica.ver')
                    ->select(['id_insc', 'id_post', 'id_prog', 'id_grupo', 'fecha_inscripcion', 'estado_inscripcion']),
                'inscripcionesAcademicas.programa:id_prog,nombre_prog,codigo_prog',
                'inscripcionesAcademicas.grupo:id_grupo,nombre_grupo,codigo_grupo',
                'rendimientosAcademicos' => fn ($relation) => $this->ambito
                    ->rendimientos($relation->getQuery(), $user, 'ficha-academica.ver')
                    ->select(['id_rend', 'id_post', 'id_prog', 'id_grupo', 'promedio_general_rend', 'nivel_riesgo_rend', 'created_at']),
            ])
            ->when($filters['buscar'] ?? null, function (Builder $query, string $search) use ($teacher) {
                $pattern = '%'.mb_strtolower(trim($search)).'%';
                $query->where(function (Builder $query) use ($pattern, $teacher) {
                    $query->whereRaw('LOWER(nombres_post) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(apellidos_post) LIKE ?', [$pattern])
                        ->orWhereRaw("LOWER(CONCAT_WS(' ', nombres_post, apellidos_post)) LIKE ?", [$pattern]);
                    if (! $teacher) {
                        $query->orWhereRaw("LOWER(COALESCE(ci_post, '')) LIKE ?", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(email_post, '')) LIKE ?", [$pattern]);
                    }
                });
            })
            ->when(
                $filters['id_prog'] ?? null,
                fn (Builder $query, int|string $value) => $query->whereHas(
                    'inscripcionesAcademicas',
                    fn (Builder $query) => $this->ambito
                        ->inscripciones($query, $user, 'ficha-academica.ver')
                        ->where('id_prog', $value),
                ),
            )
            ->when(
                $filters['id_grupo'] ?? null,
                fn (Builder $query, int|string $value) => $query->whereHas(
                    'inscripcionesAcademicas',
                    fn (Builder $query) => $this->ambito
                        ->inscripciones($query, $user, 'ficha-academica.ver')
                        ->where('id_grupo', $value),
                ),
            )
            ->when(
                $filters['nivel_riesgo_rend'] ?? null,
                fn (Builder $query, string $value) => $query->whereHas(
                    'rendimientosAcademicos',
                    fn (Builder $query) => $this->ambito
                        ->rendimientos($query, $user, 'ficha-academica.ver')
                        ->where('nivel_riesgo_rend', $value),
                ),
            )
            ->orderBy('apellidos_post')
            ->orderBy('nombres_post')
            ->paginate($perPage)
            ->withQueryString();

        return $paginator->through(function (Postulante $postulante) use ($filters, $teacher): array {
            $inscripciones = $postulante->inscripcionesAcademicas;
            if ($filters['id_grupo'] ?? null) {
                $inscripciones = $inscripciones->where('id_grupo', $filters['id_grupo']);
            } elseif ($filters['id_prog'] ?? null) {
                $inscripciones = $inscripciones->where('id_prog', $filters['id_prog']);
            }

            $inscripcion = $inscripciones
                ->sortByDesc(fn (InscripcionAcademica $item) => sprintf(
                    '%s-%010d',
                    $item->fecha_inscripcion?->format('Y-m-d') ?? '0000-00-00',
                    $item->id_insc,
                ))
                ->first();
            $rendimientos = $postulante->rendimientosAcademicos;
            if ($filters['nivel_riesgo_rend'] ?? null) {
                $rendimientos = $rendimientos->where(
                    'nivel_riesgo_rend',
                    $filters['nivel_riesgo_rend'],
                );
            }

            $rendimiento = $rendimientos
                ->sortByDesc('created_at')
                ->first();

            return [
                'id_post' => $postulante->id_post,
                'nombres_post' => $postulante->nombres_post,
                'apellidos_post' => $postulante->apellidos_post,
                ...($teacher ? [] : [
                    'ci_post' => $postulante->ci_post,
                    'email_post' => $postulante->email_post,
                ]),
                'estado_post' => $postulante->estado_post,
                'colegio' => $postulante->colegio,
                'carrera' => $postulante->carrera,
                'inscripcion' => $inscripcion,
                'rendimiento' => $rendimiento,
            ];
        });
    }

    public function ficha(Postulante $postulante, ?User $user = null): array
    {
        if (! $user && auth()->user()?->hasRole('Estudiante')) {
            $resolver = app(HabilitacionEfectivaService::class);
            abort_unless($resolver->resolver($resolver->contextual($postulante))['efectivo']['reportes'], 403, 'Consulta de reportes restringida para este contexto.');
        }
        $teacher = $user && $this->ambito->esDocenteRestringido($user, 'ficha-academica.ver');

        if ($teacher) {
            $postulante = $this->ambito->postulantes(Postulante::query(), $user, 'ficha-academica.ver')
                ->select([
                    'id_post',
                    'nombres_post',
                    'apellidos_post',
                    'estado_post',
                    'gestion_post',
                    'turno_post',
                    'id_col',
                    'id_car',
                ])
                ->findOrFail($postulante->getKey());
        }

        $postulante->load([
            'colegio',
            'carrera.universidad',
            'inscripcionesAcademicas' => fn ($relation) => $user
                ? $this->ambito->inscripciones($relation->getQuery(), $user, 'ficha-academica.ver')
                : $relation,
            'inscripcionesAcademicas.programa',
            'inscripcionesAcademicas.grupo',
            'rendimientosAcademicos' => fn ($relation) => $user
                ? $this->ambito->rendimientos($relation->getQuery(), $user, 'ficha-academica.ver')
                : $relation,
            'rendimientosAcademicos.programa',
            'rendimientosAcademicos.grupo',
        ]);

        $rendimiento = $postulante->rendimientosAcademicos
            ->sortByDesc('created_at')
            ->first();
        $inscripcion = $postulante->inscripcionesAcademicas
            ->sortByDesc('fecha_inscripcion')
            ->first();
        $tutorAsignado = null;
        $administracion = null;
        $asistencia = null;
        $evaluacionesAplicadas = collect();

        if (
            ! $teacher
            &&
            $inscripcion
            && Schema::hasTable('asignaciones_tutores')
            && Schema::hasTable('tutores_academicos')
        ) {
            $asignacion = AsignacionTutor::query()
                ->with('tutor:id_tutor,personal_id,especialidad_tutor')
                ->where('estado_asig', 'activo')
                ->where(function (Builder $query) use ($inscripcion) {
                    if ($inscripcion?->id_grupo) {
                        $query->where('id_grupo', $inscripcion->id_grupo);
                    }

                    if ($inscripcion?->id_prog) {
                        $method = $inscripcion?->id_grupo ? 'orWhere' : 'where';
                        $query->{$method}(function (Builder $query) use ($inscripcion) {
                            $query->where('id_prog', $inscripcion->id_prog)
                                ->whereNull('id_grupo');
                        });
                    }
                })
                ->orderByRaw('CASE WHEN id_grupo IS NOT NULL THEN 0 ELSE 1 END')
                ->latest('id_asig')
                ->first();

            $tutorAsignado = $asignacion?->tutor;
        }

        if (
            ! $teacher
            &&
            Schema::hasTable('matriculas_academicas')
            && Schema::hasTable('cuotas_academicas')
            && Schema::hasTable('habilitaciones_academicas')
        ) {
            $matricula = MatriculaAcademica::query()
                ->with(['cuotas', 'habilitacion'])
                ->where('id_post', $postulante->id_post)
                ->when($inscripcion, fn (Builder $query) => $query->where('id_insc', $inscripcion->id_insc))
                ->latest('fecha_matricula_mat')
                ->latest('id_mat')
                ->first();

            if ($matricula) {
                $habContextual = app(HabilitacionEfectivaService::class)->contextual($postulante);
                $habVista = $habContextual ? app(HabilitacionEfectivaService::class)->presentar($habContextual) : null;
                if (! $user && $habVista) {
                    $habVista->setAttribute('resolucion', Arr::only($habVista->getAttribute('resolucion'), ['automatico', 'efectivo', 'causas_bloqueo', 'siguiente_expiracion']));
                    $habVista->setAttribute('observacion_hab', null);
                }
                $overdue = $matricula->cuotas->where('estado_cuota', 'vencida');
                $pending = $matricula->cuotas->where('estado_cuota', 'pendiente');
                $administracion = [
                    'matricula' => $matricula->only([
                        'id_mat',
                        'codigo_mat',
                        'estado_matricula_mat',
                        'tipo_beneficio_mat',
                        'monto_matricula_mat',
                        'observacion_mat',
                    ]),
                    'habilitacion' => $habVista,
                    'resolucionHabilitacion' => $habVista?->getAttribute('resolucion') ?? app(HabilitacionEfectivaService::class)->resolver(null),
                    'estadoCuotas' => $overdue->isNotEmpty()
                        ? 'vencido'
                        : ($pending->isNotEmpty() ? 'pendiente' : 'al día'),
                    'saldoPendiente' => round((float) $matricula->cuotas
                        ->whereIn('estado_cuota', ['pendiente', 'vencida'])
                        ->sum('monto_cuota'), 2),
                    'totalCuotas' => $matricula->cuotas->count(),
                    'cuotasPagadas' => $matricula->cuotas->where('estado_cuota', 'pagada')->count(),
                    'cuotasPendientes' => $pending->count(),
                    'cuotasVencidas' => $overdue->count(),
                ];
            }
        }

        if (Schema::hasTable('asistencias_academicas')) {
            $attendanceQuery = AsistenciaAcademica::query()
                ->with('grupo:id_grupo,nombre_grupo,codigo_grupo')
                ->where('id_post', $postulante->id_post)
                ->latest('fecha_asist')
                ->latest('id_asist');
            if ($user) {
                $this->ambito->asistencias($attendanceQuery, $user, 'ficha-academica.ver');
            }
            if (! $teacher) {
                $attendanceQuery->with('tutor:id_tutor,personal_id');
            }
            $registrosAsistencia = $attendanceQuery->get();
            $totalAsistencia = $registrosAsistencia->count();
            $asistenciasComputadas = $registrosAsistencia
                ->whereIn('estado_asist', ['presente', 'retraso', 'justificado'])
                ->count();

            $asistencia = [
                'porcentaje' => $totalAsistencia > 0
                    ? round(($asistenciasComputadas / $totalAsistencia) * 100, 1)
                    : 0,
                'total' => $totalAsistencia,
                'presentes' => $registrosAsistencia->where('estado_asist', 'presente')->count(),
                'ausentes' => $registrosAsistencia->where('estado_asist', 'ausente')->count(),
                'retrasos' => $registrosAsistencia->where('estado_asist', 'retraso')->count(),
                'justificados' => $registrosAsistencia->where('estado_asist', 'justificado')->count(),
                'ultimas' => $registrosAsistencia->take(8)->values(),
            ];
        }

        if (Schema::hasTable('evaluaciones_aplicadas')) {
            $evaluationQuery = EvaluacionAplicada::query()
                ->with('plantilla:id_plan,nombre_plan')
                ->where('id_post', $postulante->id_post)
                ->latest('fecha_fin_eval_apl')
                ->latest('id_eval_apl')
                ->limit(12);
            if ($user) {
                $this->ambito->evaluaciones($evaluationQuery, $user, 'ficha-academica.ver');
            }
            if ($teacher) {
                $evaluationQuery->select([
                    'id_eval_apl',
                    'id_post',
                    'id_plantilla',
                    'codigo_eval_apl',
                    'puntaje_total_eval_apl',
                    'puntaje_maximo_eval_apl',
                    'porcentaje_eval_apl',
                    'fecha_fin_eval_apl',
                    'estado_eval_apl',
                ]);
            }
            $evaluacionesAplicadas = $evaluationQuery->get();
        }

        $position = null;
        $percentile = null;
        if ($rendimiento?->id_prog) {
            $rankingQuery = RendimientoPostulante::query()
                ->where('id_prog', $rendimiento->id_prog)
                ->orderByDesc('promedio_general_rend');
            if ($user) {
                $this->ambito->rendimientos($rankingQuery, $user, 'ficha-academica.ver');
            }
            $ranking = $rankingQuery
                ->pluck('id_post')
                ->values();
            $index = $ranking->search($postulante->id_post);
            if ($index !== false) {
                $position = $index + 1;
                $percentile = $ranking->count() <= 1
                    ? 100
                    : round((($ranking->count() - $position) / ($ranking->count() - 1)) * 100);
            }
        }

        return [
            'postulante' => $postulante,
            'inscripcion' => $inscripcion,
            'rendimiento' => $rendimiento,
            'posicion' => $position,
            'percentil' => $percentile,
            'recomendacion' => $this->recommendation($rendimiento?->nivel_riesgo_rend),
            'tutorAsignado' => $tutorAsignado,
            'administracion' => $administracion,
            'asistencia' => $asistencia,
            'evaluacionesAplicadas' => $evaluacionesAplicadas,
        ];
    }

    public function dashboardMetrics(): array
    {
        $attendance = $this->attendanceMetrics();

        return [
            'programasActivos' => ProgramaAcademico::where('estado_prog', 'activo')->count(),
            'gruposActivos' => GrupoAcademico::where('estado_grupo', 'activo')->count(),
            'postulantesInscritos' => InscripcionAcademica::where('estado_inscripcion', 'activo')->distinct('id_post')->count('id_post'),
            'proximosSimulacros' => SimulacroProgramado::whereIn('estado_sim', ['programado', 'en preparación'])
                ->whereDate('fecha_sim', '>=', today())
                ->count(),
            'promedioInstitucional' => round((float) RendimientoPostulante::avg('promedio_general_rend'), 2),
            'tutoresActivos' => Schema::hasTable('tutores_academicos')
                ? TutorAcademico::where('estado_tutor', 'activo')->count()
                : 0,
            'gruposConTutor' => Schema::hasTable('asignaciones_tutores')
                ? AsignacionTutor::where('estado_asig', 'activo')
                    ->whereNotNull('id_grupo')
                    ->distinct('id_grupo')
                    ->count('id_grupo')
                : 0,
            'asignacionesActivas' => Schema::hasTable('asignaciones_tutores')
                ? AsignacionTutor::where('estado_asig', 'activo')->count()
                : 0,
            'matriculasActivas' => Schema::hasTable('matriculas_academicas')
                ? MatriculaAcademica::where('estado_matricula_mat', 'activa')->count()
                : 0,
            'cuotasPendientes' => Schema::hasTable('cuotas_academicas')
                ? CuotaAcademica::where('estado_cuota', 'pendiente')->count()
                : 0,
            'cuotasVencidas' => Schema::hasTable('cuotas_academicas')
                ? CuotaAcademica::where('estado_cuota', 'vencida')->count()
                : 0,
            'postulantesHabilitados' => Schema::hasTable('habilitaciones_academicas')
                ? HabilitacionAcademica::where('estado_hab', 'habilitado')->count()
                : 0,
            'postulantesRestringidos' => Schema::hasTable('habilitaciones_academicas')
                ? HabilitacionAcademica::where('estado_hab', 'restringido')->count()
                : 0,
            'asistenciaPromedio' => $attendance['promedio'],
            'presentesPeriodo' => $attendance['presentes'],
            'ausenciasPeriodo' => $attendance['ausentes'],
            'gruposConAsistencia' => $attendance['grupos'],
            'seguimientoPrioritario' => RendimientoPostulante::where('nivel_riesgo_rend', 'Atención prioritaria')->count(),
        ];
    }

    private function attendanceMetrics(): array
    {
        if (! Schema::hasTable('asistencias_academicas')) {
            return ['promedio' => 0, 'presentes' => 0, 'ausentes' => 0, 'grupos' => 0];
        }

        $records = AsistenciaAcademica::query()
            ->whereBetween('fecha_asist', [
                now()->startOfMonth()->toDateString(),
                now()->endOfMonth()->toDateString(),
            ])
            ->get(['id_grupo', 'estado_asist']);
        $total = $records->count();
        $attended = $records
            ->whereIn('estado_asist', ['presente', 'retraso', 'justificado'])
            ->count();

        return [
            'promedio' => $total > 0 ? round(($attended / $total) * 100, 1) : 0,
            'presentes' => $records->where('estado_asist', 'presente')->count(),
            'ausentes' => $records->where('estado_asist', 'ausente')->count(),
            'grupos' => $records->pluck('id_grupo')->unique()->count(),
        ];
    }

    private function recommendation(?string $level): string
    {
        return match ($level) {
            'Alto rendimiento' => 'Mantener práctica avanzada y consolidar velocidad de resolución.',
            'Seguimiento regular' => 'Reforzar contenidos con variación sostenida y verificar progreso por materia.',
            'Atención prioritaria' => 'Priorizar tutoría académica y una ruta de nivelación focalizada.',
            default => 'Consolidar información académica para orientar el seguimiento tutorial.',
        };
    }
}
