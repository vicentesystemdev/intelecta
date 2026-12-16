import { useForm } from '@inertiajs/react';

export default function DistractorClassification({ alternativa, criterio, editable }) {
    const form = useForm({ categoria: '', significado: '', procedencia: '' });
    return <section className="rounded-xl border bg-white p-4">
        <h3 className="font-semibold">Criterio pedagógico · alternativa {alternativa.letra_alt}</h3>
        <p className="text-sm text-slate-500">Posible error; una selección aislada no constituye diagnóstico.</p>
        {criterio ? <><p>{criterio.categoria}: {criterio.significado}</p><p className="text-sm">Procedencia: {criterio.procedencia} · {criterio.registrada_at}</p></> : editable ?
            <form className="mt-3 space-y-2" onSubmit={e => { e.preventDefault(); form.post(route('distractores.clasificar', alternativa.id_alt), { preserveScroll: true }); }}>
                {['categoria', 'significado', 'procedencia'].map(k => <label className="block capitalize" key={k}>{k}<input required maxLength={k === 'categoria' ? 100 : 1000} className="block w-full rounded border-slate-300" value={form.data[k]} onChange={e => form.setData(k, e.target.value)} /><span className="text-red-600">{form.errors[k]}</span></label>)}
                <button disabled={form.processing} className="rounded bg-slate-900 px-4 py-2 text-white">Registrar criterio para esta versión</button>
            </form> : <p>Sin clasificar.</p>}
    </section>;
}
