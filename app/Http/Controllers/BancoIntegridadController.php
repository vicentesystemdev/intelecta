<?php

namespace App\Http\Controllers;

use App\Domains\Evaluaciones\Models\Alternativa;
use App\Domains\Evaluaciones\Services\BancoIntegridadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class BancoIntegridadController extends Controller
{
    public function index(BancoIntegridadService $service)
    {
        return Inertia::render('Evaluaciones/BancoIntegridad', ['banco' => $service->resumen()]);
    }

    public function clasificar(Request $request, Alternativa $alternativa)
    {
        $data = $request->validate(['categoria' => 'required|string|max:100', 'significado' => 'required|string|max:1000', 'procedencia' => 'required|string|max:1000']);
        DB::transaction(function () use ($request, $alternativa, $data) {
            $a = Alternativa::with('pregunta.tema.area.materia')->lockForUpdate()->findOrFail($alternativa->id_alt);
            abort_unless(! $a->es_correcta_alt && $a->pregunta?->tema?->area?->materia?->codigo_mat === 'MAT', 422, 'Solo alternativas incorrectas de Matemática.');
            abort_if(DB::table('distractor_clasificaciones')->where('id_alt', $a->id_alt)->exists(), 409, 'Clasificación existente: conserve la versión y cree una nueva si cambia el criterio.');
            DB::table('distractor_clasificaciones')->insert([...$data, 'id_alt' => $a->id_alt, 'autor_id' => $request->user()->id, 'registrada_at' => now()]);
        });

        return back()->with('success', 'Criterio pedagógico registrado. No constituye un diagnóstico individual.');
    }
}
