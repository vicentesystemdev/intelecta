<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Backups\Models\CopiaSeguridad;
use App\Domains\Backups\Services\BackupService;
use App\Domains\Backups\Services\BetaBackupTarget;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class CopiaSeguridadController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->canChangeLoginEmail(), 403);
        return Inertia::render('Admin/Backups/Index', [
            'copias' => CopiaSeguridad::with('responsable:id,name')->latest()->paginate(15),
            'activa' => CopiaSeguridad::where('active_slot', 1)->exists(),
            'requestKey' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, BackupService $service, BetaBackupTarget $target)
    {
        abort_unless($request->user()?->canChangeLoginEmail(), 403);
        $data = $request->validate(['request_key' => 'required|uuid']);
        if (array_diff(array_keys($request->except('_token')), ['request_key'])) {
            throw ValidationException::withMessages(['request_key' => 'La solicitud solo admite su identificador. El destino lo fija el servidor.']);
        }
        try {
            $target->assertApplication();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['request_key' => 'El destino beta no está disponible o no pudo verificarse. No se creó la solicitud.']);
        }
        $service->solicitar($request->user(), $data['request_key']);
        return to_route('admin.sistema.backups.index')->with('success', 'Solicitud registrada. El custodio la procesará desde la consola local.');
    }
}
