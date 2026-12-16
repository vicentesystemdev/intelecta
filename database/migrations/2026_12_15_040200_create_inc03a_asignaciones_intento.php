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
        $time = $pg ? 'TIMESTAMP WITH TIME ZONE' : 'DATETIME';
        $json = $pg ? 'JSONB' : 'TEXT';
        Schema::table('evaluaciones_aplicadas', function (Blueprint $t) {
            // Todas nullable: ningún histórico se reclasifica ni recibe contexto inferido.
            $t->string('protocolo_asignacion_version', 32)->nullable();
            $t->uuid('cobertura_id')->nullable();
            $t->string('estado_traza', 16)->nullable();
            $t->integer('cantidad_asignada')->nullable();
            $t->integer('duracion_segundos_fijada')->nullable();
            $t->timestampTz('inicio_fijado_at')->nullable();
            $t->timestampTz('vence_at')->nullable();
            $t->string('huella_asignacion', 64)->nullable();
            $t->timestampTz('asignacion_fijada_at')->nullable();
            $t->bigInteger('id_insc_fijada')->nullable();
            $t->bigInteger('id_mat_fijada')->nullable();
            $t->bigInteger('id_prog_fijado')->nullable();
            $t->bigInteger('id_grupo_fijado')->nullable();
            $t->foreign('cobertura_id', 'inc03a_eval_epoca_fk')->references('cobertura_id')->on('trazabilidad_epocas')->restrictOnDelete()->restrictOnUpdate();
        });
        DB::statement("CREATE TABLE evaluacion_preguntas_asignadas (
            id_eval_apl BIGINT NOT NULL REFERENCES evaluaciones_aplicadas(id_eval_apl) ON DELETE RESTRICT ON UPDATE RESTRICT,
            id_preg BIGINT NOT NULL REFERENCES preguntas(id_preg) ON DELETE RESTRICT ON UPDATE RESTRICT,
            orden_asignado INTEGER NOT NULL CHECK (orden_asignado > 0),
            puntaje_maximo_asignado NUMERIC(8,2) NOT NULL CHECK (puntaje_maximo_asignado > 0),
            id_tem_asignado BIGINT NULL, id_area_asignada BIGINT NULL, id_mat_asignada BIGINT NULL,
            etiquetas_taxonomia_fijadas {$json} NOT NULL,
            registrado_at {$time} NOT NULL,
            PRIMARY KEY (id_eval_apl,id_preg), UNIQUE (id_eval_apl,orden_asignado)
        )");
    }

    public function down(): void
    {
        throw new LogicException('INC-03A: preservar asignaciones y columnas; sin down automático.');
    }
};
