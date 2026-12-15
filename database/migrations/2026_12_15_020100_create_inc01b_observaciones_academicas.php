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
            throw new RuntimeException('INC-01B requiere PostgreSQL o SQLite de prueba.');
        }
        $id = $pg ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $time = $pg ? 'TIMESTAMP WITH TIME ZONE' : 'DATETIME';
        $uuid = $pg ? 'UUID' : 'VARCHAR(36)';
        DB::statement("CREATE TABLE observaciones_academicas (
            id_obs_acad {$id},
            id_hab BIGINT NOT NULL REFERENCES habilitaciones_academicas(id_hab) ON DELETE RESTRICT,
            causa VARCHAR(120) NOT NULL CHECK (length(trim(causa)) > 0),
            gravedad VARCHAR(20) NOT NULL CHECK (gravedad IN ('informativa','preventiva','restrictiva')),
            estado VARCHAR(12) NOT NULL DEFAULT 'abierta' CHECK (estado IN ('abierta','resuelta')),
            motivo VARCHAR(1000) NOT NULL CHECK (length(trim(motivo)) > 0),
            mensaje_estudiante VARCHAR(500) NULL,
            decision_restriccion_id BIGINT NULL REFERENCES decisiones_habilitacion(id_dec_hab) ON DELETE RESTRICT,
            emitida_por_user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            emitida_por_rol VARCHAR(80) NOT NULL,
            emitida_en_utc {$time} NOT NULL,
            operacion_uuid {$uuid} NOT NULL UNIQUE,
            resuelta_por_user_id BIGINT NULL REFERENCES users(id) ON DELETE RESTRICT,
            resuelta_por_rol VARCHAR(80) NULL,
            resuelta_en_utc {$time} NULL,
            motivo_resolucion VARCHAR(1000) NULL,
            mensaje_resolucion_estudiante VARCHAR(500) NULL,
            created_at {$time} NULL, updated_at {$time} NULL,
            CHECK ((gravedad = 'restrictiva' AND decision_restriccion_id IS NOT NULL) OR (gravedad <> 'restrictiva' AND decision_restriccion_id IS NULL)),
            CHECK ((estado = 'abierta' AND resuelta_por_user_id IS NULL AND resuelta_por_rol IS NULL AND resuelta_en_utc IS NULL AND motivo_resolucion IS NULL AND mensaje_resolucion_estudiante IS NULL)
                OR (estado = 'resuelta' AND resuelta_por_user_id IS NOT NULL AND resuelta_por_rol IS NOT NULL AND resuelta_en_utc IS NOT NULL AND resuelta_en_utc >= emitida_en_utc AND motivo_resolucion IS NOT NULL AND length(trim(motivo_resolucion)) > 0))
        )");
        Schema::table('observaciones_academicas', function (Blueprint $table) {
            $table->index(['id_hab', 'estado', 'emitida_en_utc'], 'obs_acad_contexto_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('INC-01B: conservar observaciones y trazabilidad; no retirar DDL automáticamente.');
    }
};
