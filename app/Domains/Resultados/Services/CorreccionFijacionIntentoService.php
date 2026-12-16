<?php

namespace App\Domains\Resultados\Services;

use App\Domains\Evaluaciones\Models\Alternativa;
use App\Domains\Resultados\DTOs\FijacionIntentoData;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Vista de cálculo, no publica notas ni sustituye ResultadoAcademicoService/H04/STOP-02. */
final class CorreccionFijacionIntentoService
{
    public function calcularPreparacion(FijacionIntentoData $data, array $selecciones): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('La corrección preparatoria requiere TX.');
        }
        $ids = array_column($data->preguntas, 'id_preg');
        foreach ($selecciones as $id => $alt) {
            if (! in_array($id, $ids, true) || ($alt !== null && (! is_int($alt) || $alt <= 0))) {
                throw new InvalidArgumentException('Pregunta no asignada o alternativa inválida.');
            }
        }
        $alternativas = Alternativa::whereIn('id_alt', array_values(array_filter($selecciones, fn ($id) => $id !== null)))
            ->orderBy('id_alt')->lockForUpdate()->get()->keyBy('id_alt');
        $total = 0;
        $detalles = [];
        foreach ($data->preguntas as $q) {
            $id = $selecciones[$q['id_preg']] ?? null;
            $alt = $id === null ? null : $alternativas->get($id);
            if ($id !== null && (! $alt || $alt->id_preg !== $q['id_preg'] || $alt->estado_alt !== 'activo')) {
                throw new InvalidArgumentException('Alternativa ajena o no disponible.');
            }
            $puntos = $alt?->es_correcta_alt ? $q['centavos'] : 0;
            $total += $puntos;
            $detalles[] = ['id_preg' => $q['id_preg'], 'orden' => $q['orden'], 'id_alt' => $id,
                'puntaje' => FijacionIntentoData::decimal($puntos), 'maximo' => FijacionIntentoData::decimal($q['centavos'])];
        }

        return ['estado' => 'PREVIA_NO_PUBLICADA', 'puntaje' => FijacionIntentoData::decimal($total),
            'maximo' => FijacionIntentoData::decimal($data->maximoCentavos()),
            'porcentaje' => number_format(round($total * 10000 / $data->maximoCentavos()) / 100, 2, '.', ''), 'respuestas' => $detalles];
    }
}
