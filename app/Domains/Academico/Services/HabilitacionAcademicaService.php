<?php

namespace App\Domains\Academico\Services;

use App\Domains\Academico\DTOs\DecisionHabilitacionData;
use App\Domains\Academico\DTOs\HabilitacionAcademicaData;
use App\Domains\Academico\Models\DecisionHabilitacion;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Repositories\AcademicoRepository;
use App\Domains\Academico\Repositories\DecisionHabilitacionRepository;
use App\Domains\Academico\Repositories\HabilitacionAcademicaRepository;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HabilitacionAcademicaService
{
    public function __construct(
        private readonly HabilitacionAcademicaRepository $repository,
        private readonly AcademicoRepository $academico,
    ) {}

    public function index(array $filters): array
    {
        return [
            'habilitaciones' => $this->repository->paginate($filters),
            'metricas' => $this->repository->metrics(),
            'programas' => $this->academico->programasOptions(),
            'grupos' => $this->academico->gruposOptions(),
        ];
    }

    public function update(
        HabilitacionAcademica $habilitacion,
        HabilitacionAcademicaData $data,
    ): HabilitacionAcademica {
        throw ValidationException::withMessages(['operacion' => 'Use una decisión explícita; la edición libre de banderas está deshabilitada.']);
    }

    public function decidir(HabilitacionAcademica $habilitacion, DecisionHabilitacionData $data, User $actor): HabilitacionAcademica
    {
        $d = $data->valores;
        $op = $d['operacion'];
        abort_unless($actor->can('habilitacion-academica.editar')
            && app(AmbitoDocenteService::class)->esGlobal($actor, 'habilitacion-academica.editar')
            && $actor->hasAnyRole(['Administrador', 'Super Administrador']), 403);
        $super = $actor->hasRole('Super Administrador');
        if (in_array($op, ['excepcion', 'conciliar'], true)) {
            abort_unless($super, 403);
        }

        return DB::transaction(function () use ($habilitacion, $actor, $super, $d, $op) {
            // Mismo orden que cuota/sincronización: matrícula -> habilitación -> decisiones -> cuotas.
            $m = MatriculaAcademica::whereKey($habilitacion->id_mat)->lockForUpdate()->first();
            if (! $m) {
                throw ValidationException::withMessages(['habilitacion' => 'CONTEXTO_NO_VERIFICABLE']);
            }
            $hab = HabilitacionAcademica::whereKey($habilitacion->id_hab)->lockForUpdate()->firstOrFail();
            if ($hab->id_mat !== $m->id_mat || $hab->id_insc !== $m->id_insc || $hab->id_post !== $m->id_post) {
                throw ValidationException::withMessages(['habilitacion' => 'CONTEXTO_NO_VERIFICABLE']);
            }
            $repo = app(DecisionHabilitacionRepository::class);
            $repo->para($hab, true);
            $m->cuotas()->orderBy('id_cuota')->lockForUpdate()->get();
            $resolver = app(HabilitacionEfectivaService::class);
            if ($op === 'revocar') {
                $decision = DecisionHabilitacion::where('id_hab', $hab->id_hab)->findOrFail($d['decision_id']);
                abort_unless($super || ($decision->tipo_decision === 'restriccion' && $decision->emitida_por_user_id === $actor->id), 403);
                if ($decision->operacion_uuid !== $d['operacion_uuid']) {
                    throw ValidationException::withMessages(['operacion_uuid' => 'La referencia de revocación no coincide.']);
                }
                if ($decision->revocada_en_utc) {
                    if ($decision->motivo_revocacion !== $d['motivo'] || $decision->revocada_por_user_id !== $actor->id) {
                        throw ValidationException::withMessages(['decision_id' => 'La decisión ya fue revocada por otro acto; no sobrescribir.']);
                    }

                    return $resolver->presentar($hab);
                }
                $decision->update(['revocada_en_utc' => now()->utc(), 'revocada_por_user_id' => $actor->id, 'motivo_revocacion' => $d['motivo']]);
            } else {
                $existentes = DecisionHabilitacion::where('operacion_uuid', $d['operacion_uuid'])->orWhere('lote_uuid', $d['operacion_uuid'])->get();
                if ($existentes->isNotEmpty()) {
                    $same = $existentes->every(function ($e) use ($d, $op, $actor, $hab) {
                        if ($e->id_hab !== $hab->id_hab || $e->emitida_por_user_id !== $actor->id || $e->motivo !== $d['motivo']) {
                            return false;
                        }
                        if ($op === 'conciliar') {
                            return $e->tipo_decision === 'conciliacion_legacy' && $e->causa_codigo === ($d['conciliacion'][$e->actividad] ? 'LEGACY_CONCILIADO' : 'LEGACY_RESTRINGIR');
                        }

                        return $e->tipo_decision === $op && $e->actividad === $d['actividad']
                            && $e->causa_codigo === ($op === 'excepcion' ? 'CUOTA_VENCIDA' : 'RESTRICCION_MANUAL')
                            && $e->vigente_desde_utc->equalTo(Carbon::parse($d['vigente_desde_utc']))
                            && (($e->vigente_hasta_utc === null && empty($d['vigente_hasta_utc']))
                                || ($e->vigente_hasta_utc && ! empty($d['vigente_hasta_utc']) && $e->vigente_hasta_utc->equalTo(Carbon::parse($d['vigente_hasta_utc']))));
                    });
                    if (! $same || $existentes->count() !== ($op === 'conciliar' ? 3 : 1)) {
                        throw ValidationException::withMessages(['operacion_uuid' => 'UUID ya utilizado con otro contenido.']);
                    }

                    return $resolver->presentar($hab);
                }
                $resolution = $resolver->resolver($hab);
                if (! $resolution['automatico']) {
                    throw ValidationException::withMessages(['habilitacion' => 'CONTEXTO_NO_VERIFICABLE']);
                }
                $now = now()->utc();
                $start = $op === 'conciliar' ? $now : Carbon::parse($d['vigente_desde_utc'])->utc();
                $end = ! empty($d['vigente_hasta_utc']) ? Carbon::parse($d['vigente_hasta_utc'])->utc() : null;
                if ($start->lt($now) || ($end && $end->lte($start))) {
                    throw ValidationException::withMessages(['vigente_desde_utc' => 'No se permiten decisiones retroactivas ni vigencias inválidas.']);
                }
                if ($op === 'excepcion' && ($d['actividad'] === 'reportes' || ($d['causa_codigo'] ?? '') !== 'CUOTA_VENCIDA'
                    || ! $end || $resolution['automatico']['causas'] !== ['CUOTA_VENCIDA'])) {
                    throw ValidationException::withMessages(['causa_codigo' => 'Solo CUOTA_VENCIDA efectivamente aplicable puede exceptuarse para E/S.']);
                }
                if ($op === 'conciliar' && $hab->procedencia_control_hab !== null) {
                    throw ValidationException::withMessages(['conciliacion' => 'El legado ya fue conciliado; no repetir con otro UUID.']);
                }
                $activities = $op === 'conciliar' ? HabilitacionEfectivaService::ACTIVIDADES : [$d['actividad']];
                foreach ($activities as $index => $a) {
                    DecisionHabilitacion::create([
                        'id_hab' => $hab->id_hab, 'actividad' => $a, 'tipo_decision' => $op === 'conciliar' ? 'conciliacion_legacy' : $op,
                        'causa_codigo' => $op === 'conciliar' ? ($d['conciliacion'][$a] ? 'LEGACY_CONCILIADO' : 'LEGACY_RESTRINGIR') : ($op === 'excepcion' ? 'CUOTA_VENCIDA' : 'RESTRICCION_MANUAL'),
                        'motivo' => $d['motivo'], 'emitida_por_user_id' => $actor->id, 'emitida_por_rol' => $super ? 'Super Administrador' : 'Administrador',
                        'vigente_desde_utc' => $start, 'vigente_hasta_utc' => $op === 'conciliar' ? null : $end,
                        'operacion_uuid' => $index === 0 ? $d['operacion_uuid'] : (string) Str::uuid(),
                        'lote_uuid' => $op === 'conciliar' ? $d['operacion_uuid'] : null,
                        'legacy_valor_previo' => $op === 'conciliar' ? $hab->{'habilitado_'.$a.'_hab'} : null,
                    ]);
                }
                if ($op === 'conciliar') {
                    $hab->update(['procedencia_control_hab' => 'inc01a']);
                }
            }
            $resolver->proyectar($hab);
            $presentada = $resolver->presentar($hab);
            $presentada->setAttribute('decision_cambio', true);

            return $presentada;
        });
    }
}
