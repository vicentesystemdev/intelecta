<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // timestampTz() sin precisión creó timestamp(0): el redondeo del sello
            // puede dejarlo anterior a la activación de la misma fracción de segundo.
            DB::statement('ALTER TABLE evaluaciones_aplicadas ALTER COLUMN asignacion_fijada_at TYPE timestamp(6) with time zone');
        }
    }

    public function down(): void
    {
        throw new LogicException('No perder precisión de sellos existentes.');
    }
};
