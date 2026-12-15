import AdminLayout from '@/Layouts/AdminLayout';
import InputError from '@/Components/InputError';
import Pagination from '@/Components/Pagination';
import { Head, Link, useForm, usePage } from '@inertiajs/react';

const field = 'w-full rounded-lg border border-brand-border bg-brand-card p-2 text-text-main';
const button = 'rounded-lg border border-brand-border px-3 py-2 font-bold disabled:opacity-40';
const date = value => value ? new Date(value).toLocaleString('es-BO', { timeZone: 'America/La_Paz' }) : '';

function Resolve({ obs, hab, allowed }) {
    const form = useForm({ motivo_resolucion: '', mensaje_resolucion_estudiante: '' });
    if (obs.estado === 'resuelta') return <div className="mt-3 border-t border-brand-border pt-3"><strong>Resuelta: {date(obs.resuelta_en_utc)}</strong><p>{obs.motivo_resolucion}</p><p>{obs.resuelta_por_rol} · actor {obs.resuelta_por_user_id}</p>{obs.mensaje_resolucion_estudiante && <p>Mensaje de resolución al estudiante: {obs.mensaje_resolucion_estudiante}</p>}</div>;
    if (!allowed) return null;
    return <form className="mt-3 space-y-3 border-t border-brand-border pt-3" onSubmit={e => { e.preventDefault(); form.patch(route('admin.institucional.observaciones.resolver', [hab, obs.id_obs_acad]), { preserveScroll: true }); }}>
        <label className="block">Motivo de resolución (privado)<textarea className={field} required maxLength={1000} value={form.data.motivo_resolucion} onChange={e => form.setData('motivo_resolucion', e.target.value)} /></label>
        <label className="block">Mensaje de resolución para el estudiante (opcional)<textarea className={field} maxLength={500} value={form.data.mensaje_resolucion_estudiante} onChange={e => form.setData('mensaje_resolucion_estudiante', e.target.value)} /></label>
        <p className="text-sm">Resolver no revoca restricciones D06 ni regulariza cuotas.</p>
        {Object.entries(form.errors).map(([k, v]) => <InputError key={k} message={v} />)}
        <button className={button} disabled={form.processing}>Registrar resolución</button>
    </form>;
}

export default function Index({ habilitacion, observaciones, restricciones = [], puedeEditar = false }) {
    const { auth, flash } = usePage().props;
    const form = useForm({ operacion_uuid: crypto.randomUUID(), causa: '', gravedad: 'informativa', motivo: '', mensaje_estudiante: '', decision_restriccion_id: '' });
    const submit = e => {
        e.preventDefault();
        form.transform(d => ({ ...d, mensaje_estudiante: d.mensaje_estudiante || null, decision_restriccion_id: d.gravedad === 'restrictiva' ? Number(d.decision_restriccion_id) : null }))
            .post(route('admin.institucional.observaciones.store', habilitacion.id_hab), { preserveScroll: true, onSuccess: () => { form.reset(); form.setData('operacion_uuid', crypto.randomUUID()); } });
    };
    return <AdminLayout title="Observaciones académicas" subtitle="Causa, gravedad y resolución por inscripción. Confidencialidad y decisiones explícitas." wide>
        <Head title="Observaciones académicas" />
        <Link className={button + ' inline-block'} href={route('admin.institucional.habilitacion.index')}>Volver a habilitaciones y decisiones D06</Link>
        <h1 className="my-4 text-xl font-bold">{habilitacion.postulante?.nombres_post} {habilitacion.postulante?.apellidos_post}</h1>
        <p>{habilitacion.inscripcion?.programa?.nombre_prog} · {habilitacion.inscripcion?.grupo?.nombre_grupo || 'Sin grupo'} · Inscripción {habilitacion.inscripcion?.id_insc}</p>
        {flash?.success && <p role="status" className="my-4 rounded-lg bg-brand-success/10 p-4">{flash.success}</p>}
        <div className="mt-5 grid gap-6 xl:grid-cols-2">
            {puedeEditar && <section className="rounded-xl border border-brand-border bg-brand-card p-5"><h2 className="mb-3 text-lg font-bold">Registrar observación</h2>
                <form className="space-y-4" onSubmit={submit}>
                    <label className="block">Causa (descripción privada)<input className={field} required maxLength={120} value={form.data.causa} onChange={e => form.setData('causa', e.target.value)} /></label>
                    <label className="block">Gravedad<select className={field} value={form.data.gravedad} onChange={e => form.setData('gravedad', e.target.value)}>{['informativa', 'preventiva', 'restrictiva'].map(g => <option key={g}>{g}</option>)}</select></label>
                    <p className="text-sm">Informativa y preventiva no restringen. Restrictiva documenta una restricción explícita D06 existente; no crea sanciones por sí sola.</p>
                    {form.data.gravedad === 'restrictiva' && <><label className="block">Restricción D06 explícita<select className={field} required value={form.data.decision_restriccion_id} onChange={e => form.setData('decision_restriccion_id', e.target.value)}><option value="">Seleccione una decisión</option>{restricciones.map(d => <option key={d.id_dec_hab} value={d.id_dec_hab}>#{d.id_dec_hab} · {d.actividad} · {d.motivo}</option>)}</select></label>{!restricciones.length && <p role="alert">Primero registre una restricción mediante D06 con su autoridad y vigencia. Después vuelva a este expediente.</p>}</>}
                    <label className="block">Motivo y detalle (privado)<textarea className={field} required maxLength={1000} value={form.data.motivo} onChange={e => form.setData('motivo', e.target.value)} /></label>
                    <label className="block">Mensaje para el estudiante (opcional)<textarea className={field} maxLength={500} value={form.data.mensaje_estudiante} onChange={e => form.setData('mensaje_estudiante', e.target.value)} /></label>
                    <p className="text-sm">Sin mensaje, la observación queda privada. Solo el texto destinado al estudiante, gravedad, estado y fechas se mostrarán en su portal.</p>
                    {Object.entries(form.errors).map(([k, v]) => <InputError key={k} message={v} />)}
                    <button className={button + ' bg-brand-primary text-white'} disabled={form.processing}>Registrar observación</button>
                </form>
            </section>}
            <section className="space-y-4"><h2 className="text-lg font-bold">Registro y trazabilidad</h2>{observaciones.data.map(obs => <article key={obs.id_obs_acad} className="rounded-xl border border-brand-border bg-brand-card p-5">
                <h3 className="font-bold">#{obs.id_obs_acad} · {obs.gravedad} · {obs.estado}</h3><p>{obs.causa}</p><p className="my-2 whitespace-pre-wrap">{obs.motivo}</p><p className="text-sm">{date(obs.emitida_en_utc)} · {obs.emitida_por_rol} · actor {obs.emitida_por_user_id}</p>
                {obs.decision_restriccion_id && <p>Referencia D06: #{obs.decision_restriccion_id}. Su vigencia y revocación se gestionan por separado.</p>}
                <p className="mt-2">{obs.mensaje_estudiante ? 'Mensaje al estudiante: ' + obs.mensaje_estudiante : 'Privada: sin mensaje al estudiante.'}</p>
                <Resolve obs={obs} hab={habilitacion.id_hab} allowed={puedeEditar && (auth.roles.includes('Super Administrador') || obs.emitida_por_user_id === auth.user.id)} />
            </article>)}{!observaciones.data.length && <p>No hay observaciones registradas.</p>}<Pagination links={observaciones.links} /></section>
        </div>
    </AdminLayout>;
}
