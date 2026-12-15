<?php

namespace App\Domains\Academico\Services;

use App\Domains\Academico\Models\DecisionHabilitacion;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\ObservacionAcademica;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ObservacionAcademicaService
{
    public function autorizado(User $actor, string $permiso): bool
    {
        return $actor->cuentaActiva() && $actor->can($permiso)
            && $actor->hasAnyRole(['Administrador', 'Super Administrador'])
            && app(AmbitoDocenteService::class)->esGlobal($actor, $permiso);
    }

    public static function reglas(bool $resolucion): array
    {
        $rules = $resolucion ? [
            'motivo_resolucion' => ['required', 'string', 'max:1000', 'regex:/\S/u'],
            'mensaje_resolucion_estudiante' => ['nullable', 'string', 'max:500', 'regex:/\S/u'],
        ] : [
            'operacion_uuid' => ['required', 'uuid'],
            'causa' => ['required', 'string', 'max:120', 'regex:/\S/u'],
            'gravedad' => ['required', 'in:informativa,preventiva,restrictiva'],
            'motivo' => ['required', 'string', 'max:1000', 'regex:/\S/u'],
            'mensaje_estudiante' => ['nullable', 'string', 'max:500', 'regex:/\S/u'],
            'decision_restriccion_id' => ['nullable', 'required_if:gravedad,restrictiva', 'prohibited_unless:gravedad,restrictiva', 'integer', 'min:1'],
        ];
        foreach (['id_hab', 'id_post', 'id_insc', 'estado', 'emitida_por_user_id', 'emitida_por_rol', 'emitida_en_utc', 'resuelta_por_user_id', 'resuelta_por_rol', 'resuelta_en_utc', 'created_at', 'updated_at'] as $field) {
            $rules[$field] = ['prohibited'];
        }

        return $rules;
    }

    private function validar(array $data, bool $resolucion): array
    {
        return Validator::make($data, self::reglas($resolucion))->validate();
    }

    private function bloquearContexto(HabilitacionAcademica $hab): HabilitacionAcademica
    {
        $mat = MatriculaAcademica::whereKey($hab->id_mat)->lockForUpdate()->first();
        $locked = HabilitacionAcademica::whereKey($hab->id_hab)->lockForUpdate()->firstOrFail();
        if (! $mat || $locked->id_mat !== $mat->id_mat || $locked->id_insc !== $mat->id_insc || $locked->id_post !== $mat->id_post) {
            throw ValidationException::withMessages(['habilitacion' => 'CONTEXTO_NO_VERIFICABLE']);
        }

        return $locked;
    }

    public function crear(HabilitacionAcademica $hab, array $input, User $actor): ObservacionAcademica
    {
        abort_unless($this->autorizado($actor, 'habilitacion-academica.editar'), 403);
        $d = $this->validar($input, false);

        return DB::transaction(function () use ($hab, $d, $actor) {
            $locked = $this->bloquearContexto($hab);
            $previous = ObservacionAcademica::where('operacion_uuid', $d['operacion_uuid'])->first();
            if ($previous) {
                $same = $previous->id_hab === $locked->id_hab && $previous->emitida_por_user_id === $actor->id;
                foreach (['causa', 'gravedad', 'motivo', 'mensaje_estudiante', 'decision_restriccion_id'] as $field) {
                    $same = $same && (string) ($previous->$field ?? '') === (string) ($d[$field] ?? '');
                }
                if (! $same) {
                    throw ValidationException::withMessages(['operacion_uuid' => 'UUID ya utilizado con otro contenido.']);
                }

                return $previous;
            }
            if ($d['gravedad'] === 'restrictiva') {
                $decision = DecisionHabilitacion::where('id_hab', $locked->id_hab)->whereKey($d['decision_restriccion_id'])->lockForUpdate()->first();
                if (! $decision || $decision->tipo_decision !== 'restriccion' || $decision->revocada_en_utc
                    || ($decision->vigente_hasta_utc && $decision->vigente_hasta_utc->lte(now()))) {
                    throw ValidationException::withMessages(['decision_restriccion_id' => 'Seleccione una restricción D06 explícita y no vencida de esta inscripción.']);
                }
                abort_unless($actor->hasRole('Super Administrador') || $decision->emitida_por_user_id === $actor->id, 403);
            }

            return ObservacionAcademica::create([
                'id_hab' => $locked->id_hab, 'causa' => $d['causa'], 'gravedad' => $d['gravedad'], 'estado' => 'abierta',
                'motivo' => $d['motivo'], 'mensaje_estudiante' => $d['mensaje_estudiante'] ?? null,
                'decision_restriccion_id' => $d['decision_restriccion_id'] ?? null,
                'operacion_uuid' => $d['operacion_uuid'], 'emitida_por_user_id' => $actor->id,
                'emitida_por_rol' => $actor->hasRole('Super Administrador') ? 'Super Administrador' : 'Administrador', 'emitida_en_utc' => now()->utc(),
            ]);
        });
    }

    public function resolver(HabilitacionAcademica $hab, ObservacionAcademica $obs, array $input, User $actor): ObservacionAcademica
    {
        abort_unless($this->autorizado($actor, 'habilitacion-academica.editar'), 403);
        $d = $this->validar($input, true);

        return DB::transaction(function () use ($hab, $obs, $d, $actor) {
            $this->bloquearContexto($hab);
            $locked = ObservacionAcademica::where('id_hab', $hab->id_hab)->whereKey($obs->id_obs_acad)->lockForUpdate()->firstOrFail();
            abort_unless($actor->hasRole('Super Administrador') || $locked->emitida_por_user_id === $actor->id, 403);
            if ($locked->estado === 'resuelta') {
                if ($locked->resuelta_por_user_id !== $actor->id || $locked->motivo_resolucion !== $d['motivo_resolucion']
                    || (string) $locked->mensaje_resolucion_estudiante !== (string) ($d['mensaje_resolucion_estudiante'] ?? '')) {
                    throw ValidationException::withMessages(['observacion' => 'Ya existe una resolución; no se sobrescribe.']);
                }

                return $locked;
            }
            $locked->update([
                'estado' => 'resuelta', 'resuelta_por_user_id' => $actor->id,
                'resuelta_por_rol' => $actor->hasRole('Super Administrador') ? 'Super Administrador' : 'Administrador',
                'resuelta_en_utc' => now()->utc(), 'motivo_resolucion' => $d['motivo_resolucion'],
                'mensaje_resolucion_estudiante' => $d['mensaje_resolucion_estudiante'] ?? null,
            ]);

            return $locked;
        });
    }

    public function paraEstudiante(User $actor): Collection
    {
        if (! $actor->cuentaActiva() || ! $actor->hasRole('Estudiante') || ! $actor->postulante) {
            return collect();
        }

        return ObservacionAcademica::query()
            ->whereIn('id_hab', HabilitacionAcademica::where('id_post', $actor->postulante->id_post)->select('id_hab'))
            ->whereNotNull('mensaje_estudiante')
            ->orderByDesc('emitida_en_utc')->orderByDesc('id_obs_acad')
            ->get(['id_obs_acad', 'gravedad', 'estado', 'mensaje_estudiante', 'emitida_en_utc', 'resuelta_en_utc', 'mensaje_resolucion_estudiante']);
    }
}
