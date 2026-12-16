<?php

namespace App\Domains\Resultados\Repositories;

use App\Domains\Resultados\DTOs\FijacionIntentoData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Persistencia preparatoria únicamente. No convierte evaluaciones ni confirma una FIJADA. */
final class FijacionIntentoRepository
{
    public function prepararNuevo(FijacionIntentoData $data, string $coberturaId): int
    {
        $this->requireTransaction();
        $epoch = DB::table('trazabilidad_epocas')->where('cobertura_id', $coberturaId)->first();
        if (! $epoch || $epoch->estado !== 'PREPARADA' || $epoch->activada_at !== null || $epoch->protocolo_version !== FijacionIntentoData::PROTOCOLO) {
            throw new LogicException('INC03A: solo preparación sin cobertura acreditada.');
        }

        // Unidad atómica incluso si el llamador captura una excepción de inserción hija.
        return DB::transaction(function () use ($data, $coberturaId) {
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:sP');
            $id = DB::table('evaluaciones_aplicadas')->insertGetId([
                'id_post' => $data->postulanteId, 'id_plantilla' => $data->plantillaId, 'id_sim' => $data->simulacroId,
                'codigo_eval_apl' => 'PREP-'.Str::uuid(), 'tipo_eval_apl' => 'convencional',
                'fecha_inicio_eval_apl' => $data->inicio->utc()->format('Y-m-d H:i:s'), 'estado_eval_apl' => 'en_progreso',
                'puntaje_maximo_eval_apl' => FijacionIntentoData::decimal($data->maximoCentavos()), 'intentos_eval_apl' => 1,
                'protocolo_asignacion_version' => FijacionIntentoData::PROTOCOLO, 'cobertura_id' => $coberturaId,
                'estado_traza' => 'PREPARANDO', 'cantidad_asignada' => count($data->preguntas),
                'duracion_segundos_fijada' => $data->duracionSegundos,
                'inicio_fijado_at' => $data->inicio->utc()->format('Y-m-d H:i:sP'), 'vence_at' => $data->vence()->utc()->format('Y-m-d H:i:sP'),
                'id_insc_fijada' => $data->inscripcionId, 'id_mat_fijada' => $data->matriculaId,
                'id_prog_fijado' => $data->programaId, 'id_grupo_fijado' => $data->grupoId,
                'created_at' => $now, 'updated_at' => $now,
            ], 'id_eval_apl');
            foreach ($data->preguntas as $q) {
                DB::table('evaluacion_preguntas_asignadas')->insert([
                    'id_eval_apl' => $id, 'id_preg' => $q['id_preg'], 'orden_asignado' => $q['orden'],
                    'puntaje_maximo_asignado' => FijacionIntentoData::decimal($q['centavos']),
                    'id_tem_asignado' => $q['id_tem'], 'id_area_asignada' => $q['id_area'], 'id_mat_asignada' => $q['id_mat'],
                    'etiquetas_taxonomia_fijadas' => json_encode($q['etiquetas'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'registrado_at' => $now,
                ]);
            }

            return $id;
        });
    }

    public function leerPreparacion(int $id): FijacionIntentoData
    {
        $this->requireTransaction();
        $e = DB::table('evaluaciones_aplicadas')->where('id_eval_apl', $id)->first();
        if (! $e || $e->estado_traza !== 'PREPARANDO' || $e->protocolo_asignacion_version !== FijacionIntentoData::PROTOCOLO || $e->asignacion_fijada_at !== null) {
            throw new LogicException('No es una preparación compatible; no reinterpretar legacy o FIJADA.');
        }
        $rows = DB::table('evaluacion_preguntas_asignadas')->where('id_eval_apl', $id)->orderBy('orden_asignado')->get()->map(fn ($q) => [
            'id_preg' => (int) $q->id_preg, 'orden' => (int) $q->orden_asignado,
            'centavos' => FijacionIntentoData::centavos((string) $q->puntaje_maximo_asignado),
            'id_tem' => $q->id_tem_asignado === null ? null : (int) $q->id_tem_asignado,
            'id_area' => $q->id_area_asignada === null ? null : (int) $q->id_area_asignada,
            'id_mat' => $q->id_mat_asignada === null ? null : (int) $q->id_mat_asignada,
            'etiquetas' => (function () use ($q) {
                $labels = json_decode($q->etiquetas_taxonomia_fijadas, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($labels) || count($labels) !== 3 || ! array_key_exists('tema', $labels) || ! array_key_exists('area', $labels) || ! array_key_exists('materia', $labels)) {
                    throw new LogicException('Etiquetas persistidas inválidas.');
                }

                return ['tema' => $labels['tema'], 'area' => $labels['area'], 'materia' => $labels['materia']];
            })(),
        ])->all();
        $data = new FijacionIntentoData((int) $e->id_post, (int) $e->id_plantilla, $e->id_sim === null ? null : (int) $e->id_sim,
            (int) $e->id_insc_fijada, (int) $e->id_mat_fijada, (int) $e->id_prog_fijado, $e->id_grupo_fijado === null ? null : (int) $e->id_grupo_fijado,
            CarbonImmutable::parse($e->inicio_fijado_at, 'UTC'), (int) $e->duracion_segundos_fijada, $rows);
        if ((int) $e->cantidad_asignada !== count($rows) || FijacionIntentoData::centavos((string) $e->puntaje_maximo_eval_apl) !== $data->maximoCentavos()
            || ! CarbonImmutable::parse($e->vence_at, 'UTC')->equalTo($data->vence())) {
            throw new LogicException('Contrato persistido incoherente.');
        }

        return $data;
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('INC03A: preparación solo dentro de TX; aún no se puede confirmar.');
        }
    }
}
