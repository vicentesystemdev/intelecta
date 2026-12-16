<?php

namespace App\Domains\Resultados\DTOs;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Contrato preparatorio, sin literales, claves de corrección ni certificación de procedencia. */
final readonly class FijacionIntentoData
{
    public const PROTOCOLO = 'H01-B-v0.2.2';

    public function __construct(
        public int $postulanteId,
        public int $plantillaId,
        public ?int $simulacroId,
        public int $inscripcionId,
        public int $matriculaId,
        public int $programaId,
        public ?int $grupoId,
        public CarbonImmutable $inicio,
        public int $duracionSegundos,
        public array $preguntas,
    ) {
        foreach ([$postulanteId, $plantillaId, $inscripcionId, $matriculaId, $programaId] as $id) {
            if ($id <= 0) {
                throw new InvalidArgumentException('Contexto obligatorio no verificable.');
            }
        }
        if (($simulacroId !== null && $simulacroId <= 0) || ($grupoId !== null && $grupoId <= 0)
            || $duracionSegundos <= 0 || $duracionSegundos > 2147483647 || $inicio->micro !== 0 || ! array_is_list($preguntas) || ! $preguntas) {
            throw new InvalidArgumentException('Tiempo o composición inválidos.');
        }
        $ids = [];
        foreach ($preguntas as $index => $q) {
            if (array_keys($q) !== ['id_preg', 'orden', 'centavos', 'id_tem', 'id_area', 'id_mat', 'etiquetas']
                || ! is_int($q['id_preg']) || $q['id_preg'] <= 0 || isset($ids[$q['id_preg']])
                || $q['orden'] !== $index + 1 || ! is_int($q['centavos']) || $q['centavos'] <= 0 || $q['centavos'] > 99999999
                || ! is_array($q['etiquetas']) || array_keys($q['etiquetas']) !== ['tema', 'area', 'materia']) {
                throw new InvalidArgumentException('Asignación incompleta, repetida o sin orden denso.');
            }
            foreach (['id_tem' => 'tema', 'id_area' => 'area', 'id_mat' => 'materia'] as $field => $label) {
                if (($q[$field] !== null && (! is_int($q[$field]) || $q[$field] <= 0))
                    || ($q[$field] === null ? $q['etiquetas'][$label] !== null
                        : (! is_string($q['etiquetas'][$label]) || trim($q['etiquetas'][$label]) === ''))) {
                    throw new InvalidArgumentException('Taxonomía y etiquetas incoherentes.');
                }
            }
            if (($q['id_tem'] !== null && $q['id_area'] === null) || ($q['id_area'] !== null && $q['id_mat'] === null)) {
                throw new InvalidArgumentException('Cadena taxonómica incompleta.');
            }
            $ids[$q['id_preg']] = true;
        }
        if ($this->maximoCentavos() > 99999999) {
            throw new InvalidArgumentException('Máximo fuera del tipo NUMERIC(8,2).');
        }
    }

    public static function centavos(string|int $importe): int
    {
        if (! preg_match('/^(0|[1-9][0-9]{0,5})(?:\.([0-9]{1,2}))?$/D', (string) $importe, $m)) {
            throw new InvalidArgumentException('Importe no decimal exacto de hasta dos posiciones.');
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    public static function decimal(int $centavos): string
    {
        if ($centavos < 0) {
            throw new InvalidArgumentException('Importe negativo.');
        }

        return intdiv($centavos, 100).'.'.str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }

    public function maximoCentavos(): int
    {
        return array_sum(array_column($this->preguntas, 'centavos'));
    }

    public function vence(): CarbonImmutable
    {
        return $this->inicio->addSeconds($this->duracionSegundos);
    }

    public function admiteRespuesta(CarbonImmutable $ahora): bool
    {
        return $ahora->gte($this->inicio) && $ahora->lt($this->vence());
    }
}
