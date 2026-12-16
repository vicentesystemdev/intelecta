<?php

namespace App\Domains\Cat\Services;

use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Services\HabilitacionEfectivaService;
use App\Domains\Postulantes\Models\Postulante;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccesoCatService
{
    public function contexto(Postulante $post, ?int $inscripcionId = null): array
    {
        return DB::transaction(function () use ($post, $inscripcionId) {
            if ($post->estado_post !== 'activo') {
                throw ValidationException::withMessages(['postulante' => 'Postulante inactivo.']);
            }
            $query = InscripcionAcademica::where('id_post', $post->id_post)->where('estado_inscripcion', 'activo');
            if ($inscripcionId) {
                $query->whereKey($inscripcionId);
            }
            $rows = $query->get();
            if ($rows->count() !== 1) {
                throw ValidationException::withMessages(['id_insc' => 'Seleccione un contexto académico propio e inequívoco.']);
            }
            $i = $rows->sole();
            app(HabilitacionEfectivaService::class)->autorizar($post, 'evaluaciones', null, $i->id_insc);

            return ['id_insc' => $i->id_insc, 'id_prog' => $i->id_prog, 'id_grupo' => $i->id_grupo];
        });
    }

    public function validar(Postulante $post, ?int $inscripcionId = null): void
    {
        $this->contexto($post, $inscripcionId);
    }

    public function evaluar(Postulante $post): array
    {
        try {
            $this->validar($post);

            return ['permitido' => true, 'motivo' => null];
        } catch (ValidationException $e) {
            return ['permitido' => false, 'motivo' => collect($e->errors())->flatten()->first()];
        }
    }
}
