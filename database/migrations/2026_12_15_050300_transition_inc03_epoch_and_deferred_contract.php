<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('trazabilidad_epocas')->exists() || DB::table('pregunta_procedencias')->exists()
            || DB::table('evaluacion_preguntas_asignadas')->exists()) {
            throw new RuntimeException('Transición únicamente desde INC03A inactivo y vacío.');
        }
        if (DB::getDriverName() === 'sqlite') {
            foreach (['inc03a_epoch_insert', 'inc03a_epoch_update', 'inc03a_fijada_insert', 'inc03a_fijada_update', 'inc03a_procedencia'] as $name) {
                // SQLite reconstruye la tabla al añadir FK y puede retirar esos triggers.
                DB::statement('DROP TRIGGER IF EXISTS '.$name);
            }

            return; // Ninguna certificación de MVCC ni DB08 con SQLite.
        }
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Motor no compatible.');
        }
        DB::unprepared(<<<'SQL'
CREATE SEQUENCE inc03_frontera_irreversible MINVALUE 1 START 1;
CREATE FUNCTION inc03_hubo_corte() RETURNS boolean LANGUAGE sql VOLATILE AS $$
 SELECT is_called FROM inc03_frontera_irreversible
$$;
CREATE FUNCTION inc03_bloquear_epoca() RETURNS uuid LANGUAGE plpgsql VOLATILE AS $$
DECLARE c uuid;
BEGIN
 IF NOT inc03_hubo_corte() THEN RETURN NULL; END IF;
 SELECT cobertura_id INTO c FROM trazabilidad_epocas WHERE estado='ACTIVA' AND activada_at IS NOT NULL FOR SHARE;
 IF c IS NULL THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_COBERTURA_NO_ACTIVA'; END IF;
 RETURN c;
END $$;

CREATE OR REPLACE FUNCTION inc03a_epoca_inactiva() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE t text;
BEGIN
 IF TG_OP='DELETE' THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_EPOCA_IRREVERSIBLE'; END IF;
 IF TG_OP='INSERT' THEN
  IF NEW.estado<>'PREPARADA' OR NEW.activada_at IS NOT NULL OR NEW.suspendida_at IS NOT NULL
   OR NEW.corte_max_id_eval_apl IS NOT NULL OR NEW.corte_max_id_preg IS NOT NULL THEN
   RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_EPOCA_REQUIERE_CORTE'; END IF;
  RETURN NEW;
 END IF;
 IF OLD.estado='PREPARADA' AND OLD.activada_at IS NULL AND NEW.estado='ACTIVA' AND NEW.activada_at IS NOT NULL THEN
  IF NEW.ambito<>'evaluacion_convencional' OR NEW.protocolo_version<>'H01-B-v0.2.2'
   OR NEW.cobertura_id<>OLD.cobertura_id OR NEW.corte_max_id_eval_apl IS NULL OR NEW.corte_max_id_preg IS NULL THEN
   RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_CORTE_INCOMPLETO'; END IF;
  FOREACH t IN ARRAY ARRAY['preguntas','evaluaciones_aplicadas','pregunta_procedencias','evaluacion_preguntas_asignadas'] LOOP
   IF NOT EXISTS(SELECT 1 FROM pg_locks WHERE pid=pg_backend_pid() AND relation=to_regclass(t)
      AND mode='ShareRowExclusiveLock' AND granted) THEN
    RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_A3_LOCKS_REQUERIDOS'; END IF;
  END LOOP;
  IF NEW.corte_max_id_eval_apl<>COALESCE((SELECT max(id_eval_apl) FROM evaluaciones_aplicadas),0)
   OR NEW.corte_max_id_preg<>COALESCE((SELECT max(id_preg) FROM preguntas),0)
   OR EXISTS(SELECT 1 FROM evaluaciones_aplicadas WHERE estado_eval_apl='en_progreso') THEN
   RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_A4_ESTADO_NO_CONFORME'; END IF;
  PERFORM nextval('inc03_frontera_irreversible');
  RETURN NEW;
 END IF;
 IF OLD.activada_at IS NOT NULL AND OLD.estado='ACTIVA' AND NEW.estado IN ('SUSPENDIDA','CERRADA','INVALIDADA')
  AND (to_jsonb(NEW)-ARRAY['estado','suspendida_at','motivo_cierre']) IS NOT DISTINCT FROM
      (to_jsonb(OLD)-ARRAY['estado','suspendida_at','motivo_cierre']) THEN RETURN NEW; END IF;
 RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_EPOCA_IRREVERSIBLE';
END $$;

CREATE OR REPLACE FUNCTION inc03a_procedencia_bloqueada() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE ep trazabilidad_epocas%ROWTYPE; q preguntas%ROWTYPE;
BEGIN
 IF TG_OP<>'INSERT' THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_PROCEDENCIA_INMUTABLE'; END IF;
 SELECT * INTO ep FROM trazabilidad_epocas WHERE cobertura_id=NEW.cobertura_id AND estado='ACTIVA' FOR SHARE;
 SELECT * INTO q FROM preguntas WHERE id_preg=NEW.id_preg;
 IF ep.cobertura_id IS NULL OR q.id_preg IS NULL OR q.id_preg<=ep.corte_max_id_preg
  OR NEW.protocolo_version<>ep.protocolo_version OR NOT inc03_hubo_corte()
  -- SAVEPOINT puede dar xmin de subtransacción, distinto del XID superior.
  -- La fila solo es visible aquí si es propia o confirmada; exigir in progress
  -- conserva la misma TX, incluidos sus hijos, y rechaza una fila ya confirmada.
  OR NOT EXISTS(SELECT 1 FROM preguntas WHERE id_preg=NEW.id_preg AND pg_xact_status(xmin::text::xid8)='in progress') THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_PROCEDENCIA_NO_PROSPECTIVA'; END IF;
 RETURN NEW;
END $$;
CREATE FUNCTION inc03_pregunta_prospectiva() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE c uuid;
BEGIN
 c:=inc03_bloquear_epoca();
 IF c IS NOT NULL THEN
  INSERT INTO pregunta_procedencias(id_preg,cobertura_id,protocolo_version,registrada_at,origen_controlado)
   VALUES(NEW.id_preg,c,'H01-B-v0.2.2',clock_timestamp(),'guardas_db_inc03');
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER inc03_pregunta_prospectiva AFTER INSERT ON preguntas FOR EACH ROW EXECUTE FUNCTION inc03_pregunta_prospectiva();

CREATE OR REPLACE FUNCTION inc03a_padre_inactivo() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE c uuid;
BEGIN
 IF TG_OP='DELETE' THEN
  IF OLD.estado_traza IS NOT NULL THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_INTENTO_INMUTABLE'; END IF;
  RETURN OLD;
 END IF;
 IF TG_OP='UPDATE' THEN
  IF OLD.estado_traza IS NULL AND NEW.estado_traza IS NOT NULL THEN
   RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_CONVERSION_LEGACY_PROHIBIDA'; END IF;
  IF OLD.estado_traza IS NOT NULL THEN
   IF (to_jsonb(NEW)-ARRAY['inc03_grupo_clave','estado_traza','asignacion_fijada_at','estado_eval_apl','fecha_fin_eval_apl','puntaje_total_eval_apl','porcentaje_eval_apl','tiempo_total_segundos_eval_apl','observacion_eval_apl','updated_at'])
      IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['inc03_grupo_clave','estado_traza','asignacion_fijada_at','estado_eval_apl','fecha_fin_eval_apl','puntaje_total_eval_apl','porcentaje_eval_apl','tiempo_total_segundos_eval_apl','observacion_eval_apl','updated_at']) THEN
    RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_PARAMETROS_FIJADOS_INMUTABLES'; END IF;
   IF OLD.estado_traza='FIJADA' AND (NEW.estado_traza IS DISTINCT FROM OLD.estado_traza OR NEW.asignacion_fijada_at IS DISTINCT FROM OLD.asignacion_fijada_at) THEN
    RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_NO_FALSO_LEGACY'; END IF;
   IF OLD.estado_eval_apl='finalizada' AND (to_jsonb(NEW)-ARRAY['updated_at','inc03_grupo_clave']) IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['updated_at','inc03_grupo_clave']) THEN
    RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_RESULTADO_INMUTABLE'; END IF;
   IF NEW.estado_traza NOT IN ('PREPARANDO','FIJADA') OR NEW.estado_traza IS NULL OR NEW.estado_eval_apl NOT IN ('en_progreso','finalizada') THEN
    RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_TRANSICION_INVALIDA'; END IF;
   IF OLD.estado_traza='PREPARANDO' AND NEW.estado_traza='FIJADA' THEN NEW.asignacion_fijada_at:=clock_timestamp(); END IF;
   RETURN NEW;
  END IF;
 END IF;
 IF NEW.estado_traza IS NULL THEN
  IF NEW.cobertura_id IS NOT NULL OR NEW.protocolo_asignacion_version IS NOT NULL OR NEW.cantidad_asignada IS NOT NULL
   OR NEW.duracion_segundos_fijada IS NOT NULL OR NEW.inicio_fijado_at IS NOT NULL OR NEW.vence_at IS NOT NULL
   OR NEW.huella_asignacion IS NOT NULL OR NEW.asignacion_fijada_at IS NOT NULL OR NEW.id_insc_fijada IS NOT NULL
   OR NEW.id_mat_fijada IS NOT NULL OR NEW.id_prog_fijado IS NOT NULL OR NEW.id_grupo_fijado IS NOT NULL OR NEW.id_sim_fijado IS NOT NULL THEN
   RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_TRAZA_PARCIAL_LEGACY'; END IF;
  IF TG_OP='INSERT' THEN
   IF inc03_hubo_corte() THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_NUEVO_LEGACY_TRAS_CORTE'; END IF;
   UPDATE preguntas SET inc03_revision_uso=inc03_revision_uso+1 WHERE id_preg IN (SELECT id_preg FROM plantilla_preguntas WHERE id_plan=NEW.id_plantilla);
  END IF;
 ELSE
  c:=inc03_bloquear_epoca();
  IF NEW.estado_traza<>'PREPARANDO' OR NEW.asignacion_fijada_at IS NOT NULL OR c IS NULL OR NEW.cobertura_id IS DISTINCT FROM c THEN
   RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_ALTA_SIN_COBERTURA'; END IF;
 END IF;
 RETURN NEW;
