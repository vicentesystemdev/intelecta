import AdminLayout from '@/Layouts/AdminLayout';
import InputError from '@/Components/InputError';
import Pagination from '@/Components/Pagination';
import ModalInstitucional from '@/Components/ModalInstitucional';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

const activities = ['evaluaciones', 'simulacros', 'reportes'];
const titles = { restriccion: 'Restringir actividad', excepcion: 'Excepción temporal por cuota vencida', revocar: 'Revocar decisión', conciliar: 'Conciliar las tres actividades' };
const reasons = { RESTRICCION_MANUAL: 'Restricción manual vigente', LEGACY_SIN_CONCILIAR: 'Bloqueo histórico pendiente de conciliación', CUOTA_VENCIDA: 'Cuota vencida', MATRICULA_INACTIVA: 'Matrícula inactiva', CONTEXTO_NO_VERIFICABLE: 'Inscripción o contexto no verificable' };
const field = 'w-full rounded-lg border border-brand-border bg-brand-card p-2 text-text-main';
const button = 'rounded-lg border border-brand-border px-3 py-2 text-sm font-bold disabled:opacity-40';
const local = t => t ? new Date(t).toLocaleString('es-BO', { timeZone: 'America/La_Paz' }) : 'Sin fin';
const input = offset => new Date(Date.now() + offset).toLocaleString('sv-SE', { timeZone: 'America/La_Paz' }).replace(' ', 'T').slice(0, 16);
const utc = value => value ? new Date(value + '-04:00').toISOString().replace(/\.\d{3}Z$/, '+00:00') : null;

