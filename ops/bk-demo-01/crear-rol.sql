\set ON_ERROR_STOP on
BEGIN;
DO $$ BEGIN
 IF current_database()<>'intelecta_beta04_trabajo' OR current_user<>'beta03_admin' OR inet_server_port()<>5433 OR host(inet_server_addr())<>'127.0.0.1' OR current_setting('data_directory')<>'D:/INTELECTA_BETA03/pgdata' OR current_setting('server_version_num')::int<>170002 THEN
  RAISE EXCEPTION 'STOP: destino administrativo incorrecto';
 END IF;
 IF EXISTS(SELECT 1 FROM pg_roles WHERE rolname='beta04_backup') THEN RAISE EXCEPTION 'STOP: rol existente; acreditar antes de reutilizar'; END IF;
 IF EXISTS(SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname !~ '^pg_' AND n.nspname<>'information_schema' AND c.relrowsecurity) THEN RAISE EXCEPTION 'STOP: RLS requiere revision focal'; END IF;
END $$;
CREATE ROLE beta04_backup LOGIN NOSUPERUSER NOCREATEROLE NOCREATEDB NOREPLICATION NOBYPASSRLS;
GRANT CONNECT ON DATABASE intelecta_beta04_trabajo TO beta04_backup;
DO $$ DECLARE s record; lo record; BEGIN
 FOR s IN SELECT nspname FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname<>'information_schema' LOOP
  EXECUTE format('GRANT USAGE ON SCHEMA %I TO beta04_backup',s.nspname);
  EXECUTE format('GRANT SELECT ON ALL TABLES IN SCHEMA %I TO beta04_backup',s.nspname);
  EXECUTE format('GRANT SELECT ON ALL SEQUENCES IN SCHEMA %I TO beta04_backup',s.nspname);
 END LOOP;
 FOR lo IN SELECT oid FROM pg_largeobject_metadata LOOP
  EXECUTE format('GRANT SELECT ON LARGE OBJECT %s TO beta04_backup',lo.oid);
 END LOOP;
END $$;
COMMIT;
SET password_encryption='scram-sha-256';
\echo PROME: elija una contraseña NUEVA y exclusiva para beta04_backup. No se ven caracteres. Introdúzcala dos veces y consérvela bajo su custodia.
\password beta04_backup
