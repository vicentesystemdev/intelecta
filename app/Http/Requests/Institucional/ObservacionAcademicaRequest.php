<?php

namespace App\Http\Requests\Institucional;

use App\Domains\Academico\Services\ObservacionAcademicaService;
use Illuminate\Foundation\Http\FormRequest;

class ObservacionAcademicaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && app(ObservacionAcademicaService::class)->autorizado($this->user(), 'habilitacion-academica.editar');
    }

    public function rules(): array
    {
        return ObservacionAcademicaService::reglas($this->isMethod('patch'));
    }
}
