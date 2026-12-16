<?php

use App\Domains\Academico\Models\RendimientoPostulante;
use App\Domains\Academico\Services\AmbitoDocenteService;
use App\Domains\Institucional\Models\Carrera;
use App\Domains\Institucional\Models\Colegio;
use App\Http\Controllers\Admin\BitacoraSistemaController;
use App\Http\Controllers\Admin\CopiaSeguridadController;
use App\Http\Controllers\Admin\RolPermisoController;
use App\Http\Controllers\Admin\UsuarioController;
use App\Http\Controllers\Analisis\ObservatorioController;
use App\Http\Controllers\AreaConocimientoController;
use App\Http\Controllers\BancoIntegridadController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Estudiante\SeguimientoAcademicoController;
use App\Http\Controllers\EvaluacionAplicadaController;
use App\Http\Controllers\Institucional\AsignacionTutorController;
use App\Http\Controllers\Institucional\AsistenciaAcademicaController;
use App\Http\Controllers\Institucional\CargoController;
use App\Http\Controllers\Institucional\FichaAcademicaController;
use App\Http\Controllers\Institucional\GrupoAcademicoController;
use App\Http\Controllers\Institucional\HabilitacionAcademicaController;
use App\Http\Controllers\Institucional\InscripcionAcademicaController;
use App\Http\Controllers\Institucional\MatriculaCuotaController;
use App\Http\Controllers\Institucional\ObservacionAcademicaController;
use App\Http\Controllers\Institucional\PersonalInstitucionalController;
use App\Http\Controllers\Institucional\ProgramaAcademicoController;
use App\Http\Controllers\Institucional\RankingAcademicoController;
use App\Http\Controllers\Institucional\SimulacroProgramadoController;
use App\Http\Controllers\Institucional\TutorAcademicoController;
use App\Http\Controllers\MateriaController;
use App\Http\Controllers\PanelAcademicoController;
use App\Http\Controllers\PlantillaEvaluacionController;
use App\Http\Controllers\PostulanteController;
use App\Http\Controllers\PrediccionO2Controller;
use App\Http\Controllers\PreguntaController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReporteAcademicoController;
use App\Http\Controllers\ResultadoAcademicoController;
use App\Http\Controllers\TemaController;
use App\Http\Middleware\EnsureStudentAccess;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/evaluaciones-postulante', function () {
    return Inertia::render('Public/EvaluacionesPostulante');
})->name('evaluaciones-postulante');

