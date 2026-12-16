<?php

namespace App\Domains\Resultados\Services;

use App\Domains\Resultados\DTOs\FijacionIntentoData;
use App\Domains\Resultados\Repositories\FijacionIntentoRepository;
use LogicException;

/** Componente inactivo: no está conectado al flujo de rendición vigente. */
final class FijacionIntentoService
{
    public const ESTADO = 'BLOQUEADA_INC03A';

    public function preparar(int $postulanteId, int $plantillaId, int $inscripcionId, string $coberturaId, ?int $simulacroId = null): int
    {
        $data = app(CapturaFijacionIntentoService::class)->capturar($postulanteId, $plantillaId, $inscripcionId, $simulacroId);

        return app(FijacionIntentoRepository::class)->prepararNuevo($data, $coberturaId);
    }

    public function recuperarPreparacion(int $id): FijacionIntentoData
    {
        return app(FijacionIntentoRepository::class)->leerPreparacion($id);
    }

    public function fijar(): never
    {
        throw new LogicException(self::ESTADO.': faltan STOP-02, coordinación de escritores, consumidores, retención y A0–A5.');
    }

    public function activarEpoca(): never
    {
        $this->fijar();
    }
}
