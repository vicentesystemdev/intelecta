<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('preguntas', function (Blueprint $t) {
            $t->bigInteger('version_de_id')->nullable();
            $t->bigInteger('inc03_revision_uso')->default(0);
            $t->foreign('version_de_id')->references('id_preg')->on('preguntas')->restrictOnDelete()->restrictOnUpdate();
        });
        if (DB::getDriverName() === 'sqlite') {
            return; // Apoyo de lógica; PostgreSQL acredita escritores directos y MVCC.
        }
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('INC03 requiere PostgreSQL o SQLite de prueba.');
        }
        DB::unprepared(<<<'SQL'
CREATE FUNCTION inc03_pregunta_protegida(p bigint) RETURNS boolean LANGUAGE sql VOLATILE AS $$
 SELECT EXISTS(SELECT 1 FROM evaluacion_preguntas_asignadas WHERE id_preg=p)
 OR EXISTS(SELECT 1 FROM respuestas_evaluacion WHERE id_preg=p)
 OR EXISTS(SELECT 1 FROM plantilla_preguntas pp JOIN evaluaciones_aplicadas e ON e.id_plantilla=pp.id_plan
   WHERE pp.id_preg=p AND e.estado_traza IS NULL AND e.estado_eval_apl IN ('en_progreso','finalizada'))
$$;
CREATE FUNCTION inc03_banco_pregunta() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE semantico boolean; protegido boolean;
BEGIN
 IF TG_OP='INSERT' THEN RETURN NEW; END IF;
 protegido:=inc03_pregunta_protegida(OLD.id_preg);
 IF TG_OP='DELETE' THEN
  IF protegido OR NOT EXISTS(SELECT 1 FROM pregunta_procedencias WHERE id_preg=OLD.id_preg) THEN
   RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='STOP02_PREGUNTA_PROTEGIDA_O_INDETERMINADA';
  END IF;
  RETURN OLD;
 END IF;
 IF NEW.id_preg<>OLD.id_preg OR NEW.version_de_id IS DISTINCT FROM OLD.version_de_id OR NEW.inc03_revision_uso<OLD.inc03_revision_uso THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='STOP02_IDENTIDAD_INMUTABLE';
 END IF;
 semantico:=(to_jsonb(NEW)-ARRAY['estado_preg','inc03_revision_uso','updated_at','created_at'])
   IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['estado_preg','inc03_revision_uso','updated_at','created_at']);
 IF semantico AND (protegido OR NOT EXISTS(SELECT 1 FROM pregunta_procedencias WHERE id_preg=OLD.id_preg)) THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='STOP02_CREAR_VERSION';
 END IF;
 IF NEW.estado_preg IS DISTINCT FROM OLD.estado_preg AND EXISTS(SELECT 1 FROM plantilla_preguntas pp
  JOIN evaluaciones_aplicadas e ON e.id_plantilla=pp.id_plan WHERE pp.id_preg=OLD.id_preg AND e.estado_traza IS NULL AND e.estado_eval_apl='en_progreso') THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='STOP02_LEGACY_ABIERTO';
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER inc03_banco_pregunta BEFORE INSERT OR UPDATE OR DELETE ON preguntas FOR EACH ROW EXECUTE FUNCTION inc03_banco_pregunta();

CREATE FUNCTION inc03_banco_alternativa() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE p bigint; protegido boolean;
BEGIN
 p:=CASE WHEN TG_OP='INSERT' THEN NEW.id_preg ELSE OLD.id_preg END;
 -- La asignación incrementa esta fila: un escritor RR con snapshot anterior obtiene 40001.
 PERFORM 1 FROM preguntas WHERE id_preg=p FOR UPDATE;
 protegido:=inc03_pregunta_protegida(p);
 IF TG_OP='INSERT' THEN
  IF protegido THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='STOP02_ALTERNATIVAS_ASIGNADAS'; END IF;
  RETURN NEW;
 END IF;
 IF TG_OP='UPDATE' AND (NEW.id_alt<>OLD.id_alt OR NEW.id_preg<>OLD.id_preg) THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='STOP02_PERTENENCIA_INMUTABLE';
 END IF;
 IF TG_OP='UPDATE' AND (to_jsonb(NEW)-'updated_at') IS NOT DISTINCT FROM (to_jsonb(OLD)-'updated_at') THEN RETURN NEW; END IF;
 IF protegido OR NOT EXISTS(SELECT 1 FROM pregunta_procedencias WHERE id_preg=p) THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='STOP02_ALTERNATIVA_PROTEGIDA_O_INDETERMINADA';
 END IF;
 IF TG_OP='DELETE' THEN RETURN OLD; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER inc03_banco_alternativa BEFORE INSERT OR UPDATE OR DELETE ON alternativas FOR EACH ROW EXECUTE FUNCTION inc03_banco_alternativa();

