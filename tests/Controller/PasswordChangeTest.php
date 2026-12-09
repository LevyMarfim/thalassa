<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class PasswordChangeTest extends WebTestCase
{
    public function testDefaultAdministratorExistsAndMustChangePassword(): void
    {
        $admin = $this->findUser('admin');
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        self::assertContains('ROLE_ADMIN', $admin->getRoles());
        self::assertTrue($admin->mustChangePassword());
        self::assertTrue($hasher->isPasswordValid($admin, 'admin'));
    }

    public function testAdministratorIsSentToThePasswordFormAfterLogin(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->filter('form')->form([
            '_username' => 'admin',
            '_password' => 'admin',
        ]));

        self::assertResponseRedirects('/');

        $client->request('GET', '/');

        self::assertResponseRedirects('/change-password');
    }

    public function testChangingTheTemporaryPasswordUnlocksTheApplication(): void
    {
        $client = static::createClient();
        $user = $this->createUser(requireChange: true);

        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->filter('form')->form([
            '_username' => $user->getUsername(),
            '_password' => 'password-123',
        ]));
        self::assertResponseRedirects('/');

        // The listener must send the freshly authenticated session to the form
        // before any other page renders.
        $client->request('GET', '/');
        self::assertResponseRedirects('/change-password');

        $crawler = $client->request('GET', '/change-password');
        self::assertResponseIsSuccessful();

        $client->submit($crawler->filter('form[name="change_password_form"]')->form([
            'change_password_form[currentPassword]' => 'password-123',
            'change_password_form[newPassword][first]' => 'brand-new-password-3',
            'change_password_form[newPassword][second]' => 'brand-new-password-3',
        ]));

        self::assertResponseRedirects('/');

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $fresh = $this->findUser($user->getUsername());
        self::assertFalse($fresh->mustChangePassword());
        self::assertTrue($hasher->isPasswordValid($fresh, 'brand-new-password-3'));
        self::assertFalse($hasher->isPasswordValid($fresh, 'password-123'));

        // The password and the credentials digest changed in the same session,
        // so the next page must still be authenticated.
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
    }

    public function testChangeFormRejectsAWrongCurrentPassword(): void
    {
        $client = static::createClient();
        $user = $this->createUser(requireChange: true);
        $client->loginUser($user);

        $crawler = $client->request('GET', '/change-password');
        $client->submit($crawler->filter('form[name="change_password_form"]')->form([
            'change_password_form[currentPassword]' => 'wrong-password-1',
            'change_password_form[newPassword][first]' => 'brand-new-password-4',
            'change_password_form[newPassword][second]' => 'brand-new-password-4',
        ]));

        self::assertResponseIsUnprocessable();

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $fresh = $this->findUser($user->getUsername());
        self::assertTrue($fresh->mustChangePassword());
        self::assertTrue($hasher->isPasswordValid($fresh, 'password-123'));
    }

    public function testUserWithoutThePasswordChangeRequirementIsNotRedirected(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser(requireChange: false));

        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
    }

    private function createUser(bool $requireChange): User
    {
        $container = static::getContainer();
        $username = sprintf('password-%s', uniqid());
        $user = new User();
        $user->setEmail(sprintf('%s@example.com', $username));
        $user->setUsername($username);
        $user->setPassword(
            $container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'password-123')
        );
        // The profiler checks ROLE_ADMIN before the forced change can run.
        $user->setRoles(['ROLE_ADMIN']);
        $user->setMustChangePassword($requireChange);

        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();

        return $user;
    }

    private function findUser(string $username): User
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $user = $entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}
