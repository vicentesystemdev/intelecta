<?php

namespace App\Domains\LearningAnalytics\Services;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Solo inferencia lineal de artefactos congelados. No entrena ni selecciona. */
final class PrediccionO2Service
{
    public const FUENTE = '8f386beed40ff39d1114676e78e2a302500d96e7';

    public const C6 = '2027-04-12T04:00:00Z';

    private const SELLOS = [
        'MAT' => '2b1f995539f0d968b8aa2aad3b5faf3baaabf1ae3928d7eb3d647ef812922fd4',
        'FIS' => '3cdfeed1024589c10176f14e1454e3fe4d34ec5768c34148282c5c01ef63f440',
    ];

    public function inferir(string $materia, array $features, array $availability, string $cut): array
    {
        if (! isset(self::SELLOS[$materia])) {
            throw ValidationException::withMessages(['materia' => 'No existe modelo seleccionado autorizado para esta materia.']);
        }
        $file = resource_path('prediccion/MODELO_'.$materia.'.json');
        if (! is_file($file) || ! hash_equals(self::SELLOS[$materia], hash_file('sha256', $file))) {
            throw new \LogicException('Sello del modelo inválido; no inferir.');
        }
        $params = resource_path('prediccion/parametros.json');
        if (! hash_equals('e3e67876fd0aad4f780ba0271c5c7598d67b4962d1f12f374c2a6edc2083768c', hash_file('sha256', $params))) {
            throw new \LogicException('Contrato científico alterado.');
        }
        $p = json_decode(file_get_contents($params), true, 512, JSON_THROW_ON_ERROR);
        $m = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if ($m['seleccion']['seleccionado'] !== 'regresion_lineal' || $m['estado'] !== 'CANDIDATO_SELECCIONADO') {
            throw new \LogicException('Artefacto sin selección lineal acreditada.');
        }
        if (CarbonImmutable::parse($cut)->utc()->ne(CarbonImmutable::parse(self::C6))) {
            throw ValidationException::withMessages(['corte' => 'Este contrato conserva el C6 congelado; no trasladarlo implícitamente a otra cohorte.']);
        }
        if (array_diff(array_keys($features), $m['caracteristicas']) || array_diff($m['caracteristicas'], array_keys($features))) {
            throw ValidationException::withMessages(['caracteristicas' => 'Se requieren exactamente las diez características congeladas, sin theta, distractores o variables adicionales.']);
        }
        foreach ($p['caracteristicas']['orden'] as $spec) {
            $key = str_replace('{M}', $materia, $spec['plantilla']);
            $v = $features[$key];
            $domain = $spec['dominio'];
            if ($v === null) {
                if (! $spec['puede_ser_nula']) {
                    throw ValidationException::withMessages([$key => 'Característica obligatoria desconocida.']);
                }
            } elseif ((! is_int($v) && ! is_float($v)) || ! is_finite((float) $v) || $v < $domain[0] || ($domain[1] !== null && $v > $domain[1]) || ($spec['tipo'] === 'entero' && floor($v) != $v)) {
                throw ValidationException::withMessages([$key => 'Valor fuera del dominio congelado.']);
            }
            $meta = $availability[$key] ?? null;
            if (! is_array($meta) || empty($meta['evento']) || empty($meta['disponible_en'])) {
                throw ValidationException::withMessages([$key => 'Falta evidencia temporal de evento y disponibilidad, incluidas sus dependencias.']);
            }
            if (CarbonImmutable::parse($meta['evento'])->gte(CarbonImmutable::parse($cut)) || CarbonImmutable::parse($meta['disponible_en'])->gte(CarbonImmutable::parse($cut))) {
                throw ValidationException::withMessages([$key => 'Evento o disponibilidad no anteriores a C6.']);
            }
        }
        $t = $m['transformaciones'];
        $linear = $m['candidatos']['regresion_lineal'];
        if ($t['finales'] !== $linear['columnas'] || count($linear['columnas']) !== count($linear['coeficientes'])) {
            throw new \LogicException('Orden de parámetros incoherente.');
        }
        $values = $features;
        foreach ($t['indicadores'] as $name) {
            $values['falta_'.$name] = $features[$name] === null ? 1 : 0;
        }
        foreach ($t['columnas'] as $key) {
            if ($values[$key] === null) {
                $values[$key] = $t['medianas'][$key];
            }
        }
        $raw = (float) $linear['intercepto'];
        foreach ($linear['columnas'] as $n => $key) {
            $scale = $t['desviaciones'][$key];
            if (! is_finite($scale) || $scale <= 0) {
                throw new \LogicException('Escala inválida.');
            }$raw += (($values[$key] - $t['medias'][$key]) / $scale) * $linear['coeficientes'][$n];
        }
        if (! is_finite($raw)) {
            throw new \LogicException('Inferencia no finita; no sustituir.');
        }

        return ['materia' => $materia, 'prediccion' => min(100, max(0, $raw)), 'bruta' => $raw, 'acotada' => $raw < 0 || $raw > 100, 'unidad' => '% de puntos futuros O2 (0–100)', 'modelo' => 'regresion_lineal', 'artefacto_sha256' => self::SELLOS[$materia], 'fuente' => self::FUENTE, 'corte' => $cut, 'estado' => 'EXPERIMENTAL', 'inferencia_cientifica' => 'INFERENCIA_INCONCLUSA', 'validacion_externa' => false, 'columnas' => $linear['columnas']];
    }

    public function ejemplo(string $materia): array
    {
        $features = ['asis_obs_pct' => 90, 'asis_justificado_pct' => 5, 'asis_retraso_pct' => 10, 'sin_registro_pct' => 10, 'rm_obs_'.$materia => 60, 'rm_obs_n_elegibles_'.$materia => 48, 'eval_rendidas_obs_'.$materia => 4, 'pendiente_'.$materia => 1.5, 'ultimo_pct_'.$materia => 65, 'tiempo_medio_resp_'.$materia => 90];
        $availability = array_fill_keys(array_keys($features), ['evento' => '2027-04-10T16:00:00Z', 'disponible_en' => '2027-04-11T16:00:00Z']);

        return ['naturaleza' => 'VECTOR FICTICIO ILUSTRATIVO; fechas contractuales ficticias; sin filas de investigación ni pronóstico de un postulante operativo', 'caracteristicas' => $features, 'disponibilidad' => $availability, 'resultado' => $this->inferir($materia, $features, $availability, self::C6)];
    }

    public function estadoOperativo(): array
    {
        return ['estado' => 'NO_ACREDITADO', 'motivo' => 'La base recién creada no acredita seis semanas de características FIJADA disponibles al C6 congelado ni el contrato de disponibilidad de todas sus dependencias. No se inventan historiales, fechas o predicciones individuales.', 'corte_cientifico' => self::C6, 'demostracion' => 'Solo cálculo con vectores ficticios contractuales, separado de resultados académicos.'];
    }
}