END $$;

CREATE OR REPLACE FUNCTION inc03a_hija_inmutable() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e evaluaciones_aplicadas%ROWTYPE; tax record; pp record;
BEGIN
 IF TG_OP<>'INSERT' THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_ASIGNACION_INMUTABLE'; END IF;
 SELECT * INTO e FROM evaluaciones_aplicadas WHERE id_eval_apl=NEW.id_eval_apl FOR UPDATE;
 IF e.estado_traza IS DISTINCT FROM 'PREPARANDO' THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_HIJA_SIN_PREPARACION'; END IF;
 IF jsonb_typeof(NEW.etiquetas_taxonomia_fijadas) IS DISTINCT FROM 'object' THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_TAXONOMIA_INVALIDA'; END IF;
 UPDATE preguntas SET inc03_revision_uso=inc03_revision_uso+1 WHERE id_preg=NEW.id_preg;
 SELECT q.id_tem,t.id_area,a.id_mat,jsonb_build_object('tema',t.nombre_tem,'area',a.nombre_area,'materia',m.nombre_mat) as etiquetas
  INTO tax FROM preguntas q LEFT JOIN temas t ON t.id_tem=q.id_tem LEFT JOIN areas_conocimiento a ON a.id_area=t.id_area
  LEFT JOIN materias m ON m.id_mat=a.id_mat WHERE q.id_preg=NEW.id_preg;
 IF tax.id_tem IS DISTINCT FROM NEW.id_tem_asignado OR tax.id_area IS DISTINCT FROM NEW.id_area_asignada
  OR tax.id_mat IS DISTINCT FROM NEW.id_mat_asignada OR tax.etiquetas IS DISTINCT FROM NEW.etiquetas_taxonomia_fijadas THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='DB08_TAXONOMIA_INCOHERENTE'; END IF;
 SELECT x.orden,x.puntaje INTO pp FROM (SELECT p.id_preg,row_number() OVER(ORDER BY p.orden_pp ASC NULLS LAST,p.id_preg) as orden,
  COALESCE(p.puntaje_pp,q.puntaje_preg) as puntaje FROM plantilla_preguntas p JOIN preguntas q ON q.id_preg=p.id_preg WHERE p.id_plan=e.id_plantilla) x WHERE x.id_preg=NEW.id_preg;
 IF pp.orden IS NULL OR pp.orden<>NEW.orden_asignado OR pp.puntaje IS DISTINCT FROM NEW.puntaje_maximo_asignado THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='DB08_ASIGNACION_NO_CAPTURADA'; END IF;
 RETURN NEW;
