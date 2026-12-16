<?php

namespace App\Domains\Evaluaciones\Services;

use App\Domains\Evaluaciones\Models\PlantillaEvaluacion;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Evaluaciones\Models\Tema;
use Illuminate\Validation\ValidationException;

final class BancoIntegridadService
{
    public function resumen(): array
    {
        $questions = Pregunta::with('tema.area.materia', 'alternativas')->get();
        $counts = $questions->countBy('id_tem');
        $duplicateGroups = $questions->groupBy(fn ($q) => mb_strtolower(preg_replace('/\s+/u', ' ', trim(strip_tags($q->enunciado_preg)))))
            ->filter(fn ($g) => $g->count() > 1)->map(fn ($g) => $g->pluck('id_preg')->all())->values();
        $invalid = [];
        foreach ($questions as $q) {
            try {
                app(ConsistenciaEvaluacionService::class)->validarPreguntaAplicable($q);
            } catch (ValidationException $e) {
                $invalid[] = ['id_preg' => $q->id_preg, 'motivos' => array_values($e->errors())];
            }
        }

        return ['preguntas' => $questions->count(), 'activas' => $questions->where('estado_preg', 'activo')->count(), 'no_elegibles' => $invalid,
            'duplicados_por_revisar' => $duplicateGroups, 'temas' => Tema::with('area.materia')->get()->map(fn ($t) => [
                'id_tem' => $t->id_tem, 'tema' => $t->nombre_tem, 'materia' => $t->area?->materia?->nombre_mat, 'preguntas' => $counts[$t->id_tem] ?? 0,
            ]), 'instrumentos' => PlantillaEvaluacion::with('preguntas')->get()->map(fn ($p) => [
                'id_plan' => $p->id_plan, 'nombre' => $p->nombre_plan, 'preguntas' => $p->preguntas->count(),
                'version_contenido' => hash('sha256', json_encode([$p->id_plan, $p->duracion_minutos_plan, $p->preguntas->map(fn ($q) => [$q->id_preg, $q->version_de_id, $q->pivot->orden_pp, $q->pivot->puntaje_pp])->all()])),
            ]), 'alcance' => 'Elegibilidad estructural; no acredita calibración psicométrica.'];
    }
}
