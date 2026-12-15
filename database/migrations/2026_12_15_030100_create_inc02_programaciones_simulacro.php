<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $pg = DB::getDriverName() === 'pgsql';
        if (! $pg && DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('INC-02 requiere PostgreSQL o SQLite de prueba.');
        }
        $id = $pg ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $time = $pg ? 'TIMESTAMP WITH TIME ZONE' : 'DATETIME';
        DB::statement("CREATE TABLE programaciones_simulacro (
            id_prog_sim {$id},
            id_sim BIGINT NOT NULL REFERENCES simulacros_programados(id_sim) ON DELETE RESTRICT,
            operacion VARCHAR(20) NOT NULL CHECK (operacion IN ('creacion','reprogramacion','edicion_descriptiva')),
            motivo VARCHAR(500) NOT NULL CHECK (length(trim(motivo)) > 0),
            excepcion_hoy BOOLEAN NOT NULL,
            actor_user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            actor_rol VARCHAR(80) NOT NULL,
            registrada_en_utc {$time} NOT NULL,
            antes TEXT NULL, despues TEXT NOT NULL,
            created_at {$time} NULL, updated_at {$time} NULL
        )");
        Schema::table('programaciones_simulacro', function (Blueprint $table) {
            $table->index(['id_sim', 'registrada_en_utc']);
        });
    }

    public function down(): void
    {
        throw new LogicException('INC-02: conservar auditoría; no retirar DDL automáticamente.');
    }
};
