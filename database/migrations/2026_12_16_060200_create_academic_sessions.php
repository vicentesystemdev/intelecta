<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sesiones_academicas', function (Blueprint $t) {
            $t->id('id_sesion');
            $t->unsignedBigInteger('id_grupo');
            $t->foreign('id_grupo')->references('id_grupo')->on('grupos_academicos')->restrictOnDelete();
            $t->unsignedBigInteger('id_mat');
            $t->foreign('id_mat')->references('id_mat')->on('materias')->restrictOnDelete();
            $t->string('titulo', 120);
            $t->timestampTz('inicio_at', 6);
            $t->timestampTz('fin_at', 6);
            $t->foreignId('autor_id')->constrained('users')->restrictOnDelete();
            $t->timestampsTz(6);
            $t->unique(['id_grupo', 'id_mat', 'inicio_at']);
        });
        Schema::table('asistencias_academicas', function (Blueprint $t) {
            $t->foreignId('id_sesion')->nullable()->constrained('sesiones_academicas', 'id_sesion')->restrictOnDelete();
            $t->unique(['id_sesion', 'id_post']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Preservar disponibilidad y vínculos de sesiones.');
    }
};