END $$;

CREATE OR REPLACE FUNCTION inc03a_contrato_diferido() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e evaluaciones_aplicadas%ROWTYPE; ep trazabilidad_epocas%ROWTYPE; n bigint; minimo int; maximo int; suma numeric;
DECLARE nr bigint; obtenidos numeric; maxima numeric;
BEGIN
 SELECT * INTO e FROM evaluaciones_aplicadas WHERE id_eval_apl=NEW.id_eval_apl;
 IF NOT FOUND OR e.estado_traza IS NULL THEN RETURN NULL; END IF;
 IF e.estado_traza<>'FIJADA' OR e.asignacion_fijada_at IS NULL THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='DB08_PREPARANDO_NO_CONFIRMABLE'; END IF;
 SELECT count(*),min(orden_asignado),max(orden_asignado),sum(puntaje_maximo_asignado) INTO n,minimo,maximo,suma
  FROM evaluacion_preguntas_asignadas WHERE id_eval_apl=e.id_eval_apl;
 IF n<1 OR e.cantidad_asignada IS DISTINCT FROM n OR minimo<>1 OR maximo<>n OR suma IS DISTINCT FROM e.puntaje_maximo_eval_apl THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='DB08_COMPOSICION_INCOHERENTE'; END IF;
 SELECT * INTO ep FROM trazabilidad_epocas WHERE cobertura_id=e.cobertura_id;
 IF ep.activada_at IS NULL OR e.protocolo_asignacion_version IS DISTINCT FROM ep.protocolo_version OR e.id_eval_apl<=ep.corte_max_id_eval_apl
  OR e.inicio_fijado_at IS NULL OR e.inicio_fijado_at<date_trunc('second',ep.activada_at)
  OR e.asignacion_fijada_at<ep.activada_at OR e.asignacion_fijada_at<e.inicio_fijado_at
  OR e.duracion_segundos_fijada IS NULL OR e.duracion_segundos_fijada<=0 OR e.vence_at IS NULL
  OR e.vence_at<>e.inicio_fijado_at+e.duracion_segundos_fijada*interval '1 second'
  OR e.asignacion_fijada_at>=e.vence_at OR e.id_sim IS DISTINCT FROM e.id_sim_fijado THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='DB08_TIEMPO_O_COBERTURA_INVALIDOS'; END IF;
 IF NOT EXISTS(SELECT 1 FROM inscripciones_academicas i JOIN matriculas_academicas m ON m.id_insc=i.id_insc
  WHERE i.id_insc=e.id_insc_fijada AND m.id_mat=e.id_mat_fijada AND i.id_post=e.id_post AND m.id_post=e.id_post
    AND i.id_prog=e.id_prog_fijado AND m.id_prog=e.id_prog_fijado
    AND i.id_grupo IS NOT DISTINCT FROM e.id_grupo_fijado AND m.id_grupo IS NOT DISTINCT FROM e.id_grupo_fijado)
  OR (e.id_sim_fijado IS NOT NULL AND NOT EXISTS(SELECT 1 FROM simulacros_programados s WHERE s.id_sim=e.id_sim_fijado
    AND s.id_prog=e.id_prog_fijado AND (s.id_grupo IS NULL OR s.id_grupo=e.id_grupo_fijado))) THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='DB08_CONTEXTO_INCOHERENTE'; END IF;
 IF e.estado_eval_apl='finalizada' THEN
  SELECT count(*),sum(puntaje_obtenido_resp),sum(puntaje_maximo_resp) INTO nr,obtenidos,maxima FROM respuestas_evaluacion WHERE id_eval_apl=e.id_eval_apl;
  IF nr<>n OR obtenidos IS DISTINCT FROM e.puntaje_total_eval_apl OR maxima IS DISTINCT FROM suma OR e.fecha_fin_eval_apl IS NULL
   OR e.porcentaje_eval_apl IS DISTINCT FROM round(obtenidos*100/suma,2) THEN
   RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='DB08_RESULTADO_INCOHERENTE'; END IF;
 END IF;
 IF e.asignacion_fijada_at>=transaction_timestamp() AND n<>(SELECT count(*) FROM plantilla_preguntas WHERE id_plan=e.id_plantilla) THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='DB08_COMPOSICION_INCOMPLETA'; END IF;
 RETURN NULL;
