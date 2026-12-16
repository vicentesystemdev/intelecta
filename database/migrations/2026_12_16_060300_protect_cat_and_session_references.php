<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION inc03_pregunta_protegida(p bigint) RETURNS boolean LANGUAGE sql VOLATILE AS $$
 SELECT EXISTS(SELECT 1 FROM evaluacion_preguntas_asignadas WHERE id_preg=p)
 OR EXISTS(SELECT 1 FROM respuestas_evaluacion WHERE id_preg=p)
 OR EXISTS(SELECT 1 FROM plantilla_preguntas pp JOIN evaluaciones_aplicadas e ON e.id_plantilla=pp.id_plan
   WHERE pp.id_preg=p AND e.estado_traza IS NULL AND e.estado_eval_apl IN ('en_progreso','finalizada'))
 OR EXISTS(SELECT 1 FROM instrumento_cat_preguntas WHERE id_preg=p)
$$;
CREATE FUNCTION demo_cat_instrumento_inmutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_OP<>'INSERT' THEN RAISE EXCEPTION 'Instrumento CAT publicado: crear nueva versión, no reescribir'; END IF;
 IF TG_TABLE_NAME='instrumento_cat_preguntas' AND EXISTS(SELECT 1 FROM intentos_cat WHERE id_instrumento_cat=NEW.id_instrumento_cat) THEN
  RAISE EXCEPTION 'Pool CAT ya utilizado'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER demo_cat_instrumento_inmutable BEFORE UPDATE OR DELETE ON instrumentos_cat FOR EACH ROW EXECUTE FUNCTION demo_cat_instrumento_inmutable();
CREATE TRIGGER demo_cat_pool_inmutable BEFORE INSERT OR UPDATE OR DELETE ON instrumento_cat_preguntas FOR EACH ROW EXECUTE FUNCTION demo_cat_instrumento_inmutable();
CREATE FUNCTION demo_cat_respuesta_inmutable() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e intentos_cat%ROWTYPE; correct boolean;
BEGIN
 IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Respuesta CAT confirmada inmutable'; END IF;
 IF TG_OP='UPDATE' THEN
  IF (to_jsonb(NEW)-'metricas_cat') IS DISTINCT FROM (to_jsonb(OLD)-'metricas_cat')
   OR (OLD.metricas_cat IS NOT NULL AND NEW.metricas_cat IS DISTINCT FROM OLD.metricas_cat) THEN
   RAISE EXCEPTION 'Respuesta CAT: identidad, selección, corrección y métrica confirmada inmutables'; END IF;
  RETURN NEW;
 END IF;
 SELECT * INTO e FROM intentos_cat WHERE id_intento_cat=NEW.id_intento_cat FOR UPDATE;
 SELECT (a->>'correcta')::boolean INTO correct FROM jsonb_array_elements(e.snapshot->'items') i
 CROSS JOIN LATERAL jsonb_array_elements(i->'alternativas') a
 WHERE (i->>'id_preg')::bigint=NEW.id_preg AND (a->>'id_alt')::bigint=NEW.id_alt;
 IF e.estado<>'en_progreso' OR e.calculo_pendiente OR e.id_preg_actual IS DISTINCT FROM NEW.id_preg
  OR NEW.revision<>e.revision+1 OR NOT FOUND OR correct IS DISTINCT FROM NEW.correcta
  OR clock_timestamp()>=e.vence_en OR NEW.respondida_en<e.iniciado_en OR NEW.respondida_en>=e.vence_en THEN
  RAISE EXCEPTION 'Respuesta CAT incompatible con snapshot, revisión o plazo'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER demo_cat_respuesta_inmutable BEFORE INSERT OR UPDATE OR DELETE ON respuestas_cat FOR EACH ROW EXECUTE FUNCTION demo_cat_respuesta_inmutable();
ALTER TABLE sesiones_academicas ADD CONSTRAINT demo_sesion_intervalo CHECK(fin_at>inicio_at);
CREATE FUNCTION demo_asistencia_sesion() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE s sesiones_academicas%ROWTYPE; p bigint;
BEGIN
 IF TG_OP='UPDATE' AND OLD.id_sesion IS NOT NULL AND NEW.id_sesion IS DISTINCT FROM OLD.id_sesion THEN RAISE EXCEPTION 'Vínculo de sesión inmutable'; END IF;
 IF NEW.id_sesion IS NULL THEN RETURN NEW; END IF;
 SELECT * INTO s FROM sesiones_academicas WHERE id_sesion=NEW.id_sesion FOR SHARE;
 SELECT id_prog INTO p FROM grupos_academicos WHERE id_grupo=s.id_grupo;
 IF NOT FOUND OR NEW.id_grupo IS DISTINCT FROM s.id_grupo OR NEW.id_prog IS DISTINCT FROM p
  OR NEW.fecha_asist IS DISTINCT FROM (s.inicio_at AT TIME ZONE 'America/La_Paz')::date
  OR NEW.sesion_asist<>'S-'||s.id_sesion OR s.inicio_at>clock_timestamp() THEN
  RAISE EXCEPTION 'Asistencia incompatible con sesión efectiva'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER demo_asistencia_sesion BEFORE INSERT OR UPDATE ON asistencias_academicas FOR EACH ROW EXECUTE FUNCTION demo_asistencia_sesion();
SQL);
    }

    public function down(): void
    {
        throw new LogicException('Preservar integridad de registros; corrección hacia adelante.');
    }
};
