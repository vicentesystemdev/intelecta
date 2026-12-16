<?php

namespace Tests\Unit;

use App\Domains\LearningAnalytics\Services\PrediccionO2Service;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PrediccionO2Test extends TestCase
{
    public function test_six_new_vectors_match_frozen_transformations_without_training(): void
    {
        $s = app(PrediccionO2Service::class);
        $cases = json_decode(file_get_contents(base_path('tests/Fixtures/o2_inferencia.json')), true);
        foreach ($cases['cases'] as $c) {
            $meta = array_fill_keys(array_keys($c['features']), ['evento' => '2027-04-10T16:00:00Z', 'disponible_en' => '2027-04-11T16:00:00Z']);
            $r = $s->inferir($c['materia'], $c['features'], $meta, PrediccionO2Service::C6);
            $this->assertEqualsWithDelta($c['bruta'], $r['bruta'], 1e-10);
            $this->assertEqualsWithDelta($c['acotada'], $r['prediccion'], 1e-10);
            $this->assertFalse($r['validacion_externa']);
            $this->assertSame('INFERENCIA_INCONCLUSA', $r['inferencia_cientifica']);
        }
    }

    public function test_extra_features_bad_domains_wrong_cut_and_late_availability_fail_closed(): void
    {
        $s = app(PrediccionO2Service::class);
        $base = $s->ejemplo('MAT');
        foreach (['extra', 'dominio', 'entero', 'nulo', 'tardio', 'corte', 'materia'] as $case) {
            $features = $base['caracteristicas'];
            $meta = $base['disponibilidad'];
            $cut = PrediccionO2Service::C6;
            $subject = 'MAT';
            match ($case) {
                'extra' => $features['theta'] = 0,'dominio' => $features['asis_obs_pct'] = 101,'entero' => $features['eval_rendidas_obs_MAT'] = 1.5,'nulo' => $features['sin_registro_pct'] = null,'tardio' => $meta['ultimo_pct_MAT']['disponible_en'] = $cut,'corte' => $cut = '2026-12-16T04:00:00Z','materia' => $subject = 'QMC'
            };
            try {
                $s->inferir($subject, $features, $meta, $cut);
                $this->fail($case);
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame('NO_ACREDITADO', $s->estadoOperativo()['estado']);
    }
}
