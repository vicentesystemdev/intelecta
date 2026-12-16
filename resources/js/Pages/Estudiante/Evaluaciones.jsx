import InputError from '@/Components/InputError';
import ConfirmModal from '@/Components/ConfirmModal';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Progress } from '@/Components/ui/progress';
import StudentTrackingNav from '@/Components/Estudiante/StudentTrackingNav';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    Award,
    BookOpenCheck,
    CheckCircle2,
    Clock,
    GraduationCap,
    History,
    RefreshCw,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';

const formatTime = (seconds) => {
    const safeSeconds = Math.max(0, seconds);
    const minutes = Math.floor(safeSeconds / 60);
    const remaining = safeSeconds % 60;
    return `${String(minutes).padStart(2, '0')}:${String(remaining).padStart(2, '0')}`;
};

const formatDate = (value) =>
    value
        ? new Date(value).toLocaleString('es-BO', {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : 'Sin fecha';

export default function Evaluaciones({
    postulanteVinculado = false,
    habilitacionAcademica = null,
    estructuraResultadosDisponible = false,
    plantillas = [],
    evaluacionActiva = null,
    resultado = null,
    historial = [],
    cierrePendiente = null,
    observacionesAcademicas = [],
    simulacrosProgramados = [],
    contextosDisponibles = [],
    agregadosContextualizados = null,
}) {
    const { errors = {}, flash } = usePage().props;
    const [selectedTemplate, setSelectedTemplate] = useState(
        evaluacionActiva?.plantilla?.id_plan || plantillas[0]?.id_plan || '',
    );
    const [answers, setAnswers] = useState({});
    const [selectedContext, setSelectedContext] = useState(contextosDisponibles.length === 1 ? contextosDisponibles[0].id_insc : '');
    const context = contextosDisponibles.find(c => String(c.id_insc) === String(selectedContext));
    const [savedAnswers, setSavedAnswers] = useState({});
    const [saveStates, setSaveStates] = useState({});
    const [saveErrors, setSaveErrors] = useState({});
    const [processing, setProcessing] = useState(false);
    const [closeError, setCloseError] = useState('');
    const [confirmClose, setConfirmClose] = useState(null);
    const [secondsLeft, setSecondsLeft] = useState(evaluacionActiva?.segundos_restantes ?? 0);
    const activeRef = useRef(evaluacionActiva);
    const attemptRef = useRef(null);
    const answersRef = useRef({});
    const confirmedRef = useRef({});
    const versionsRef = useRef({});
    const queuedRef = useRef(new Map());
    const savingRef = useRef(new Set());
    const clockRef = useRef(null);
    const secondsRef = useRef(secondsLeft);
    const processingRef = useRef(false);
    const autoCloseRef = useRef(false);
    const mountedRef = useRef(true);
    activeRef.current = evaluacionActiva;
    secondsRef.current = secondsLeft;

    const accessRestricted = !evaluacionActiva && contextosDisponibles.length
        ? context?.evaluaciones !== true
        : evaluacionActiva?.id_sim
        ? habilitacionAcademica?.habilitado_simulacros_hab !== true
        : habilitacionAcademica?.habilitado_evaluaciones_hab !== true;
    const selected = useMemo(
        () => plantillas.find((item) => String(item.id_plan) === String(selectedTemplate)) || plantillas[0],
        [plantillas, selectedTemplate],
    );
    const answeredCount = Object.keys(answers).length;
    const savedCount = Object.keys(savedAnswers).length;
    const totalQuestions = evaluacionActiva?.preguntas?.length || 0;
    const submittedQuestions = evaluacionActiva?.preguntas?.filter((question) => answers[question.id_preg]) || [];
    const pendingCount = Object.keys(answers).filter((id) => saveStates[id] !== 'guardado').length;

    function syncClock(timing, reset = false) {
        if (!timing) return;
        const serverTime = Date.parse(timing.servidor_ahora);
        const endTime = Date.parse(timing.fecha_vencimiento);
        if (!Number.isFinite(serverTime) || !Number.isFinite(endTime)) return;
        if (!reset && clockRef.current && serverTime < clockRef.current.serverTime) return;
        let remaining = Math.max(0, endTime - serverTime);
        // Una confirmación retrasada no puede volver a extender el contador.
        if (!reset && clockRef.current) {
            remaining = Math.min(remaining, Math.max(0, clockRef.current.remaining - (performance.now() - clockRef.current.at)));
        }
        clockRef.current = {serverTime, remaining, at: performance.now()};
        secondsRef.current = Math.ceil(remaining / 1000);
        setSecondsLeft(secondsRef.current);
    }

    useEffect(() => {
        mountedRef.current = true;
        return () => { mountedRef.current = false; };
    }, []);

    useEffect(() => {
        if (!evaluacionActiva) return;
        const id = evaluacionActiva.id_eval_apl;
        if (attemptRef.current !== id) {
            attemptRef.current = id;
            answersRef.current = {};
            confirmedRef.current = {};
            versionsRef.current = {};
            queuedRef.current = new Map();
            savingRef.current = new Set();
            clockRef.current = null;
            autoCloseRef.current = false;
            setSaveErrors({});
            setSaveStates({});
            setCloseError('');
        }
        const next = {...answersRef.current};
        const states = {};
        for (const item of evaluacionActiva.borrador || []) {
            const key = String(item.id_preg);
            if (Number(item.version) < (versionsRef.current[key] || 0)) continue;
            versionsRef.current[key] = Number(item.version);
            if (item.id_alt != null) {
                confirmedRef.current[key] = Number(item.id_alt);
                if (!queuedRef.current.has(key) && !savingRef.current.has(key)) {
                    next[key] = Number(item.id_alt);
                    states[key] = 'guardado';
                }
            }
        }
        answersRef.current = next;
        setAnswers(next);
        setSavedAnswers({...confirmedRef.current});
        setSaveStates((current) => ({...current, ...states}));
        setSelectedTemplate(evaluacionActiva.plantilla.id_plan);
        syncClock(evaluacionActiva);
    }, [evaluacionActiva]);

    useEffect(() => {
        if (!evaluacionActiva || resultado) return undefined;
        const timer = window.setInterval(() => {
            const clock = clockRef.current;
            if (!clock) return;
            const remaining = Math.max(0, clock.remaining - (performance.now() - clock.at));
            secondsRef.current = Math.ceil(remaining / 1000);
            setSecondsLeft(secondsRef.current);
        }, 250);
        const beforeUnload = (event) => {
            if (queuedRef.current.size || savingRef.current.size) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        const refresh = () => {
            if (document.visibilityState === 'visible' && !processingRef.current) {
                router.reload({only: ['evaluacionActiva', 'resultado', 'historial', 'cierrePendiente', 'habilitacionAcademica']});
            }
        };
        window.addEventListener('beforeunload', beforeUnload);
        document.addEventListener('visibilitychange', refresh);
        window.addEventListener('online', refresh);
        return () => {
            window.clearInterval(timer);
            window.removeEventListener('beforeunload', beforeUnload);
            document.removeEventListener('visibilitychange', refresh);
            window.removeEventListener('online', refresh);
        };
    }, [evaluacionActiva?.id_eval_apl, resultado]);

    useEffect(() => {
        if (evaluacionActiva && !resultado && secondsLeft <= 0 && clockRef.current
            && !processing && !autoCloseRef.current && !cierrePendiente && !closeError) {
            submit(true);
        }
    }, [evaluacionActiva?.id_eval_apl, secondsLeft, resultado, processing, cierrePendiente, closeError]);

    function selectAnswer(questionId, alternativeId) {
        if (!activeRef.current || secondsRef.current <= 0 || processingRef.current || accessRestricted) return;
        const key = String(questionId);
        answersRef.current = {...answersRef.current, [key]: alternativeId};
        setAnswers(answersRef.current);
        queuedRef.current.set(key, alternativeId);
        setSaveStates((current) => ({...current, [key]: 'pendiente'}));
        setSaveErrors((current) => ({...current, [key]: ''}));
        void flushQuestion(key);
    }

    async function flushQuestion(key) {
        const active = activeRef.current;
        if (!active || savingRef.current.has(key) || !queuedRef.current.has(key)
            || secondsRef.current <= 0 || processingRef.current) return;
        const attemptId = active.id_eval_apl;
        const alternativeId = queuedRef.current.get(key);
        const version = versionsRef.current[key] || 0;
        queuedRef.current.delete(key);
        savingRef.current.add(key);
        setSaveStates((current) => ({...current, [key]: 'guardando'}));
        let continueQueue = false;
        try {
            const {data} = await axios.patch(
                route('estudiante.evaluaciones.borrador', attemptId),
                {id_preg: Number(key), id_alt: alternativeId, version},
                {headers: {Accept: 'application/json'}, timeout: 15000},
            );
            if (!mountedRef.current || activeRef.current?.id_eval_apl !== attemptId) return;
            versionsRef.current[key] = Number(data.respuesta.version);
            confirmedRef.current[key] = Number(data.respuesta.id_alt);
            setSavedAnswers({...confirmedRef.current});
            syncClock(data.tiempo);
            continueQueue = true;
            setSaveStates((current) => ({...current, [key]: queuedRef.current.has(key) ? 'pendiente' : 'guardado'}));
        } catch (error) {
            if (!mountedRef.current || activeRef.current?.id_eval_apl !== attemptId) return;
            if (error.response?.status === 409) {
                const actual = error.response.data.respuesta;
                versionsRef.current[key] = Number(actual?.version || 0);
                queuedRef.current.delete(key);
                const restored = {...answersRef.current};
                if (actual?.id_alt != null) {
                    confirmedRef.current[key] = Number(actual.id_alt);
                    restored[key] = Number(actual.id_alt);
                } else {
                    delete confirmedRef.current[key];
                    delete restored[key];
                }
                answersRef.current = restored;
                setAnswers(restored);
                setSavedAnswers({...confirmedRef.current});
                setSaveStates((current) => ({...current, [key]: 'conflicto'}));
                setSaveErrors((current) => ({...current, [key]: 'Se recuperó la selección confirmada en otra solicitud. Revisa y selecciona de nuevo si quieres cambiarla.'}));
            } else {
                queuedRef.current.set(key, answersRef.current[key]);
                setSaveStates((current) => ({...current, [key]: 'error'}));
                const message = Object.values(error.response?.data?.errors || {}).flat()[0]
                    || 'No se confirmó el guardado. Comprueba tu conexión y reintenta.';
                setSaveErrors((current) => ({...current, [key]: message}));
                if (error.response?.data?.errors?.evaluacion) {
                    router.reload({only: ['evaluacionActiva', 'resultado', 'historial', 'cierrePendiente']});
                }
            }
        } finally {
            if (mountedRef.current && activeRef.current?.id_eval_apl === attemptId) {
                savingRef.current.delete(key);
                if (continueQueue && queuedRef.current.has(key) && secondsRef.current > 0) void flushQuestion(key);
            }
        }
    }

    const start = () => {
        if (!selected || accessRestricted || !postulanteVinculado || !estructuraResultadosDisponible) return;
        router.post(route('estudiante.evaluaciones.iniciar', selected.id_plan),
            {tipo_eval_apl: selected.dificultad_plan, ...(selectedContext ? {id_insc: Number(selectedContext)} : {})},
            {preserveScroll: true, onStart: () => {processingRef.current = true; setProcessing(true);}, onFinish: () => {processingRef.current = false; setProcessing(false);}},
        );
    };

    function submit(expired = false, retry = false) {
        const active = activeRef.current;
        if (!active || processingRef.current) return;
        if (!expired && (savingRef.current.size || queuedRef.current.size || pendingCount
            || answeredCount < totalQuestions || !totalQuestions)) return;
        if (expired && autoCloseRef.current && !retry) return;
        processingRef.current = true;
        setProcessing(true);
        setCloseError('');
        const finish = () => {
            processingRef.current = false;
            if (mountedRef.current) setProcessing(false);
        };
        if (!expired) {
            router.post(route('estudiante.evaluaciones.enviar', active.id_eval_apl), {}, {
                preserveScroll: true, onFinish: finish,
            });
            return;
        }
        autoCloseRef.current = true;
        axios.post(route('estudiante.evaluaciones.vencimiento', active.id_eval_apl), {}, {
            headers: {Accept: 'application/json'}, timeout: 15000,
        }).then(({data}) => {
            if (!mountedRef.current || activeRef.current?.id_eval_apl !== active.id_eval_apl) return;
            router.get(route('estudiante.evaluaciones'), {resultado: data.id_eval_apl}, {onFinish: finish});
        }).catch((error) => {
            if (!mountedRef.current) return;
            const timing = error.response?.data?.tiempo;
            if (timing?.segundos_restantes > 0) {
                syncClock(timing, true);
                autoCloseRef.current = false;
            } else {
                setCloseError(Object.values(error.response?.data?.errors || {}).flat()[0]
                    || 'No se pudo confirmar el cierre. Reintenta al recuperar la conexión.');
            }
            finish();
        });
    }

    return (
        <AuthenticatedLayout
            header={
                <h2 className="flex items-center gap-2 text-xl font-bold text-text-main">
                    <GraduationCap className="h-6 w-6 text-brand-secondary" />
                    Centro de Evaluaciones Académicas
                </h2>
            }
        >
            <Head title="Evaluaciones del Postulante" />

            <main className="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
                <StudentTrackingNav />
                {!evaluacionActiva && contextosDisponibles.length > 0 && <section className="rounded-2xl border border-brand-border bg-brand-card p-5">
                    <label htmlFor="contexto-evaluacion" className="font-bold">Contexto de la evaluación libre</label>
                    <select id="contexto-evaluacion" value={selectedContext} onChange={e => setSelectedContext(e.target.value)} className="mt-2 block w-full rounded-lg text-slate-900">
                        <option value="">Seleccione una inscripción</option>
                        {contextosDisponibles.map(c => <option key={c.id_insc} value={c.id_insc}>{c.programa} · {c.grupo || 'Sin grupo'}{c.evaluaciones ? '' : ' · Acceso restringido'}</option>)}
                    </select>
                    <InputError message={errors.id_insc || errors.contexto} />
                </section>}
                {agregadosContextualizados && <section aria-label="Resultados por contexto" className="rounded-2xl border border-brand-border bg-brand-card p-5">
                    <h2 className="font-bold">Resultados por programa y grupo</h2>
                    {agregadosContextualizados.grupos.map(g => <p key={`${g.id_prog}:${g.id_grupo ?? 'NULL'}`}>Programa {g.id_prog} · {g.id_grupo ? `Grupo ${g.id_grupo}` : 'Sin grupo'}: {Number(g.promedio).toFixed(2)}% · {g.evaluaciones} evaluación(es)</p>)}
                    {!agregadosContextualizados.elegibles && <p>No hay resultados con contexto verificado para este resumen.</p>}
                    {!!agregadosContextualizados.excluidos.CONTEXTO_NO_VERIFICABLE && <p className="text-sm">{agregadosContextualizados.excluidos.CONTEXTO_NO_VERIFICABLE} resultado(s) histórico(s) sin contexto verificable: sus notas se conservan y no se incluyen en este resumen.</p>}
                </section>}
                {!evaluacionActiva && <section aria-label="Simulacros programados" className="space-y-3 rounded-2xl border border-brand-border bg-brand-card p-5">
                    <h2 className="font-bold">Simulacros programados</h2>
                    <p>Horario académico de Bolivia. La habilitación y la ventana se comprueban en el servidor al iniciar.</p>
                    <button className="rounded-lg border border-brand-border px-3 py-2" onClick={() => router.reload({ only: ['simulacrosProgramados', 'habilitacionAcademica'] })}>Actualizar disponibilidad</button>
                    {simulacrosProgramados.map(sim => <article key={sim.id_sim} className="rounded-lg border border-brand-border p-3">
                        <h3 className="font-semibold">{sim.titulo_sim}</h3><p>{sim.fecha_sim} · {sim.hora_inicio_sim?.slice(0, 5)} a {sim.hora_fin_sim?.slice(0, 5)} (America/La_Paz)</p>
                        <button disabled={!sim.disponible_ahora || processing} className="mt-2 rounded-lg border border-brand-border px-3 py-2 disabled:opacity-40" onClick={() => { setProcessing(true); router.post(route('estudiante.evaluaciones.iniciar', sim.id_plantilla), { id_sim: sim.id_sim, tipo_eval_apl: 'simulacro' }, { onFinish: () => setProcessing(false) }); }}>{sim.disponible_ahora ? 'Iniciar simulacro' : 'Fuera de ventana'}</button>
                    </article>)}
                    {!simulacrosProgramados.length && <p>No hay simulacros programados para tu contexto.</p>}
                </section>}
                {!evaluacionActiva && observacionesAcademicas.length > 0 && (
                    <section aria-label="Mis observaciones académicas" className="space-y-3 rounded-2xl border border-brand-border bg-brand-card p-5">
                        <h2 className="font-bold">Mis observaciones académicas</h2>
                        {observacionesAcademicas.map(obs => <article key={obs.id_obs_acad} className="rounded-lg border border-brand-border p-3">
                            <p className="font-semibold capitalize">{obs.gravedad} · {obs.estado}</p>
                            <p className="whitespace-pre-wrap">{obs.mensaje_estudiante}</p>
                            <p className="text-sm">{new Date(obs.emitida_en_utc).toLocaleString('es-BO', { timeZone: 'America/La_Paz' })}</p>
                            {obs.estado === 'resuelta' && <><p>Resolución registrada: {new Date(obs.resuelta_en_utc).toLocaleString('es-BO', { timeZone: 'America/La_Paz' })}</p>{obs.mensaje_resolucion_estudiante && <p className="whitespace-pre-wrap">{obs.mensaje_resolucion_estudiante}</p>}</>}
                        </article>)}
                    </section>
                )}

                {(errors?.postulante ||
                    errors?.habilitacion ||
                    errors?.plantilla ||
                    errors?.evaluacion ||
                    errors?.respuestas) && (
                    <div className="rounded-2xl border border-brand-danger/20 bg-brand-danger/10 p-4 text-sm text-brand-danger">
                        {errors.postulante ||
                            errors.habilitacion ||
                            errors.plantilla ||
                            errors.evaluacion ||
                            errors.respuestas}
                    </div>
                )}

                {flash?.success && (
                    <div className="rounded-2xl border border-brand-success/20 bg-brand-success/10 p-4 text-sm font-semibold text-brand-success">
                        {flash.success}
                    </div>
                )}

                {evaluacionActiva && (cierrePendiente || closeError) && (
                    <div role="alert" className="rounded-2xl border border-brand-danger/20 bg-brand-danger/10 p-4 text-sm text-brand-danger">
                        <p>Cierre pendiente: {cierrePendiente || closeError}</p>
                        {secondsLeft <= 0 && (
                            <button type="button" onClick={() => submit(true, true)} disabled={processing} className="mt-3 font-bold underline disabled:opacity-50">
                                Reintentar cierre
                            </button>
                        )}
                    </div>
                )}

                {accessRestricted && (
                    <div className="flex items-start gap-3 rounded-2xl border border-brand-danger/20 bg-brand-danger/10 p-5 text-brand-danger">
                        <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0" />
                        <div>
                            <p className="text-sm font-bold">
                                Habilitación académica temporalmente restringida
                            </p>
                            <p className="mt-1 text-xs leading-5">
                                {habilitacionAcademica?.motivo_hab === 'CONTEXTO_NO_VERIFICABLE'
                                    ? 'No se puede identificar una inscripción aplicable de forma inequívoca. Consulta con administración académica.'
                                    : 'La actividad está restringida por tu habilitación vigente. Tus respuestas confirmadas se conservan y el plazo sigue vigente; al vencer se cerrará el intento.'}
                            </p>
                        </div>
                    </div>
                )}

                {!postulanteVinculado && (
                    <div className="rounded-2xl border border-brand-warning/25 bg-brand-warning/10 p-5">
                        <p className="font-bold text-text-main">
                            Cuenta pendiente de vinculación académica
                        </p>
                        <p className="mt-1 text-sm text-text-muted">
                            Esta cuenta todavía no tiene un expediente académico
                            vinculado. Administración debe verificar la identidad
                            antes de iniciar una evaluación.
                        </p>
                    </div>
                )}

                {!estructuraResultadosDisponible && (
                    <div className="rounded-2xl border border-brand-info/25 bg-brand-info/10 p-5">
                        <p className="font-bold text-text-main">
                            Estructura de resultados pendiente de habilitación
                        </p>
                        <p className="mt-1 text-sm text-text-muted">
                            Las migraciones de evaluaciones aplicadas deben
                            ejecutarse antes de registrar respuestas.
                        </p>
                    </div>
                )}

                {!evaluacionActiva && !resultado && (
                    <>
                        <section className="relative overflow-hidden rounded-3xl bg-gradient-to-br from-brand-primary via-brand-primary to-brand-secondary p-7 text-white shadow-xl sm:p-9">
                            <div className="relative z-10 max-w-3xl">
                                <span className="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/10 px-3 py-1 text-xs font-bold text-brand-accent">
                                    <BookOpenCheck className="h-4 w-4" />
                                    Evaluaciones institucionales
                                </span>
                                <h1 className="mt-4 text-3xl font-black">
                                    Evaluaciones con resultados trazables
                                </h1>
                                <p className="mt-3 text-sm leading-6 text-slate-200">
                                    Cada respuesta será registrada y calificada con
                                    la ponderación definida en la plantilla
                                    académica.
                                </p>
                            </div>
                        </section>

                        <section>
                            <h2 className="text-lg font-black text-text-main">
                                Instrumentos disponibles
                            </h2>
                            <p className="mt-1 text-sm text-text-muted">
                                Selecciona una plantilla para iniciar una aplicación
                                académica.
                            </p>
                            <div className="mt-4 grid gap-4 md:grid-cols-2">
                                {plantillas.map((plantilla) => {
                                    const isSelected =
                                        String(selected?.id_plan) ===
                                        String(plantilla.id_plan);
                                    return (
                                        <button
                                            key={plantilla.id_plan}
                                            type="button"
                                            onClick={() =>
                                                setSelectedTemplate(
                                                    plantilla.id_plan,
                                                )
                                            }
                                            className={`rounded-2xl border p-5 text-left transition ${
                                                isSelected
                                                    ? 'border-brand-secondary bg-brand-secondary/10 shadow-md'
                                                    : 'border-brand-border bg-brand-card hover:border-brand-secondary/40'
                                            }`}
                                        >
                                            <div className="flex items-start justify-between gap-4">
                                                <div>
                                                    <h3 className="font-black leading-snug text-text-main">
                                                        {plantilla.nombre_plan}
                                                    </h3>
                                                    <p className="mt-2 text-xs leading-5 text-text-muted">
                                                        {plantilla.descripcion_plan ||
                                                            'Instrumento académico institucional.'}
                                                    </p>
                                                </div>
                                                <span className="rounded-xl bg-brand-primary/10 px-3 py-2 text-xs font-black text-brand-primary dark:text-slate-100">
                                                    {
                                                        plantilla.preguntas_count
                                                    }{' '}
                                                    preguntas
                                                </span>
                                            </div>
                                            <div className="mt-4 flex flex-wrap gap-2">
                                                {plantilla.materias.map(
                                                    (materia) => (
                                                        <span
                                                            key={materia}
                                                            className="rounded-full border border-brand-border bg-brand-bg px-2.5 py-1 text-[10px] font-bold text-text-muted"
                                                        >
                                                            {materia}
                                                        </span>
                                                    ),
                                                )}
                                            </div>
                                            <p className="mt-4 text-xs font-semibold text-text-muted">
                                                {plantilla.duracion_minutos_plan ||
                                                    60}{' '}
                                                minutos ·{' '}
                                                {Number(
                                                    plantilla.puntaje_maximo,
                                                ).toFixed(2)}{' '}
                                                puntos
                                            </p>
                                        </button>
                                    );
                                })}
                            </div>
                        </section>

                        <Card className="border-brand-border bg-brand-card">
                            <CardContent className="flex flex-col items-center p-6 text-center sm:p-8">
                                <h3 className="text-lg font-black text-text-main">
                                    {selected?.nombre_plan ||
                                        'Sin plantilla disponible'}
                                </h3>
                                <p className="mt-2 max-w-xl text-sm leading-6 text-text-muted">
                                    Al iniciar se abrirá un registro de evaluación
                                    aplicado asociado a tu ficha académica.
                                </p>
                                <button
                                    type="button"
                                    onClick={start}
                                    disabled={
                                        processing ||
                                        accessRestricted ||
                                        !postulanteVinculado ||
                                        !estructuraResultadosDisponible ||
                                        !selected
                                    }
                                    className="mt-5 inline-flex items-center gap-2 rounded-xl bg-brand-secondary px-6 py-3 text-sm font-bold text-white transition hover:bg-brand-secondary/90 disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    Iniciar evaluación
                                    <ArrowRight className="h-4 w-4" />
                                </button>
                                <InputError message={errors.tipo_eval_apl || errors.id_sim} />
                            </CardContent>
                        </Card>
                    </>
                )}

                {evaluacionActiva && !resultado && (
                    <>
                        <div className="sticky top-4 z-20 rounded-2xl border border-brand-border bg-brand-card/95 p-4 shadow-lg backdrop-blur sm:p-5">
                            <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                                <div>
                                    <p className="text-sm font-black text-text-main">
                                        {evaluacionActiva.plantilla.nombre_plan}
                                    </p>
                                    <p className="mt-1 text-xs text-text-muted">
                                        {savedCount} de {totalQuestions}{' '}
                                        respuestas guardadas
                                    </p>
                                </div>
                                <span className="inline-flex items-center gap-2 rounded-xl bg-brand-warning/10 px-4 py-2 font-black text-brand-warning">
                                    <Clock className="h-4 w-4" />
                                    {formatTime(secondsLeft)}
                                </span>
                            </div>
                            <Progress
                                value={
                                    totalQuestions
                                        ? (savedCount / totalQuestions) * 100
                                        : 0
                                }
                                className="mt-4 h-2"
                            />
                            <p role="status" aria-live="polite" className="mt-3 text-xs text-text-muted">
                                {secondsLeft <= 0
                                    ? (processing ? 'Tiempo agotado. Finalizando con lo guardado…' : 'Tiempo agotado. No se admiten cambios.')
                                    : pendingCount > 0
                                      ? 'Hay selecciones pendientes de confirmación. No se mostrarán como guardadas hasta recibir respuesta.'
                                      : 'Cada selección confirmada se recupera al recargar. Al vencer, las omitidas reciben cero puntos.'}
                            </p>
                        </div>

                        <div className="space-y-5">
                            {evaluacionActiva.preguntas.map((pregunta, index) => (
                                <Card
                                    key={pregunta.id_preg}
                                    data-testid={`pregunta-${pregunta.id_preg}`}
                                    className="overflow-hidden border-brand-border bg-brand-card"
                                >
                                    <CardHeader>
                                        <div className="flex flex-wrap justify-between gap-2 text-xs">
                                            <span className="font-bold uppercase tracking-wider text-brand-secondary">
                                                {pregunta.materia} ·{' '}
                                                {pregunta.area}
                                            </span>
                                            <span className="text-text-muted">
                                                Pregunta {index + 1} de{' '}
                                                {totalQuestions} ·{' '}
                                                {Number(
                                                    pregunta.puntaje,
                                                ).toFixed(2)}{' '}
                                                pts
                                            </span>
                                        </div>
                                        <CardTitle className="mt-3 whitespace-pre-line text-base leading-7 text-text-main">
                                            {pregunta.enunciado_preg}
                                        </CardTitle>
                                    </CardHeader>
                                    <CardContent className="grid gap-3">
                                        {Object.entries(errors).filter(([key]) => key === `respuestas.${submittedQuestions.findIndex((question) => question.id_preg === pregunta.id_preg)}` || key.startsWith(`respuestas.${submittedQuestions.findIndex((question) => question.id_preg === pregunta.id_preg)}.`)).map(([key, message]) => <InputError key={key} message={message} />)}
                                        {pregunta.alternativas.map(
                                            (alternativa) => {
                                                const checked =
                                                    answers[
                                                        pregunta.id_preg
                                                    ] === alternativa.id_alt;
                                                return (
                                                    <button
                                                        key={
                                                            alternativa.id_alt
                                                        }
                                                        type="button"
                                                        onClick={() => selectAnswer(pregunta.id_preg, alternativa.id_alt)}
                                                        disabled={processing || secondsLeft <= 0 || accessRestricted}
                                                        className={`flex items-start gap-3 rounded-xl border p-4 text-left text-sm transition ${
                                                            checked
                                                                ? 'border-brand-secondary bg-brand-secondary/10 text-brand-secondary'
                                                                : 'border-brand-border bg-brand-bg text-text-main hover:border-brand-secondary/40'
                                                        }`}
                                                    >
                                                        <span
                                                            className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-xs font-black ${
                                                                checked
                                                                    ? 'bg-brand-secondary text-white'
                                                                    : 'bg-brand-card text-text-muted'
                                                            }`}
                                                        >
                                                            {
                                                                alternativa.letra_alt
                                                            }
                                                        </span>
                                                        <span className="leading-6">
                                                            {
                                                                alternativa.texto_alt
                                                            }
                                                        </span>
                                                    </button>
                                                );
                                            },
                                        )}
                                        <div aria-live="polite" className="text-xs text-text-muted">
                                            {saveStates[pregunta.id_preg] === 'guardado' ? 'Guardado'
                                                : saveStates[pregunta.id_preg] === 'guardando' ? 'Guardando…'
                                                : saveStates[pregunta.id_preg] === 'pendiente' ? 'Pendiente de guardar'
                                                : saveStates[pregunta.id_preg] === 'error' ? 'Sin guardar'
                                                : saveStates[pregunta.id_preg] === 'conflicto' ? 'Selección recuperada: revisar'
                                                : 'Sin respuesta'}
                                            {saveErrors[pregunta.id_preg] && <p className="mt-1 text-brand-danger">{saveErrors[pregunta.id_preg]}</p>}
                                            {['error', 'conflicto'].includes(saveStates[pregunta.id_preg]) && answers[pregunta.id_preg] && secondsLeft > 0 && (
                                                <button type="button" onClick={() => selectAnswer(pregunta.id_preg, answers[pregunta.id_preg])} disabled={processing || accessRestricted} className="mt-2 font-bold underline">
                                                    Reintentar guardado
                                                </button>
                                            )}
                                        </div>
                                    </CardContent>
                                </Card>
                            ))}
                        </div>

                        <InputError message={errors.tiempo_total_segundos} />
                        <div className="flex justify-end">
                            <button
                                type="button"
                                onClick={() => setConfirmClose(evaluacionActiva.id_eval_apl)}
                                disabled={
                                    processing ||
                                    pendingCount > 0 || secondsLeft <= 0 || accessRestricted ||
                                    answeredCount < totalQuestions
                                }
                                className="inline-flex items-center gap-2 rounded-xl bg-brand-secondary px-6 py-3 text-sm font-bold text-white transition hover:bg-brand-secondary/90 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                Finalizar y calificar
                                <ArrowRight className="h-4 w-4" />
                            </button>
                        </div>
                    </>
                )}

                {resultado && (
                    <>
                        <Card className="overflow-hidden border-brand-border bg-brand-card">
                            <div className="bg-gradient-to-br from-brand-primary to-brand-secondary p-7 text-center text-white sm:p-9">
                                <span className="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-bold text-brand-accent">
                                    <Award className="h-4 w-4" />
                                    Evaluación finalizada
                                </span>
                                <h1 className="mt-4 text-2xl font-black">
                                    {resultado.plantilla?.nombre_plan}
                                </h1>
                                {resultado.contexto_academico?.estado === 'CONTEXTO_NO_VERIFICABLE'
                                    ? <p className="mt-2 text-sm">Nota histórica conservada. Contexto académico no verificable.</p>
                                    : resultado.contexto_academico && <p className="mt-2 text-sm">Programa {resultado.contexto_academico.id_prog} · Inscripción {resultado.contexto_academico.id_insc}</p>}
                                <p className="mt-5 text-5xl font-black">
                                    {Number(resultado.porcentaje).toFixed(1)}%
                                </p>
                                <p className="mt-2 text-sm text-slate-200">
                                    {Number(resultado.puntaje_total).toFixed(2)} de{' '}
                                    {Number(resultado.puntaje_maximo).toFixed(2)}{' '}
                                    puntos · {resultado.correctas} de{' '}
                                    {resultado.total_preguntas} respuestas
                                    correctas
                                </p>
                            </div>
                        </Card>

                        <section className="space-y-3">
                            <h2 className="text-lg font-black text-text-main">
                                Respuestas registradas
                            </h2>
                            {resultado.respuestas.map((respuesta) => (
                                <article
                                    key={respuesta.id_resp_eval}
                                    className="rounded-2xl border border-brand-border bg-brand-card p-5"
                                >
                                    <div className="flex items-start gap-3">
                                        <span
                                            className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-xl ${
                                                respuesta.es_correcta
                                                    ? 'bg-brand-success/10 text-brand-success'
                                                    : 'bg-brand-danger/10 text-brand-danger'
                                            }`}
                                        >
                                            {respuesta.es_correcta ? (
                                                <CheckCircle2 className="h-5 w-5" />
                                            ) : (
                                                <AlertTriangle className="h-5 w-5" />
                                            )}
                                        </span>
                                        <div className="min-w-0">
                                            <p className="text-xs font-bold uppercase tracking-wider text-brand-secondary">
                                                {respuesta.materia} ·{' '}
                                                {respuesta.area}
                                            </p>
                                            <p className="mt-2 text-sm font-semibold leading-6 text-text-main">
                                                {respuesta.enunciado}
                                            </p>
                                            <p className="mt-2 text-xs text-text-muted">
                                                Respuesta:{' '}
                                                {respuesta.alternativa
                                                    ? `${respuesta.alternativa.letra_alt}. ${respuesta.alternativa.texto_alt}`
                                                    : 'Sin respuesta'}{' '}
                                                ·{' '}
                                                {Number(
                                                    respuesta.puntaje_obtenido,
                                                ).toFixed(2)}{' '}
                                                /{' '}
                                                {Number(
                                                    respuesta.puntaje_maximo,
                                                ).toFixed(2)}{' '}
                                                pts
                                            </p>
                                            {respuesta.explicacion && (
                                                <p className="mt-3 rounded-xl bg-brand-bg p-3 text-xs leading-5 text-text-muted">
                                                    {respuesta.explicacion}
                                                </p>
                                            )}
                                        </div>
                                    </div>
                                </article>
                            ))}
                        </section>

                        <button
                            type="button"
                            onClick={() =>
                                router.get(
                                    route('estudiante.evaluaciones'),
                                )
                            }
                            className="inline-flex items-center gap-2 rounded-xl border border-brand-border px-5 py-3 text-sm font-bold text-text-main hover:bg-brand-border/30"
                        >
                            <RefreshCw className="h-4 w-4" />
                            Volver a evaluaciones
                        </button>
                    </>
                )}

                {!evaluacionActiva && historial.length > 0 && (
                    <section className="rounded-2xl border border-brand-border bg-brand-card p-5 sm:p-6">
                        <h2 className="flex items-center gap-2 text-lg font-black text-text-main">
                            <History className="h-5 w-5 text-brand-secondary" />
                            Historial reciente
                        </h2>
                        <div className="mt-4 grid gap-3 md:grid-cols-2">
                            {historial.map((item) => (
                                <button
                                    key={item.id_eval_apl}
                                    type="button"
                                    onClick={() =>
                                        router.get(
                                            route('estudiante.evaluaciones'),
                                            {
                                                resultado:
                                                    item.id_eval_apl,
                                            },
                                        )
                                    }
                                    className="rounded-xl border border-brand-border bg-brand-bg p-4 text-left hover:border-brand-secondary/40"
                                >
                                    <p className="font-bold leading-snug text-text-main">
                                        {item.plantilla?.nombre_plan}
                                    </p>
                                    <p className="mt-2 text-xs text-text-muted">
                                        {formatDate(
                                            item.fecha_fin_eval_apl,
                                        )}{' '}
                                        ·{' '}
                                        {Number(
                                            item.porcentaje_eval_apl,
                                        ).toFixed(1)}
                                        %
                                    </p>
                                </button>
                            ))}
                        </div>
                    </section>
                )}
                <ConfirmModal
                    open={!!evaluacionActiva && confirmClose === evaluacionActiva.id_eval_apl && secondsLeft > 0}
                    onOpenChange={open => setConfirmClose(open ? evaluacionActiva?.id_eval_apl : null)}
                    title="Finalizar evaluación"
                    message="¿Confirmas que deseas finalizar y calificar esta evaluación?"
                    supportingText="Después de finalizar no podrás cambiar las respuestas. El vencimiento se sigue controlando en el servidor."
                    confirmLabel="Sí, finalizar y calificar"
                    processing={processing}
                    onConfirm={() => { setConfirmClose(null); submit(false); }}
                />
            </main>
        </AuthenticatedLayout>
    );
}
