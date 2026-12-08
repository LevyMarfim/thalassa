<?php

declare(strict_types=1);

namespace App\Backup;

use Doctrine\DBAL\Connection;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs pg_dump and psql against the application's own database.
 *
 * A full dump is a backup of every table and user, and a restore replaces the
 * public schema. Both commands therefore run as separate processes: the
 * application connection is closed before a restore so it does not hold locks
 * while psql drops the schema, and it reconnects on the next query.
 */
final readonly class DatabaseDump
{
    private const int PROCESS_TIMEOUT = 300;

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return string path to a temporary SQL file, owned by the caller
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
                '--format=plain',
                '--encoding=UTF8',
                '--no-owner',
                '--no-privileges',
                '--no-tablespaces',
                '--clean',
                '--if-exists',
                '--file', $path,
            ]);
        } catch (\Throwable $exception) {
            @unlink($path);

            throw $exception;
        }

        return $path;
    }

    /**
     * Replaces the public schema with the dump in one transaction, so a file
     * that psql rejects leaves the database as it was.
     */
    public function restore(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('The uploaded database dump cannot be read.');
        }

        // Release the application's locks before psql drops the schema. The
        // connection reconnects the next time Doctrine queries the database.
        $this->connection->close();

        $this->run('psql', [
            ...$this->connectionArguments(),
            '--no-password',
            '--single-transaction',
            '--set', 'ON_ERROR_STOP=on',
            '--command', 'DROP SCHEMA public CASCADE; CREATE SCHEMA public;',
            '--file', $path,
        ]);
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
