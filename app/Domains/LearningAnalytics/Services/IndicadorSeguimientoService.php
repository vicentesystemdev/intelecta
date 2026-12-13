<?php

namespace App\Domains\LearningAnalytics\Services;

use App\Domains\Academico\Models\AsistenciaAcademica;
use App\Domains\Academico\Services\AmbitoDocenteService;
use App\Domains\LearningAnalytics\DTOs\IndicadorData;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class IndicadorSeguimientoService
{
    public function __construct(private AmbitoDocenteService $ambito) {}

    public function calcular(User $user, array $filters): array
    {
        abort_unless($user->can('asistencia.ver') && ($this->ambito->esGlobal($user, 'asistencia.ver')
            || $this->ambito->esDocenteRestringido($user, 'asistencia.ver')), 403);
        $filters = array_intersect_key($filters, array_flip(['id_prog', 'id_grupo', 'fecha_inicio', 'fecha_fin']));
        $source = 'asistencias_academicas (fecha_asist)';
        $formula = '100 × (presente + retraso + justificado) / total_registros_elegibles';
        if (! IndicadorData::permiteFixtures()) {
            return (new IndicadorData(null, 'PUBLICACION_RESTRINGIDA', 0, $source, $formula, $filters))->toArray();
        }
        $query = $this->ambito->asistencias(AsistenciaAcademica::query(), $user)
            ->when($filters['id_prog'] ?? null, fn ($q, $id) => $q->where('id_prog', $id))
            ->when($filters['id_grupo'] ?? null, fn ($q, $id) => $q->where('id_grupo', $id))
            ->when($filters['fecha_inicio'] ?? null, fn ($q, $date) => $q->whereDate('fecha_asist', '>=', $date))
            ->when($filters['fecha_fin'] ?? null, fn ($q, $date) => $q->whereDate('fecha_asist', '<=', $date));
        // EXISTS in AmbitoDocenteService avoids multiplication by enrollments.
        $counts = DB::query()->fromSub($query->select('estado_asist'), 'a')
            ->selectRaw('estado_asist, COUNT(*) AS cantidad')->groupBy('estado_asist')->pluck('cantidad', 'estado_asist');
        $states = collect(['presente', 'retraso', 'ausente', 'justificado'])
            ->mapWithKeys(fn ($state) => [$state => (int) ($counts[$state] ?? 0)])->all();
        $eligible = array_sum($states);
        $counted = $states['presente'] + $states['retraso'] + $states['justificado'];
        $candidates = (int) $counts->sum();

        return (new IndicadorData(
            IndicadorData::porcentaje($counted, $eligible),
            $eligible > 0 ? 'CALCULABLE' : ($candidates > 0 ? 'RELACION_NO_VERIFICABLE' : 'SIN_REGISTROS'),
            $eligible, $source, $formula, $filters,
            [
                'estados' => $states, 'candidatos' => $candidates, 'elegibles' => $eligible,
                'excluidos' => $candidates - $eligible,
                'motivos_exclusion' => ['ESTADO_NO_RECONOCIDO' => $candidates - $eligible],
                'numerador' => $counted, 'denominador' => $eligible,
                'cobertura' => 'Registros no archivados dentro del ámbito autorizado y del período civil (America/La_Paz).',
            ],
            ['Las asistencias contabilizadas incluyen justificados; no equivalen a presencia física efectiva.'],
        ))->toArray();
    }
}
