<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $pg = DB::getDriverName() === 'pgsql';
        if (! $pg && DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('INC-03A solo admite PostgreSQL o SQLite de prueba.');
        }
        $uuid = $pg ? 'UUID' : 'VARCHAR(36)';
        $time = $pg ? 'TIMESTAMP WITH TIME ZONE' : 'DATETIME';
        DB::statement("CREATE TABLE trazabilidad_epocas (
            cobertura_id {$uuid} PRIMARY KEY,
            ambito VARCHAR(40) NOT NULL CHECK (ambito = 'evaluacion_convencional'),
            estado VARCHAR(16) NOT NULL CHECK (estado IN ('PREPARADA','ACTIVA','SUSPENDIDA','CERRADA','INVALIDADA')),
            protocolo_version VARCHAR(32) NOT NULL,
            huella_perimetro VARCHAR(64) NOT NULL,
            revision_esquema VARCHAR(80) NOT NULL,
            activada_at {$time} NULL, suspendida_at {$time} NULL,
            motivo_cierre VARCHAR(128) NULL, registrada_at {$time} NOT NULL,
            corte_max_id_eval_apl BIGINT NULL, corte_max_id_preg BIGINT NULL
        )");
        DB::statement("CREATE UNIQUE INDEX inc03a_una_epoca_activa ON trazabilidad_epocas(ambito) WHERE estado = 'ACTIVA'");
        DB::statement("CREATE TABLE pregunta_procedencias (
            id_preg BIGINT PRIMARY KEY REFERENCES preguntas(id_preg) ON DELETE RESTRICT ON UPDATE RESTRICT,
            cobertura_id {$uuid} NOT NULL REFERENCES trazabilidad_epocas(cobertura_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
            protocolo_version VARCHAR(32) NOT NULL,
            registrada_at {$time} NOT NULL,
            origen_controlado VARCHAR(64) NOT NULL CHECK (length(trim(origen_controlado)) > 0)
        )");
    }

    public function down(): void
    {
        throw new LogicException('INC-03A: no retirar trazabilidad ni ejecutar recuperación destructiva automática.');
    }
};
