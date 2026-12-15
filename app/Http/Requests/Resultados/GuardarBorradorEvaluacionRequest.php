<?php

namespace App\Http\Requests\Resultados;

use Illuminate\Foundation\Http\FormRequest;

class GuardarBorradorEvaluacionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('Estudiante') ?? false;
    }

    public function rules(): array
    {
        return [
            'id_preg' => ['required', 'integer', 'min:1'],
            'id_alt' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'integer', 'min:0', 'max:32767'],
        ];
    }
}
