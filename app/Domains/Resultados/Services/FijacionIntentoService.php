<?php

namespace App\Domains\Resultados\Services;

use App\Domains\Resultados\DTOs\FijacionIntentoData;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Repositories\FijacionIntentoRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/** La implementación no habilita la cobertura: el corte beta requiere resolución de Dirección 00. */
final class FijacionIntentoService
{
    public const ESTADO = 'CONDICIONADA_POR_EPOCA';

    public function bloquearEscritor(): ?string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('La época se bloquea al principio de la TX.');
        }
        if (DB::getDriverName() === 'pgsql') {
            return DB::selectOne('select inc03_bloquear_epoca() as cobertura')->cobertura;
        }
        // SQLite solo apoya tests; no acredita frontera entre snapshots.
        $hubo = DB::table('trazabilidad_epocas')->whereNotNull('activada_at')->exists();
        $active = DB::table('trazabilidad_epocas')->where('estado', 'ACTIVA')->whereNotNull('activada_at')->first();
        if ($hubo && ! $active) {
            throw ValidationException::withMessages(['evaluacion' => 'Nuevos inicios suspendidos.']);
        }

        return $active?->cobertura_id;
    }

    public function bloquearLectura(EvaluacionAplicada $e): void
    {
        if ($e->esFijada()) {
            $epoch = DB::table('trazabilidad_epocas')->where('cobertura_id', $e->cobertura_id)->sharedLock()->first();
            if (! $epoch?->activada_at) {
                throw new LogicException('Cobertura de intento no verificable.');
            }
        }
    }

    public function preparar(int $postulanteId, int $plantillaId, int $inscripcionId, string $coberturaId, ?int $simulacroId = null): int
    {
        $data = app(CapturaFijacionIntentoService::class)->capturar($postulanteId, $plantillaId, $inscripcionId, $simulacroId);

        return app(FijacionIntentoRepository::class)->prepararNuevo($data, $coberturaId);
    }

    public function recuperarPreparacion(int $id): FijacionIntentoData
    {
        return app(FijacionIntentoRepository::class)->leerPreparacion($id);
    }

    public function fijar(int $postulanteId, int $plantillaId, int $inscripcionId, string $coberturaId, ?int $simulacroId = null): EvaluacionAplicada
    {
        $data = app(CapturaFijacionIntentoService::class)->capturar($postulanteId, $plantillaId, $inscripcionId, $simulacroId);

        return app(FijacionIntentoRepository::class)->fijarNuevo($data, $coberturaId);
    }

    /** A4 solamente, después de A0–A3 y habilitación externa; nunca invocado al desplegar. */
    public function activarEpoca(string $coberturaId): void
    {
        if (DB::getDriverName() !== 'pgsql' || DB::transactionLevel() !== 1) {
            throw new LogicException('El corte requiere PostgreSQL y una TX A3 explícita.');
        }
        // backend_type/state pueden estar ocultos al rol normal: no filtrar por ellos.
        if (DB::selectOne('select count(*) as n from pg_stat_activity where datname=current_database() and pid<>pg_backend_pid()')->n > 0) {
            throw new LogicException('A2 no conforme: existen otras sesiones; no se terminan forzadamente.');
        }
        foreach (['preguntas', 'evaluaciones_aplicadas', 'pregunta_procedencias', 'evaluacion_preguntas_asignadas'] as $table) {
            $held = DB::selectOne("select exists(select 1 from pg_locks where pid=pg_backend_pid() and relation=to_regclass(?) and mode='ShareRowExclusiveLock' and granted) as held", [$table])->held;
            if (! $held) {
                throw new LogicException('Faltan locks A3 previos a la fila de época.');
            }
        }
        $e = DB::table('trazabilidad_epocas')->where('cobertura_id', $coberturaId)->lockForUpdate()->first();
        if (! $e || $e->estado !== 'PREPARADA' || $e->activada_at !== null
            || DB::table('evaluaciones_aplicadas')->where('estado_eval_apl', 'en_progreso')->exists()) {
            throw new LogicException('A4 no conforme; mantener barrera externa y conservar evidencia.');
        }
        DB::table('trazabilidad_epocas')->where('cobertura_id', $coberturaId)->update([
            'estado' => 'ACTIVA', 'activada_at' => now()->utc()->format('Y-m-d H:i:s.uP'),
            'corte_max_id_eval_apl' => (int) DB::table('evaluaciones_aplicadas')->max('id_eval_apl'),
            'corte_max_id_preg' => (int) DB::table('preguntas')->max('id_preg'),
        ]);
    }
}
