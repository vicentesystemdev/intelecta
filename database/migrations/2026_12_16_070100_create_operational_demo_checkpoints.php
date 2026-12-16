<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_ejecuciones', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('paquete')->unique();
            $t->string('estado');
            $t->string('fase');
            $t->json('conteos')->nullable();
            $t->timestampsTz(6);
        });
        Schema::create('demo_evaluaciones', function (Blueprint $t) {
            $t->id();
            $t->uuid('ejecucion_id');
            $t->foreign('ejecucion_id')->references('id')->on('demo_ejecuciones')->restrictOnDelete();
            $t->foreignId('id_post')->constrained('postulantes', 'id_post')->restrictOnDelete();
            $t->foreignId('id_plan')->constrained('plantillas_evaluacion', 'id_plan')->restrictOnDelete();
            $t->foreignId('id_eval_apl')->unique()->constrained('evaluaciones_aplicadas', 'id_eval_apl')->restrictOnDelete();
            $t->unique(['ejecucion_id', 'id_post', 'id_plan']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Preservar evidencia de cargas y parciales.');
    }
};
