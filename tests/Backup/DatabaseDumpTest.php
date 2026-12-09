<?php

declare(strict_types=1);

namespace App\Tests\Backup;

use App\Backup\DatabaseDump;
use App\Entity\Account;
use App\Entity\User;
use App\Enum\CurrencyEnum;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Process\Process;

final class DatabaseDumpTest extends WebTestCase
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function testAdminDownloadsAFullDatabaseDump(): void
    {
        $client = static::createClient();
        $this->createUser($client, ['ROLE_ADMIN']);

        $client->request('GET', '/settings/data/database/export');

        self::assertResponseIsSuccessful();
        self::assertInstanceOf(BinaryFileResponse::class, $client->getResponse());
        self::assertSame(
            'application/octet-stream',
            $client->getResponse()->headers->get('Content-Type'),
        );
        self::assertStringContainsString(
            'no-store',
            (string) $client->getResponse()->headers->get('Cache-Control'),
        );
        self::assertSame('no-cache', $client->getResponse()->headers->get('Pragma'));
        self::assertStringContainsString(
            'attachment',
            (string) $client->getResponse()->headers->get('Content-Disposition'),
        );
        self::assertStringContainsString(
            'thalassa-database-',
            (string) $client->getResponse()->headers->get('Content-Disposition'),
        );
        self::assertStringContainsString(
            '.dump',
            (string) $client->getResponse()->headers->get('Content-Disposition'),
        );
    }

    public function testDumpContainsEveryTableAndUser(): void
    {
        static::createClient();
        $admin = $this->createUser(null, ['ROLE_ADMIN']);
        $other = $this->createUser();

        $dump = $this->dump();
        $contents = file_get_contents($dump);
        \assert(\is_string($contents));
        self::assertStringStartsWith('PGDMP', $contents);

        $sql = $this->sqlFromArchive($dump);

        self::assertStringContainsString('CREATE TABLE public.app_user', $sql);
        self::assertStringContainsString('CREATE TABLE public.app_account', $sql);
        self::assertStringContainsString('CREATE TABLE public.app_transaction', $sql);
        self::assertStringContainsString('COPY public.app_user', $sql);
        self::assertStringContainsString((string) $admin->getUsername(), $sql);
        self::assertStringContainsString((string) $other->getUsername(), $sql);
    }

    public function testRestoreReplacesTheWholeDatabase(): void
    {
        $client = static::createClient();
        $admin = $this->createUser($client, ['ROLE_ADMIN']);
        $this->createAccount($admin, 'Keep me');

        $dump = $this->dump();

        // These rows and this table appear after the dump and must be gone
        // after the restore.
        $this->createAccount($admin, 'Remove me');
        $extraUser = $this->createUser();
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('CREATE TABLE database_dump_restore_probe (id int)');

        $this->uploadDump($client, $this->read($dump));

        self::assertResponseRedirects('/settings/data');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert--success', 'Database restored.');

        self::assertNull($connection->fetchOne("SELECT to_regclass('public.database_dump_restore_probe')"));

        $entityManager = $this->entityManager();
        $entityManager->clear();

        self::assertNull($entityManager->getRepository(User::class)->find($extraUser->getId()));
        $restoredAdmin = $entityManager->getRepository(User::class)->find($admin->getId());
        self::assertInstanceOf(User::class, $restoredAdmin);
        self::assertSame($admin->getUsername(), $restoredAdmin->getUsername());

        $accounts = $entityManager->getRepository(Account::class)->findBy(['user' => $restoredAdmin]);
        self::assertSame(['Keep me'], array_map(
            static fn (Account $account): string => (string) $account->getName(),
            $accounts,
        ));
    }

    public function testInvalidArchiveIsRejectedAndLeavesTheDatabaseUntouched(): void
    {
        $client = static::createClient();
        $admin = $this->createUser($client, ['ROLE_ADMIN']);
        $this->createAccount($admin, 'Keep me');

        // Random bytes are reported as application/octet-stream, so the upload
        // passes the form and pg_restore is the component that rejects it.
        $this->uploadDump($client, random_bytes(64));

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains(
            'form[name="database_dump_import_form"]',
            'The database dump could not be restored. Check the application log for details.',
        );

        $entityManager = $this->entityManager();
        $entityManager->clear();
        $restoredAdmin = $entityManager->getRepository(User::class)->find($admin->getId());
        self::assertInstanceOf(User::class, $restoredAdmin);
        self::assertCount(1, $entityManager->getRepository(Account::class)->findBy([
            'user' => $restoredAdmin,
        ]));
    }

    public function testRestoreRequiresTheCurrentPassword(): void
    {
        $client = static::createClient();
        $admin = $this->createUser($client, ['ROLE_ADMIN']);
        $this->createAccount($admin, 'Keep me');
        $dump = $this->read($this->dump());

        $this->uploadDump($client, $dump, currentPassword: 'wrong-password');

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains(
            'form[name="database_dump_import_form"]',
            'The current password is incorrect.',
        );

        $entityManager = $this->entityManager();
        $entityManager->clear();
        $restoredAdmin = $entityManager->getRepository(User::class)->find($admin->getId());
        self::assertInstanceOf(User::class, $restoredAdmin);
        self::assertCount(1, $entityManager->getRepository(Account::class)->findBy([
            'user' => $restoredAdmin,
        ]));
    }

    public function testRestoreDoesNotRunPsqlMetaCommandsFromAPlainSqlFile(): void
    {
        $client = static::createClient();
        $this->createUser($client, ['ROLE_ADMIN']);

        $marker = tempnam(sys_get_temp_dir(), 'thalassa-meta-command-');
        \assert(\is_string($marker));
        unlink($marker);
        $this->temporaryFiles[] = $marker;

        // psql turns a line starting with a backslash into a meta-command and
        // \! runs a shell command. The uploaded file is an archive now, so
        // pg_restore rejects this text before anything executes it.
        $sql = sprintf("\\! touch %s\n", escapeshellarg($marker));
        $this->uploadDump($client, $sql);

        self::assertResponseIsUnprocessable();
        self::assertFileDoesNotExist($marker);
    }

    public function testRestoreRequiresTheConfirmationCheckbox(): void
    {
        $client = static::createClient();
        $admin = $this->createUser($client, ['ROLE_ADMIN']);
        $this->createAccount($admin, 'Keep me');

        $this->uploadDump($client, '-- a valid-looking dump', confirm: false);

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains(
            'form[name="database_dump_import_form"]',
            'Confirm that the restore replaces the entire database.',
        );
    }

    public function testNonAdminCannotSeeOrUseTheDatabaseDump(): void
    {
        $client = static::createClient();
        $this->createUser($client);

        $crawler = $client->request('GET', '/settings/data');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="/settings/data/database/export"]'));
        self::assertCount(0, $crawler->filter('form[name="database_dump_import_form"]'));

        $client->request('GET', '/settings/data/database/export');
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', '/settings/data/database/restore');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnonymousIsRedirectedToLogin(): void
    {
        $client = static::createClient();

        $client->request('GET', '/settings/data/database/export');
        self::assertResponseRedirects('/login');

        $client->request('POST', '/settings/data/database/restore');
        self::assertResponseRedirects('/login');
    }

    public function testAdminSeesTheDatabaseDumpSection(): void
    {
        $client = static::createClient();
        $this->createUser($client, ['ROLE_ADMIN']);

        $crawler = $client->request('GET', '/settings/data');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href="/settings/data/database/export"]'));
        self::assertCount(1, $crawler->filter('form[name="database_dump_import_form"]'));

        $client->request('GET', '/settings/data/database/restore');
        self::assertResponseStatusCodeSame(405);
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(?KernelBrowser $client = null, array $roles = []): User
    {
        $container = static::getContainer();
        $username = sprintf('database-%s', uniqid());

        $user = new User();
        $user->setEmail(sprintf('%s@example.com', $username));
        $user->setUsername($username);
        $user->setPassword(
            $container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'password-123'),
        );
        $user->setRoles($roles);

        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();

        $client?->loginUser($user);

        return $user;
    }

    private function createAccount(User $user, string $name): Account
    {
        $entityManager = $this->entityManager();
        $owner = $entityManager->find(User::class, $user->getId());
        \assert($owner instanceof User);

        $account = new Account();
        $account->setUser($owner);
        $account->setName($name);
        $account->setCurrency(CurrencyEnum::BRL);
        $account->setActive(true);
        $account->setColor('#10b981');
        $entityManager->persist($account);
        $entityManager->flush();
        $entityManager->clear();

        return $account;
    }

    private function dump(): string
    {
        $path = static::getContainer()->get(DatabaseDump::class)->dump();
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function read(string $path): string
    {
        $contents = file_get_contents($path);
        \assert(\is_string($contents));

        return $contents;
    }

    private function sqlFromArchive(string $archive): string
    {
        $sqlPath = tempnam(sys_get_temp_dir(), 'database-dump-sql-');
        \assert(\is_string($sqlPath));
        $this->temporaryFiles[] = $sqlPath;

        $process = new Process(['pg_restore', '--file', $sqlPath, $archive]);
        $process->mustRun();

        return $this->read($sqlPath);
    }

    private function uploadDump(
        KernelBrowser $client,
        string $contents,
        bool $confirm = true,
        string $currentPassword = 'password-123',
    ): void {
        $crawler = $client->request('GET', '/settings/data');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="database_dump_import_form[_token]"]')->attr('value');
        $file = $this->file($contents);

        $parameters = [
            'database_dump_import_form' => [
                '_token' => $token,
                'currentPassword' => $currentPassword,
            ],
        ];
        if ($confirm) {
            $parameters['database_dump_import_form']['confirm'] = '1';
        }

        $client->request('POST', '/settings/data/database/restore', $parameters, [
            'database_dump_import_form' => ['file' => $file],
        ]);
    }

    private function file(string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'database-dump-');
        \assert(\is_string($path));
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, 'dump.dump', 'application/octet-stream', null, true);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
