<?php

namespace App\Http\Requests\Resultados;

use App\Http\Requests\NormalizedFormRequest;

class IniciarEvaluacionAplicadaRequest extends NormalizedFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('Estudiante') ?? false;
    }

    public function rules(): array
    {
        return [
            'id_sim' => ['nullable', 'integer', 'exists:simulacros_programados,id_sim'],
            'id_insc' => ['nullable', 'integer', 'exists:inscripciones_academicas,id_insc'],
            'tipo_eval_apl' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function messages(): array
    {
        return [
            'id_sim.exists' => 'El simulacro seleccionado no existe.',
            'tipo_eval_apl.max' => 'El tipo de evaluación no puede superar los 120 caracteres.',
        ];
    }
}