CREATE FUNCTION inc03_taxonomia() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE q record; afectado boolean;
BEGIN
 IF TG_OP='UPDATE' AND (to_jsonb(NEW)-'updated_at') IS NOT DISTINCT FROM (to_jsonb(OLD)-'updated_at') THEN RETURN NEW; END IF;
 FOR q IN SELECT p.id_preg FROM preguntas p LEFT JOIN temas t ON t.id_tem=p.id_tem
   LEFT JOIN areas_conocimiento a ON a.id_area=t.id_area
   WHERE (TG_TABLE_NAME='temas' AND t.id_tem=(to_jsonb(OLD)->>'id_tem')::bigint)
    OR (TG_TABLE_NAME='areas_conocimiento' AND a.id_area=(to_jsonb(OLD)->>'id_area')::bigint)
    OR (TG_TABLE_NAME='materias' AND a.id_mat=(to_jsonb(OLD)->>'id_mat')::bigint)
   ORDER BY p.id_preg FOR UPDATE OF p LOOP
  IF inc03_pregunta_protegida(q.id_preg) OR NOT EXISTS(SELECT 1 FROM pregunta_procedencias WHERE id_preg=q.id_preg) THEN
   RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='STOP02_TAXONOMIA_PROTEGIDA';
  END IF;
 END LOOP;
 IF TG_OP='DELETE' THEN RETURN OLD; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER inc03_tema BEFORE UPDATE OR DELETE ON temas FOR EACH ROW EXECUTE FUNCTION inc03_taxonomia();
CREATE TRIGGER inc03_area BEFORE UPDATE OR DELETE ON areas_conocimiento FOR EACH ROW EXECUTE FUNCTION inc03_taxonomia();
CREATE TRIGGER inc03_materia BEFORE UPDATE OR DELETE ON materias FOR EACH ROW EXECUTE FUNCTION inc03_taxonomia();

CREATE FUNCTION inc03_plantilla_legacy() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE p bigint;
BEGIN
 p:=CASE WHEN TG_TABLE_NAME='plantillas_evaluacion' THEN (to_jsonb(OLD)->>'id_plan')::bigint
      ELSE COALESCE((to_jsonb(OLD)->>'id_plan')::bigint,(to_jsonb(NEW)->>'id_plan')::bigint) END;
 IF EXISTS(SELECT 1 FROM evaluaciones_aplicadas WHERE id_plantilla=p AND estado_traza IS NULL AND estado_eval_apl='en_progreso') THEN
  IF TG_TABLE_NAME<>'plantillas_evaluacion' OR TG_OP='DELETE'
    OR (to_jsonb(NEW)-ARRAY['nombre_plan','descripcion_plan','objetivo_plan','updated_at']) IS DISTINCT FROM
       (to_jsonb(OLD)-ARRAY['nombre_plan','descripcion_plan','objetivo_plan','updated_at']) THEN
   RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='DB04_PLANTILLA_LEGACY_ABIERTA';
  END IF;
 END IF;
 IF TG_OP='DELETE' THEN RETURN OLD; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER inc03_plantilla_legacy BEFORE UPDATE OR DELETE ON plantillas_evaluacion FOR EACH ROW EXECUTE FUNCTION inc03_plantilla_legacy();
CREATE TRIGGER inc03_pivot_legacy BEFORE INSERT OR UPDATE OR DELETE ON plantilla_preguntas FOR EACH ROW EXECUTE FUNCTION inc03_plantilla_legacy();
SQL);
    }

    public function down(): void
    {
        throw new LogicException('STOP02: no retirar protección ni versiones mediante down automático.');
    }
};
