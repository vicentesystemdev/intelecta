import AdminLayout from '@/Layouts/AdminLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

const pct = n => n === null || n === undefined ? 'Sin evidencia' : `${n}%`;
export default function Panel({ panel, distractores, filtros, grupos, materias, sesiones, postulantes, puedeRegistrar }) {
    const filter = useForm({ id_prog: filtros.id_prog ?? '', id_grupo: filtros.id_grupo ?? '', id_mat: filtros.id_mat ?? '', desde: filtros.desde ?? '', hasta: filtros.hasta ?? '' });
    const programs = [...new Map(grupos.map(g => [g.id_prog, g.programa])).entries()];
    const groupLabel = row => grupos.find(g => g.id_grupo === row.id_grupo);
    const session = useForm({ id_grupo: filtros.id_grupo ?? '', id_mat: '', titulo: '', inicio_at: '', fin_at: '' });
    const [sesionId, setSesionId] = useState(''); const [states, setStates] = useState({});
    const attendance = panel.asistencia;
    const query = new URLSearchParams(Object.entries(filter.data).filter(([,v]) => v !== '')).toString();
    return <AdminLayout title="Seguimiento académico" subtitle="Datos ficticios · descriptivos locales por contexto verificable">
        <Head title="Seguimiento académico" />
        <div className="space-y-6">
            <form onSubmit={e => {e.preventDefault();filter.get(route('academico.panel'));}} className="flex flex-wrap gap-3 rounded-xl bg-white p-4">
                <select aria-label="Programa" value={filter.data.id_prog} onChange={e=>filter.setData({...filter.data,id_prog:e.target.value,id_grupo:''})} className="rounded border-slate-300"><option value="">Todos mis programas</option>{programs.map(([id,p])=><option key={id} value={id}>{p?.nombre_prog ?? `Programa ${id}`}</option>)}</select>
                <select aria-label="Grupo" value={filter.data.id_grupo} onChange={e=>filter.setData('id_grupo',e.target.value)} className="rounded border-slate-300"><option value="">Todos mis grupos</option>{grupos.filter(g=>!filter.data.id_prog||String(g.id_prog)===String(filter.data.id_prog)).map(g=><option key={g.id_grupo} value={g.id_grupo}>{g.nombre_grupo}</option>)}</select>
                <select aria-label="Materia" value={filter.data.id_mat} onChange={e=>filter.setData('id_mat',e.target.value)} className="rounded border-slate-300"><option value="">Todas las materias</option>{materias.map(m=><option key={m.id_mat} value={m.id_mat}>{m.nombre_mat}</option>)}</select>
                {['desde','hasta'].map(k=><label key={k}>{k}<input type="date" value={filter.data[k]} onChange={e=>filter.setData(k,e.target.value)} className="ml-2 rounded border-slate-300" /></label>)}
                <button disabled={filter.processing} className="rounded bg-brand-primary px-4 py-2 text-white disabled:opacity-50">{filter.processing?'Aplicando…':'Aplicar'}</button><a className="p-2 underline" href={route('academico.export','xlsx')+'?'+query}>Excel</a><a className="p-2 underline" href={route('academico.export','pdf')+'?'+query}>PDF</a>
                {Object.keys(filter.errors).length>0&&<p role="alert" className="w-full text-red-700">{Object.values(filter.errors).join(' ')}</p>}
            </form>
            <section className="grid gap-3 md:grid-cols-4">{[['Presencia física',pct(attendance.presencia_pct),`${attendance.presencia_n}/${attendance.registrados} registros`],['Asistencia computada',pct(attendance.obs_pct),`${attendance.obs_n}/${attendance.registrados} registros`],['Sin registro',pct(attendance.sin_registro_pct),`${attendance.sin_registro}/${attendance.oportunidades} oportunidades`],['Sesiones verificables',attendance.sesiones,'No equivale a presencia individual']].map(([title,value,n])=><div className="rounded-xl border bg-white p-4" key={title}><p>{title}</p><strong className="text-2xl">{value}</strong><p className="text-sm text-slate-500">{n}</p></div>)}</section>
            <section className="overflow-x-auto rounded-xl bg-white p-5"><h2 className="mb-3 text-lg font-bold">Rendimiento y series semanales</h2>
                <table className="w-full text-left text-sm"><thead><tr><th>Programa / grupo</th><th>Materia · semana</th><th>Puntos</th><th>% de puntos</th><th>Promedio de evaluaciones</th><th>Cobertura observada</th></tr></thead><tbody>{panel.series.map((r,i)=><tr className="border-t" key={i}><td className="p-2">{groupLabel(r)?.programa?.nombre_prog ?? `Programa ${r.id_prog}`} / {groupLabel(r)?.nombre_grupo ?? `Grupo ${r.id_grupo}`}</td><td>{r.materia} · {r.semana}</td><td>{r.obtenido} / {r.maximo}</td><td className="min-w-36">{pct(r.porcentaje)}<div className="h-2 rounded bg-slate-100"><div className="h-2 rounded bg-brand-primary" style={{width:`${r.porcentaje??0}%`}} /></div></td><td>{pct(r.promedio_evaluaciones)} ({r.evaluaciones})</td><td>{r.preguntas_distintas} preguntas · {r.temas_distintos} temas · {r.postulantes} personas</td></tr>)}</tbody></table>{!panel.series.length&&<p className="py-5 text-slate-500">Sin evaluaciones finalizadas con contexto verificable para este filtro.</p>}
            </section>
            {puedeRegistrar&&<details className="rounded-xl bg-white p-5"><summary className="cursor-pointer font-bold">Sesiones y registro de asistencia</summary>
                <form className="my-4 flex flex-wrap gap-2" onSubmit={e=>{e.preventDefault();session.post(route('academico.sesiones'),{preserveScroll:true});}}>
                    <select required value={session.data.id_grupo} onChange={e=>session.setData('id_grupo',e.target.value)}><option value="">Grupo</option>{grupos.map(g=><option key={g.id_grupo} value={g.id_grupo}>{g.nombre_grupo}</option>)}</select>
                    <select required value={session.data.id_mat} onChange={e=>session.setData('id_mat',e.target.value)}><option value="">Materia</option>{materias.map(m=><option key={m.id_mat} value={m.id_mat}>{m.nombre_mat}</option>)}</select>
                    <input required placeholder="Nombre de sesión" value={session.data.titulo} onChange={e=>session.setData('titulo',e.target.value)} />
                    {['inicio_at','fin_at'].map(k=><label key={k}>{k}<input required type="datetime-local" value={session.data[k]} onChange={e=>session.setData(k,e.target.value)} /></label>)}<button className="rounded border px-3">Crear sesión (hora La Paz)</button>
                </form><p className="text-red-700">{Object.values(session.errors).join(' ')}</p>
                <p>Filtra un grupo arriba para registrar sus postulantes. Solo se guardan los estados elegidos expresamente.</p>
                <select className="my-3" value={sesionId} onChange={e=>setSesionId(e.target.value)}><option value="">Selecciona una sesión</option>{sesiones.filter(s=>String(s.id_grupo)===String(filtros.id_grupo)).map(s=><option key={s.id_sesion} value={s.id_sesion}>{s.titulo} · {s.inicio_at}</option>)}</select>
                <div className="grid gap-2 md:grid-cols-3">{postulantes.map(p=><label key={p.id_post} className="flex items-center gap-2 text-sm">{p.nombre}<select value={states[p.id_post]??''} onChange={e=>setStates({...states,[p.id_post]:e.target.value})}><option value="">Sin registrar</option>{['presente','retraso','justificado','ausente'].map(v=><option key={v}>{v}</option>)}</select></label>)}</div>
                <button disabled={!sesionId} className="mt-3 rounded bg-brand-primary p-2 text-white" onClick={()=>router.post('/admin/institucional/asistencia/grupo',{id_grupo:filtros.id_grupo,id_sesion:sesionId,sesion_asist:'Sesión académica',registros:Object.entries(states).filter(([,v])=>v).map(([id_post,estado_asist])=>({id_post:Number(id_post),estado_asist}))},{preserveScroll:true})}>Guardar estados seleccionados</button>
            </details>}
            <section className="space-y-3 rounded-xl bg-white p-5"><h2 className="text-lg font-bold">Distractores · Matemática</h2><p>{distractores.naturaleza}</p><p className="text-sm">{distractores.denominador}</p>
                {distractores.items.map((q,i)=><details key={i} className="rounded border p-3"><summary className="cursor-pointer">Pregunta {q.id_preg} · {q.modalidad} · {q.instrumento} · {q.validas} respuestas seleccionadas · {q.empate?'Empate en distractor dominante':q.distractores_dominantes.length?'Distractor dominante: '+q.distractores_dominantes.join(', '):'Sin distractor dominante'}</summary><p className="break-all text-xs">Versión: {q.version}</p><p className="text-sm">{q.postulantes_unicos} personas · Omisiones: {q.omitidas??'no verificables'} · Asignaciones: {q.asignaciones??'no se usa el pool como exposición'}</p>{q.alternativas.map(a=><div key={a.id_alt} className="my-2"><p>{a.letra} · {a.texto}: {a.selecciones} / {q.validas} · {pct(a.porcentaje)} {a.correcta?'(correcta)':''}</p><div className="h-2 rounded bg-slate-100"><div className="h-2 rounded bg-amber-500" style={{width:`${a.porcentaje??0}%`}} /></div>{!a.correcta&&<p className="text-sm text-slate-500">{a.criterio?`${a.criterio.categoria}: ${a.criterio.significado} (${a.criterio.procedencia})`:'No clasificada'}</p>}</div>)}<p className="text-xs">{q.limite_exposicion}</p></details>)}
                <h3 className="font-bold">Selecciones clasificadas por tema</h3>{(distractores.patrones_por_tema??[]).map((p,i)=><p className="text-sm" key={i}>{p.instrumento} · tema {p.id_tem} · {p.categoria}: {p.selecciones} selecciones, {p.preguntas_distintas} preguntas y {p.postulantes_unicos} personas. Posible patrón descriptivo; no diagnóstico.</p>)}
                {!distractores.items.length&&<p>Sin respuestas de Matemática en este ámbito. No se estima un diagnóstico.</p>}
            </section>
            <aside className="space-y-1 text-sm text-slate-500">{[...panel.limites,...distractores.limites].map(l=><p key={l}>{l}</p>)}</aside>
        </div>
    </AdminLayout>;
}