END $$;

CREATE FUNCTION inc03_respuesta_protegida() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e evaluaciones_aplicadas%ROWTYPE; a evaluacion_preguntas_asignadas%ROWTYPE; correcta boolean;
BEGIN
 SELECT * INTO e FROM evaluaciones_aplicadas WHERE id_eval_apl=COALESCE(NEW.id_eval_apl,OLD.id_eval_apl) FOR UPDATE;
 IF e.estado_traza IS DISTINCT FROM 'FIJADA' THEN
  IF TG_OP='DELETE' THEN RETURN OLD; END IF; RETURN NEW;
 END IF;
 IF TG_OP='DELETE' OR e.estado_eval_apl='finalizada' THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_RESPUESTA_PROTEGIDA'; END IF;
 IF TG_OP='UPDATE' AND ROW(NEW.id_eval_apl,NEW.id_preg,NEW.id_resp_eval) IS DISTINCT FROM ROW(OLD.id_eval_apl,OLD.id_preg,OLD.id_resp_eval) THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_RESPUESTA_IDENTIDAD'; END IF;
 SELECT * INTO a FROM evaluacion_preguntas_asignadas WHERE id_eval_apl=e.id_eval_apl AND id_preg=NEW.id_preg;
 IF a.id_preg IS NULL OR NEW.deleted_at IS NOT NULL THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_RESPUESTA_NO_ASIGNADA'; END IF;
 IF NEW.id_alt IS NOT NULL THEN
  SELECT es_correcta_alt INTO correcta FROM alternativas WHERE id_alt=NEW.id_alt AND id_preg=NEW.id_preg AND estado_alt='activo';
  IF NOT FOUND THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_ALTERNATIVA_AJENA'; END IF;
 END IF;
 IF clock_timestamp()>=e.vence_at AND ((TG_OP='INSERT' AND NEW.id_alt IS NOT NULL) OR (TG_OP='UPDATE' AND
  ROW(NEW.id_alt,NEW.respuesta_texto_resp,NEW.intentos_resp) IS DISTINCT FROM ROW(OLD.id_alt,OLD.respuesta_texto_resp,OLD.intentos_resp))) THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_RESPUESTA_FUERA_DE_PLAZO'; END IF;
 IF NEW.puntaje_maximo_resp<>0 AND (NEW.puntaje_maximo_resp<>a.puntaje_maximo_asignado
  OR NEW.puntaje_obtenido_resp<>CASE WHEN COALESCE(correcta,false) THEN a.puntaje_maximo_asignado ELSE 0 END
  OR NEW.es_correcta_resp IS DISTINCT FROM COALESCE(correcta,false)) THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_CALIFICACION_INCOHERENTE'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER inc03_respuesta_protegida BEFORE INSERT OR UPDATE OR DELETE ON respuestas_evaluacion FOR EACH ROW EXECUTE FUNCTION inc03_respuesta_protegida();
CREATE CONSTRAINT TRIGGER inc03_respuestas_completas AFTER INSERT OR UPDATE ON respuestas_evaluacion
 DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION inc03a_contrato_diferido();
SQL);
    }

    public function down(): void
    {
        throw new LogicException('Frontera irreversible: corrección hacia adelante, nunca retirar enforcement.');
    }
};
