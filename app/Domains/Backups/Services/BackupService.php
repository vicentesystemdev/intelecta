<?php

namespace App\Domains\Backups\Services;

use App\Domains\Backups\Models\CopiaSeguridad;
use App\Domains\Seguridad\Models\BitacoraSistema;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class BackupService
{
    public function solicitar(User $user, string $key): CopiaSeguridad
    {
        abort_unless(User::find($user->id)?->canChangeLoginEmail(), 403);
        try {
            return DB::transaction(function () use ($user, $key) {
                if ($old = CopiaSeguridad::where('request_key', $key)->first()) {
                    abort_unless($old->user_id === $user->id, 403);
                    return $old;
                }
                if (CopiaSeguridad::where('active_slot', 1)->exists()) {
                    throw ValidationException::withMessages(['request_key' => 'Ya existe una copia pendiente o en ejecución. Actualice el historial.']);
                }
                $row = CopiaSeguridad::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'request_key' => $key,
                    'active_slot' => 1, 'estado' => 'pendiente', 'mensaje' => 'Solicitud recibida. Espera al ejecutor local supervisado.']);
                $this->audit($row, 'backup_solicitado');
                return $row;
            });
        } catch (UniqueConstraintViolationException) {
            $old = CopiaSeguridad::where('request_key', $key)->where('user_id', $user->id)->first();
            if ($old) {
                return $old;
            }
            throw ValidationException::withMessages(['request_key' => 'Otra solicitud ya está activa. Actualice el historial.']);
        }
    }

    public function procesar(string $id, string $password, PostgresBackup $engine): bool
    {
        $row = DB::transaction(function () use ($id) {
            $row = CopiaSeguridad::lockForUpdate()->findOrFail($id);
            if ($row->estado !== 'pendiente' || $row->active_slot !== 1) {
                throw ValidationException::withMessages(['id' => 'La solicitud ya fue procesada o no está disponible. No se reintenta.']);
            }
            $row->update(['estado' => 'ejecutando', 'iniciado_at' => now(), 'mensaje' => 'Copia en ejecución supervisada.']);
            $this->audit($row, 'backup_ejecutando');
            return $row;
        });
        try {
            $result = $engine->generar($row->id, $password);
            if (! is_int($result['bytes'] ?? null) || $result['bytes'] <= 0 || ! preg_match('/^[A-F0-9]{64}$/D', $result['sha256'] ?? '')
                || ($result['cobertura']['snapshot'] ?? false) !== true) {
                throw new \RuntimeException('BK_RECIBO');
            }
        } catch (Throwable) {
            // No publicar excepciones de procesos, DSN, contraseñas, rutas o salida SQL.
            DB::transaction(function () use ($row) {
                $row->update(['estado' => 'fallido', 'active_slot' => null, 'finalizado_at' => now(), 'bytes' => null, 'sha256' => null,
                    'mensaje' => 'No se acreditó la copia. Consulte al custodio; no se reintenta automáticamente.']);
                $this->audit($row, 'backup_fallido');
            });
            return false;
        }
        DB::transaction(function () use ($row, $result) {
            $row->update(['estado' => 'completado', 'active_slot' => null, 'finalizado_at' => now(),
                'bytes' => $result['bytes'], 'sha256' => $result['sha256'], 'cobertura' => $result['cobertura'],
                'mensaje' => 'Archivo inspeccionado e integridad SHA-256 verificada. Restauración no acreditada.']);
            $this->audit($row, 'backup_completo_generado');
        });
        return true;
    }

    private function audit(CopiaSeguridad $row, string $action): void
    {
        $user = User::findOrFail($row->user_id);
        BitacoraSistema::create(['user_id' => $user->id, 'nombre_usuario' => $user->name, 'correo_usuario' => $user->email,
            'rol_usuario' => $user->rolesLabel(), 'accion' => $action, 'modulo' => 'Copias de seguridad',
            'entidad' => 'copias_seguridad', 'entidad_id' => $row->id, 'descripcion' => $row->mensaje,
            'valores_nuevos' => ['estado' => $row->estado, 'bytes' => $row->bytes, 'sha256' => $row->sha256], 'severidad' => 'info']);
    }
}
