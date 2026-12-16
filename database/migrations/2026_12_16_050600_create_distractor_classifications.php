<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('distractor_clasificaciones', function (Blueprint $t) {
            $t->foreignId('id_alt')->primary()->constrained('alternativas', 'id_alt')->restrictOnDelete()->restrictOnUpdate();
            $t->string('categoria', 100);
            $t->text('significado');
            $t->text('procedencia');
            $t->foreignId('autor_id')->constrained('users')->restrictOnDelete();
            $t->timestampTz('registrada_at', 6);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE FUNCTION demo_distractor_inmutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_OP<>'INSERT' THEN RAISE EXCEPTION 'Clasificación ligada a versión de alternativa: crear versión nueva'; END IF;
 IF NOT EXISTS(SELECT 1 FROM alternativas a JOIN preguntas q ON q.id_preg=a.id_preg
 JOIN temas t ON t.id_tem=q.id_tem JOIN areas_conocimiento ar ON ar.id_area=t.id_area JOIN materias m ON m.id_mat=ar.id_mat
 WHERE a.id_alt=NEW.id_alt AND NOT a.es_correcta_alt AND m.codigo_mat='MAT') THEN
 RAISE EXCEPTION 'Solo distractores incorrectos de Matemática'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER demo_distractor_inmutable BEFORE INSERT OR UPDATE OR DELETE ON distractor_clasificaciones FOR EACH ROW EXECUTE FUNCTION demo_distractor_inmutable();
SQL);
        }
    }

    public function down(): void
    {
        throw new LogicException('Preservar criterios pedagógicos registrados.');
    }
};
