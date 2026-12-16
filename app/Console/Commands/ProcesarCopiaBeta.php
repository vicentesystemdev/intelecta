<?php

namespace App\Console\Commands;

use App\Domains\Backups\Services\BackupService;
use App\Domains\Backups\Services\BetaBackupTarget;
use App\Domains\Backups\Services\PostgresBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class ProcesarCopiaBeta extends Command
{
    protected $signature = 'beta:backup {id : Identificador de solicitud pendiente}';
    protected $description = 'Procesa una solicitud de respaldo lógico beta desde custodia local; no restaura ni reintenta.';

    public function handle(BetaBackupTarget $target, BackupService $service, PostgresBackup $engine): int
    {
        if (! Str::isUuid($this->argument('id')) || ! $this->input->isInteractive()) {
            $this->error('Se requiere una solicitud válida y consola interactiva de custodia.');
            return self::FAILURE;
        }
        try {
            $target->assertApplication();
            $target->assertCustody();
            $password = getenv('BK_DEMO_PASSWORD');
            putenv('BK_DEMO_PASSWORD');
            unset($_ENV['BK_DEMO_PASSWORD'], $_SERVER['BK_DEMO_PASSWORD']);
            if (! is_string($password) || $password === '') {
                throw new \RuntimeException('Credencial interactiva ausente');
            }
            $ok = $service->procesar($this->argument('id'), $password, $engine);
            unset($password);
            $ok ? $this->info('Copia completada e inspeccionada; restauración NO ACREDITADA.') : $this->error('Copia fallida. Conservar parciales y consultar evidencias privadas.');
            return $ok ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('No se inició o completó la operación. Revise la solicitud, destino y custodia. No se reintenta automáticamente.');
            return self::FAILURE;
        }
    }
}
