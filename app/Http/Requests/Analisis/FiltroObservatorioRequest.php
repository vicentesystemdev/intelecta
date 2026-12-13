<?php

namespace App\Http\Requests\Analisis;

use App\Domains\Academico\Models\GrupoAcademico;
use App\Domains\Academico\Models\ProgramaAcademico;
use App\Domains\Academico\Services\AmbitoDocenteService;
use App\Domains\LearningAnalytics\DTOs\IndicadorData;
use App\Domains\LearningAnalytics\Services\RendimientoMateriaService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class FiltroObservatorioRequest extends FormRequest
{
    public function secciones(): array
    {
        $user = $this->user();
        $ambito = app(AmbitoDocenteService::class);
        $allowed = fn (string $permission) => $user && $user->cuentaActiva()
            && $user->hasAnyRole(['Super Administrador', 'Administrador', 'Docente'])
            && $user->can($permission)
            && ($ambito->esGlobal($user, $permission) || $ambito->esDocenteRestringido($user, $permission));

        return ['asistencia' => $allowed('asistencia.ver'), 'rendimiento' => $allowed('resultados.ver')];
    }

    public function authorize(): bool
    {
        return in_array(true, $this->secciones(), true);
    }

    public function rules(): array
    {
        return [
            // Resource existence belongs to the effective scope below, including
            // global roles. Syntax errors alone may disclose validation errors.
            'id_prog' => ['nullable', 'integer', 'min:1'],
            'id_grupo' => ['nullable', 'integer', 'min:1'],
            // While restricted, even existence checks must not depend on performance.
            'id_mat' => ['nullable', 'integer', 'min:1', Rule::when(IndicadorData::permiteFixtures(), 'exists:materias,id_mat')],
            'fecha_inicio' => ['nullable', 'date_format:Y-m-d'],
            'fecha_fin' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('fecha_inicio'), 'after_or_equal:fecha_inicio')],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->query()), array_keys($this->rules())) as $unknown) {
                $validator->errors()->add('filtros', 'La consulta contiene filtros no admitidos.');
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            // No independently scoped subject catalogue is accredited here. Reject
            // every well-formed subject filter identically, including nonexistent IDs.
            if ($this->filled('id_mat') && ! IndicadorData::permiteFixtures()) {
                abort(403);
            }
            $ambito = app(AmbitoDocenteService::class);
            foreach ($this->secciones() as $section => $enabled) {
                if (! $enabled) {
                    continue;
                }
                $permission = $section === 'asistencia' ? 'asistencia.ver' : 'resultados.ver';
                if ($this->filled('id_prog')) {
                    abort_unless($ambito->puedeVerPrograma($this->user(), (int) $this->id_prog, $permission), 403);
                }
                if ($this->filled('id_grupo')) {
                    abort_unless($ambito->puedeVerGrupo($this->user(), (int) $this->id_grupo, $permission), 403);
                }
            }
            // Both resources have passed every enabled section's scope first.
            if ($this->filled('id_prog') && $this->filled('id_grupo')
                && ! GrupoAcademico::whereKey($this->id_grupo)->where('id_prog', $this->id_prog)->exists()) {
                $validator->errors()->add('id_grupo', 'El grupo no corresponde al programa seleccionado.');
            }
            if ($this->filled('id_mat')) {
                abort_unless($this->secciones()['rendimiento'], 403);
                // An administrative capability accredits the independent catalogue;
                // a restricted teacher may use only subjects with eligible fixtures.
                if (! $ambito->esGlobal($this->user(), 'resultados.ver')) {
                    abort_unless(app(RendimientoMateriaService::class)->materiasDisponibles($this->user(), $this->only('id_prog', 'id_grupo', 'fecha_inicio', 'fecha_fin'))
                        ->contains('id_mat', (int) $this->id_mat), 403);
                }
            }
        });
    }

    public function opcionesAcademicas(): array
    {
        $ambito = app(AmbitoDocenteService::class);
        $programas = ProgramaAcademico::query();
        $grupos = GrupoAcademico::query();
        foreach ($this->secciones() as $section => $enabled) {
            if ($enabled) {
                $permission = $section === 'asistencia' ? 'asistencia.ver' : 'resultados.ver';
                $ambito->programas($programas, $this->user(), $permission);
                $ambito->grupos($grupos, $this->user(), $permission);
            }
        }

        return [
            'programas' => $programas->orderBy('nombre_prog')->get(['id_prog', 'nombre_prog']),
            'grupos' => $grupos->when($this->filled('id_prog'), fn ($q) => $q->where('id_prog', $this->id_prog))
                ->orderBy('nombre_grupo')->get(['id_grupo', 'id_prog', 'nombre_grupo']),
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        // Fixed GET contract, including ordinary browser and Inertia requests.
        throw new HttpResponseException(response()->json([
            'message' => 'Filtros del Observatorio inválidos.', 'errors' => $validator->errors(),
        ], 422));
    }
}
