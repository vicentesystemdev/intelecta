import { formatDateLatam } from '@/lib/dateOnly';
import {
    InstitutionalBanner,
    InstitutionalStatus,
    MetricTile,
    cardClass,
    secondaryButtonClass,
} from '@/Components/Institucional/InstitutionalUi';
import AdminLayout from '@/Layouts/AdminLayout';
import { Head, Link } from '@inertiajs/react';
import {
    ArrowLeft,
    Award,
    BookOpenCheck,
    CalendarCheck2,
    ClipboardCheck,
    GraduationCap,
    School,
    Target,
    UserRoundCheck,
    WalletCards,
} from 'lucide-react';
import { useState } from 'react';

const baseTabs = [
    ['datos', 'Datos académicos'],
    ['programa', 'Programa y grupo'],
    ['rendimiento', 'Rendimiento'],
    ['evaluaciones', 'Evaluaciones aplicadas'],
    ['administracion', 'Estado administrativo'],
    ['asistencia', 'Asistencia'],
    ['seguimiento', 'Seguimiento'],
];

export default function Show({
    postulante,
    inscripcion,
    rendimiento,
    posicion,
    percentil,
    recomendacion,
    tutorAsignado,
    administracion,
    asistencia,
    evaluacionesAplicadas = [],
    vistaDocente = false,
}) {
    const [activeTab, setActiveTab] = useState('datos');
    const fullName = `${postulante.nombres_post} ${postulante.apellidos_post}`;
    const score = (value) => (value === null || value === undefined ? '—' : Number(value).toFixed(1));
    const tabs = vistaDocente
        ? baseTabs.filter(([key]) => key !== 'administracion')
        : baseTabs;
    const detail = (label, value) => (
        <div className="rounded-xl border border-brand-border bg-brand-card p-4">
            <p className="text-xs text-text-muted">{label}</p>
            <p className="mt-1 break-words text-sm font-bold text-text-main">{value || 'No registrado'}</p>
        </div>
    );

    return (
        <AdminLayout
            title="Ficha Académica del Postulante"
            subtitle="Consolidación institucional de inscripción, rendimiento y seguimiento."
            wide
        >
            <Head title={`Ficha académica - ${fullName}`} />
            <div className="mb-4">
                <Link href={route('admin.institucional.ficha.index')} className={secondaryButtonClass}>
                    <ArrowLeft className="h-4 w-4" />
                    Volver a fichas
                </Link>
            </div>
            <InstitutionalBanner
                eyebrow="Seguimiento académico"
                title={fullName}
                description="Esta ficha consolida una lectura académica preliminar del postulante, integrando inscripción, grupo, rendimiento referencial y asistencia para apoyar el seguimiento tutorial."
                icon={GraduationCap}
                action={<InstitutionalStatus status={rendimiento?.nivel_riesgo_rend || 'Seguimiento regular'} />}
            />

            <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <MetricTile label="Promedio histórico referencial" value={score(rendimiento?.promedio_general_rend)} note="No agrega resultados FIJADA. Ver Evaluaciones aplicadas." icon={Award} tone="accent" />
                <MetricTile label="Asistencia" value={`${score(asistencia?.porcentaje ?? rendimiento?.asistencia_porcentaje_rend)}%`} note="Participación en el ciclo" icon={CalendarCheck2} tone="success" />
                <MetricTile label="Posición" value={posicion ? `#${posicion}` : '—'} note="Ranking del programa académico" icon={Target} tone="primary" />
                <MetricTile label="Percentil aproximado" value={percentil !== null ? `${percentil}` : '—'} note="Ubicación relativa referencial" icon={BookOpenCheck} tone="info" />
            </div>

            <div className={`${cardClass} overflow-hidden`}>
                <div className="flex gap-1 overflow-x-auto border-b border-brand-border p-2">
                    {tabs.map(([key, label]) => (
                        <button key={key} onClick={() => setActiveTab(key)} className={`shrink-0 rounded-xl px-4 py-2.5 text-xs font-bold transition ${activeTab === key ? 'bg-brand-secondary text-white' : 'text-text-muted hover:bg-brand-border/30 hover:text-text-main'}`}>
                            {label}
                        </button>
                    ))}
                </div>
                <div className="p-5 sm:p-6">
                    {activeTab === 'datos' && (
                        <div>
                            <h2 className="text-lg font-black text-text-main">Datos académicos del postulante</h2>
                            <p className="mt-1 text-sm text-text-muted">Información básica y objetivo de postulación.</p>
                            <div className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                                {detail('Nombres', postulante.nombres_post)}
                                {detail('Apellidos', postulante.apellidos_post)}
                                {!vistaDocente && detail('Fecha de nacimiento', formatDateLatam(postulante.fecha_nacimiento_post) || 'Pendiente de completar')}
                                {!vistaDocente && detail('Edad', postulante.edad_actual ? `${postulante.edad_actual} años` : null)}
                                {detail('Colegio de procedencia', postulante.colegio?.nombre_col)}
                                {detail('Universidad objetivo', postulante.carrera?.universidad?.sigla_uni || postulante.carrera?.universidad?.nombre_uni)}
                                {detail('Carrera objetivo', postulante.carrera?.nombre_car)}
                                {detail('Turno de referencia', postulante.turno_post)}
                                {detail('Gestión', postulante.gestion_post)}
                                {detail('Estado del postulante', postulante.estado_post)}
                            </div>
                        </div>
                    )}
                    {activeTab === 'programa' && (
                        <div>
                            <h2 className="text-lg font-black text-text-main">Programa y grupo/paralelo</h2>
                            <p className="mt-1 text-sm text-text-muted">Asignación institucional vigente para el ciclo de nivelación.</p>
                            <div className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                                {detail('Programa académico', inscripcion?.programa?.nombre_prog)}
                                {detail('Código del programa', inscripcion?.programa?.codigo_prog)}
                                {detail('Grupo/paralelo', inscripcion?.grupo?.nombre_grupo)}
                                {detail('Código del grupo', inscripcion?.grupo?.codigo_grupo)}
                                {detail(
                                    'Tutor responsable',
                                    tutorAsignado?.nombre_completo ||
                                        (tutorAsignado
                                            ? `${tutorAsignado.personal?.nombres} ${tutorAsignado.personal?.apellidos}`.trim()
                                            : null) ||
                                        inscripcion?.grupo?.tutor_responsable_grupo ||
                                        'Sin tutor asignado',
                                )}
                                {detail('Fecha de inscripción', inscripcion?.fecha_inscripcion ? new Date(`${inscripcion.fecha_inscripcion.slice(0, 10)}T00:00:00`).toLocaleDateString('es-BO') : null)}
                            </div>
                        </div>
                    )}
                    {activeTab === 'rendimiento' && (
                        <div>
                            <h2 className="text-lg font-black text-text-main">Rendimiento por materia</h2>
                            <p className="mt-1 text-sm text-text-muted">Lectura referencial consolidada del ciclo académico.</p>
                            <div className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                                {[['Matemática', rendimiento?.promedio_matematica_rend, 'bg-brand-primary'], ['Física', rendimiento?.promedio_fisica_rend, 'bg-brand-secondary'], ['Química', rendimiento?.promedio_quimica_rend, 'bg-brand-success'], ['Razonamiento académico', rendimiento?.promedio_paa_rend, 'bg-brand-accent']].map(([label, value, color]) => {
                                    const numeric = Number(value || 0);
                                    return <div key={label} className="rounded-2xl border border-brand-border p-5"><p className="text-xs font-bold text-text-muted">{label}</p><p className="mt-3 text-3xl font-black text-text-main">{score(value)}</p><div className="mt-4 h-2 overflow-hidden rounded-full bg-brand-border"><div className={`h-full rounded-full ${color}`} style={{ width: `${Math.min(100, numeric)}%` }} /></div></div>;
                                })}
                            </div>
                        </div>
                    )}
                    {activeTab === 'evaluaciones' && (
                        <div>
                            <h2 className="flex items-center gap-2 text-lg font-black text-text-main">
                                <ClipboardCheck className="h-5 w-5 text-brand-secondary" />
                                Evaluaciones aplicadas
                            </h2>
                            <p className="mt-1 text-sm text-text-muted">
                                Historial trazable de aplicaciones y puntajes calculados.
                            </p>
                            {evaluacionesAplicadas.length ? (
                                <div className="mt-5 grid gap-3">
                                    {evaluacionesAplicadas.map((evaluacion) => (
                                        <article
                                            key={evaluacion.id_eval_apl}
                                            className="grid gap-4 rounded-2xl border border-brand-border bg-brand-bg p-4 md:grid-cols-[1fr_130px_130px_140px]"
                                        >
                                            <div>
                                                <p className="break-words text-sm font-black leading-snug text-text-main">
                                                    {evaluacion.plantilla?.nombre_plan || 'Plantilla no disponible'}
                                                </p>
                                                <p className="mt-1 text-xs text-text-muted">
                                                    {evaluacion.codigo_eval_apl || 'Sin código de aplicación'}
                                                </p>
                                            </div>
                                            <div>
                                                <p className="text-[10px] font-bold uppercase tracking-wider text-text-muted">Puntaje</p>
                                                <p className="mt-1 text-sm font-black text-text-main">
                                                    {Number(evaluacion.puntaje_total_eval_apl || 0).toFixed(2)} / {Number(evaluacion.puntaje_maximo_eval_apl || 0).toFixed(2)}
                                                </p>
                                            </div>
                                            <div>
                                                <p className="text-[10px] font-bold uppercase tracking-wider text-text-muted">Porcentaje</p>
                                                <p className="mt-1 text-lg font-black text-brand-primary dark:text-slate-100">
                                                    {Number(evaluacion.porcentaje_eval_apl || 0).toFixed(1)}%
                                                </p>
                                            </div>
                                            <div>
                                                <p className="text-[10px] font-bold uppercase tracking-wider text-text-muted">Finalización</p>
                                                <p className="mt-1 text-xs font-semibold leading-5 text-text-main">
                                                    {evaluacion.fecha_fin_eval_apl
                                                        ? new Date(evaluacion.fecha_fin_eval_apl).toLocaleString('es-BO', { dateStyle: 'medium', timeStyle: 'short' })
                                                        : 'En progreso'}
                                                </p>
                                            </div>
                                        </article>
                                    ))}
                                </div>
                            ) : (
                                <div className="mt-5 rounded-2xl border border-dashed border-brand-border p-8 text-center">
                                    <p className="font-bold text-text-main">Sin evaluaciones aplicadas registradas.</p>
                                    <p className="mt-1 text-sm text-text-muted">
                                        El historial se mostrará cuando el postulante finalice una evaluación desde su portal.
                                    </p>
                                </div>
                            )}
                        </div>
                    )}
                    {activeTab === 'administracion' && (
                        <div>
                            <h2 className="flex items-center gap-2 text-lg font-black text-text-main">
                                <WalletCards className="h-5 w-5 text-brand-secondary" />
                                Estado administrativo académico
                            </h2>
                            <p className="mt-1 text-sm text-text-muted">
                                Lectura interna de matrícula, cuotas y habilitación vigente.
                            </p>
                            {administracion ? (
                                <>
                                    <div className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                                        {detail('Código de matrícula', administracion.matricula?.codigo_mat)}
                                        <div className="rounded-xl border border-brand-border bg-brand-card p-4">
                                            <p className="text-xs text-text-muted">Estado de matrícula</p>
                                            <div className="mt-2"><InstitutionalStatus status={administracion.matricula?.estado_matricula_mat} /></div>
                                        </div>
                                        <div className="rounded-xl border border-brand-border bg-brand-card p-4">
                                            <p className="text-xs text-text-muted">Estado de cuotas</p>
                                            <div className="mt-2"><InstitutionalStatus status={administracion.estadoCuotas} /></div>
                                        </div>
                                        {detail('Saldo pendiente referencial', `Bs ${Number(administracion.saldoPendiente || 0).toFixed(2)}`)}
                                        <div className="rounded-xl border border-brand-border bg-brand-card p-4">
                                            <p className="text-xs text-text-muted">Habilitación académica</p>
                                            <div className="mt-2"><InstitutionalStatus status={administracion.habilitacion?.estado_hab || 'Sin registro'} /></div>
                                        </div>
                                        {detail('Beneficio', administracion.matricula?.tipo_beneficio_mat)}
                                    </div>
                                    <div className="mt-5 grid gap-4 sm:grid-cols-3">
                                        {[
                                            ['Evaluaciones', administracion.habilitacion?.habilitado_evaluaciones_hab],
                                            ['Simulacros', administracion.habilitacion?.habilitado_simulacros_hab],
                                            ['Reportes', administracion.habilitacion?.habilitado_reportes_hab],
                                        ].map(([label, enabled]) => (
                                            <div key={label} className="rounded-2xl border border-brand-border p-4">
                                                <p className="text-xs font-bold text-text-muted">{label}</p>
                                                <p className={`mt-2 text-sm font-black ${enabled ? 'text-brand-success' : 'text-text-muted'}`}>
                                                    {enabled ? 'Acceso habilitado' : 'Acceso restringido'}
                                                </p>
                                            </div>
                                        ))}
                                    </div>
                                    <div className="mt-5 rounded-2xl bg-brand-bg p-5">
                                        <p className="text-xs font-bold uppercase tracking-wider text-text-muted">Observación administrativa</p>
                                        <p className="mt-3 text-sm leading-6 text-text-main">
                                            {administracion.habilitacion?.observacion_hab ||
                                                administracion.matricula?.observacion_mat ||
                                                'Sin observaciones administrativas vigentes.'}
                                        </p>
                                    </div>
                                </>
                            ) : (
                                <div className="mt-5 rounded-2xl border border-dashed border-brand-border p-8 text-center">
                                    <p className="font-bold text-text-main">Sin registro administrativo</p>
                                    <p className="mt-1 text-sm text-text-muted">
                                        No existe una matrícula académica asociada a la inscripción vigente.
                                    </p>
                                </div>
                            )}
                        </div>
                    )}
                    {activeTab === 'asistencia' && (
                        <div>
                            <h2 className="flex items-center gap-2 text-lg font-black text-text-main">
                                <CalendarCheck2 className="h-5 w-5 text-brand-secondary" />
                                Control de asistencia académica
                            </h2>
                            <p className="mt-1 text-sm text-text-muted">
                                Variable complementaria para seguimiento académico.
                            </p>
                            {asistencia?.total > 0 ? (
                                <>
                                    <div className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                                        {[
                                            ['Asistencia', `${Number(asistencia.porcentaje).toFixed(1)}%`],
                                            ['Registros', asistencia.total],
                                            ['Presentes', asistencia.presentes],
                                            ['Ausentes', asistencia.ausentes],
                                            ['Retrasos / justificados', `${asistencia.retrasos} / ${asistencia.justificados}`],
                                        ].map(([label, value]) => (
                                            <div key={label} className="rounded-2xl border border-brand-border bg-brand-card p-4">
                                                <p className="text-xs font-bold text-text-muted">{label}</p>
                                                <p className="mt-2 text-2xl font-black text-text-main">{value}</p>
                                            </div>
                                        ))}
                                    </div>
                                    <div className="mt-6">
                                        <h3 className="text-sm font-black text-text-main">Últimas asistencias</h3>
                                        <div className="mt-3 grid gap-3 md:grid-cols-2">
                                            {asistencia.ultimas.map((registro) => (
                                                <article key={registro.id_asist} className="rounded-2xl border border-brand-border bg-brand-bg p-4">
                                                    <div className="flex items-start justify-between gap-3">
                                                        <div>
                                                            <p className="text-sm font-bold text-text-main">
                                                                {registro.grupo?.nombre_grupo || 'Grupo no disponible'}
                                                            </p>
                                                            <p className="mt-1 text-xs text-text-muted">
                                                                {registro.fecha_asist
                                                                    ? new Date(`${registro.fecha_asist.slice(0, 10)}T00:00:00`).toLocaleDateString('es-BO')
                                                                    : 'Sin fecha'} · {registro.sesion_asist}
                                                            </p>
                                                        </div>
                                                        <InstitutionalStatus status={registro.estado_asist} />
                                                    </div>
                                                    <p className="mt-3 text-xs leading-5 text-text-muted">
                                                        {registro.observacion_asist || 'Sin observación registrada.'}
                                                    </p>
                                                </article>
                                            ))}
                                        </div>
                                    </div>
                                </>
                            ) : (
                                <div className="mt-5 rounded-2xl border border-dashed border-brand-border p-8 text-center">
                                    <p className="font-bold text-text-main">Sin registros de asistencia</p>
                                    <p className="mt-1 text-sm text-text-muted">
                                        Aún no se consolidaron sesiones académicas para este postulante.
                                    </p>
                                </div>
                            )}
                        </div>
                    )}
                    {activeTab === 'seguimiento' && (
                        <div>
                            <h2 className="text-lg font-black text-text-main">Seguimiento académico</h2>
                            <p className="mt-1 text-sm text-text-muted">Observaciones y orientación institucional para tutoría.</p>
                            <div className="mt-5 grid gap-5 lg:grid-cols-2">
                                <div className="rounded-2xl border border-brand-border bg-brand-bg p-5"><p className="text-xs font-bold uppercase tracking-wider text-text-muted">Estado de seguimiento</p><div className="mt-3"><InstitutionalStatus status={rendimiento?.nivel_riesgo_rend || 'Seguimiento regular'} /></div><p className="mt-4 text-sm leading-6 text-text-muted">{rendimiento?.observacion_rend || 'Información pendiente de consolidación académica.'}</p></div>
                                <div className="rounded-2xl border border-brand-secondary/25 bg-brand-secondary/10 p-5"><p className="text-xs font-bold uppercase tracking-wider text-brand-secondary">Recomendación institucional</p><p className="mt-3 text-sm leading-6 text-text-main">{recomendacion}</p></div>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </AdminLayout>
    );
}
