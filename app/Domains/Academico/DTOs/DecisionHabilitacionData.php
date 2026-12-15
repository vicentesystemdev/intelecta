<?php

namespace App\Domains\Academico\DTOs;

final readonly class DecisionHabilitacionData
{
    public function __construct(public array $valores) {}

    public static function fromArray(array $data): self
    {
        if (isset($data['operacion_uuid'])) {
            $data['operacion_uuid'] = strtolower($data['operacion_uuid']);
        }

        return new self(array_intersect_key($data, array_flip([
            'operacion', 'operacion_uuid', 'actividad', 'causa_codigo', 'motivo',
            'vigente_desde_utc', 'vigente_hasta_utc', 'decision_id', 'conciliacion',
        ])));
    }
}
