import AdminLayout from '@/Layouts/AdminLayout';
import { Head, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { BarChart3, CalendarCheck2, LockKeyhole } from 'lucide-react';

const empty = 'Sin registros suficientes para calcular';
const number = (value) => new Intl.NumberFormat('es-BO', { maximumFractionDigits: 2 }).format(value);
const percentage = (indicator) => indicator.estado === 'PUBLICACION_RESTRINGIDA'
    ? 'Publicación restringida'
    : indicator.valor === null ? empty : `${number(indicator.valor)} %`;
const inputClass = 'mt-1 w-full rounded-lg border-brand-border bg-brand-card text-sm text-text-main';

function Details({ indicator }) {
    return (
        <details className="mt-5 border-t border-brand-border pt-4 text-sm text-text-muted">
            <summary className="cursor-pointer font-semibold text-text-main">Procedencia, fórmula y cobertura</summary>
            <dl className="mt-3 space-y-2 break-words">
                <div><dt className="font-semibold">Fuente</dt><dd>{indicator.fuente}</dd></div>
                <div><dt className="font-semibold">Fórmula</dt><dd>{indicator.formula}</dd></div>
                <div><dt className="font-semibold">Procedencia</dt><dd>{indicator.procedencia}</dd></div>
                <div><dt className="font-semibold">Estado</dt><dd>{indicator.estado}</dd></div>
                {indicator.cobertura && <div><dt className="font-semibold">Cobertura</dt><dd>{indicator.cobertura}</dd></div>}
                {indicator.denominador !== undefined && <div><dt className="font-semibold">Numerador / denominador</dt><dd>{number(indicator.numerador)} / {number(indicator.denominador)}</dd></div>}
            </dl>
            {Object.entries(indicator.motivos_exclusion || {}).filter(([, count]) => count > 0).map(([reason, count]) => (
                <p key={reason} className="mt-2">{reason.replaceAll('_', ' ')}: {number(count)}</p>
            ))}
            {indicator.advertencias?.map((warning) => <p key={warning} className="mt-3 leading-relaxed">{warning}</p>)}
        </details>
    );
}

function Coverage({ indicator }) {
    if (indicator.candidatos === undefined) return null;
    return (
        <p className="mt-4 text-sm text-text-muted">
            Candidatos: <strong>{number(indicator.candidatos)}</strong> · Elegibles: <strong>{number(indicator.elegibles)}</strong> · Excluidos: <strong>{number(indicator.excluidos)}</strong>
            {indicator.evaluaciones_distintas !== undefined && <> · Evaluaciones distintas: <strong>{number(indicator.evaluaciones_distintas)}</strong></>}
        </p>
    );
}

export default function Observatorio({ secciones, permisos, filtros, opciones, publicacion, zona_horaria }) {
    const [form, setForm] = useState(() => Object.fromEntries(['id_prog', 'id_grupo', 'fecha_inicio', 'fecha_fin', 'id_mat'].map((key) => [key, filtros[key] || ''])));
    const [loading, setLoading] = useState(false);
    const [filterErrors, setFilterErrors] = useState([]);
    useEffect(() => router.on('invalid', (event) => {
        if (event.detail.response.status === 422 && event.detail.response.data?.errors) {
            event.preventDefault();
            setFilterErrors(Object.values(event.detail.response.data.errors).flat());
            setLoading(false);
        }
    }), []);
    const update = (key, value) => setForm((previous) => ({ ...previous, [key]: value, ...(key === 'id_prog' ? { id_grupo: '', id_mat: '' } : {}), ...(key === 'id_grupo' ? { id_mat: '' } : {}) }));
    const apply = (event) => {
        event.preventDefault();
        setFilterErrors([]);
        const query = Object.fromEntries(Object.entries(form).filter(([key, value]) => value !== '' && (key !== 'id_mat' || permisos.rendimiento)));
        router.get(route('admin.analisis.observatorio'), query, { preserveState: false, preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });
    };
    const assistance = secciones.asistencia;
    const performance = secciones.rendimiento;
    const groups = opciones.grupos.filter((group) => !form.id_prog || String(group.id_prog) === String(form.id_prog));
    return (
        <AdminLayout title="Observatorio Académico" subtitle="Consulta descriptiva de asistencia y rendimiento por materia." wide>
            <Head title="Observatorio Académico" />
            <aside className="mb-6 flex items-start gap-3 rounded-2xl border border-amber-300 bg-amber-50 p-5 text-amber-950" role="status">
                <LockKeyhole className="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                <div><p className="font-bold">Publicación institucional bloqueada</p><p className="mt-1 text-sm">{publicacion.mensaje}</p>
                    {publicacion.prueba_sintetica && <p className="mt-2 font-semibold">SINTÉTICA / ENTORNO AISLADO — resultados de prueba.</p>}
                </div>
            </aside>
            <form onSubmit={apply} className="mb-6 rounded-2xl border border-brand-border bg-brand-card p-5">
                <h2 className="font-bold text-text-main">Filtros de consulta</h2>
                <p className="mt-1 text-xs text-text-muted">Días inclusivos en {zona_horaria}. Asistencia por fecha de registro; rendimiento por finalización.</p>
                {filterErrors.length > 0 && <ul role="alert" className="mt-3 list-inside list-disc text-sm text-red-700">{filterErrors.map((error, index) => <li key={index}>{error}</li>)}</ul>}
                <div className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                    <label className="text-sm text-text-main">Programa<select className={inputClass} value={form.id_prog} onChange={(e) => update('id_prog', e.target.value)}><option value="">Todos los autorizados</option>{opciones.programas.map((p) => <option key={p.id_prog} value={p.id_prog}>{p.nombre_prog}</option>)}</select></label>
                    <label className="text-sm text-text-main">Grupo<select className={inputClass} value={form.id_grupo} onChange={(e) => update('id_grupo', e.target.value)}><option value="">Todos los autorizados</option>{groups.map((g) => <option key={g.id_grupo} value={g.id_grupo}>{g.nombre_grupo}</option>)}</select></label>
                    <label className="text-sm text-text-main">Fecha inicial<input className={inputClass} type="date" value={form.fecha_inicio} onChange={(e) => update('fecha_inicio', e.target.value)} /></label>
                    <label className="text-sm text-text-main">Fecha final<input className={inputClass} type="date" min={form.fecha_inicio || undefined} value={form.fecha_fin} onChange={(e) => update('fecha_fin', e.target.value)} /></label>
                    {permisos.rendimiento && <label className="text-sm text-text-main">Materias con rendimiento elegible<select className={inputClass} disabled={!publicacion.prueba_sintetica} value={form.id_mat} onChange={(e) => update('id_mat', e.target.value)}><option value="">{publicacion.prueba_sintetica ? 'Todas las autorizadas' : 'Publicación restringida'}</option>{opciones.materias.map((m) => <option key={m.id_mat} value={m.id_mat}>{m.nombre_mat}</option>)}</select></label>}
                </div>
                <button disabled={loading} className="mt-4 rounded-lg bg-brand-primary px-5 py-2 text-sm font-semibold text-white disabled:opacity-50">{loading ? 'Consultando…' : 'Aplicar filtros'}</button>
            </form>
            <div className="space-y-6">
                {assistance && <section className="rounded-2xl border border-brand-border bg-brand-card p-5 sm:p-6">
                    <h2 className="flex items-center gap-2 text-lg font-bold text-text-main"><CalendarCheck2 className="h-5 w-5" /> Asistencia y seguimiento</h2>
                    <p className="mt-4 text-2xl font-bold text-text-main">{percentage(assistance)}</p>
                    <p className="mt-1 text-sm text-text-muted">Asistencias contabilizadas: presentes + retrasos + justificados.</p>
                    {assistance.estados && <dl className="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-4">{Object.entries(assistance.estados).map(([state, count]) => <div key={state} className="rounded-xl bg-brand-bg p-4"><dt className="text-sm capitalize text-text-muted">{state}</dt><dd className="mt-1 text-xl font-bold text-text-main">{number(count)}</dd></div>)}</dl>}
                    <Coverage indicator={assistance} /><Details indicator={assistance} />
                </section>}
                {performance && <section className="rounded-2xl border border-brand-border bg-brand-card p-5 sm:p-6">
                    <h2 className="flex items-center gap-2 text-lg font-bold text-text-main"><BarChart3 className="h-5 w-5" /> Rendimiento por materia</h2>
                    <p className="mt-2 text-sm text-text-muted">Razón entre las sumas de puntajes de respuestas elegibles de evaluaciones finalizadas.</p>
                    {performance.materias.length ? <div className="mt-5 grid gap-4 lg:grid-cols-2">{performance.materias.map((subject) => <article key={subject.id_mat} className="rounded-xl border border-brand-border p-4">
                        <h3 className="font-bold text-text-main">{subject.materia}</h3><p className="mt-2 text-xl font-bold text-text-main">{percentage(subject)}</p>
                        <p className="mt-2 text-sm text-text-muted">Obtenido: {number(subject.puntaje_obtenido)} · Máximo: {number(subject.puntaje_maximo)}</p>
                        <Coverage indicator={subject} /><Details indicator={subject} />
                    </article>)}</div> : <p className="mt-5 rounded-xl bg-brand-bg p-5 text-text-muted">{performance.estado === 'PUBLICACION_RESTRINGIDA' ? 'Publicación restringida. No se consultaron resultados académicos.' : empty}</p>}
                    <Coverage indicator={performance} /><Details indicator={performance} />
                </section>}
            </div>
        </AdminLayout>
    );
}
