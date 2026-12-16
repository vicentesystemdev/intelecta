<?php

namespace App\Domains\Backups\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class BetaBackupTarget
{
    public const DATABASE = 'intelecta_beta04_trabajo';
    public const ROLE = 'beta04_backup';
    public const ROOT = 'D:/INTELECTA_BETA04_BACKUPS';
    public const BIN = 'C:/laragon/bin/postgresql/postgresql/bin';

    public function assertApplication(): void
    {
        $c = config('database.connections.pgsql');
        if (realpath(base_path()) !== realpath('D:/INTELECTA_BETA03/app') || config('database.default') !== 'pgsql'
            || ($c['host'] ?? null) !== '127.0.0.1' || (string) ($c['port'] ?? '') !== '5433'
            || ($c['database'] ?? null) !== self::DATABASE || ($c['username'] ?? null) !== 'beta04_app' || filled($c['url'] ?? null)) {
            throw new RuntimeException('BK_DESTINO');
        }
        $i = DB::selectOne('select current_database() db,current_user rol,host(inet_server_addr()) host,inet_server_port() port');
        if ($i->db !== self::DATABASE || $i->rol !== 'beta04_app' || $i->host !== '127.0.0.1' || $i->port !== 5433) {
            throw new RuntimeException('BK_DESTINO');
        }
    }

    public function assertCustody(): array
    {
        if (PHP_OS_FAMILY !== 'Windows' || ! app()->runningInConsole()) {
            throw new RuntimeException('BK_CUSTODIA');
        }
        $root = realpath(self::ROOT);
        if (! $root || strcasecmp(str_replace('\\', '/', $root), self::ROOT) !== 0) {
            throw new RuntimeException('BK_CUSTODIA');
        }
        $r = json_decode(file_get_contents(self::ROOT.'/custodia.json'), true, flags: JSON_THROW_ON_ERROR);
        $age = time() - ($r['unix'] ?? 0);
        if (($r['encrypted'] ?? false) !== true || ($r['privateAcl'] ?? false) !== true || ($r['noReparse'] ?? false) !== true || ($r['hbaVerified'] ?? false) !== true
            || $age < 0 || $age > 300 || ($r['root'] ?? null) !== self::ROOT || ($r['freeBytes'] ?? 0) < 2 * 1024 ** 3) {
            throw new RuntimeException('BK_CUSTODIA');
        }
        return $r;
    }
}
