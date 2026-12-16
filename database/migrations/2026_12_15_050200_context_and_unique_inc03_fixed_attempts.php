<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('evaluaciones_aplicadas')->whereNotNull('estado_traza')->exists()) {
            throw new RuntimeException('La transición requiere base INC03A sin trazas activadas.');
        }
        Schema::table('evaluaciones_aplicadas', function (Blueprint $t) {
            $t->bigInteger('id_sim_fijado')->nullable();
            foreach (['id_sim_fijado' => ['simulacros_programados', 'id_sim'], 'id_insc_fijada' => ['inscripciones_academicas', 'id_insc'],
                'id_mat_fijada' => ['matriculas_academicas', 'id_mat'], 'id_prog_fijado' => ['programas_academicos', 'id_prog'],
                'id_grupo_fijado' => ['grupos_academicos', 'id_grupo']] as $column => [$table, $pk]) {
                $t->foreign($column, 'inc03_'.$column.'_fk')->references($pk)->on($table)->restrictOnDelete()->restrictOnUpdate();
            }
        });
        DB::statement("CREATE UNIQUE INDEX inc03_un_abierto_contextual ON evaluaciones_aplicadas
            (id_post,id_insc_fijada,id_plantilla,COALESCE(id_sim_fijado,0))
            WHERE estado_traza='FIJADA' AND estado_eval_apl='en_progreso'");
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
-- Referencias compuestas nuevas: los checks MVCC por sí solos no protegen
-- contra una actualización referenciada desde un snapshot RR anterior.
ALTER TABLE inscripciones_academicas ADD COLUMN inc03_grupo_clave BIGINT GENERATED ALWAYS AS (COALESCE(id_grupo,0)) STORED;
ALTER TABLE matriculas_academicas ADD COLUMN inc03_grupo_clave BIGINT GENERATED ALWAYS AS (COALESCE(id_grupo,0)) STORED;
ALTER TABLE evaluaciones_aplicadas ADD COLUMN inc03_grupo_clave BIGINT GENERATED ALWAYS AS
 (CASE WHEN estado_traza IS NULL THEN NULL ELSE COALESCE(id_grupo_fijado,0) END) STORED;
ALTER TABLE inscripciones_academicas ADD CONSTRAINT inc03_insc_tupla UNIQUE (id_insc,id_post,id_prog,inc03_grupo_clave);
ALTER TABLE matriculas_academicas ADD CONSTRAINT inc03_mat_tupla UNIQUE (id_mat,id_insc,id_post,id_prog,inc03_grupo_clave);
ALTER TABLE grupos_academicos ADD CONSTRAINT inc03_grupo_programa UNIQUE (id_grupo,id_prog);
ALTER TABLE evaluaciones_aplicadas ADD CONSTRAINT inc03_insc_contexto_fk
 FOREIGN KEY(id_insc_fijada,id_post,id_prog_fijado,inc03_grupo_clave)
 REFERENCES inscripciones_academicas(id_insc,id_post,id_prog,inc03_grupo_clave) ON UPDATE RESTRICT ON DELETE RESTRICT;
ALTER TABLE evaluaciones_aplicadas ADD CONSTRAINT inc03_mat_contexto_fk
 FOREIGN KEY(id_mat_fijada,id_insc_fijada,id_post,id_prog_fijado,inc03_grupo_clave)
 REFERENCES matriculas_academicas(id_mat,id_insc,id_post,id_prog,inc03_grupo_clave) ON UPDATE RESTRICT ON DELETE RESTRICT;
ALTER TABLE evaluaciones_aplicadas ADD CONSTRAINT inc03_grupo_contexto_fk
 FOREIGN KEY(id_grupo_fijado,id_prog_fijado) REFERENCES grupos_academicos(id_grupo,id_prog) ON UPDATE RESTRICT ON DELETE RESTRICT;
CREATE FUNCTION inc03_contexto_referenciado() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE usado boolean;
BEGIN
 IF TG_TABLE_NAME='simulacros_programados' THEN
  usado:=EXISTS(SELECT 1 FROM evaluaciones_aplicadas WHERE id_sim_fijado=OLD.id_sim);
  IF TG_OP='UPDATE' AND (to_jsonb(NEW)-ARRAY['titulo_sim','modalidad_sim','observacion_sim','updated_at']) IS NOT DISTINCT FROM
    (to_jsonb(OLD)-ARRAY['titulo_sim','modalidad_sim','observacion_sim','updated_at']) THEN RETURN NEW; END IF;
 ELSIF TG_TABLE_NAME='inscripciones_academicas' THEN
  usado:=EXISTS(SELECT 1 FROM evaluaciones_aplicadas WHERE id_insc_fijada=OLD.id_insc);
  IF TG_OP='UPDATE' AND ROW(NEW.id_post,NEW.id_prog,NEW.id_grupo) IS NOT DISTINCT FROM ROW(OLD.id_post,OLD.id_prog,OLD.id_grupo) THEN RETURN NEW; END IF;
 ELSIF TG_TABLE_NAME='matriculas_academicas' THEN
  usado:=EXISTS(SELECT 1 FROM evaluaciones_aplicadas WHERE id_mat_fijada=OLD.id_mat);
  IF TG_OP='UPDATE' AND ROW(NEW.id_insc,NEW.id_post,NEW.id_prog,NEW.id_grupo) IS NOT DISTINCT FROM ROW(OLD.id_insc,OLD.id_post,OLD.id_prog,OLD.id_grupo) THEN RETURN NEW; END IF;
 ELSE usado:=false;
 END IF;
 IF usado THEN RAISE EXCEPTION USING ERRCODE='23514',MESSAGE='DB07_CONTEXTO_FIJADO'; END IF;
 IF TG_OP='DELETE' THEN RETURN OLD; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER inc03_sim_contexto BEFORE UPDATE OR DELETE ON simulacros_programados FOR EACH ROW EXECUTE FUNCTION inc03_contexto_referenciado();
CREATE TRIGGER inc03_insc_contexto BEFORE UPDATE OR DELETE ON inscripciones_academicas FOR EACH ROW EXECUTE FUNCTION inc03_contexto_referenciado();
CREATE TRIGGER inc03_mat_contexto BEFORE UPDATE OR DELETE ON matriculas_academicas FOR EACH ROW EXECUTE FUNCTION inc03_contexto_referenciado();
SQL);
    }

    public function down(): void
    {
        throw new LogicException('DB06/07: conservar contexto y unicidad; sin down destructivo.');
    }
};
