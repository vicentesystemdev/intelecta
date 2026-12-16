<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('copias_seguridad', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key')->unique();
            // Solo una solicitud pendiente/ejecutando, incluso entre procesos concurrentes.
            $table->unsignedTinyInteger('active_slot')->nullable()->unique();
            $table->string('estado', 16)->default('pendiente');
            $table->string('mensaje', 240);
            $table->unsignedBigInteger('bytes')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->json('cobertura')->nullable();
            $table->timestampTz('iniciado_at')->nullable();
            $table->timestampTz('finalizado_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        // No se automatiza eliminación de solicitudes/evidencias de respaldo.
        throw new RuntimeException('Conservar evidencias; reversión de esquema requiere resolución expresa.');
    }
};
