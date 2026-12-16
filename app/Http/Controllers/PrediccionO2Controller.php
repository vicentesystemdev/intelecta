<?php

namespace App\Http\Controllers;

use App\Domains\LearningAnalytics\Services\PrediccionO2Service;
use Inertia\Inertia;

class PrediccionO2Controller extends Controller
{
    public function index(PrediccionO2Service $service)
    {
        return Inertia::render('Academico/PrediccionO2', ['operativa' => $service->estadoOperativo(), 'ejemplos' => [$service->ejemplo('MAT'), $service->ejemplo('FIS')]]);
    }
}
