<?php

namespace Database\Seeders;

use App\Domains\Academico\DTOs\SimulacroProgramadoData;
use App\Domains\Academico\Models\AsignacionTutor;
use App\Domains\Academico\Models\AsistenciaAcademica;
use App\Domains\Academico\Models\CuotaAcademica;
use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\SesionAcademica;
use App\Domains\Academico\Models\TutorAcademico;
use App\Domains\Academico\Services\AcademicoService;
use App\Domains\Cat\Services\IntentoCatService;
use App\Domains\Cat\Services\PrepararInstrumentoDemo;
use App\Domains\Evaluaciones\Models\Materia;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Institucional\Models\PersonalInstitucional;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Resultados\DTOs\EnviarEvaluacionData;
use App\Domains\Resultados\Models\EvaluacionAplicada;
use App\Domains\Resultados\Services\EvaluacionAplicadaService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Cohorte operativa nueva, determinista; no se importa SINT-1000 ni se crea investigación. */
class Demo1000OperativaSeeder extends Seeder
{
    public function run(): void
    {
        DemostracionBaseSeeder::guard();
        if (DB::table('demo_ejecuciones')->where('paquete', 'DEMO-1000-v1')->exists()) {
            throw new \RuntimeException('Carga ya registrada: revisar estado y evidencia; no repetir seeder a ciegas.');
        }
        if (EvaluacionAplicada::where('estado_eval_apl', 'en_progreso')->exists() || DB::table('intentos_cat')->where('estado', 'en_progreso')->exists()) {
            throw new \RuntimeException('Intentos activos afectados.');
        }
        if (Postulante::whereNull('observaciones_post')->orWhere('observaciones_post', 'not like', 'DEMO-%')->exists()) {
            throw new \RuntimeException('Población ajena a la fixture: conservar sin cambios.');
        }
        if (! DB::table('trazabilidad_epocas')->where('estado', 'ACTIVA')->exists()) {
            throw new \RuntimeException('FIJADA no activa; no fabricar legacy.');
        }
        $id = (string) Str::uuid();
        $now = now()->utc();
        DB::table('demo_ejecuciones')->insert(['id' => $id, 'paquete' => 'DEMO-1000-v1', 'estado' => 'EN_EJECUCION', 'fase' => 'PERSONAS', 'created_at' => $now, 'updated_at' => $now]);
        try {
            DemostracionBaseSeeder::agregarPersonas(1000);
            if (Postulante::count() !== 1000) {
                throw new \RuntimeException('Cardinalidad distinta de 1000.');
            }
            $admin = User::role('Administrador')->firstOrFail();
            $this->tutores();
            $this->cuotas();
            $this->sesiones($admin);
            $this->fase($id, 'EVALUACIONES');
            $this->evaluaciones($id);
            $this->fase($id, 'SIMULACROS');
            $this->simulacros($admin);
            $this->fase($id, 'CAT');
            $this->cat();
            $counts = ['postulantes' => Postulante::count(), 'inscripciones' => InscripcionAcademica::count(), 'matriculas' => MatriculaAcademica::count(), 'habilitaciones' => HabilitacionAcademica::count(), 'cuotas' => CuotaAcademica::count(), 'sesiones' => SesionAcademica::count(), 'asistencias' => AsistenciaAcademica::count(), 'evaluaciones' => EvaluacionAplicada::count(), 'respuestas' => DB::table('respuestas_evaluacion')->count(), 'cat' => DB::table('intentos_cat')->count()];
            DB::table('demo_ejecuciones')->where('id', $id)->update(['estado' => 'COMPLETADA', 'fase' => 'CIERRE', 'conteos' => json_encode($counts), 'updated_at' => now()->utc()]);
            $this->command?->info('DEMO-1000 completada: '.json_encode($counts));
        } catch (\Throwable $e) {
            DB::table('demo_ejecuciones')->where('id', $id)->update(['estado' => 'FALLIDA', 'updated_at' => now()->utc()]);
            throw $e;
        }
    }

