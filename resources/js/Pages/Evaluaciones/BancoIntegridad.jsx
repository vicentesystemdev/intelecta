import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';

export default function BancoIntegridad({ banco }) {
    return <AuthenticatedLayout><Head title="Integridad del banco" /><main className="mx-auto max-w-6xl space-y-6 p-6">
        <h1 className="text-2xl font-semibold">Banco e instrumentos</h1><p>{banco.alcance}</p>
        <p>{banco.preguntas} preguntas · {banco.activas} activas · {banco.no_elegibles.length} no elegibles</p>
        <table className="w-full text-left"><thead><tr><th>Materia</th><th>Tema</th><th>Preguntas</th></tr></thead><tbody>{banco.temas.map(t => <tr key={t.id_tem}><td>{t.materia ?? 'Sin materia'}</td><td>{t.tema}</td><td>{t.preguntas}</td></tr>)}</tbody></table>
        <h2 className="text-xl">Revisión pendiente</h2>{banco.no_elegibles.map(q => <p key={q.id_preg}><Link href={route('preguntas.edit', q.id_preg)}>Pregunta {q.id_preg}</Link>: {q.motivos.flat().join(' ')}</p>)}
        <p>Coincidencias de enunciado para revisión humana: {banco.duplicados_por_revisar.map(g => g.join(', ')).join(' / ') || 'Ninguna'}. No se eliminan automáticamente.</p>
        <h2 className="text-xl">Instrumentos</h2>{banco.instrumentos.map(p => <div key={p.id_plan} className="rounded border p-3"><strong>{p.nombre}</strong> · {p.preguntas} preguntas <p className="break-all text-xs">Versión de contenido: {p.version_contenido}</p></div>)}
    </main></AuthenticatedLayout>;
}
