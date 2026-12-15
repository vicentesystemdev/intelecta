<?php

namespace App\Domains\Resultados\Repositories;

use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Models\RespuestaEvaluacion;
use Illuminate\Validation\ValidationException;

class RespuestaEvaluacionRepository
{
    /** El intento debe estar bloqueado por el servicio antes de comparar y guardar. */
    public function guardarBorrador(EvaluacionAplicada $evaluacion, int $preguntaId, int $alternativaId, int $version): array
    {
        $actual = RespuestaEvaluacion::withTrashed()
            ->where('id_eval_apl', $evaluacion->id_eval_apl)
            ->where('id_preg', $preguntaId)
            ->lockForUpdate()
            ->first();

        if ($actual?->trashed()) {
            throw ValidationException::withMessages(['respuestas' => 'La respuesta está archivada y no puede modificarse.']);
        }

        // intentos_resp cuenta selecciones confirmadas. También permite reconocer
        // reintentos de red y rechazar escrituras antiguas, incluso en un ciclo A-B-A.
        $revision = (int) ($actual?->intentos_resp ?? 0);
        $misma = $actual && (int) $actual->id_alt === $alternativaId;
        if ($version !== $revision) {
            if ($misma && $revision === $version + 1) {
                return ['guardada' => true, 'respuesta' => $this->borradorPublico($actual)];
            }

            return ['guardada' => false, 'respuesta' => $actual ? $this->borradorPublico($actual) : null];
        }
        if ($misma) {
            return ['guardada' => true, 'respuesta' => $this->borradorPublico($actual)];
        }
        if ($revision >= 32767) {
            throw ValidationException::withMessages(['version' => 'Se alcanzó el límite de cambios de esta respuesta.']);
        }

        $respuesta = $this->save($evaluacion, [
            'id_preg' => $preguntaId,
            'id_alt' => $alternativaId,
            'respuesta_texto_resp' => null,
            'es_correcta_resp' => false,
            'puntaje_obtenido_resp' => 0,
            'puntaje_maximo_resp' => 0,
            'intentos_resp' => $revision + 1,
        ]);

        return ['guardada' => true, 'respuesta' => $this->borradorPublico($respuesta)];
    }

    public function borradorPublico(RespuestaEvaluacion $respuesta): array
    {
        return [
            'id_preg' => $respuesta->id_preg,
            'id_alt' => $respuesta->id_alt,
            'version' => (int) $respuesta->intentos_resp,
            'guardada_en' => $respuesta->updated_at?->toISOString(),
        ];
    }

    public function save(EvaluacionAplicada $evaluacion, array $attributes): RespuestaEvaluacion
    {
        return RespuestaEvaluacion::updateOrCreate(
            [
                'id_eval_apl' => $evaluacion->id_eval_apl,
                'id_preg' => $attributes['id_preg'],
            ],
            $attributes,
        );
    }
}