    private function fase(string $id, string $phase): void
    {
        DB::table('demo_ejecuciones')->where('id', $id)->update(['fase' => $phase, 'updated_at' => now()->utc()]);
        $this->command?->info('DEMO-1000 fase '.$phase);
    }

    private function tutores(): void
    {
        $teachers = User::role('Docente')->orderBy('id')->get();
        $groups = GrupoAcademico::where('codigo_grupo', 'like', 'DEMO-%')->orderBy('id_grupo')->get();
        foreach ($groups as $n => $g) {
            $u = $teachers[$n % $teachers->count()];
            $p = PersonalInstitucional::forceCreate(['user_id' => $u->id, 'nombres' => 'Docente ficticio', 'apellidos' => 'DEMO '.($n + 1), 'estado' => 'activo']);
            $t = TutorAcademico::create(['personal_id' => $p->id_personal, 'especialidad_tutor' => 'Seguimiento académico DEMO', 'estado_tutor' => 'activo']);
            AsignacionTutor::create(['id_tutor' => $t->id_tutor, 'id_prog' => $g->id_prog, 'id_grupo' => $g->id_grupo, 'materia_referencia_asig' => 'Materias de demostración', 'rol_asig' => 'Tutor académico', 'fecha_inicio_asig' => today('America/La_Paz')->subWeeks(6), 'estado_asig' => 'activo']);
        }
    }

    private function cuotas(): void
    {
        foreach (MatriculaAcademica::orderBy('id_mat')->cursor() as $m) {
            $overdue = $m->id_post > 980 && $m->id_post % 7 === 0;
            CuotaAcademica::create(['id_mat' => $m->id_mat, 'nro_cuota' => 1, 'concepto_cuota' => 'Cuota ficticia de demostración, no arancel institucional', 'monto_cuota' => 100, 'fecha_vencimiento_cuota' => $overdue ? today('America/La_Paz')->subDay() : today('America/La_Paz')->addDays(15), 'estado_cuota' => $overdue ? 'pendiente' : 'pagada', 'fecha_pago_cuota' => $overdue ? null : today('America/La_Paz'), 'metodo_pago_cuota' => $overdue ? null : 'DEMO']);
        }
    }

    private function sesiones(User $admin): void
    {
        foreach (GrupoAcademico::where('codigo_grupo', 'like', 'DEMO-%')->orderBy('id_grupo')->get() as $g) {
            $people = InscripcionAcademica::where('id_grupo', $g->id_grupo)->orderBy('id_post')->pluck('id_post');
            foreach (Materia::orderBy('id_mat')->get() as $m) {
                foreach (range(1, 6) as $week) {
                    $start = today('America/La_Paz')->subWeeks(7 - $week)->setTime(8 + $m->id_mat, 0)->utc();
                    $session = SesionAcademica::create(['id_grupo' => $g->id_grupo, 'id_mat' => $m->id_mat, 'titulo' => 'DEMO '.$m->codigo_mat.' semana '.$week, 'inicio_at' => $start, 'fin_at' => $start->copy()->addMinutes(45), 'autor_id' => $admin->id]);
                    $rows = [];
                    foreach ($people as $post) {
                        if (($post + $week + $m->id_mat) % 10 === 0) {
                            continue;
                        }
                        $rows[] = ['id_sesion' => $session->id_sesion, 'id_prog' => $g->id_prog, 'id_grupo' => $g->id_grupo, 'id_post' => $post, 'fecha_asist' => $start->copy()->setTimezone('America/La_Paz')->format('Y-m-d'), 'sesion_asist' => 'S-'.$session->id_sesion, 'estado_asist' => ['presente', 'retraso', 'justificado', 'ausente'][($post + $week) % 4], 'observacion_asist' => 'Registro ficticio DEMO; carga actual de evento simulado', 'created_at' => now()->utc(), 'updated_at' => now()->utc()];
                    }
                    foreach (array_chunk($rows, 250) as $chunk) {
                        DB::table('asistencias_academicas')->insert($chunk);
                    }
                }
            }
        }
    }

