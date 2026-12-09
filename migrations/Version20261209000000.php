<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds the first-login password change flag and seeds the default administrator.
 *
 * The password hash is for "admin" with bcrypt cost 13. The account must set a
 * new password on its first login, and SettingsController also clears the flag
 * when the password is changed there.
 *
 * A database restored from a dump older than this migration runs this one
 * again, so the statements tolerate an "admin" row that already exists.
 */
final class Version20261209000000 extends AbstractMigration
{
    private const string DEFAULT_PASSWORD_HASH = '$2y$13$DTRHjJt5Kww1zj9lPSB1Fun.PSk.PEP52b9nY7dVscWfpp68m2wdG';

    public function getDescription(): string
    {
        return 'Add a password change requirement and create the default administrator.';
    }

    public function up(Schema $schema): void
    {
        // The default lets existing rows pass the NOT NULL constraint. It is
        // dropped afterwards so the column has no default in the schema.
        $this->addSql('ALTER TABLE app_user ADD must_change_password BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql('ALTER TABLE app_user ALTER COLUMN must_change_password DROP DEFAULT');

        $this->addSql(sprintf(<<<'SQL'
            INSERT INTO app_user (email, roles, password, created_at, username, must_change_password)
            SELECT 'admin@thalassa.local',
                   '["ROLE_ADMIN"]'::json,
                   '%s',
                   NOW(),
                   'admin',
                   TRUE
            WHERE NOT EXISTS (SELECT 1 FROM app_user WHERE username = 'admin')
        SQL, self::DEFAULT_PASSWORD_HASH));

        // An existing "admin" account keeps its password. It must have the
        // administrator role, and only the default password still forces a
        // change: a password the account already chose must not be reset.
        $this->addSql(sprintf(<<<'SQL'
            UPDATE app_user
               SET roles = CASE
                       WHEN roles::jsonb @> '["ROLE_ADMIN"]'::jsonb THEN roles
                       ELSE (roles::jsonb || '["ROLE_ADMIN"]'::jsonb)::json
                   END,
                   must_change_password = (must_change_password OR password = '%1$s')
             WHERE username = 'admin'
               AND (NOT (roles::jsonb @> '["ROLE_ADMIN"]'::jsonb)
                    OR password = '%1$s')
        SQL, self::DEFAULT_PASSWORD_HASH));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP must_change_password');
    }
}
