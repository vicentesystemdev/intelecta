import AdminLayout from '@/Layouts/AdminLayout';
import Pagination from '@/Components/Pagination';
import { Head, router, useForm } from '@inertiajs/react';
import { useEffect } from 'react';

const date = value => value ? new Intl.DateTimeFormat('es-BO', { dateStyle: 'short', timeStyle: 'medium', timeZone: 'America/La_Paz' }).format(new Date(value)) : '—';
export default function Index({ copias, activa, requestKey }) {
    const form = useForm({ request_key: requestKey });
    useEffect(() => { if (!activa) form.setData('request_key', requestKey); }, [requestKey, activa]);
    return <AdminLayout title="Copias de seguridad" subtitle="Respaldo lógico de la beta académica bajo custodia local.">
        <Head title="Copias de seguridad" />
        <div className="space-y-5">
            <section className="rounded-xl border bg-white p-5 dark:bg-slate-900">
                <h2 className="text-lg font-bold">Copia de seguridad de la beta</h2>
                <p className="my-3 text-sm text-slate-600 dark:text-slate-300">La solicitud se procesa en una consola local supervisada. Esta pantalla no ejecuta el respaldo ni permite descargarlo. Los archivos permanecen bajo custodia privada.</p>
                <form onSubmit={e => { e.preventDefault(); form.post(route('admin.sistema.backups.store')); }} className="flex flex-wrap items-center gap-3">
                    <button disabled={activa || form.processing} className="rounded-lg bg-brand-secondary px-4 py-2 font-semibold text-white disabled:opacity-50">{form.processing ? 'Registrando…' : 'Solicitar copia de seguridad'}</button>
                    <button type="button" onClick={() => router.reload({ only: ['copias', 'activa'] })} className="rounded-lg border px-4 py-2">Actualizar historial</button>
                    {activa && <p role="status">Existe una solicitud pendiente o en ejecución.</p>}
                    {form.errors.request_key && <p role="alert" className="w-full text-red-700">{form.errors.request_key}</p>}
                </form>
            </section>
            <section className="overflow-x-auto rounded-xl border bg-white p-5 dark:bg-slate-900">
                <h2 className="mb-3 text-lg font-bold">Historial de copias</h2>
                <table className="w-full text-left text-sm"><thead><tr>{['Identificador', 'Solicitud / finalización', 'Responsable', 'Estado', 'Tamaño', 'SHA-256 / resultado'].map(x => <th key={x} className="p-2">{x}</th>)}</tr></thead>
                    <tbody>{copias.data.map(c => <tr key={c.id} className="border-t align-top"><td className="p-2 font-mono text-xs">{c.id}</td><td className="p-2 whitespace-nowrap">{date(c.created_at)}<br />{date(c.finalizado_at)}</td><td className="p-2">{c.responsable?.name ?? 'Responsable registrado'}</td><td className="p-2 capitalize font-semibold">{c.estado}</td><td className="p-2 whitespace-nowrap">{c.estado === 'completado' ? `${Number(c.bytes).toLocaleString('es-BO')} bytes` : '—'}</td><td className="min-w-64 max-w-md p-2"><p className="break-all font-mono text-xs">{c.estado === 'completado' ? c.sha256 : 'Sin archivo acreditado'}</p><p className="mt-1">{c.mensaje}</p></td></tr>)}</tbody>
                </table>
                {!copias.data.length && <p className="py-6 text-slate-500">Todavía no hay solicitudes. No se ha generado ninguna copia desde este módulo.</p>}
                <Pagination links={copias.links} />
            </section>
        </div>
    </AdminLayout>;
}