export default function Index({ habilitaciones, metricas = {}, programas = [], grupos = [], filtros = {} }) {
    const { auth, flash } = usePage().props;
    const superAdmin = auth.roles.includes('Super Administrador');
    const canEdit = auth.permissions.includes('habilitacion-academica.editar') && (superAdmin || auth.roles.includes('Administrador'));
    const [selected, setSelected] = useState(null);
    const [filters, setFilters] = useState({ buscar: filtros.buscar || '', id_prog: filtros.id_prog || '', id_grupo: filtros.id_grupo || '', estado_hab: filtros.estado_hab || '' });
    const form = useForm({ operacion: 'restriccion', operacion_uuid: '', actividad: 'evaluaciones', motivo: '', inicio: '', fin: '', decision_id: null, conciliacion: { evaluaciones: false, simulacros: false, reportes: false } });
    function open(hab, op, decision = null) {
        form.clearErrors();
        form.setData({ operacion: op, operacion_uuid: decision?.operacion_uuid || crypto.randomUUID(), actividad: 'evaluaciones', motivo: '', inicio: input(60000), fin: op === 'excepcion' ? input(3660000) : '', decision_id: decision?.id_dec_hab || null, conciliacion: Object.fromEntries(activities.map(a => [a, hab.resolucion?.legacy_valores?.[a] === true])) });
        setSelected(hab);
    }
    function submit(event) {
        event.preventDefault();
        form.transform(data => {
            const payload = { operacion: data.operacion, operacion_uuid: data.operacion_uuid, motivo: data.motivo };
            if (['restriccion', 'excepcion'].includes(data.operacion)) {
                Object.assign(payload, { actividad: data.actividad, vigente_desde_utc: utc(data.inicio), vigente_hasta_utc: utc(data.fin) });
                if (data.operacion === 'excepcion') payload.causa_codigo = 'CUOTA_VENCIDA';
            }
            if (data.operacion === 'revocar') payload.decision_id = data.decision_id;
            if (data.operacion === 'conciliar') payload.conciliacion = data.conciliacion;
            return payload;
        }).post(route('admin.institucional.habilitacion.decisiones', selected.id_hab), { preserveScroll: true, onSuccess: () => setSelected(null) });
    }
    return <AdminLayout title="Habilitación Académica" subtitle="Estado automático, decisiones y acceso vigente por inscripción." wide>
        <Head title="Habilitación Académica" />
        {flash?.success && <p role="status" className="mb-4 rounded-lg bg-brand-success/10 p-4">{flash.success}</p>}
        <div className="mb-5 grid grid-cols-2 gap-3 md:grid-cols-4">{Object.entries(metricas).map(([key, count]) => <div key={key} className="rounded-xl border border-brand-border p-4"><strong>{count}</strong><p className="capitalize">{key}</p></div>)}</div>
        <form className="mb-5 flex flex-wrap gap-3" onSubmit={e => { e.preventDefault(); router.get(route('admin.institucional.habilitacion.index'), filters); }}>
            <input className={field + ' max-w-xs'} aria-label="Buscar postulante" placeholder="Buscar postulante" value={filters.buscar} onChange={e => setFilters({ ...filters, buscar: e.target.value })} />
            <select className={field + ' max-w-xs'} aria-label="Programa" value={filters.id_prog} onChange={e => setFilters({ ...filters, id_prog: e.target.value, id_grupo: '' })}><option value="">Todos los programas</option>{programas.map(p => <option key={p.id_prog} value={p.id_prog}>{p.nombre_prog}</option>)}</select>
            <select className={field + ' max-w-xs'} aria-label="Grupo" value={filters.id_grupo} onChange={e => setFilters({ ...filters, id_grupo: e.target.value })}><option value="">Todos los grupos</option>{grupos.filter(g => !filters.id_prog || String(g.id_prog) === String(filters.id_prog)).map(g => <option key={g.id_grupo} value={g.id_grupo}>{g.nombre_grupo}</option>)}</select>
            <select className={field + ' max-w-xs'} aria-label="Estado efectivo" value={filters.estado_hab} onChange={e => setFilters({ ...filters, estado_hab: e.target.value })}><option value="">Todos los estados</option>{['habilitado', 'observado', 'restringido', 'temporal'].map(s => <option key={s}>{s}</option>)}</select>
            <button className={button}>Filtrar</button><button type="button" className={button} onClick={() => router.reload({ only: ['habilitaciones', 'metricas'] })}>Actualizar vigencia</button>
        </form>
        <div className="grid gap-5 xl:grid-cols-2">{habilitaciones.data.map(hab => <article key={hab.id_hab} className="rounded-2xl border border-brand-border bg-brand-card p-5">
            <h2 className="text-lg font-bold">{hab.postulante?.nombres_post} {hab.postulante?.apellidos_post}</h2>
            <p>{hab.inscripcion?.programa?.nombre_prog} · {hab.inscripcion?.grupo?.nombre_grupo || 'Sin grupo'}</p>
            <p className="my-3 font-semibold">{hab.resolucion?.procedencia === 'inc01a' ? 'Gestión explícita' : 'Origen histórico pendiente de conciliación'}</p>
            <table className="w-full text-left text-sm"><thead><tr><th>Actividad</th><th>Automático</th><th>Efectivo</th></tr></thead><tbody>{activities.map(a => <tr key={a}><th className="py-2 capitalize">{a}</th><td>{hab.resolucion?.automatico ? (hab.resolucion.automatico.actividades[a] ? 'Permitido' : 'Restringido') : 'No verificable'}</td><td>{hab.resolucion?.efectivo?.[a] ? 'Permitido' : 'Restringido'}<p className="text-xs">{(hab.resolucion?.causas_bloqueo?.[a] || []).map(c => reasons[c] || 'Regularización pendiente').join(' · ')}</p></td></tr>)}</tbody></table>
            <p className="my-3 text-xs">La vigencia se vuelve a comprobar al acceder. Próximo cambio: {local(hab.resolucion?.siguiente_expiracion)}.</p>
            <h3 className="font-bold">Decisiones registradas</h3>
            {(superAdmin || auth.roles.includes('Administrador')) && <Link className={button + ' my-3 inline-block'} href={route('admin.institucional.observaciones.index', hab.id_hab)}>Observaciones académicas</Link>}
            <ul className="my-3 space-y-2">{(hab.resolucion?.decisiones || []).map(d => <li key={d.id_dec_hab} className="rounded-lg bg-brand-bg p-3 text-sm"><strong>{d.tipo_decision === 'conciliacion_legacy' ? 'Conciliación histórica' : d.tipo_decision === 'restriccion' ? 'Restricción' : 'Excepción temporal'} · {d.actividad}</strong><p>{d.motivo}</p><p>{d.emitida_por_rol}, actor {d.emitida_por_user_id} · {local(d.vigente_desde_utc)} → {local(d.vigente_hasta_utc)}</p>{d.revocada_en_utc ? <p>Revocada: {local(d.revocada_en_utc)} · {d.motivo_revocacion}</p> : canEdit && (superAdmin || (d.tipo_decision === 'restriccion' && d.emitida_por_user_id === auth.user.id)) && <button className={button} type="button" onClick={() => open(hab, 'revocar', d)}>Revocar decisión</button>}</li>)}</ul>
            {canEdit && <div className="flex flex-wrap gap-2"><button className={button} onClick={() => open(hab, 'restriccion')}>Restringir actividad</button>{superAdmin && <button className={button} onClick={() => open(hab, 'excepcion')}>Excepción por cuota vencida</button>}{superAdmin && hab.resolucion?.procedencia !== 'inc01a' && <button className={button} onClick={() => open(hab, 'conciliar')}>Conciliar historial</button>}</div>}
        </article>)}</div>
        {!habilitaciones.data.length && <p>No hay habilitaciones para estos filtros.</p>}
        <Pagination links={habilitaciones.links} />
        <ModalInstitucional open={Boolean(selected)} onOpenChange={value => { if (!value) setSelected(null); }} title={titles[form.data.operacion]} size="lg">
            <form onSubmit={submit} className="space-y-4">
                {['restriccion', 'excepcion'].includes(form.data.operacion) && <>
                    <label className="block">Actividad<select className={field} value={form.data.actividad} onChange={e => form.setData('actividad', e.target.value)}>{activities.filter(a => form.data.operacion !== 'excepcion' || a !== 'reportes').map(a => <option key={a}>{a}</option>)}</select></label>
                    <label className="block">Inicio (Bolivia, UTC−04)<input required type="datetime-local" className={field} value={form.data.inicio} onChange={e => form.setData('inicio', e.target.value)} /></label>
                    <label className="block">Fin (Bolivia, UTC−04){form.data.operacion === 'restriccion' && ' — opcional'}<input required={form.data.operacion === 'excepcion'} type="datetime-local" className={field} value={form.data.fin} onChange={e => form.setData('fin', e.target.value)} /></label>
                    <p>La decisión tendrá efecto desde el inicio indicado. La excepción solo neutraliza una cuota vencida; los demás vetos permanecen.</p>
                </>}
                {form.data.operacion === 'conciliar' && <><p>Revise las tres actividades. Marcar retira únicamente el bloqueo histórico desconocido; desmarcar conserva una restricción explícita. Los vetos automáticos y otras decisiones siguen vigentes.</p>{activities.map(a => <label key={a} className="block"><input type="checkbox" checked={form.data.conciliacion[a]} onChange={e => form.setData('conciliacion', { ...form.data.conciliacion, [a]: e.target.checked })} /> Conciliar sin bloqueo histórico: {a}</label>)}</>}
                <label className="block">Motivo obligatorio<textarea className={field} required maxLength={500} value={form.data.motivo} onChange={e => form.setData('motivo', e.target.value)} /></label>
                {Object.entries(form.errors).map(([key, error]) => <InputError key={key} message={error} />)}
                <div className="flex justify-end gap-3"><button type="button" className={button} onClick={() => setSelected(null)}>Cancelar</button><button className={button + ' bg-brand-primary text-white'} disabled={form.processing}>Confirmar decisión</button></div>
            </form>
        </ModalInstitucional>
    </AdminLayout>;
}
