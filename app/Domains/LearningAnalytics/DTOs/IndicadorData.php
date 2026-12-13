<?php

namespace App\Domains\LearningAnalytics\DTOs;

use Illuminate\Support\Facades\DB;

final readonly class IndicadorData
{
    public function __construct(
        public ?float $valor,
        public string $estado,
        public int $n,
        public string $fuente,
        public string $formula,
        public array $filtros,
        public array $detalle = [],
        public array $advertencias = [],
    ) {}

    // No environment variable enables publication. Only verified test fixtures may bypass it.
    public static function permiteFixtures(): bool
    {
        return app()->environment('testing')
            && config('observatorio.fixtures_sinteticos') === true
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && empty(config('database.connections.sqlite.url'))
            && DB::connection()->getDriverName() === 'sqlite'
            && DB::connection()->getDatabaseName() === ':memory:';
    }

    public static function porcentaje(float $numerador, float $denominador): ?float
    {
        return $denominador > 0 ? 100 * $numerador / $denominador : null;
    }

    public function toArray(): array
    {
        return [
            'valor' => $this->valor,
            'unidad' => '%',
            'estado' => $this->estado,
            'n' => $this->n,
            'fuente' => $this->fuente,
            'formula' => $this->formula,
            'filtros' => $this->filtros,
            'procedencia' => self::permiteFixtures() ? 'SINTÉTICA / ENTORNO AISLADO' : 'PUBLICACION_RESTRINGIDA',
            'advertencias' => $this->advertencias,
            ...$this->detalle,
        ];
    }
}
