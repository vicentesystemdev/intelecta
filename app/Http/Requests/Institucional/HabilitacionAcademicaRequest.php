<?php

namespace App\Http\Requests\Institucional;

use App\Http\Requests\NormalizedFormRequest;
use Illuminate\Validation\Rule;

class HabilitacionAcademicaRequest extends NormalizedFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('habilitacion-academica.editar') ?? false;
    }

    public function rules(): array
    {
        return [
            'operacion' => ['required', Rule::in(['restriccion', 'excepcion', 'revocar', 'conciliar'])],
            'operacion_uuid' => ['required', 'uuid'],
            'actividad' => ['required_if:operacion,restriccion,excepcion', 'prohibited_if:operacion,revocar,conciliar', 'nullable', Rule::in(['evaluaciones', 'simulacros', 'reportes'])],
            'causa_codigo' => ['required_if:operacion,excepcion', 'prohibited_unless:operacion,excepcion', 'nullable', Rule::in(['CUOTA_VENCIDA'])],
            'motivo' => ['required', 'string', 'min:1', 'max:500'],
            'vigente_desde_utc' => ['required_if:operacion,restriccion,excepcion', 'prohibited_if:operacion,revocar,conciliar', 'nullable', 'date_format:Y-m-d\TH:i:sP'],
            'vigente_hasta_utc' => ['required_if:operacion,excepcion', 'prohibited_if:operacion,revocar,conciliar', 'nullable', 'date_format:Y-m-d\TH:i:sP'],
            'decision_id' => ['required_if:operacion,revocar', 'prohibited_unless:operacion,revocar', 'nullable', 'integer'],
            'conciliacion' => ['required_if:operacion,conciliar', 'prohibited_unless:operacion,conciliar', 'nullable', 'array:evaluaciones,simulacros,reportes'],
            'conciliacion.evaluaciones' => ['required_if:operacion,conciliar', 'boolean'],
            'conciliacion.simulacros' => ['required_if:operacion,conciliar', 'boolean'],
            'conciliacion.reportes' => ['required_if:operacion,conciliar', 'boolean'],
            'emitida_por_user_id' => ['prohibited'], 'emitida_por_rol' => ['prohibited'], 'procedencia_control_hab' => ['prohibited'],
            'estado_hab' => ['prohibited'], 'motivo_hab' => ['prohibited'], 'fecha_inicio_hab' => ['prohibited'], 'fecha_fin_hab' => ['prohibited'],
            'habilitado_evaluaciones_hab' => ['prohibited'], 'habilitado_simulacros_hab' => ['prohibited'], 'habilitado_reportes_hab' => ['prohibited'], 'observacion_hab' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'operacion.required' => 'Seleccione una decisión explícita.',
            'operacion.in' => 'La operación solicitada no está permitida.',
            'motivo.required' => 'El motivo de la decisión es obligatorio.',
            'vigente_desde_utc.required_if' => 'Indique el instante de inicio.',
            'vigente_desde_utc.date_format' => 'El inicio debe incluir fecha, hora y zona horaria.',
            'vigente_hasta_utc.required_if' => 'La excepción temporal requiere un instante de fin.',
            'vigente_hasta_utc.date_format' => 'El fin debe incluir fecha, hora y zona horaria.',
            'conciliacion.required_if' => 'Revise explícitamente las tres actividades del historial.',
            'estado_hab.required' => 'Seleccione el estado de habilitación académica.',
            'estado_hab.in' => 'Seleccione un estado válido de habilitación académica.',
            'fecha_inicio_hab.date' => 'La fecha de inicio no tiene un formato válido.',
            'fecha_fin_hab.date' => 'La fecha de finalización no tiene un formato válido.',
            'fecha_fin_hab.after_or_equal' => 'La fecha de finalización debe ser posterior o igual a la fecha de inicio.',
            'habilitado_evaluaciones_hab.required' => 'Indique si el postulante tiene acceso a evaluaciones.',
            'habilitado_evaluaciones_hab.boolean' => 'El acceso a evaluaciones debe tener un valor válido.',
            'habilitado_simulacros_hab.required' => 'Indique si el postulante tiene acceso a simulacros.',
            'habilitado_simulacros_hab.boolean' => 'El acceso a simulacros debe tener un valor válido.',
            'habilitado_reportes_hab.required' => 'Indique si el postulante tiene acceso a reportes.',
            'habilitado_reportes_hab.boolean' => 'El acceso a reportes debe tener un valor válido.',
        ];
    }
}
