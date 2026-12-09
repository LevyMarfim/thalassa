<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stops the application from connecting as a PostgreSQL superuser.
 *
 * PostgreSQL does not let a cluster remove the SUPERUSER attribute from the
 * bootstrap role (the role named by POSTGRES_USER when the volume was created),
 * and it does not let a session rename its own role. The migration therefore
 * creates a temporary superuser, switches the session to it, and then:
 *
 * - renames the previous superuser role to <role>_admin. It keeps LOGIN so it
 *   can still be used from inside the database container, and loses its
 *   password so it cannot authenticate over the network;
 * - creates a new <role> without SUPERUSER or CREATEROLE that owns the
 *   databases, schemas and user objects. CREATEDB stays because the test
 *   target creates the *_test database.
 *
 * Fresh clusters get the same split from
 * docker/docker-entrypoint-initdb.d/zzz-application-role.sql, because init
 * scripts do not run on an existing volume. This migration is one-way:
 * restoring the superuser attributes automatically would undo the fix.
 *
 * A restored dump cannot use pg_read_file, COPY ... FROM PROGRAM or ALTER ROLE
 * to run commands in the database container. REASSIGN OWNED cannot be used
 * because the bootstrap role also owns system catalogs, so the migration
 * transfers the user schemas and their objects explicitly. It opens a
 * connection to every database owned by the old role, so it is deliberately
 * not wrapped in a transaction.
 */
