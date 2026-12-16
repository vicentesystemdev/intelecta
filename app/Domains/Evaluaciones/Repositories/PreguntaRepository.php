<?php

namespace App\Domains\Evaluaciones\Repositories;

use App\Domains\Evaluaciones\DTOs\PreguntaData;
use App\Domains\Evaluaciones\Models\AreaConocimiento;
use App\Domains\Evaluaciones\Models\Materia;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Evaluaciones\Models\Tema;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PreguntaRepository
{
    public function paginate(array $filters): LengthAwarePaginator
    {
        return Pregunta::query()
            ->with([
                'tema:id_tem,id_area,nombre_tem',
                'tema.area:id_area,id_mat,nombre_area',
                'tema.area.materia:id_mat,codigo_mat,nombre_mat,color_mat',
            ])
            ->when($filters['buscar'] ?? null, function (Builder $query, string $search) {
                $query->whereRaw('LOWER(enunciado_preg) LIKE ?', ['%'.mb_strtolower($search).'%']);
            })
            ->when(
                $filters['id_mat'] ?? null,
                fn (Builder $query, int|string $id) => $query->whereHas(
                    'tema.area',
                    fn (Builder $query) => $query->where('id_mat', $id)
                )
            )
            ->when(
                $filters['id_area'] ?? null,
                fn (Builder $query, int|string $id) => $query->whereHas(
                    'tema',
                    fn (Builder $query) => $query->where('id_area', $id)
                )
            )
            ->when(
                $filters['id_tem'] ?? null,
                fn (Builder $query, int|string $id) => $query->where('id_tem', $id)
            )
            ->when($filters['dificultad_preg'] ?? null, fn (Builder $query, string $value) => $query->where('dificultad_preg', $value))
            ->when($filters['tipo_preg'] ?? null, fn (Builder $query, string $value) => $query->where('tipo_preg', $value))
            ->when($filters['estado_preg'] ?? null, fn (Builder $query, string $value) => $query->where('estado_preg', $value))
            ->latest('id_preg')
            ->paginate(12)
            ->withQueryString();
    }

    public function create(PreguntaData $data): Pregunta
    {
        $pregunta = Pregunta::create($data->questionAttributes());
        $this->replaceAlternatives($pregunta, $data->alternativas);

        return $pregunta->load(['tema.area.materia', 'alternativas']);
    }

    public function update(Pregunta $pregunta, PreguntaData $data): Pregunta
    {
        $this->validarPertenencia($pregunta, $data->alternativas);
        // Sin prueba prospectiva local el no uso es indeterminado. Nunca certificado global.
        if ($this->requiereVersion($pregunta, $data)) {
            $alternativas = array_map(function ($a) {
                unset($a['id_alt']);

                return $a;
            }, $data->alternativas);
            $nueva = new Pregunta($data->questionAttributes());
            $nueva->forceFill(['version_de_id' => $pregunta->id_preg])->save();
            $this->replaceAlternatives($nueva, $alternativas);

            return $nueva->load(['tema.area.materia', 'alternativas']);
        }
        $pregunta->update($data->questionAttributes());
        $this->replaceAlternatives($pregunta, $data->alternativas);

        return $pregunta->refresh()->load(['tema.area.materia', 'alternativas']);
    }

    public function changeStatus(Pregunta $pregunta, string $estado): Pregunta
    {
        $pregunta->update(['estado_preg' => $estado]);

        return $pregunta->refresh();
    }

    public function find(int $id): Pregunta
    {
        return Pregunta::with(['tema.area.materia', 'alternativas', 'plantillas'])->findOrFail($id);
    }

    public function options(): array
    {
        return [
            'materias' => Materia::query()
                ->where('estado_mat', 'activo')
                ->orderBy('nombre_mat')
                ->get(['id_mat', 'codigo_mat', 'nombre_mat', 'color_mat']),
            'areas' => AreaConocimiento::query()
                ->with('materia:id_mat,codigo_mat,nombre_mat')
                ->where('estado_area', 'activo')
                ->orderBy('nombre_area')
                ->get(['id_area', 'id_mat', 'nombre_area']),
            'temas' => Tema::query()->with('area:id_area,nombre_area')->where('estado_tem', 'activo')->orderBy('nombre_tem')->get(['id_tem', 'id_area', 'nombre_tem']),
        ];
    }

    private function replaceAlternatives(Pregunta $pregunta, array $alternativas): void
    {
        $this->validarPertenencia($pregunta, $alternativas);
        $ids = [];
        // Retirar solo las omitidas antes de insertar nuevas evita colisiones por letra.
        $preservadas = array_map('intval', array_column($alternativas, 'id_alt'));
        $pregunta->alternativas()->whereNotIn('id_alt', $preservadas)->delete();
        // Las letras son únicas. Una permuta válida libera primero las letras cambiadas;
        // solo ocurre sobre banco sin uso protegido y dentro de la TX del servicio.
        foreach ($alternativas as $i => $a) {
            if (isset($a['id_alt'])) {
                $row = $pregunta->alternativas()->whereKey((int) $a['id_alt'])->firstOrFail();
                if ($row->letra_alt !== ($a['letra_alt'] ?? chr(65 + $i))) {
                    $row->update(['letra_alt' => null]);
                }
            }
        }

        foreach ($alternativas as $index => $alternativa) {
            $attributes = [
                'texto_alt' => $alternativa['texto_alt'],
                'letra_alt' => $alternativa['letra_alt'] ?? chr(65 + $index),
                'es_correcta_alt' => (bool) ($alternativa['es_correcta_alt'] ?? false),
                'orden_alt' => $alternativa['orden_alt'] ?? ($index + 1),
                'estado_alt' => $alternativa['estado_alt'] ?? 'activo',
            ];
            if (isset($alternativa['id_alt'])) {
                $row = $pregunta->alternativas()->whereKey((int) $alternativa['id_alt'])->firstOrFail();
                $row->fill($attributes);
                if ($row->isDirty()) {
                    $row->save();
                }
            } else {
                $row = $pregunta->alternativas()->create($attributes);
            }
            $ids[] = $row->id_alt;
        }
        $pregunta->alternativas()->whereNotIn('id_alt', $ids)->delete();
    }

    public function requiereVersion(Pregunta $p, PreguntaData $data): bool
    {
        $attributes = $data->questionAttributes();
        unset($attributes['estado_preg']);
        $changed = (clone $p)->fill($attributes)->isDirty();
        $old = $p->alternativas()->orderBy('id_alt')->get()->map(fn ($a) => [$a->id_alt, $a->texto_alt, $a->letra_alt,
            $a->es_correcta_alt, (int) $a->orden_alt, $a->estado_alt])->all();
        $new = collect($data->alternativas)->map(fn ($a, $i) => [isset($a['id_alt']) ? (int) $a['id_alt'] : null,
            $a['texto_alt'], $a['letra_alt'] ?? chr(65 + $i), (bool) ($a['es_correcta_alt'] ?? false),
            (int) ($a['orden_alt'] ?? $i + 1), $a['estado_alt'] ?? 'activo'])->sortBy(fn ($a) => $a[0] ?? PHP_INT_MAX)->values()->all();
        $changed = $changed || $old !== $new;
        $protected = DB::table('evaluacion_preguntas_asignadas')->where('id_preg', $p->id_preg)->exists()
            || DB::table('respuestas_evaluacion')->where('id_preg', $p->id_preg)->exists()
            || DB::table('plantilla_preguntas as pp')->join('evaluaciones_aplicadas as e', 'e.id_plantilla', '=', 'pp.id_plan')
                ->where('pp.id_preg', $p->id_preg)->whereNull('e.estado_traza')->whereIn('e.estado_eval_apl', ['en_progreso', 'finalizada'])->exists();

        $protected = $protected || (Schema::hasTable('instrumento_cat_preguntas')
            && DB::table('instrumento_cat_preguntas')->where('id_preg', $p->id_preg)->exists());

        return $changed && ($protected || ! DB::table('pregunta_procedencias')->where('id_preg', $p->id_preg)->exists());
    }

    private function validarPertenencia(Pregunta $p, array $alternativas): void
    {
        $ids = array_map('intval', array_column($alternativas, 'id_alt'));
        if (count($ids) !== count(array_unique($ids)) || count($ids) !== $p->alternativas()->whereIn('id_alt', $ids)->count()) {
            throw ValidationException::withMessages(['alternativas' => 'Identificadores repetidos o ajenos a esta pregunta.']);
        }
    }
}
