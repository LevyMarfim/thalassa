<?php

declare(strict_types=1);

namespace App\Backup;

use Doctrine\DBAL\Connection;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs pg_dump and pg_restore against the application's own database.
 *
 * Dumps use the custom archive format so a restore never feeds an uploaded
 * file to psql. psql interprets backslash meta-commands inside a script, and
 * \! would run a shell command on the container that restores the file.
 *
 * A restore replaces the application schema. The application connection is
 * closed first so it does not hold locks while the schema is dropped, and it
 * reconnects on the next query.
 */
final readonly class DatabaseDump
{
    private const int PROCESS_TIMEOUT = 300;

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return string path to a temporary dump, owned by the caller
     */
    public function dump(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'thalassa-database-');
        if (false === $path) {
            throw new \RuntimeException('Cannot create a temporary file for the database dump.');
        }

        try {
            $this->run('pg_dump', [
                ...$this->connectionArguments(),
                '--no-password',
                '--format=custom',
                '--encoding=UTF8',
                '--no-owner',
                '--no-privileges',
                '--no-tablespaces',
                '--file', $path,
            ]);
        } catch (\Throwable $exception) {
            @unlink($path);

            throw $exception;
        }

        return $path;
    }

    /**
     * Replaces the application schema with the archive in one transaction, so
     * a file that cannot be restored leaves the database as it was.
     */
    public function restore(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('The uploaded database dump cannot be read.');
        }

        $schema = $this->currentSchema();
        $sql = $this->archiveToSql($path);

        try {
            // Release the application's locks before PostgreSQL drops the
            // schema. The connection reconnects the next time Doctrine queries
            // the database.
            $this->connection->close();

            $quotedSchema = $this->quoteIdentifier($schema);
            $commands = [sprintf('DROP SCHEMA IF EXISTS %s CASCADE;', $quotedSchema)];

            // pg_dump omits the public schema because PostgreSQL creates it,
            // so put it back when the archive does not contain it.
            if (!str_contains($sql, sprintf('CREATE SCHEMA %s;', $schema))
                && !str_contains($sql, sprintf('CREATE SCHEMA %s;', $quotedSchema))
            ) {
                $commands[] = sprintf('CREATE SCHEMA %s;', $quotedSchema);
            }

            $arguments = [
                ...$this->connectionArguments(),
                '--no-password',
                '--single-transaction',
                '--set', 'ON_ERROR_STOP=on',
            ];
            foreach ($commands as $command) {
                $arguments[] = '--command';
                $arguments[] = $command;
            }
            $arguments[] = '--file';
            $arguments[] = $sql;

            $this->run('psql', $arguments);
        } finally {
            @unlink($sql);
        }
    }

    /**
     * Turns the archive into plain SQL with pg_restore, which does not execute
     * psql meta-commands. The result is scanned as a second guard before psql
     * reads it, because an archive can carry arbitrary text.
     */
    private function archiveToSql(string $archive): string
    {
        $path = tempnam(sys_get_temp_dir(), 'thalassa-restore-');
        if (false === $path) {
            throw new \RuntimeException('Cannot create a temporary file for the database restore.');
        }

        try {
            $this->run('pg_restore', [
                '--clean',
                '--if-exists',
                '--no-owner',
                '--no-privileges',
                '--file', $path,
                $archive,
            ]);

            $sql = file_get_contents($path);
            if (false === $sql) {
                throw new \RuntimeException('The database restore file cannot be read.');
            }

            // COPY data escapes a leading backslash as "\\", so a line that
            // starts with a single backslash is a psql meta-command. Allow the
            // commands pg_restore itself emits and reject anything else.
            if (preg_match('/^\\\\(?!\\\\|restrict\b|unrestrict\b|\.$)/m', $sql) === 1) {
                throw new \RuntimeException('The database dump contains a psql meta-command.');
            }
        } catch (\Throwable $exception) {
            @unlink($path);

            throw $exception;
        }

        return $path;
    }

    private function currentSchema(): string
    {
        $schema = $this->connection->fetchOne('SELECT current_schema()');
        if (!\is_string($schema) || '' === $schema) {
            throw new \RuntimeException('The database connection has no current schema.');
        }

        if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $schema)) {
            throw new \RuntimeException('The database current schema has an unsupported name.');
        }

        return $schema;
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    /**
     * @return list<string>
     */
    private function connectionArguments(): array
    {
        return [
            '--host', $this->parameter('host'),
            '--port', $this->parameter('port'),
            '--username', $this->parameter('user'),
            '--dbname', $this->parameter('dbname'),
        ];
    }

    private function parameter(string $key): string
    {
        $value = $this->connection->getParams()[$key] ?? null;
        if (!\is_string($value) && !\is_int($value)) {
            throw new \RuntimeException(sprintf('The database connection has no "%s" parameter.', $key));
        }

        return (string) $value;
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        $environment = ['PGCONNECT_TIMEOUT' => '10'];

        $password = $this->connection->getParams()['password'] ?? null;
        if (\is_string($password) && '' !== $password) {
            $environment['PGPASSWORD'] = $password;
        }

        $sslMode = $this->connection->getParams()['sslmode'] ?? null;
        if (\is_string($sslMode) && '' !== $sslMode) {
            $environment['PGSSLMODE'] = $sslMode;
        }

        return $environment;
    }

    /**
     * @param list<string> $arguments
     */
    private function run(string $binary, array $arguments): void
    {
        $executable = (new ExecutableFinder())->find($binary);
        if (null === $executable) {
            throw new \RuntimeException(sprintf('The "%s" command is not installed.', $binary));
        }

        $process = new Process([$executable, ...$arguments], null, $this->environment());
        $process->setTimeout(self::PROCESS_TIMEOUT);
        $process->run();

        if (!$process->isSuccessful()) {
            $error = trim($process->getErrorOutput()) ?: trim($process->getOutput());

            throw new \RuntimeException(sprintf(
                'The "%s" command failed: %s',
                $binary,
                '' === $error ? 'no error output' : $error,
            ));
        }
    }
}
