-- The official PostgreSQL image creates POSTGRES_USER as the bootstrap
-- superuser, and the application connects with that same role. PostgreSQL does
-- not allow the bootstrap role to lose SUPERUSER, and a session cannot rename
-- its own role. This script therefore creates a temporary superuser, switches
-- the session to it, and then splits the roles:
--
-- - the bootstrap role becomes <role>_admin. It keeps LOGIN for local access
--   from inside this container, but loses its password so it cannot
--   authenticate over the network;
-- - a new <role> is the application login. It has no SUPERUSER or CREATEROLE,
--   and it owns the database and the schema created by init-schema.sql.
--
-- CREATEDB stays because the test target creates the *_test database.
--
-- This file runs after init-schema.sql and must stay last. A fresh volume has
-- no tables yet, so migrations run later as the new role and create them. On an
-- existing volume init scripts do not run; migration Version20261208000000
-- makes the same change there.
DO $do$
DECLARE
    app_role text := current_user;
    admin_role text := current_user || '_admin';
    switch_role text := current_user || '_switch';
    suffix integer := 2;
    old_oid oid;
    app_password text;
    r record;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = app_role AND rolsuper) THEN
        RETURN;
    END IF;

    WHILE EXISTS (SELECT 1 FROM pg_roles WHERE rolname = admin_role) LOOP
        admin_role := app_role || '_admin_' || suffix;
        suffix := suffix + 1;
    END LOOP;

    WHILE EXISTS (SELECT 1 FROM pg_roles WHERE rolname = switch_role) LOOP
        switch_role := app_role || '_switch_' || suffix;
        suffix := suffix + 1;
    END LOOP;

    SELECT oid INTO old_oid FROM pg_roles WHERE rolname = app_role;
    SELECT rolpassword INTO app_password FROM pg_authid WHERE rolname = app_role;

    EXECUTE format('CREATE ROLE %I SUPERUSER NOLOGIN', switch_role);
    EXECUTE format('SET SESSION AUTHORIZATION %I', switch_role);

    EXECUTE format('ALTER ROLE %I RENAME TO %I', app_role, admin_role);
    EXECUTE format(
        'CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEROLE CREATEDB PASSWORD %L',
        app_role,
        app_password
    );

    EXECUTE format('ALTER DATABASE %I OWNER TO %I', current_database(), app_role);

    FOR r IN
        SELECT nspname
        FROM pg_namespace
        WHERE nspowner = old_oid
          AND nspname NOT LIKE 'pg\_%'
          AND nspname <> 'information_schema'
    LOOP
        EXECUTE format('ALTER SCHEMA %I OWNER TO %I', r.nspname, app_role);
    END LOOP;

    EXECUTE format('ALTER ROLE %I PASSWORD NULL', admin_role);

    EXECUTE 'RESET SESSION AUTHORIZATION';
    EXECUTE format('DROP ROLE %I', switch_role);
END
$do$;
