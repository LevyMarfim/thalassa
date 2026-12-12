<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class SecurityControllerTest extends WebTestCase
{
    public function testLoginPageIsPublic(): void
    {
        $crawler = static::createClient()->request('GET', '/login');

        self::assertResponseIsSuccessful();
        // The Stimulus csrf-protection controller must bind to the token input,
        // otherwise the raw "csrf-token" placeholder is submitted and rejected.
        self::assertCount(1, $crawler->filter('form input[name="_csrf_token"][data-controller="csrf-protection"]'));
    }

    public function testGetLogoutDoesNotEndTheSession(): void
    {
        $client = static::createClient();
        $user = $this->createUser(
            sprintf('prefetch-%s@example.com', uniqid()),
            sprintf('prefetch-%s', uniqid()),
            'very-long-test-password-2',
        );
        $client->loginUser($user);

        // Turbo prefetches links on hover, so a GET to the logout path must not
        // end the session. The route only accepts the form POST.
        $client->request('GET', '/logout');

        self::assertResponseStatusCodeSame(405);
        self::assertNotNull(
            static::getContainer()->get(TokenStorageInterface::class)->getToken()
        );
    }

    public function testLoginAndLogoutCycle(): void
    {
        $email = sprintf('login-%s@example.com', uniqid());
        $username = sprintf('login-%s', uniqid());
        $plainPassword = 'very-long-test-password-2';

        $client = static::createClient();
        $this->createUser($email, $username, $plainPassword);

        $crawler = $client->request('GET', '/login');
        $form = $crawler->filter('form')->form([
            '_username' => $username,
            '_password' => $plainPassword,
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/');
        self::assertNotNull(
            static::getContainer()->get(TokenStorageInterface::class)->getToken()
        );

        $user = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)
            ->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);
        self::assertNotNull($user->getLastAccessAt());
        self::assertTrue($user->isActive());

        $crawler = $client->followRedirect();
        $logoutForm = $crawler->filter('form.shell-user__logout-form')->form();
        $client->submit($logoutForm);

        self::assertResponseRedirects();
        self::assertNull(
            static::getContainer()->get(TokenStorageInterface::class)->getToken()
        );
    }

    public function testLoginRejectsBadCredentials(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/login');
        $form = $crawler->filter('form')->form([
            '_username' => 'unknown-user',
            '_password' => 'wrong-password-123',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/login');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertNull(
            static::getContainer()->get(TokenStorageInterface::class)->getToken()
        );
    }

    public function testInactiveUserCannotLogIn(): void
    {
        $email = sprintf('inactive-%s@example.com', uniqid());
        $username = sprintf('inactive-%s', uniqid());
        $plainPassword = 'very-long-test-password-2';

        $client = static::createClient();
        $user = $this->createUser($email, $username, $plainPassword);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $managed = $entityManager->find(User::class, $user->getId());
        \assert($managed instanceof User);
        $managed->setInactivatedAt(new \DateTimeImmutable());
        $entityManager->flush();
        $entityManager->clear();

        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->filter('form')->form([
            '_username' => $username,
            '_password' => $plainPassword,
        ]));

        self::assertResponseRedirects('/login');
        $client->followRedirect();
        self::assertSelectorTextContains('.alert--error', 'This account is inactive.');
        self::assertNull(
            static::getContainer()->get(TokenStorageInterface::class)->getToken()
        );
    }

    public function testDeactivatingAUserEndsTheOpenSession(): void
    {
        $email = sprintf('deactivated-%s@example.com', uniqid());
        $username = sprintf('deactivated-%s', uniqid());
        $plainPassword = 'very-long-test-password-2';

        $client = static::createClient();
        $user = $this->createUser($email, $username, $plainPassword);

        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->filter('form')->form([
            '_username' => $username,
            '_password' => $plainPassword,
        ]));
        self::assertResponseRedirects('/');
        $client->followRedirect();

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $managed = $entityManager->find(User::class, $user->getId());
        \assert($managed instanceof User);
        $managed->setInactivatedAt(new \DateTimeImmutable());
        $entityManager->flush();
        $entityManager->clear();

        $client->request('GET', '/');

        self::assertResponseRedirects('/login');
        self::assertNull(
            static::getContainer()->get(TokenStorageInterface::class)->getToken()
        );
    }

    public function testChangingTheEmailEndsOtherSessions(): void
    {
        $email = sprintf('stale-%s@example.com', uniqid());
        $username = sprintf('stale-%s', uniqid());
        $plainPassword = 'very-long-test-password-2';

        $client = static::createClient();
        $user = $this->createUser($email, $username, $plainPassword);

        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->filter('form')->form([
            '_username' => $username,
            '_password' => $plainPassword,
        ]));
        self::assertResponseRedirects('/');
        $client->followRedirect();

        // Simulate a change made in another browser: only the database row
        // changes, so this session still holds the previous digest. The
        // password and username are handled by Symfony's own refresh check,
        // which does not compare the email address.
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $managed = $entityManager->find(User::class, $user->getId());
        \assert($managed instanceof User);
        $managed->setEmail(sprintf('changed-%s@example.com', uniqid()));
        $entityManager->flush();
        $entityManager->clear();

        $client->request('GET', '/');

        self::assertResponseRedirects('/login');
        self::assertNull(
            static::getContainer()->get(TokenStorageInterface::class)->getToken()
        );
        $client->followRedirect();
        self::assertSelectorTextContains('.alert--error', 'Your credentials changed.');
    }

    public function testLoginDoesNotFollowAnExternalTargetPath(): void
    {
        $email = sprintf('target-%s@example.com', uniqid());
        $username = sprintf('target-%s', uniqid());
        $plainPassword = 'very-long-test-password-2';

        $client = static::createClient();
        $this->createUser($email, $username, $plainPassword);

        $crawler = $client->request('GET', '/login');
        $csrfToken = (string) $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $client->request('POST', '/login', [
            '_username' => $username,
            '_password' => $plainPassword,
            '_csrf_token' => $csrfToken,
            '_target_path' => 'https://evil.example/phishing',
        ]);

        self::assertResponseRedirects('/');
    }

    public function testResponsesCarrySecurityHeaders(): void
    {
        $client = static::createClient();
        $client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSame('nosniff', $client->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertSame('DENY', $client->getResponse()->headers->get('X-Frame-Options'));
        self::assertSame(
            'strict-origin-when-cross-origin',
            $client->getResponse()->headers->get('Referrer-Policy'),
        );
        self::assertSame(
            "frame-ancestors 'none'",
            $client->getResponse()->headers->get('Content-Security-Policy'),
        );
    }

    private function createUser(string $email, string $username, string $plainPassword): User
    {
        $container = static::getContainer();
        $user = new User();
        $user->setEmail($email);
        $user->setUsername($username);
        $user->setPassword(
            $container->get(UserPasswordHasherInterface::class)->hashPassword($user, $plainPassword)
        );

        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();

        return $user;
    }
}
