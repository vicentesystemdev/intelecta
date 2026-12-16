<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite no acredita DB-08 diferible. Solo barreras básicas para pruebas de lógica.
            foreach (['INSERT', 'UPDATE'] as $event) {
                $suffix = strtolower($event);
                DB::unprepared("CREATE TRIGGER inc03a_epoch_{$suffix} BEFORE {$event} ON trazabilidad_epocas
                    WHEN NEW.estado <> 'PREPARADA' OR NEW.activada_at IS NOT NULL OR NEW.suspendida_at IS NOT NULL
                    OR NEW.corte_max_id_eval_apl IS NOT NULL OR NEW.corte_max_id_preg IS NOT NULL
                    BEGIN SELECT RAISE(ABORT, 'INC03A_ACTIVACION_BLOQUEADA'); END");
                DB::unprepared("CREATE TRIGGER inc03a_fijada_{$suffix} BEFORE {$event} ON evaluaciones_aplicadas
                    WHEN NEW.estado_traza IS NOT NULL AND NEW.estado_traza <> 'PREPARANDO'
                    BEGIN SELECT RAISE(ABORT, 'INC03A_FIJADA_BLOQUEADA'); END");
            }
            DB::unprepared("CREATE TRIGGER inc03a_procedencia BEFORE INSERT ON pregunta_procedencias
                BEGIN SELECT RAISE(ABORT, 'INC03A_PROCEDENCIA_SIN_ACTIVACION'); END");

            return;
        }
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Motor no admitido.');
        }
        DB::unprepared(<<<'SQL'
CREATE FUNCTION inc03a_epoca_inactiva() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_EVIDENCIA_INMUTABLE';
    END IF;
    IF NEW.estado <> 'PREPARADA' OR NEW.activada_at IS NOT NULL OR NEW.suspendida_at IS NOT NULL
        OR NEW.motivo_cierre IS NOT NULL OR NEW.corte_max_id_eval_apl IS NOT NULL OR NEW.corte_max_id_preg IS NOT NULL THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_ACTIVACION_BLOQUEADA';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER inc03a_epoca_inactiva BEFORE INSERT OR UPDATE OR DELETE ON trazabilidad_epocas
FOR EACH ROW EXECUTE FUNCTION inc03a_epoca_inactiva();

CREATE FUNCTION inc03a_procedencia_bloqueada() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_PROCEDENCIA_SIN_ACTIVACION';
END $$;
CREATE TRIGGER inc03a_procedencia_bloqueada BEFORE INSERT OR UPDATE OR DELETE ON pregunta_procedencias
FOR EACH ROW EXECUTE FUNCTION inc03a_procedencia_bloqueada();

CREATE FUNCTION inc03a_padre_inactivo() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.estado_traza IS NOT NULL THEN
            RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_EVIDENCIA_INMUTABLE';
        END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.estado_traza IS NOT NULL THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_EVIDENCIA_INMUTABLE';
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.estado_traza IS NULL AND NEW.estado_traza IS NOT NULL THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_CONVERSION_LEGACY_PROHIBIDA';
    END IF;
    IF NEW.estado_traza IS NULL THEN
        IF NEW.cobertura_id IS NOT NULL OR NEW.protocolo_asignacion_version IS NOT NULL
            OR NEW.cantidad_asignada IS NOT NULL OR NEW.duracion_segundos_fijada IS NOT NULL
            OR NEW.inicio_fijado_at IS NOT NULL OR NEW.vence_at IS NOT NULL OR NEW.asignacion_fijada_at IS NOT NULL
            OR NEW.huella_asignacion IS NOT NULL OR NEW.id_insc_fijada IS NOT NULL OR NEW.id_mat_fijada IS NOT NULL
            OR NEW.id_prog_fijado IS NOT NULL OR NEW.id_grupo_fijado IS NOT NULL THEN
            RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_TRAZA_PARCIAL_LEGACY';
        END IF;
    ELSIF NEW.estado_traza <> 'PREPARANDO' OR NEW.asignacion_fijada_at IS NOT NULL THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_FIJADA_BLOQUEADA';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER inc03a_padre_inactivo BEFORE INSERT OR UPDATE OR DELETE ON evaluaciones_aplicadas
FOR EACH ROW EXECUTE FUNCTION inc03a_padre_inactivo();

CREATE FUNCTION inc03a_hija_inmutable() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE estado_padre text;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_EVIDENCIA_INMUTABLE';
    END IF;
    SELECT estado_traza INTO estado_padre FROM evaluaciones_aplicadas WHERE id_eval_apl=NEW.id_eval_apl FOR UPDATE;
    IF estado_padre IS DISTINCT FROM 'PREPARANDO' THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_HIJA_SIN_PREPARACION';
    END IF;
    IF jsonb_typeof(NEW.etiquetas_taxonomia_fijadas) IS DISTINCT FROM 'object' THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_TAXONOMIA_INVALIDA';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER inc03a_hija_inmutable BEFORE INSERT OR UPDATE OR DELETE ON evaluacion_preguntas_asignadas
FOR EACH ROW EXECUTE FUNCTION inc03a_hija_inmutable();

CREATE FUNCTION inc03a_contrato_diferido() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e evaluaciones_aplicadas%ROWTYPE; n bigint; minimo integer; maximo integer; suma numeric;
BEGIN
    SELECT * INTO e FROM evaluaciones_aplicadas WHERE id_eval_apl=NEW.id_eval_apl;
    IF NOT FOUND OR e.estado_traza IS NULL THEN RETURN NULL; END IF;
    SELECT count(*),min(orden_asignado),max(orden_asignado),sum(puntaje_maximo_asignado)
        INTO n,minimo,maximo,suma FROM evaluacion_preguntas_asignadas WHERE id_eval_apl=e.id_eval_apl;
    IF n < 1 OR e.cantidad_asignada IS DISTINCT FROM n OR minimo <> 1 OR maximo <> n
        OR suma IS DISTINCT FROM e.puntaje_maximo_eval_apl THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_COMPOSICION_INCOHERENTE';
    END IF;
    IF e.protocolo_asignacion_version IS DISTINCT FROM 'H01-B-v0.2.2' OR e.cobertura_id IS NULL
        OR e.duracion_segundos_fijada IS NULL OR e.duracion_segundos_fijada <= 0
        OR e.inicio_fijado_at IS NULL OR e.vence_at IS NULL
        OR e.vence_at <> e.inicio_fijado_at + e.duracion_segundos_fijada * interval '1 second'
        OR e.id_insc_fijada IS NULL OR e.id_mat_fijada IS NULL OR e.id_prog_fijado IS NULL THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_METADATOS_INCOHERENTES';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM inscripciones_academicas i JOIN matriculas_academicas m ON m.id_insc=i.id_insc
        WHERE i.id_insc=e.id_insc_fijada AND m.id_mat=e.id_mat_fijada AND i.id_post=e.id_post AND m.id_post=e.id_post
        AND i.id_prog=e.id_prog_fijado AND m.id_prog=e.id_prog_fijado
        AND i.id_grupo IS NOT DISTINCT FROM e.id_grupo_fijado AND m.id_grupo IS NOT DISTINCT FROM e.id_grupo_fijado)
        OR (e.id_sim IS NOT NULL AND NOT EXISTS (SELECT 1 FROM simulacros_programados s WHERE s.id_sim=e.id_sim
            AND s.id_prog=e.id_prog_fijado AND (s.id_grupo IS NULL OR s.id_grupo=e.id_grupo_fijado))) THEN
        RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_CONTEXTO_INCOHERENTE';
    END IF;
    -- No se habilita FIJADA ni se permite confirmar una preparación, aunque sea completa.
    RAISE EXCEPTION USING ERRCODE='23514', MESSAGE='INC03A_PREPARANDO_NO_CONFIRMABLE';
END $$;
CREATE CONSTRAINT TRIGGER inc03a_padre_completo AFTER INSERT OR UPDATE ON evaluaciones_aplicadas
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION inc03a_contrato_diferido();
CREATE CONSTRAINT TRIGGER inc03a_hijas_completas AFTER INSERT ON evaluacion_preguntas_asignadas
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION inc03a_contrato_diferido();
SQL);
    }

    public function down(): void
    {
        throw new LogicException('INC-03A: no desactivar barreras mediante rollback automático.');
    }
};