    private function evaluaciones(string $execution): void
    {
        $plans = PlantillaEvaluacion::where('nombre_plan', 'like', 'DEMO % v1')->orderBy('id_plan')->get();
        if ($plans->count() !== 4) {
            throw new \RuntimeException('Instrumentos de demo ambiguos.');
        }
        $s = app(EvaluacionAplicadaService::class);
        $done = 0;
        foreach (Postulante::orderBy('id_post')->cursor() as $p) {
            if ($p->id_post > 980 && $p->id_post % 7 === 0) {
                continue;
            } // Escenario de deuda: no eludir D06 para generar resultados.
            $plan = $plans[intdiv($p->id_post - 1, 4) % 4];
            $i = InscripcionAcademica::where('id_post', $p->id_post)->sole();
            DB::transaction(function () use ($s, $p, $plan, $i, $execution) {
                $e = $s->iniciar($p, $plan, inscripcionId: $i->id_insc);
                $questions = $plan->preguntas()->with('alternativas')->orderBy('id_preg')->get();
                foreach ($questions as $n => $q) {
                    if (($p->id_post + $n) % 7 === 0) {
                        continue;
                    }$a = $q->alternativas->sortBy('orden_alt')->values()[($p->id_post + $n) % 5];
                    $s->guardarBorrador($e, $p, ['id_preg' => $q->id_preg, 'id_alt' => $a->id_alt, 'version' => 0]);
                }
                $s->enviar($e, $p, new EnviarEvaluacionData([], null));
                DB::table('demo_evaluaciones')->insert(['ejecucion_id' => $execution, 'id_post' => $p->id_post, 'id_plan' => $plan->id_plan, 'id_eval_apl' => $e->id_eval_apl]);
            });
            if (++$done % 100 === 0) {
                $this->command?->info('Evaluaciones FIJADA confirmadas: '.$done);
            }
        }
    }

    private function simulacros(User $admin): void
    {
        $plan = PlantillaEvaluacion::where('nombre_plan', 'DEMO MAT v1')->sole();
        foreach (GrupoAcademico::where('codigo_grupo', 'like', 'DEMO-%')->get() as $n => $g) {
            $start = CarbonImmutable::tomorrow('America/La_Paz')->setTime(9 + $n, 0);
            app(AcademicoService::class)->saveSimulacro(SimulacroProgramadoData::fromArray(['id_prog' => $g->id_prog, 'id_grupo' => $g->id_grupo, 'id_plantilla' => $plan->id_plan, 'titulo_sim' => 'DEMO-1000 programación ordinaria '.$g->codigo_grupo, 'fecha_sim' => $start->format('Y-m-d'), 'hora_inicio_sim' => $start->format('H:i:s'), 'hora_fin_sim' => $start->copy()->addMinutes(10)->format('H:i:s'), 'estado_sim' => 'programado', 'motivo_programacion' => 'Escenario ficticio reproducible DEMO-1000; no constituye horario institucional.']), actor: $admin);
        }
    }

    private function cat(): void
    {
        $instrument = app(PrepararInstrumentoDemo::class)->ejecutar();
        $s = app(IntentoCatService::class);
        foreach ([3, 4, 6] as $id) {
            $post = Postulante::findOrFail($id);
            $e = $s->iniciar($post, $instrument->id_instrumento_cat);
            while ($e->estado === 'en_progreso') {
                if ($e->calculo_pendiente || ! $e->id_preg_actual) {
                    throw new \RuntimeException('Cálculo CAT pendiente: conservar intento y detener esta fase sin reintento.');
                }
                $item = collect($e->snapshot['items'])->firstWhere('id_preg', $e->id_preg_actual);
                $e = $s->responder($post, $e->id_intento_cat, ['id_preg' => $item['id_preg'], 'id_alt' => $item['alternativas'][($id + $e->revision) % 5]['id_alt'], 'revision' => $e->revision]);
            }
        }
    }
}