final class Version20261208000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move the application login to a role without the PostgreSQL superuser attribute.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // The statements depend on query results and on new connections, so
        // they run through the connection instead of addSql(). Doctrine
        // reports "no SQL statements" for migrations that do this.
        $connection = $this->connection;
        $role = (string) $connection->fetchOne('SELECT current_user');

        if (!$this->hasAttribute($connection, 'rolsuper')) {
            if ($this->hasAttribute($connection, 'rolcreaterole')) {
                $connection->executeStatement(sprintf(
                    'ALTER ROLE %s NOCREATEROLE',
                    $connection->quoteSingleIdentifier($role),
                ));
            }

            return;
        }

        $password = $connection->fetchOne('SELECT rolpassword FROM pg_authid WHERE rolname = current_user');
        $databases = $connection->fetchFirstColumn(
            <<<'SQL'
                SELECT datname
                FROM pg_database
                WHERE datdba = (SELECT oid FROM pg_roles WHERE rolname = current_user)
                  AND datname NOT IN ('template0', 'template1')
                ORDER BY datname
                SQL,
        );

        $admin = $this->availableName($connection, $role.'_admin');
        $switch = $this->availableName($connection, $role.'_switch');
        $quotedRole = $connection->quoteSingleIdentifier($role);
        $quotedAdmin = $connection->quoteSingleIdentifier($admin);
        $quotedSwitch = $connection->quoteSingleIdentifier($switch);
        $transfer = $this->transferOwnershipSql(
            $connection->quote($admin),
            $connection->quote($role),
        );

        // A session cannot rename the role that owns it.
        $connection->executeStatement(sprintf('CREATE ROLE %s SUPERUSER NOLOGIN', $quotedSwitch));

        try {
            $connection->executeStatement(sprintf('SET SESSION AUTHORIZATION %s', $quotedSwitch));

            $connection->executeStatement(sprintf('ALTER ROLE %s RENAME TO %s', $quotedRole, $quotedAdmin));
            $connection->executeStatement(sprintf(
                'CREATE ROLE %s LOGIN NOSUPERUSER NOCREATEROLE CREATEDB PASSWORD %s',
                $quotedRole,
                \is_string($password) ? $connection->quote($password) : 'NULL',
            ));

            $params = $connection->getParams();
            unset($params['url']);
            $params['user'] = $admin;

            foreach ($databases as $database) {
                // The public schema belongs to pg_database_owner, which is the
                // database owner. Change the owner first so the new role has
                // CREATE there when the objects below change hands.
                $connection->executeStatement(sprintf(
                    'ALTER DATABASE %s OWNER TO %s',
                    $connection->quoteSingleIdentifier($database),
                    $quotedRole,
                ));

                $params['dbname'] = $database;

                $adminConnection = DriverManager::getConnection($params);
                try {
                    $adminConnection->executeStatement($transfer);
                } finally {
                    $adminConnection->close();
                }
            }

            // The administrative role stays usable from inside the database
            // container, where local connections are trusted, but no longer
            // from the network.
            $connection->executeStatement(sprintf('ALTER ROLE %s PASSWORD NULL', $quotedAdmin));
        } finally {
            $connection->executeStatement('RESET SESSION AUTHORIZATION');
            $connection->executeStatement(sprintf('DROP ROLE %s', $quotedSwitch));
        }
    }

    public function down(Schema $schema): void
    {
        // Restoring cluster privileges automatically would undo the security
        // fix and cannot be inferred safely, so this migration is one-way.
    }

    private function hasAttribute(Connection $connection, string $attribute): bool
    {
        return 1 === (int) $connection->fetchOne(sprintf(
            'SELECT count(*) FROM pg_roles WHERE rolname = current_user AND %s',
            $attribute,
        ));
    }

    private function availableName(Connection $connection, string $name): string
    {
        $candidate = $name;
        $suffix = 2;

        while (1 === (int) $connection->fetchOne(
            'SELECT count(*) FROM pg_roles WHERE rolname = ?',
            [$candidate],
        )) {
            $candidate = $name.'_'.$suffix;
            ++$suffix;
        }

        return $candidate;
    }

    /**
     * Transfers the user schemas and the objects inside them. System catalogs
     * also belong to the bootstrap role, and REASSIGN OWNED refuses to move
     * them, so this walks the catalogs instead. Table row types, indexes and
     * linked sequences follow their table and are skipped here.
     */
    private function transferOwnershipSql(string $oldRole, string $newRole): string
    {
        $sql = <<<'SQL'
            DO $do$
            DECLARE
                old_role name := {{old_role}};
                new_role name := {{new_role}};
                old_oid oid;
                r record;
            BEGIN
                SELECT oid INTO old_oid FROM pg_roles WHERE rolname = old_role;

                FOR r IN
                    SELECT nspname
                    FROM pg_namespace
                    WHERE nspowner = old_oid
                      AND nspname NOT LIKE 'pg\_%'
                      AND nspname <> 'information_schema'
                LOOP
                    EXECUTE format('ALTER SCHEMA %I OWNER TO %I', r.nspname, new_role);
                END LOOP;

                FOR r IN
                    SELECT c.relkind, n.nspname, c.relname
                    FROM pg_class c
                    JOIN pg_namespace n ON n.oid = c.relnamespace
                    WHERE c.relowner = old_oid
                      AND n.nspname NOT LIKE 'pg\_%'
                      AND n.nspname <> 'information_schema'
                      AND c.relkind IN ('r', 'p', 'S', 'v', 'm', 'f')
                      AND NOT (c.relkind = 'S' AND EXISTS (
                          SELECT 1
                          FROM pg_depend d
                          WHERE d.classid = 'pg_class'::regclass
                            AND d.objid = c.oid
                            AND d.deptype IN ('a', 'i')
                      ))
                LOOP
                    EXECUTE format(
                        CASE r.relkind
                            WHEN 'S' THEN 'ALTER SEQUENCE %I.%I OWNER TO %I'
                            WHEN 'v' THEN 'ALTER VIEW %I.%I OWNER TO %I'
                            WHEN 'm' THEN 'ALTER MATERIALIZED VIEW %I.%I OWNER TO %I'
                            WHEN 'f' THEN 'ALTER FOREIGN TABLE %I.%I OWNER TO %I'
                            ELSE 'ALTER TABLE %I.%I OWNER TO %I'
                        END,
                        r.nspname, r.relname, new_role
                    );
                END LOOP;

                FOR r IN
                    SELECT n.nspname, t.typname, t.typtype
                    FROM pg_type t
                    JOIN pg_namespace n ON n.oid = t.typnamespace
                    LEFT JOIN pg_class c ON c.oid = t.typrelid
                    WHERE t.typowner = old_oid
                      AND n.nspname NOT LIKE 'pg\_%'
                      AND n.nspname <> 'information_schema'
                      AND (t.typtype IN ('d', 'e') OR (t.typtype = 'c' AND c.relkind = 'c'))
                LOOP
                    EXECUTE format(
                        CASE r.typtype
                            WHEN 'd' THEN 'ALTER DOMAIN %I.%I OWNER TO %I'
                            ELSE 'ALTER TYPE %I.%I OWNER TO %I'
                        END,
                        r.nspname, r.typname, new_role
                    );
                END LOOP;

                FOR r IN
                    SELECT n.nspname, p.proname, pg_get_function_identity_arguments(p.oid) AS arguments, p.prokind
                    FROM pg_proc p
                    JOIN pg_namespace n ON n.oid = p.pronamespace
                    WHERE p.proowner = old_oid
                      AND n.nspname NOT LIKE 'pg\_%'
                      AND n.nspname <> 'information_schema'
                LOOP
                    EXECUTE format(
                        'ALTER %s %I.%I(%s) OWNER TO %I',
                        CASE r.prokind
                            WHEN 'p' THEN 'PROCEDURE'
                            WHEN 'a' THEN 'AGGREGATE'
                            ELSE 'FUNCTION'
                        END,
                        r.nspname, r.proname, r.arguments, new_role
                    );
                END LOOP;
            END
            $do$;
            SQL;

        return str_replace(
            ['{{old_role}}', '{{new_role}}'],
            [$oldRole, $newRole],
            $sql,
        );
    }
}
