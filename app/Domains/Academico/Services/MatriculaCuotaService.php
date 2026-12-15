<?php

namespace App\Domains\Academico\Services;

use App\Domains\Academico\DTOs\CuotaAcademicaData;
use App\Domains\Academico\DTOs\MatriculaAcademicaData;
use App\Domains\Academico\Models\CuotaAcademica;
use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Repositories\AcademicoRepository;
use App\Domains\Academico\Repositories\DecisionHabilitacionRepository;
use App\Domains\Academico\Repositories\HabilitacionAcademicaRepository;
use App\Domains\Academico\Repositories\MatriculaCuotaRepository;
use App\Domains\Postulantes\Models\Postulante;
use App\Support\Validation\AcademicDatePolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MatriculaCuotaService
{
    public function __construct(
        private readonly MatriculaCuotaRepository $repository,
        private readonly HabilitacionAcademicaRepository $habilitaciones,
        private readonly AcademicoRepository $academico,
        private readonly ContextoAcademicoService $contexto,
    ) {}

    public function index(array $filters): array
    {
        return [
            'matriculas' => $this->repository->paginate($filters),
            'metricas' => $this->repository->metrics(),
            'inscripciones' => $this->repository->inscripcionesOptions(),
            'programas' => $this->academico->programasOptions(),
            'grupos' => $this->academico->gruposOptions(),
        ];
    }

    public function saveMatricula(
        MatriculaAcademicaData $data,
        ?MatriculaAcademica $matricula = null,
    ): MatriculaAcademica {
        return DB::transaction(function () use ($data, $matricula) {
            // Adquirir contexto en el mismo orden Grupo -> Programa -> Postulante
            // que el inicio de un intento; después matrícula -> habilitación.
            $contexto = InscripcionAcademica::findOrFail($data->inscripcionId);
            if ($contexto->id_grupo) {
                GrupoAcademico::withTrashed()->whereKey($contexto->id_grupo)->lockForUpdate()->first();
            }
            ProgramaAcademico::withTrashed()->whereKey($contexto->id_prog)->lockForUpdate()->first();
            Postulante::withTrashed()->whereKey($contexto->id_post)->lockForUpdate()->first();
            $locked = $matricula ? MatriculaAcademica::whereKey($matricula->getKey())->lockForUpdate()->firstOrFail() : null;

            if ($locked && $locked->id_insc !== $data->inscripcionId) {
                throw ValidationException::withMessages([
                    'id_insc' => 'La inscripción de una matrícula existente no puede modificarse.',
                ]);
            }

            $inscripcion = InscripcionAcademica::query()
                ->whereKey($data->inscripcionId)
                ->lockForUpdate()
                ->first();

            if (! $inscripcion) {
                throw ValidationException::withMessages([
                    'id_insc' => 'La inscripción académica seleccionada no existe.',
                ]);
            }

            $estadoOperativo = in_array($data->estado, ['activa', 'becada', 'exenta'], true);

            if (! $locked || $estadoOperativo) {
                $this->validarInscripcionMatriculable($inscripcion);

                if ($locked && (
                    $locked->id_post !== $inscripcion->id_post
                    || $locked->id_prog !== $inscripcion->id_prog
                    || $locked->id_grupo !== $inscripcion->id_grupo
                )) {
                    throw ValidationException::withMessages([
                        'id_insc' => 'La matrícula no coincide con el contexto actual de su inscripción y no puede activarse.',
                    ]);
                }

                if (! $locked && MatriculaAcademica::withTrashed()->where('id_insc', $inscripcion->id_insc)->exists()) {
                    throw ValidationException::withMessages([
                        'id_insc' => 'La inscripción ya tiene una matrícula académica registrada.',
                    ]);
                }
            }

            $attributes = [
                ...$data->toArray(),
                'id_post' => $inscripcion->id_post,
                'id_prog' => $inscripcion->id_prog,
                'id_grupo' => $inscripcion->id_grupo,
                'codigo_mat' => $locked?->codigo_mat,
                'fecha_matricula_mat' => $locked?->fecha_matricula_mat?->format('Y-m-d')
                    ?? AcademicDatePolicy::todayString(),
            ];

            $saved = $locked
                ? $this->repository->update($locked, $attributes)
                : $this->repository->create($attributes);

            if (! $saved->codigo_mat) {
                $saved = $this->repository->update($saved, [
                    ...$attributes,
                    'codigo_mat' => sprintf(
                        'MTR-%s-%06d',
                        $saved->fecha_matricula_mat->format('Y'),
                        $saved->id_mat,
                    ),
                ]);
            }

            $this->habilitaciones->syncForMatricula($saved);

            return $saved;
        }, 3);
    }

    private function validarInscripcionMatriculable(InscripcionAcademica $inscripcion): void
    {
        if ($inscripcion->estado_inscripcion !== 'activo') {
            throw ValidationException::withMessages([
                'id_insc' => 'Solo una inscripción activa puede generar una nueva matrícula.',
            ]);
        }

        if ($inscripcion->id_grupo) {
            $this->contexto->grupoOperativo($inscripcion->id_grupo, $inscripcion->id_prog, true);
        }

        $this->contexto->programaOperativo($inscripcion->id_prog, true);

        $this->contexto->postulanteOperativo($inscripcion->id_post, true);
    }

    public function saveCuota(CuotaAcademicaData $data, ?CuotaAcademica $cuota = null): CuotaAcademica
    {
        return DB::transaction(function () use ($data, $cuota) {
            $ids = collect([$data->matriculaId, $cuota?->id_mat])->filter()->unique()->sort()->values();
            MatriculaAcademica::whereIn('id_mat', $ids)->orderBy('id_mat')->lockForUpdate()->get();
            $habs = HabilitacionAcademica::whereIn('id_mat', $ids)->orderBy('id_hab')->lockForUpdate()->get();
            foreach ($habs as $hab) {
                app(DecisionHabilitacionRepository::class)->para($hab, true);
            }
            if ($cuota) {
                $cuota = CuotaAcademica::whereKey($cuota->id_cuota)->lockForUpdate()->firstOrFail();
                if (! $ids->contains($cuota->id_mat)) {
                    throw ValidationException::withMessages(['id_mat' => 'La cuota cambió de contexto; recargue antes de continuar.']);
                }
            }
            $saved = $cuota
                ? $this->repository->updateCuota($cuota, $data)
                : $this->repository->createCuota($data);

            foreach (MatriculaAcademica::whereIn('id_mat', $ids)->orderBy('id_mat')->get() as $matricula) {
                $this->habilitaciones->syncForMatricula($matricula);
            }

            return $saved;
        });
    }
}