Route::get('/dashboard', DashboardController::class)
    ->middleware(['auth', 'verified', 'administrative', 'permission:dashboard.ver'])
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::prefix('areas-conocimiento')
        ->middleware(['verified', 'administrative'])
        ->name('areas-conocimiento.')
        ->group(function () {
            Route::get('/', [AreaConocimientoController::class, 'index'])->middleware('permission:areas.ver')->name('index');
            Route::get('/crear', [AreaConocimientoController::class, 'create'])->middleware('permission:areas.crear')->name('create');
            Route::post('/', [AreaConocimientoController::class, 'store'])->middleware('permission:areas.crear')->name('store');
            Route::get('/{area}/editar', [AreaConocimientoController::class, 'edit'])->middleware('permission:areas.editar')->name('edit');
            Route::put('/{area}', [AreaConocimientoController::class, 'update'])->middleware('permission:areas.editar')->name('update');
        });

    Route::prefix('temas')
        ->middleware(['verified', 'administrative'])
        ->name('temas.')
        ->group(function () {
            Route::get('/', [TemaController::class, 'index'])->middleware('permission:temas.ver')->name('index');
            Route::get('/crear', [TemaController::class, 'create'])->middleware('permission:temas.crear')->name('create');
            Route::post('/', [TemaController::class, 'store'])->middleware('permission:temas.crear')->name('store');
            Route::get('/{tema}/editar', [TemaController::class, 'edit'])->middleware('permission:temas.editar')->name('edit');
            Route::put('/{tema}', [TemaController::class, 'update'])->middleware('permission:temas.editar')->name('update');
        });

    Route::prefix('preguntas')
        ->middleware(['verified', 'administrative'])
        ->name('preguntas.')
        ->group(function () {
            Route::get('/', [PreguntaController::class, 'index'])->middleware('permission:preguntas.ver')->name('index');
            Route::get('/crear', [PreguntaController::class, 'create'])->middleware('permission:preguntas.crear')->name('create');
            Route::post('/', [PreguntaController::class, 'store'])->middleware('permission:preguntas.crear')->name('store');
            Route::get('/{pregunta}', [PreguntaController::class, 'show'])->middleware('permission:preguntas.ver')->name('show');
            Route::get('/{pregunta}/editar', [PreguntaController::class, 'edit'])->middleware('permission:preguntas.editar')->name('edit');
            Route::put('/{pregunta}', [PreguntaController::class, 'update'])->middleware('permission:preguntas.editar')->name('update');
            Route::patch('/{pregunta}/estado', [PreguntaController::class, 'cambiarEstado'])->middleware('permission:preguntas.eliminar')->name('cambiar-estado');
        });

    Route::prefix('plantillas-evaluacion')
        ->middleware(['verified', 'administrative'])
        ->name('plantillas-evaluacion.')
        ->group(function () {
            Route::get('/', [PlantillaEvaluacionController::class, 'index'])->middleware('permission:plantillas.ver')->name('index');
            Route::get('/crear', [PlantillaEvaluacionController::class, 'create'])->middleware('permission:plantillas.crear')->name('create');
            Route::post('/', [PlantillaEvaluacionController::class, 'store'])->middleware('permission:plantillas.crear')->name('store');
            Route::get('/{plantilla}', [PlantillaEvaluacionController::class, 'show'])->middleware('permission:plantillas.ver')->name('show');
            Route::get('/{plantilla}/editar', [PlantillaEvaluacionController::class, 'edit'])->middleware('permission:plantillas.editar')->name('edit');
            Route::put('/{plantilla}', [PlantillaEvaluacionController::class, 'update'])->middleware('permission:plantillas.editar')->name('update');
            Route::patch('/{plantilla}/estado', [PlantillaEvaluacionController::class, 'cambiarEstado'])->middleware('permission:plantillas.eliminar')->name('cambiar-estado');
        });

    Route::prefix('postulantes')
        ->middleware(['verified', 'administrative'])
        ->name('postulantes.')
        ->group(function () {
            Route::get('/', [PostulanteController::class, 'index'])
                ->middleware('permission:postulantes.ver')
                ->name('index');
            Route::get('/crear', [PostulanteController::class, 'create'])
                ->middleware('permission:postulantes.crear')
                ->name('create');
            Route::post('/', [PostulanteController::class, 'store'])
                ->middleware('permission:postulantes.crear')
                ->name('store');
            Route::get('/{postulante}', [PostulanteController::class, 'show'])
                ->middleware('permission:postulantes.ver')
                ->name('show');
            Route::get('/{postulante}/editar', [PostulanteController::class, 'edit'])
                ->middleware('permission:postulantes.editar')
                ->name('edit');
            Route::put('/{postulante}', [PostulanteController::class, 'update'])
                ->middleware('permission:postulantes.editar')
                ->name('update');
            Route::patch('/{postulante}/estado', [PostulanteController::class, 'cambiarEstado'])
                ->middleware('permission:postulantes.eliminar')
                ->name('cambiar-estado');
        });

    Route::get('/reportes-academicos', [ReporteAcademicoController::class, 'index'])
        ->middleware(['verified', 'administrative', 'permission:reportes.ver'])
        ->name('reportes-academicos.index');
    Route::get('/reportes-academicos/pdf/{tipo}', [ReporteAcademicoController::class, 'descargarPdf'])
        ->middleware(['verified', 'administrative', 'permission:reportes.ver'])
        ->name('reportes.pdf');
    Route::get('/reportes-academicos/excel/{tipo}', [ReporteAcademicoController::class, 'descargarExcel'])
        ->middleware(['verified', 'administrative', 'permission:reportes.ver'])
        ->name('reportes.excel');

    // Rutas planificadas del panel administrativo
    Route::prefix('admin')
        ->middleware(['verified', 'administrative'])
        ->group(function () {
            Route::prefix('institucional')
                ->name('admin.institucional.')
                ->group(function () {
                    Route::get('/cargos', [CargoController::class, 'index'])->middleware('organization:cargos.ver')->name('cargos.index');
                    Route::post('/cargos', [CargoController::class, 'store'])->middleware('organization:cargos.crear')->name('cargos.store');
                    Route::put('/cargos/{cargo}', [CargoController::class, 'update'])->middleware('organization:cargos.editar')->name('cargos.update');
                    Route::patch('/cargos/{cargo}/estado', [CargoController::class, 'cambiarEstado'])->middleware('organization:cargos.cambiar_estado')->name('cargos.estado');
                    Route::get('/personal', [PersonalInstitucionalController::class, 'index'])->middleware('organization:personal.ver')->name('personal.index');
                    Route::get('/personal/usuarios-elegibles', [PersonalInstitucionalController::class, 'usuariosElegibles'])->middleware('organization:personal.ver')->name('personal.usuarios-elegibles');
                    Route::post('/personal', [PersonalInstitucionalController::class, 'store'])->middleware('organization:personal.crear')->name('personal.store');
                    Route::put('/personal/{personal}', [PersonalInstitucionalController::class, 'update'])->middleware('organization:personal.editar')->name('personal.update');
                    Route::patch('/personal/{personal}/estado', [PersonalInstitucionalController::class, 'cambiarEstado'])->middleware('organization:personal.cambiar_estado')->name('personal.estado');
                    Route::post('/personal/{personal}/vincular', [PersonalInstitucionalController::class, 'vincular'])->middleware('organization:personal.ver')->name('personal.vincular');

                    Route::get('/programas', [ProgramaAcademicoController::class, 'index'])
                        ->middleware('permission:programas.ver')
                        ->name('programas.index');
                    Route::post('/programas', [ProgramaAcademicoController::class, 'store'])
                        ->middleware('permission:programas.crear')
                        ->name('programas.store');
                    Route::put('/programas/{programa}', [ProgramaAcademicoController::class, 'update'])
                        ->middleware('permission:programas.editar')
                        ->name('programas.update');

                    Route::get('/grupos', [GrupoAcademicoController::class, 'index'])
                        ->middleware('permission:grupos.ver')
                        ->name('grupos.index');
                    Route::post('/grupos', [GrupoAcademicoController::class, 'store'])
                        ->middleware('permission:grupos.crear')
                        ->name('grupos.store');
                    Route::put('/grupos/{grupo}', [GrupoAcademicoController::class, 'update'])
                        ->middleware('permission:grupos.editar')
                        ->name('grupos.update');

                    Route::get('/inscripciones', [InscripcionAcademicaController::class, 'index'])
                        ->middleware('permission:inscripciones.ver')
                        ->name('inscripciones.index');
                    Route::post('/inscripciones', [InscripcionAcademicaController::class, 'store'])
                        ->middleware('permission:inscripciones.crear')
                        ->name('inscripciones.store');
                    Route::patch('/inscripciones/{inscripcion}', [InscripcionAcademicaController::class, 'update'])
                        ->middleware('permission:inscripciones.editar')
                        ->name('inscripciones.update');

                    Route::get('/simulacros', [SimulacroProgramadoController::class, 'index'])
                        ->middleware('permission:simulacros.ver')
                        ->name('simulacros.index');
                    Route::post('/simulacros', [SimulacroProgramadoController::class, 'store'])
                        ->middleware('permission:simulacros.crear')
                        ->name('simulacros.store');
                    Route::put('/simulacros/{simulacro}', [SimulacroProgramadoController::class, 'update'])
                        ->middleware('permission:simulacros.editar')
                        ->name('simulacros.update');

                    Route::get('/ranking', [RankingAcademicoController::class, 'index'])
                        ->middleware('permission:ranking.ver')
                        ->name('ranking.index');
                    Route::get('/ficha-academica', [FichaAcademicaController::class, 'index'])
                        ->middleware('permission:ficha-academica.ver')
                        ->name('ficha.index');
                    Route::get('/ficha-academica/{postulante}', [FichaAcademicaController::class, 'show'])
                        ->middleware('permission:ficha-academica.ver')
                        ->name('ficha.postulante');

                    Route::get('/tutores', [TutorAcademicoController::class, 'index'])
                        ->middleware('permission:tutores.ver')
                        ->name('tutores.index');
                    Route::post('/tutores', [TutorAcademicoController::class, 'store'])
                        ->middleware('permission:tutores.crear')
                        ->name('tutores.store');
                    Route::get('/tutores/{tutor}', [TutorAcademicoController::class, 'show'])
                        ->middleware('permission:tutores.ver')
                        ->name('tutores.show');
                    Route::patch('/tutores/{tutor}', [TutorAcademicoController::class, 'update'])
                        ->middleware('permission:tutores.editar')
                        ->name('tutores.update');

                    Route::get('/asignacion-tutores', [AsignacionTutorController::class, 'index'])
                        ->middleware('permission:asignaciones-tutores.ver')
                        ->name('asignacion-tutores.index');
                    Route::post('/asignacion-tutores', [AsignacionTutorController::class, 'store'])
                        ->middleware('permission:asignaciones-tutores.crear')
                        ->name('asignacion-tutores.store');
                    Route::patch('/asignacion-tutores/{asignacion}', [AsignacionTutorController::class, 'update'])
                        ->middleware('permission:asignaciones-tutores.editar')
                        ->name('asignacion-tutores.update');

                    Route::get('/matriculas-cuotas', [MatriculaCuotaController::class, 'index'])
                        ->middleware('permission:matriculas-cuotas.ver')
                        ->name('matriculas-cuotas.index');
                    Route::post('/matriculas-cuotas', [MatriculaCuotaController::class, 'storeMatricula'])
                        ->middleware('permission:matriculas-cuotas.crear')
                        ->name('matriculas-cuotas.store');
                    Route::patch('/matriculas-cuotas/{matricula}', [MatriculaCuotaController::class, 'updateMatricula'])
                        ->middleware('permission:matriculas-cuotas.editar')
                        ->name('matriculas-cuotas.update');
                    Route::post('/cuotas', [MatriculaCuotaController::class, 'storeCuota'])
                        ->middleware('permission:matriculas-cuotas.crear')
                        ->name('cuotas.store');
                    Route::patch('/cuotas/{cuota}', [MatriculaCuotaController::class, 'updateCuota'])
                        ->middleware('permission:matriculas-cuotas.editar')
                        ->name('cuotas.update');

                    Route::get('/habilitacion-academica', [HabilitacionAcademicaController::class, 'index'])
                        ->middleware('permission:habilitacion-academica.ver')
                        ->name('habilitacion.index');
                    Route::patch('/habilitacion-academica/{habilitacion}', [HabilitacionAcademicaController::class, 'update'])
                        ->middleware('permission:habilitacion-academica.editar')
                        ->name('habilitacion.update');
                    Route::post('/habilitacion-academica/{habilitacion}/decisiones', [HabilitacionAcademicaController::class, 'update'])
                        ->middleware('permission:habilitacion-academica.editar')
                        ->name('habilitacion.decisiones');

                    Route::get('/habilitacion-academica/{habilitacion}/observaciones', [ObservacionAcademicaController::class, 'index'])
                        ->middleware('permission:habilitacion-academica.ver')
                        ->name('observaciones.index');
                    Route::post('/habilitacion-academica/{habilitacion}/observaciones', [ObservacionAcademicaController::class, 'store'])
                        ->middleware('permission:habilitacion-academica.editar')
                        ->name('observaciones.store');
                    Route::patch('/habilitacion-academica/{habilitacion}/observaciones/{observacion}/resolver', [ObservacionAcademicaController::class, 'resolver'])
                        ->middleware('permission:habilitacion-academica.editar')
                        ->name('observaciones.resolver');

                    Route::get('/asistencia', [AsistenciaAcademicaController::class, 'index'])
                        ->middleware('permission:asistencia.ver')
                        ->name('asistencia.index');
                    Route::post('/asistencia', [AsistenciaAcademicaController::class, 'store'])
                        ->middleware('permission:asistencia.crear')
                        ->name('asistencia.store');
                    Route::post('/asistencia/grupo', [AsistenciaAcademicaController::class, 'storeGroup'])
                        ->middleware('permission:asistencia.crear')
                        ->name('asistencia.store-grupo');
                    Route::patch('/asistencia/{asistencia}', [AsistenciaAcademicaController::class, 'update'])
                        ->middleware('permission:asistencia.editar')
                        ->name('asistencia.update');
                });

            Route::prefix('gestion-academica')->group(function () {
                Route::get('/docentes', function () {
                    return Inertia::render('Modulos/TutoresAcademicos');
                })->middleware('permission:tutores.ver')->name('admin.docentes');

                Route::get('/carreras', function (Request $request, AmbitoDocenteService $ambito) {
                    abort_unless($ambito->esGlobal($request->user(), 'postulantes.ver'), 403);

                    $items = Carrera::query()
                        ->with('universidad:id_uni,nombre_uni,sigla_uni')
                        ->withCount('postulantes')
                        ->orderBy('nombre_car')
                        ->get();

                    return Inertia::render('Catalogos/Index', [
                        'tipo' => 'carreras',
                        'items' => $items,
                        'metricas' => [
                            'total' => $items->count(),
                            'activos' => $items->where('estado_car', 'activo')->count(),
                            'vinculados' => $items->where('postulantes_count', '>', 0)->count(),
                            'postulantes' => $items->sum('postulantes_count'),
                        ],
                    ]);
                })->middleware('permission:postulantes.ver')->name('admin.carreras');

                Route::get('/colegios', function (Request $request, AmbitoDocenteService $ambito) {
                    abort_unless($ambito->esGlobal($request->user(), 'postulantes.ver'), 403);

                    $items = Colegio::query()
                        ->withCount('postulantes')
                        ->orderBy('nombre_col')
                        ->get();

                    return Inertia::render('Catalogos/Index', [
                        'tipo' => 'colegios',
                        'items' => $items,
                        'metricas' => [
                            'total' => $items->count(),
                            'activos' => $items->where('estado_col', 'activo')->count(),
                            'vinculados' => $items->where('postulantes_count', '>', 0)->count(),
                            'postulantes' => $items->sum('postulantes_count'),
                        ],
                    ]);
                })->middleware('permission:postulantes.ver')->name('admin.colegios');
            });

            Route::prefix('evaluaciones')->group(function () {
                Route::redirect('/areas', '/areas-conocimiento')
                    ->middleware('permission:areas.ver')
                    ->name('admin.evaluaciones.areas');
                Route::redirect('/temas', '/temas')
                    ->middleware('permission:temas.ver')
                    ->name('admin.evaluaciones.temas');
                Route::redirect('/preguntas', '/preguntas')
                    ->middleware('permission:preguntas.ver')
                    ->name('admin.evaluaciones.preguntas');
                Route::redirect('/plantillas', '/plantillas-evaluacion')
                    ->middleware('permission:plantillas.ver')
                    ->name('admin.evaluaciones.plantillas');

                Route::get('/materias', [MateriaController::class, 'index'])
                    ->middleware('permission:materias.ver')->name('admin.evaluaciones.materias');
                Route::post('/materias', [MateriaController::class, 'store'])
                    ->middleware('permission:materias.crear')->name('admin.evaluaciones.materias.store');
                Route::put('/materias/{materia}', [MateriaController::class, 'update'])
                    ->middleware('permission:materias.editar')->name('admin.evaluaciones.materias.update');
                Route::patch('/materias/{materia}/estado', [MateriaController::class, 'changeStatus'])
                    ->middleware('permission:materias.cambiar_estado')->name('admin.evaluaciones.materias.estado');

                Route::get('/', function () {
                    return Inertia::render('Modulos/CentroEvaluaciones');
                })->middleware('permission:evaluaciones.ver')->name('admin.evaluaciones.index');

                Route::get('/resultados', [ResultadoAcademicoController::class, 'index'])
                    ->middleware('permission:resultados.ver')
                    ->name('admin.evaluaciones.resultados');
            });

            Route::prefix('analisis')->group(function () {
                Route::get('/observatorio', ObservatorioController::class)
                    ->middleware('permission:asistencia.ver|resultados.ver')
                    ->name('admin.analisis.observatorio');

                Route::get('/learning-analytics', function () {
                    return Inertia::render('Analisis/LearningAnalytics');
                })->middleware('permission:learning_analytics.ver')->name('admin.analisis.learning-analytics');

                Route::get('/riesgo-academico', function () {
                    $registros = RendimientoPostulante::query()
                        ->with([
                            'postulante:id_post,nombres_post,apellidos_post,id_car',
                            'postulante.carrera:id_car,nombre_car',
                            'programa:id_prog,nombre_prog',
                            'grupo:id_grupo,nombre_grupo',
                        ])
                        ->orderByRaw("CASE nivel_riesgo_rend WHEN 'Atención prioritaria' THEN 0 WHEN 'Seguimiento regular' THEN 1 ELSE 2 END")
                        ->orderBy('promedio_general_rend')
                        ->take(24)
                        ->get();

                    return Inertia::render('Analisis/RiesgoAcademico', [
                        'registros' => $registros,
                        'metricas' => [
                            'total' => $registros->count(),
                            'prioritarios' => $registros->where('nivel_riesgo_rend', 'Atención prioritaria')->count(),
                            'seguimiento' => $registros->where('nivel_riesgo_rend', 'Seguimiento regular')->count(),
                            'favorables' => $registros->where('nivel_riesgo_rend', 'Alto rendimiento')->count(),
                        ],
                    ]);
                })->middleware('permission:indicadores.ver')->name('admin.analisis.riesgo-academico');
            });

            Route::prefix('sistema')->middleware('security')->group(function () {
                Route::get('/copias-seguridad', [CopiaSeguridadController::class, 'index'])->name('admin.sistema.backups.index');
                Route::post('/copias-seguridad', [CopiaSeguridadController::class, 'store'])->name('admin.sistema.backups.store');
                Route::get('/usuarios', [UsuarioController::class, 'index'])
                    ->middleware('permission:usuarios.ver')
                    ->name('admin.sistema.usuarios');
                Route::post('/usuarios', [UsuarioController::class, 'store'])
                    ->middleware('permission:usuarios.crear')
                    ->name('admin.sistema.usuarios.store');
                Route::put('/usuarios/{usuario}', [UsuarioController::class, 'update'])
                    ->middleware('permission:usuarios.editar')
                    ->name('admin.sistema.usuarios.update');
                Route::post('/usuarios/{usuario}/bloquear', [UsuarioController::class, 'bloquear'])
                    ->name('admin.sistema.usuarios.bloquear');
                Route::put('/usuarios/{usuario}/roles', [UsuarioController::class, 'asignarRoles'])
                    ->middleware('permission:usuarios.asignar_roles')->name('admin.sistema.usuarios.roles');
                Route::post('/usuarios/{usuario}/desbloquear', [UsuarioController::class, 'desbloquear'])
                    ->name('admin.sistema.usuarios.desbloquear');
                Route::post('/usuarios/{usuario}/reenviar-activacion', [UsuarioController::class, 'reenviarActivacion'])
                    ->middleware('throttle:6,1')->name('admin.sistema.usuarios.reenviar-activacion');

                Route::get('/roles-permisos', [RolPermisoController::class, 'index'])
                    ->middleware('permission:roles-permisos.ver')
                    ->name('admin.sistema.roles-permisos');
                Route::put('/roles-permisos/{rol}', [RolPermisoController::class, 'update'])
                    ->middleware('permission:roles-permisos.editar')
                    ->name('admin.sistema.roles-permisos.update');

                Route::get('/bitacora', [BitacoraSistemaController::class, 'index'])
                    ->middleware('permission:bitacora.ver')
                    ->name('admin.sistema.bitacora.index');
                Route::get('/bitacora/exportar', [BitacoraSistemaController::class, 'exportar'])
                    ->middleware('permission:bitacora.exportar')
                    ->name('admin.sistema.bitacora.exportar');

                Route::get('/configuracion', function () {
                    return Inertia::render('Sistema/Configuracion/Index');
                })->middleware('permission:configuracion.ver')->name('admin.sistema.configuracion');
            });
        });

    Route::get('/estudiante/evaluaciones', [EvaluacionAplicadaController::class, 'index'])
        ->middleware(['verified', EnsureStudentAccess::class])
        ->name('estudiante.evaluaciones');
    Route::get('/estudiante/mi-ficha', [SeguimientoAcademicoController::class, 'ficha'])
        ->middleware(['verified', EnsureStudentAccess::class])
        ->name('estudiante.ficha');
    Route::get('/estudiante/ranking', [SeguimientoAcademicoController::class, 'ranking'])
        ->middleware(['verified', EnsureStudentAccess::class])
        ->name('estudiante.ranking');
    Route::post(
        '/estudiante/evaluaciones/{plantilla}/iniciar',
        [EvaluacionAplicadaController::class, 'iniciar'],
    )
        ->middleware(['verified', EnsureStudentAccess::class])
        ->name('estudiante.evaluaciones.iniciar');
    Route::post(
        '/estudiante/evaluaciones/{evaluacion}/enviar',
        [EvaluacionAplicadaController::class, 'enviar'],
    )
        ->middleware(['verified', EnsureStudentAccess::class])
        ->name('estudiante.evaluaciones.enviar');

    Route::patch('/estudiante/evaluaciones/{evaluacion}/borrador', [EvaluacionAplicadaController::class, 'guardarBorrador'])
        ->middleware(['verified', EnsureStudentAccess::class])
        ->name('estudiante.evaluaciones.borrador');
    Route::post('/estudiante/evaluaciones/{evaluacion}/vencimiento', [EvaluacionAplicadaController::class, 'cerrarVencida'])
        ->middleware(['verified', EnsureStudentAccess::class])
        ->name('estudiante.evaluaciones.vencimiento');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

require __DIR__.'/auth.php';

Route::middleware(['auth', 'verified', 'permission:preguntas.ver'])->get('/banco-integridad', [BancoIntegridadController::class, 'index'])->name('banco.integridad');
Route::middleware(['auth', 'verified', 'permission:preguntas.editar'])->post('/alternativas/{alternativa}/clasificacion', [BancoIntegridadController::class, 'clasificar'])->name('distractores.clasificar');

require __DIR__.'/cat.php';

Route::middleware(['auth', 'verified', 'permission:resultados.ver', 'permission:asistencia.ver'])->group(function () {
    Route::get('/academico/seguimiento', [PanelAcademicoController::class, 'index'])->name('academico.panel');
    Route::post('/academico/sesiones', [PanelAcademicoController::class, 'sesion'])->middleware('permission:asistencia.crear')->name('academico.sesiones');
    Route::get('/academico/seguimiento/exportar/{format}', [PanelAcademicoController::class, 'export'])->middleware('permission:reportes.ver')->name('academico.export');
});

Route::middleware(['auth', 'verified', 'permission:resultados.ver'])->get('/academico/prediccion-o2', [PrediccionO2Controller::class, 'index'])->name('academico.prediccion');
