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
            throw new RuntimeException('INC-01A requiere PostgreSQL o SQLite de prueba.');
        }
        $id = $pg ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $time = $pg ? 'TIMESTAMP WITH TIME ZONE' : 'DATETIME';
        $uuid = $pg ? 'UUID' : 'VARCHAR(36)';
        DB::statement("CREATE TABLE decisiones_habilitacion (
            id_dec_hab {$id},
            id_hab BIGINT NOT NULL REFERENCES habilitaciones_academicas(id_hab) ON DELETE RESTRICT,
            actividad VARCHAR(20) NOT NULL CHECK (actividad IN ('evaluaciones','simulacros','reportes')),
            tipo_decision VARCHAR(24) NOT NULL CHECK (tipo_decision IN ('restriccion','excepcion','conciliacion_legacy')),
            causa_codigo VARCHAR(40) NOT NULL,
            motivo VARCHAR(500) NOT NULL CHECK (length(trim(motivo)) > 0),
            emitida_por_user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            emitida_por_rol VARCHAR(80) NOT NULL,
            vigente_desde_utc {$time} NOT NULL,
            vigente_hasta_utc {$time} NULL,
            revocada_en_utc {$time} NULL,
            revocada_por_user_id BIGINT NULL REFERENCES users(id) ON DELETE RESTRICT,
            motivo_revocacion VARCHAR(500) NULL,
            operacion_uuid {$uuid} NOT NULL UNIQUE,
            lote_uuid {$uuid} NULL,
            legacy_valor_previo BOOLEAN NULL,
            created_at {$time} NULL, updated_at {$time} NULL,
            CHECK (vigente_hasta_utc IS NULL OR vigente_hasta_utc > vigente_desde_utc),
            CHECK (tipo_decision <> 'excepcion' OR (vigente_hasta_utc IS NOT NULL AND causa_codigo = 'CUOTA_VENCIDA' AND actividad IN ('evaluaciones','simulacros'))),
            CHECK ((revocada_en_utc IS NULL AND revocada_por_user_id IS NULL AND motivo_revocacion IS NULL) OR (revocada_en_utc IS NOT NULL AND revocada_por_user_id IS NOT NULL AND motivo_revocacion IS NOT NULL AND length(trim(motivo_revocacion)) > 0)),
            CHECK ((tipo_decision = 'conciliacion_legacy' AND legacy_valor_previo IS NOT NULL AND lote_uuid IS NOT NULL) OR (tipo_decision <> 'conciliacion_legacy' AND legacy_valor_previo IS NULL))
        )");
        Schema::table('decisiones_habilitacion', function (Blueprint $table) {
            $table->index(['id_hab', 'actividad', 'tipo_decision', 'vigente_desde_utc'], 'dec_hab_vigencia_idx');
        });
        Schema::table('habilitaciones_academicas', function (Blueprint $table) {
            $table->string('procedencia_control_hab', 30)->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException('INC-01A: conservar decisiones y marcador; retirar DDL requiere autorización específica.');
    }
};
