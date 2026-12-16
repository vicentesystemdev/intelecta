<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return; // SQLite no acredita COMMIT diferible PostgreSQL.
        }
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Motor no autorizado.');
        }
        // OLD y NEW antes del retorno legacy; sin nuevos locks en operaciones válidas.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION inc03_respuesta_protegida() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e evaluaciones_aplicadas%ROWTYPE; a evaluacion_preguntas_asignadas%ROWTYPE; correcta boolean;
BEGIN
 IF TG_OP='UPDATE' AND ROW(NEW.id_eval_apl,NEW.id_preg,NEW.id_resp_eval)
    IS DISTINCT FROM ROW(OLD.id_eval_apl,OLD.id_preg,OLD.id_resp_eval)
    AND EXISTS(SELECT 1 FROM evaluaciones_aplicadas WHERE id_eval_apl IN (OLD.id_eval_apl,NEW.id_eval_apl) AND estado_traza='FIJADA') THEN
  RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='INC03_RESPUESTA_IDENTIDAD';
 END IF;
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

SQL);
    }

    public function down(): void
    {
        throw new LogicException('Preservar la guarda; corrección hacia adelante.');
    }
};
