<?php

namespace App\Domains\Academico\Services;

use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\SimulacroProgramado;
use App\Domains\Academico\Repositories\DecisionHabilitacionRepository;
use App\Domains\Postulantes\Models\Postulante;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HabilitacionEfectivaService
{
    public const ACTIVIDADES = ['evaluaciones', 'simulacros', 'reportes'];

    public function automatico(MatriculaAcademica $m): array
    {
        $m->load('cuotas');
        [$estado, $causa, $enabled] = match (true) {
            $m->estado_matricula_mat === 'inactiva' => ['restringido', 'MATRICULA_INACTIVA', false],
            in_array($m->estado_matricula_mat, ['becada', 'exenta'], true) => ['habilitado', 'BENEFICIO_VIGENTE', true],
            $m->cuotas->contains('estado_cuota', 'vencida') => ['restringido', 'CUOTA_VENCIDA', false],
            $m->estado_matricula_mat === 'observada' || $m->cuotas->contains('estado_cuota', 'pendiente') => ['observado', 'OBSERVACION_PREVENTIVA', true],
            default => ['habilitado', 'SIN_RESTRICCION_AUTOMATICA', true],
        };

        return ['estado' => $estado, 'causas' => [$causa], 'actividades' => ['evaluaciones' => $enabled, 'simulacros' => $enabled, 'reportes' => true]];
    }

    public function resolver(?HabilitacionAcademica $hab, ?Carbon $ahora = null): array
    {
        $ahora ??= now()->utc();
        $deny = array_fill_keys(self::ACTIVIDADES, false);
        $invalid = ['automatico' => null, 'efectivo' => $deny, 'causas_bloqueo' => array_fill_keys(self::ACTIVIDADES, ['CONTEXTO_NO_VERIFICABLE']),
            'procedencia' => $hab?->procedencia_control_hab ?? 'legacy_desconocida', 'estado_hab' => 'restringido', 'decisiones' => [], 'siguiente_expiracion' => null];
        if (! $hab) {
            return $invalid;
        }
        $invalid['decisiones'] = app(DecisionHabilitacionRepository::class)->para($hab);
        $hab->load('matricula.inscripcion.programa', 'matricula.inscripcion.grupo', 'postulante');
        $m = $hab->matricula;
        $i = $m?->inscripcion;
        if (! $m || ! $i || $hab->id_insc !== $i->id_insc || $hab->id_post !== $i->id_post || $m->id_post !== $i->id_post
            || $m->id_prog !== $i->id_prog || $m->id_grupo !== $i->id_grupo
            || $i->estado_inscripcion !== 'activo' || $hab->postulante?->estado_post !== 'activo'
            || $i->programa?->estado_prog !== 'activo'
            || ($i->id_grupo && (! $i->grupo || $i->grupo->estado_grupo !== 'activo' || $i->grupo->id_prog !== $i->id_prog))) {
            return $invalid;
        }
        $auto = $this->automatico($m);
        $decisiones = app(DecisionHabilitacionRepository::class)->para($hab);
        $vigentes = $decisiones->filter(fn ($d) => ! $d->revocada_en_utc && $d->vigente_desde_utc->lte($ahora)
            && (! $d->vigente_hasta_utc || $ahora->lt($d->vigente_hasta_utc)));
        $efectivo = $auto['actividades'];
        $causas = [];
        $temporal = false;
        foreach (self::ACTIVIDADES as $actividad) {
            $veto = [];
            if ($vigentes->where('actividad', $actividad)->contains(fn ($d) => $d->tipo_decision === 'restriccion'
                || ($d->tipo_decision === 'conciliacion_legacy' && $d->causa_codigo === 'LEGACY_RESTRINGIR'))) {
                $veto[] = 'RESTRICCION_MANUAL';
            }
            if ($hab->procedencia_control_hab !== 'inc01a' && $hab->{'habilitado_'.$actividad.'_hab'} !== true) {
                $veto[] = 'LEGACY_SIN_CONCILIAR';
            }
            if (! $efectivo[$actividad]) {
                $excepcion = $auto['causas'] === ['CUOTA_VENCIDA'] && $actividad !== 'reportes'
                    && $vigentes->where('actividad', $actividad)->where('tipo_decision', 'excepcion')->where('causa_codigo', 'CUOTA_VENCIDA')->isNotEmpty();
                if ($excepcion && ! $veto) {
                    $efectivo[$actividad] = true;
                    $temporal = true;
                } else {
                    $veto = [...$veto, ...$auto['causas']];
                }
            }
            if ($veto) {
                $efectivo[$actividad] = false;
            }
            $causas[$actividad] = $veto;
        }
        $siguiente = $decisiones->flatMap(fn ($d) => $d->revocada_en_utc ? [] : [$d->vigente_desde_utc, $d->vigente_hasta_utc])
            ->filter(fn ($t) => $t && $t->gt($ahora))->sort()->first();

        return ['automatico' => $auto, 'efectivo' => $efectivo, 'causas_bloqueo' => $causas,
            'legacy_valores' => collect(self::ACTIVIDADES)->mapWithKeys(fn ($a) => [$a => $hab->{'habilitado_'.$a.'_hab'}])->all(),
            'procedencia' => $hab->procedencia_control_hab ?? 'legacy_desconocida', 'decisiones' => $decisiones,
            'estado_hab' => in_array(false, $efectivo, true) ? 'restringido' : ($temporal ? 'temporal' : $auto['estado']),
            'siguiente_expiracion' => $siguiente?->toISOString()];
    }

    public function presentar(HabilitacionAcademica $hab): HabilitacionAcademica
    {
        $r = $this->resolver($hab);
        $copy = clone $hab;
        $copy->setAttribute('resolucion', $r);
        $copy->setAttribute('estado_hab', $r['estado_hab']);
        foreach (self::ACTIVIDADES as $a) {
            $copy->setAttribute('habilitado_'.$a.'_hab', $r['efectivo'][$a]);
        }
        $copy->setAttribute('motivo_hab', collect($r['causas_bloqueo'])->flatten()->unique()->implode(', ') ?: $r['automatico']['causas'][0]);

        return $copy;
    }

    public function proyectar(HabilitacionAcademica $hab): HabilitacionAcademica
    {
        // PT01: ninguna proyección persistida puede reemplazar los valores legacy.
        if ($hab->procedencia_control_hab === 'inc01a') {
            $view = $this->presentar($hab);
            $hab->update($view->only(['estado_hab', 'motivo_hab', 'habilitado_evaluaciones_hab', 'habilitado_simulacros_hab', 'habilitado_reportes_hab']));
        }

        return $hab->refresh();
    }

    public function contextual(?Postulante $post, ?int $simulacroId = null, bool $lock = false, ?int $inscripcionId = null): ?HabilitacionAcademica
    {
        if (! $post) {
            return null;
        }
        if ($lock && DB::transactionLevel() < 1) {
            throw new \LogicException('La habilitación debe verificarse dentro de la transacción.');
        }
        $sim = $simulacroId ? SimulacroProgramado::find($simulacroId) : null;
        if ($simulacroId && ! $sim) {
            return null;
        }
        $inscripciones = InscripcionAcademica::where('id_post', $post->id_post)->where('estado_inscripcion', 'activo')
            ->when($lock, fn ($q) => $q->orderBy('id_insc')->lockForUpdate())
            ->when($inscripcionId !== null, fn ($q) => $q->whereKey($inscripcionId))
            ->when($sim, fn ($q) => $q->where('id_prog', $sim->id_prog)->when($sim->id_grupo, fn ($q) => $q->where('id_grupo', $sim->id_grupo)))->get();
        if ($inscripciones->count() !== 1) {
            return null;
        }
        $m = MatriculaAcademica::where('id_insc', $inscripciones->sole()->id_insc)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (! $m) {
            return null;
        }
        $hab = HabilitacionAcademica::where('id_insc', $m->id_insc)->where('id_mat', $m->id_mat)->where('id_post', $post->id_post)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($hab && $lock) {
            app(DecisionHabilitacionRepository::class)->para($hab, true);
            $m->cuotas()->orderBy('id_cuota')->lockForUpdate()->get();
        }

        return $hab;
    }

    public function autorizar(Postulante $post, string $actividad, ?int $sim = null, ?int $inscripcionId = null): void
    {
        $hab = $this->contextual($post, $sim, true, $inscripcionId);
        $r = $this->resolver($hab);
        if (! ($r['efectivo'][$actividad] ?? false)) {
            throw ValidationException::withMessages(['habilitacion' => 'Acceso a '.$actividad.' restringido: '.implode(', ', $r['causas_bloqueo'][$actividad] ?? ['CONTEXTO_NO_VERIFICABLE'])]);
        }
    }
}
