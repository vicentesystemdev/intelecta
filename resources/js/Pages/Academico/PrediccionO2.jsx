import AdminLayout from '@/Layouts/AdminLayout';
import {Head} from '@inertiajs/react';

export default function PrediccionO2({operativa,ejemplos}){
    return <AdminLayout title="Inferencia experimental O2" subtitle="Artefactos congelados de Matemática y Física · sin decisiones académicas automáticas"><Head title="O2 experimental" />
        <section className="mb-5 rounded-xl border border-amber-300 bg-amber-50 p-5"><h2 className="font-bold">Pronóstico sobre postulantes operativos: no acreditado</h2><p>{operativa.motivo}</p><p className="mt-2 text-sm">C6 científico: {operativa.corte_cientifico}. No se cambian las fechas del contrato para completar la demostración.</p></section>
        <div className="grid gap-5 lg:grid-cols-2">{ejemplos.map(e=><section key={e.resultado.materia} className="rounded-xl border bg-white p-5"><h2 className="text-xl font-bold">{e.resultado.materia} · ejemplo de cálculo</h2><p className="my-3 text-3xl font-bold">{e.resultado.prediccion.toFixed(2)}%</p><p>{e.naturaleza}</p><details className="my-3"><summary className="cursor-pointer font-semibold">Diez características y unidades contractuales</summary><table className="my-3 w-full text-sm"><tbody>{Object.entries(e.caracteristicas).map(([k,v])=><tr key={k}><td className="p-1">{k}</td><td>{v??'Desconocida (imputación congelada)'}</td></tr>)}</tbody></table></details><p className="break-all text-xs">Modelo SHA-256: {e.resultado.artefacto_sha256}</p><p className="mt-3 text-sm">Regresión lineal seleccionada; transformaciones congeladas. Inferencia científica inconclusa y sin validación externa. No es probabilidad de ingreso.</p></section>)}</div>
        <p className="mt-5 text-sm text-slate-500">No existen candidatos seleccionados de Química ni Aptitud Académica. Sin entrenamiento, calibración, consumo de prueba ni nuevas variables.</p>
    </AdminLayout>;
}
