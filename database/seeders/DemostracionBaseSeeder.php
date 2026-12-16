<?php

namespace Database\Seeders;

use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\InscripcionAcademica;
use App\Domains\Academico\Models\MatriculaAcademica;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Repositories\HabilitacionAcademicaRepository;
use App\Domains\Evaluaciones\Models\Materia;
use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Postulantes\Models\Postulante;
use App\Domains\Seguridad\Enums\EstadoCuenta;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Población OPERATIVA ficticia. No utiliza ningún dataset científico. */
class DemostracionBaseSeeder extends Seeder
{
    public static function guard(): void
    {
        $sqlite = app()->environment('testing') && DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:';
        $pg = DB::getDriverName() === 'pgsql' && config('database.connections.pgsql.host') === '127.0.0.1'
            && (string) config('database.connections.pgsql.port') === '5433' && config('database.connections.pgsql.database') === 'intelecta_beta04_trabajo';
        if (! $sqlite && ! $pg) {
            throw new \RuntimeException('Seeder exclusivo de beta04_trabajo nueva o SQLite en memoria.');
        }
        if ($pg) {
            $i = DB::selectOne('select current_database() as db,current_user as role,host(inet_server_addr()) as host,inet_server_port() as port');
            if ($i->db !== 'intelecta_beta04_trabajo' || $i->role !== 'beta04_app' || $i->host !== '127.0.0.1' || $i->port !== 5433) {
                throw new \RuntimeException('Identidad beta distinta.');
            }
        }
    }

    public function run(): void
    {
        self::guard();
        if (DB::table('users')->exists() || DB::table('postulantes')->exists()) {
            throw new \RuntimeException('Carga inicial requiere tablas vacías; no repetir a ciegas.');
        }
        DB::transaction(function () {
            $this->call([RolesAndUsersSeeder::class, MateriasSeeder::class, AreasConocimientoSeeder::class, TemasSeeder::class, PreguntasSeeder::class, PreguntasCienciasSeeder::class]);
            for ($p = 1; $p <= 2; $p++) {
                $program = ProgramaAcademico::create(['codigo_prog' => 'DEMO-P'.$p, 'nombre_prog' => 'Programa académico ficticio '.$p, 'estado_prog' => 'activo', 'fecha_inicio_prog' => today('America/La_Paz')->subWeeks(6), 'fecha_fin_prog' => today('America/La_Paz')->addWeeks(6)]);
                for ($g = 1; $g <= 2; $g++) {
                    GrupoAcademico::create(['id_prog' => $program->id_prog, 'codigo_grupo' => 'DEMO-'.$p.'-'.$g, 'nombre_grupo' => 'Grupo ficticio '.$p.'-'.$g, 'estado_grupo' => 'activo', 'capacidad_grupo' => 300]);
                }
            }
            foreach (Materia::all() as $m) {
                $ids = Pregunta::whereHas('tema.area', fn ($q) => $q->where('id_mat', $m->id_mat))->orderBy('id_preg')->limit(4)->pluck('id_preg');
                if ($ids->count() !== 4) {
                    throw new \RuntimeException('Cobertura inicial insuficiente '.$m->codigo_mat);
                }
                $plan = PlantillaEvaluacion::create(['nombre_plan' => 'DEMO '.$m->codigo_mat.' v1', 'duracion_minutos_plan' => 10, 'estado_plan' => 'activa']);
                foreach ($ids as $order => $id) {
                    $plan->preguntas()->attach($id, ['orden_pp' => $order + 1, 'puntaje_pp' => '25.00']);
                }
            }
            self::agregarPersonas(12);
        });
    }

    public static function agregarPersonas(int $hasta): void
    {
        self::guard();
        if ($hasta < 1 || $hasta > 1000) {
            throw new \InvalidArgumentException('Población fuera del alcance.');
        }
        $groups = GrupoAcademico::where('codigo_grupo', 'like', 'DEMO-%')->orderBy('id_grupo')->get();
        if ($groups->count() !== 4) {
            throw new \RuntimeException('Grupos de la demostración incompletos.');
        }
        $password = User::role('Estudiante')->firstOrFail()->getRawOriginal('password');
        for ($n = 1; $n <= $hasta; $n++) {
            $code = 'DEMO-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            $existing = Postulante::where('observaciones_post', $code)->first();
            if ($existing) {
                $i = InscripcionAcademica::where('id_post', $existing->id_post)->get();
                if (! $existing->user_id || $i->count() !== 1 || MatriculaAcademica::where('id_insc', $i->sole()->id_insc)->count() !== 1) {
                    throw new \RuntimeException('Fixture existente incompleta: conservar y conciliar.');
                }

                continue;
            } // Append exclusivamente; no altera existentes.
            DB::transaction(function () use ($n, $code, $groups, $password) {
                $group = $groups[($n - 1) % 4];
                $email = 'postulante'.str_pad((string) $n, 4, '0', STR_PAD_LEFT).'@demo.intelecta.test';
                $email = match ($n) {
                    1 => RolesAndUsersSeeder::STUDENT_EMAIL,2 => 'diego.mamani@postulante.avalancha.edu.bo',3 => 'mariana.quispe@postulante.avalancha.edu.bo',default => $email
                };
                $user = $n <= 3 ? User::where('email', $email)->firstOrFail() : null;
                if ($n > 3 && User::where('email', $email)->exists()) {
                    throw new \RuntimeException('Cuenta sin postulante esperado; conciliación manual.');
                }
                $user ??= User::forceCreate(['name' => 'Persona ficticia '.$n, 'email' => $email, 'password' => $password, 'email_verified_at' => now(), 'estado_cuenta' => EstadoCuenta::ACTIVA]);
                $user->assignRole('Estudiante');
                $post = Postulante::forceCreate(['observaciones_post' => $code, 'nombres_post' => 'Persona ficticia', 'apellidos_post' => (string) $n, 'email_post' => $email, 'gestion_post' => 2026, 'estado_post' => 'activo', 'user_id' => $user->id]);
                $i = InscripcionAcademica::create(['id_post' => $post->id_post, 'id_prog' => $group->id_prog, 'id_grupo' => $group->id_grupo, 'fecha_inscripcion' => today('America/La_Paz')->subWeeks(6), 'estado_inscripcion' => 'activo']);
                $m = MatriculaAcademica::create(['id_insc' => $i->id_insc, 'id_post' => $post->id_post, 'id_prog' => $group->id_prog, 'id_grupo' => $group->id_grupo, 'fecha_matricula_mat' => today('America/La_Paz')->subWeeks(6), 'monto_matricula_mat' => 100, 'estado_matricula_mat' => 'activa']);
                app(HabilitacionAcademicaRepository::class)->syncForMatricula($m);
            });
        }
    }
}
