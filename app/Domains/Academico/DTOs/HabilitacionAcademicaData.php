<?php

namespace App\Domains\Academico\DTOs;

use Illuminate\Validation\ValidationException;

final readonly class HabilitacionAcademicaData
{
    public function __construct(
        public string $estado,
        public ?string $motivo,
        public ?string $fechaInicio,
        public ?string $fechaFin,
        public bool $evaluaciones,
        public bool $simulacros,
        public bool $reportes,
        public ?string $observacion,
    ) {}

    public static function fromArray(array $data): self
    {
        throw ValidationException::withMessages(['operacion' => 'Use DecisionHabilitacionData; no se permite sustituir banderas arbitrariamente.']);
    }

    public function toArray(): array
    {
        return [
            'estado_hab' => $this->estado,
            'motivo_hab' => $this->motivo,
            'fecha_inicio_hab' => $this->fechaInicio,
            'fecha_fin_hab' => $this->fechaFin,
            'habilitado_evaluaciones_hab' => $this->evaluaciones,
            'habilitado_simulacros_hab' => $this->simulacros,
            'habilitado_reportes_hab' => $this->reportes,
            'observacion_hab' => $this->observacion,
        ];
    }

    private static function nullable(mixed $value): ?string
    {
        return filled($value) ? trim((string) $value) : null;
    }
}
