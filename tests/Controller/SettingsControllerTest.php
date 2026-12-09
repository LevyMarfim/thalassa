<?php

namespace App\Tests\Controller;

use App\Entity\Account;
use App\Entity\OperationType;
use App\Entity\Ticker;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\CurrencyEnum;
use App\Enum\OperationEnum;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SettingsControllerTest extends WebTestCase
{
    public function testAnonymousSettingsRedirectsToLogin(): void
    {
        $client = static::createClient();

        $client->request('GET', '/settings');
        self::assertResponseRedirects('/login');

        $client->request('GET', '/settings/account');
        self::assertResponseRedirects('/login');

        $client->request('GET', '/settings/operation-types');
        self::assertResponseRedirects('/login');

        $client->request('GET', '/settings/tickers');
        self::assertResponseRedirects('/login');
    }

    public function testSettingsHubLinksToEachSection(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $crawler = $client->request('GET', '/settings');

        self::assertResponseIsSuccessful();
        // The hub holds no forms of its own; it only links into the sections.
        self::assertCount(0, $crawler->filter('main form'));
        self::assertSame(1, $crawler->filter('a[href="/settings/account"]')->count());
        self::assertSame(1, $crawler->filter('a[href="/settings/users"]')->count());
        self::assertSame(1, $crawler->filter('a[href="/settings/operation-types"]')->count());
        self::assertSame(1, $crawler->filter('a[href="/settings/tickers"]')->count());
    }

    public function testNonAdminCannotSeeOrManageSharedVocabulary(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser(roles: []));

        $crawler = $client->request('GET', '/settings');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="/settings/operation-types"]'));
        self::assertCount(0, $crawler->filter('a[href="/settings/tickers"]'));

        $client->request('GET', '/settings/operation-types');
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', '/settings/operation-types', [
            'operation_type_form' => ['type' => $this->uniqueOperationType('NOPE')],
        ]);
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/settings/tickers');
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', '/settings/tickers', [
            'ticker_form' => ['ticker' => $this->uniqueSymbol('NOPE'), 'name' => 'No'],
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testNonAdminCannotSeeOrManageUsers(): void
    {
        $client = static::createClient();
        $admin = $this->createUser();
        $client->loginUser($this->createUser(roles: []));

        $crawler = $client->request('GET', '/settings');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="/settings/users"]'));

        $client->request('GET', '/settings/users');
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', sprintf('/settings/users/%d/edit', $admin->getId()));
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', sprintf('/settings/users/%d/edit', $admin->getId()), [
            'user_edit_form' => ['role' => 'ROLE_USER'],
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testUsersPageListsRegisteredAccounts(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $first = $this->createUser();
        $second = $this->createUser(roles: []);

        $crawler = $client->request('GET', '/settings/users');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.type-list', $first->getUsername());
        self::assertSelectorTextContains('.type-list', $first->getEmail());
        self::assertSelectorTextContains('.type-list', $second->getUsername());
        self::assertSelectorTextContains('.type-list', $second->getEmail());
        // Credentials are not part of the listing.
        self::assertStringNotContainsString($first->getPassword(), $crawler->filter('.type-list')->text());
    }

    public function testUsersPageHighlightsItsSection(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $client->request('GET', '/settings/users');

        self::assertSelectorTextContains('.settings-nav__item--active', 'Users');
    }

    public function testAdminGrantsAndRemovesAdministratorRole(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $target = $this->createUser(roles: []);

        $crawler = $client->request('GET', sprintf('/settings/users/%d/edit', $target->getId()));
        $form = $crawler->filter('form[name="user_edit_form"]')->form([
            'user_edit_form[role]' => 'ROLE_ADMIN',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/users');
        self::assertContains('ROLE_ADMIN', $this->findUser($target->getUsername())->getRoles());

        $crawler = $client->request('GET', sprintf('/settings/users/%d/edit', $target->getId()));
        $form = $crawler->filter('form[name="user_edit_form"]')->form([
            'user_edit_form[role]' => 'ROLE_USER',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/users');
        $fresh = $this->findUser($target->getUsername());
        self::assertNotContains('ROLE_ADMIN', $fresh->getRoles());
        self::assertContains('ROLE_USER', $fresh->getRoles());
    }

    public function testAdminCanChangeOwnRole(): void
    {
        $client = static::createClient();
        $admin = $this->createUser();
        $client->loginUser($admin);

        $crawler = $client->request('GET', sprintf('/settings/users/%d/edit', $admin->getId()));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="user_edit_form"]')->form([
            'user_edit_form[role]' => 'ROLE_USER',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings');
        self::assertNotContains('ROLE_ADMIN', $this->findUser($admin->getUsername())->getRoles());

        // The session carries the new role immediately.
        $client->request('GET', '/settings');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/settings/users');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminEditsAnotherUsersDetails(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $target = $this->createUser(roles: []);
        $newUsername = sprintf('edited-%s', uniqid());
        $newEmail = sprintf('%s@example.com', $newUsername);

        $crawler = $client->request('GET', sprintf('/settings/users/%d/edit', $target->getId()));
        $form = $crawler->filter('form[name="user_edit_form"]')->form();
        $form['user_edit_form[username]'] = $newUsername;
        $form['user_edit_form[email]'] = $newEmail;
        $form['user_edit_form[role]'] = 'ROLE_ADMIN';
        $form['user_edit_form[mustChangePassword]']->tick();
        $form['user_edit_form[plainPassword][first]'] = 'new-password-123';
        $form['user_edit_form[plainPassword][second]'] = 'new-password-123';
        $client->submit($form);

        self::assertResponseRedirects('/settings/users');
        $fresh = $this->findUser($newUsername);
        self::assertSame($newEmail, $fresh->getEmail());
        self::assertContains('ROLE_ADMIN', $fresh->getRoles());
        self::assertTrue($fresh->mustChangePassword());
        self::assertTrue($fresh->isActive());

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($fresh, 'new-password-123'));
    }

    public function testAdminDeactivatesAnotherUser(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $target = $this->createUser(roles: []);

        $crawler = $client->request('GET', sprintf('/settings/users/%d/edit', $target->getId()));
        $form = $crawler->filter('form[name="user_edit_form"]')->form();
        $form['user_edit_form[active]']->untick();
        $client->submit($form);

        self::assertResponseRedirects('/settings/users');
        self::assertFalse($this->findUser($target->getUsername())->isActive());
    }

    public function testAdminDeactivatingOwnAccountEndsTheSession(): void
    {
        $client = static::createClient();
        $admin = $this->createUser();
        $client->loginUser($admin);

        $crawler = $client->request('GET', sprintf('/settings/users/%d/edit', $admin->getId()));
        $form = $crawler->filter('form[name="user_edit_form"]')->form();
        $form['user_edit_form[active]']->untick();
        $client->submit($form);

        self::assertResponseRedirects('/login');
        $client->request('GET', '/settings');
        self::assertResponseRedirects('/login');
        self::assertFalse($this->findUser($admin->getUsername())->isActive());
    }

    public function testAdminCanSetASixCharacterPassword(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $target = $this->createUser(roles: []);

        $crawler = $client->request('GET', sprintf('/settings/users/%d/edit', $target->getId()));
        $form = $crawler->filter('form[name="user_edit_form"]')->form();
        $form['user_edit_form[plainPassword][first]'] = '123456';
        $form['user_edit_form[plainPassword][second]'] = '123456';
        $client->submit($form);

        self::assertResponseRedirects('/settings/users');
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($this->findUser($target->getUsername()), '123456'));
    }

    public function testAdminCanChangeOwnPasswordAndStayLoggedIn(): void
    {
        $client = static::createClient();
        $admin = $this->createUser();
        $client->loginUser($admin);

        $crawler = $client->request('GET', sprintf('/settings/users/%d/edit', $admin->getId()));
        $form = $crawler->filter('form[name="user_edit_form"]')->form();
        $form['user_edit_form[plainPassword][first]'] = 'brand-new-password-1';
        $form['user_edit_form[plainPassword][second]'] = 'brand-new-password-1';
        $client->submit($form);

        self::assertResponseRedirects('/settings');
        $client->request('GET', '/settings');
        self::assertResponseIsSuccessful();

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($this->findUser($admin->getUsername()), 'brand-new-password-1'));
    }

    public function testAdminCannotTakeAnotherUsersEmail(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $other = $this->createUser();
        $target = $this->createUser(roles: []);

        $crawler = $client->request('GET', sprintf('/settings/users/%d/edit', $target->getId()));
        $form = $crawler->filter('form[name="user_edit_form"]')->form();
        $form['user_edit_form[email]'] = $other->getEmail();
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertNotSame($other->getEmail(), $this->findUser($target->getUsername())->getEmail());
    }

    public function testAdminCanChangeOwnUsernameAndStayLoggedIn(): void
    {
        $client = static::createClient();
        $admin = $this->createUser();
        $client->loginUser($admin);
        $newUsername = sprintf('self-%s', uniqid());

        $crawler = $client->request('GET', sprintf('/settings/users/%d/edit', $admin->getId()));
        $form = $crawler->filter('form[name="user_edit_form"]')->form();
        $form['user_edit_form[username]'] = $newUsername;
        $client->submit($form);

        self::assertResponseRedirects('/settings');
        // The token must be refreshed, not left pointing at the old username.
        $client->request('GET', '/settings');
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->findUser($newUsername));
    }

    public function testAdminCannotAssignAnUnknownRole(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $target = $this->createUser(roles: []);

        $client->request('POST', sprintf('/settings/users/%d/edit', $target->getId()), [
            'user_edit_form' => [
                'username' => $target->getUsername(),
                'email' => $target->getEmail(),
                'role' => 'ROLE_SUPERADMIN',
            ],
        ]);

        self::assertResponseIsUnprocessable();
        self::assertNotContains('ROLE_SUPERADMIN', $this->findUser($target->getUsername())->getRoles());
    }

    public function testSettingsHubShowsSectionCounts(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        // The test database is shared and other test classes also create these
        // fixtures, so measure a baseline instead of asserting an absolute
        // number that drifts depending on which tests ran first.
        $typeBaseline = $this->countOperationTypes();
        $tickerBaseline = $this->countTickers();

        $this->createOperationType($this->uniqueOperationType('PIX'));
        $this->createTicker('PETR');
        $this->createTicker('VALE');

        $crawler = $client->request('GET', '/settings');

        // Scoping to each card, because the count differs per section.
        self::assertStringContainsString(
            sprintf('%d %s', $typeBaseline + 1, 1 === $typeBaseline + 1 ? 'type' : 'types'),
            $crawler->filter('a[href="/settings/operation-types"]')->text()
        );
        self::assertStringContainsString(
            sprintf('%d %s', $tickerBaseline + 2, 1 === $tickerBaseline + 2 ? 'ticker' : 'tickers'),
            $crawler->filter('a[href="/settings/tickers"]')->text()
        );
    }

    public function testAccountPageShowsBothForms(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $crawler = $client->request('GET', '/settings/account');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[name="change_email_form"]'));
        self::assertCount(1, $crawler->filter('form[name="change_password_form"]'));
    }

    public function testAccountPageHighlightsAccountSection(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $client->request('GET', '/settings/account');

        self::assertSelectorTextContains('.settings-nav__item--active', 'Account');
    }

    public function testChangeEmailSuccess(): void
    {
        $client = static::createClient();
        $user = $this->createUser();
        $this->login($client, $user);

        $newEmail = sprintf('new-%s@example.com', uniqid());
        $crawler = $client->request('GET', '/settings/account');
        $form = $crawler->filter('form[name="change_email_form"]')->form([
            'change_email_form[email]' => $newEmail,
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/account');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert--success', 'email');

        $fresh = $this->findUser($user->getUsername());
        self::assertSame($newEmail, $fresh->getEmail());
    }

    public function testChangeEmailRejectsDuplicate(): void
    {
        $client = static::createClient();
        $other = $this->createUser();
        $user = $this->createUser();
        $client->loginUser($user);

        $crawler = $client->request('GET', '/settings/account');
        $form = $crawler->filter('form[name="change_email_form"]')->form([
            'change_email_form[email]' => $other->getEmail(),
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertNotSame($other->getEmail(), $this->findUser($user->getUsername())->getEmail());
    }

    public function testChangePasswordSuccess(): void
    {
        $client = static::createClient();
        $user = $this->createUser();
        $this->login($client, $user);

        $crawler = $client->request('GET', '/settings/account');
        $form = $crawler->filter('form[name="change_password_form"]')->form([
            'change_password_form[currentPassword]' => 'password-123',
            'change_password_form[newPassword][first]' => 'brand-new-password-1',
            'change_password_form[newPassword][second]' => 'brand-new-password-1',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/account');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert--success', 'password');

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $fresh = $this->findUser($user->getUsername());
        self::assertTrue($hasher->isPasswordValid($fresh, 'brand-new-password-1'));
        self::assertFalse($hasher->isPasswordValid($fresh, 'password-123'));
    }

    public function testChangePasswordRejectsWrongCurrentPassword(): void
    {
        $client = static::createClient();
        $user = $this->createUser();
        $client->loginUser($user);

        $crawler = $client->request('GET', '/settings/account');
        $form = $crawler->filter('form[name="change_password_form"]')->form([
            'change_password_form[currentPassword]' => 'wrong-password-1',
            'change_password_form[newPassword][first]' => 'brand-new-password-2',
            'change_password_form[newPassword][second]' => 'brand-new-password-2',
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $fresh = $this->findUser($user->getUsername());
        self::assertTrue($hasher->isPasswordValid($fresh, 'password-123'));
    }

    public function testSettingsListsOperationTypes(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $pix = $this->uniqueOperationType('PIX');
        $boleto = $this->uniqueOperationType('Boleto');
        $this->createOperationType($pix);
        $this->createOperationType($boleto);

        $crawler = $client->request('GET', '/settings/operation-types');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.type-list', $pix);
        self::assertSelectorTextContains('.type-list', $boleto);
    }

    public function testOperationTypesPageHighlightsItsSection(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $client->request('GET', '/settings/operation-types');

        self::assertSelectorTextContains('.settings-nav__item--active', 'Operation types');
    }

    public function testCreateOperationTypeSuccess(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $name = $this->uniqueOperationType('TED');

        $crawler = $client->request('GET', '/settings/operation-types');
        $form = $crawler->filter('form[name="operation_type_form"]')->form([
            'operation_type_form[type]' => $name,
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/operation-types');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.type-list', $name);
        self::assertNotNull($this->findOperationType($name));
    }

    public function testCreateOperationTypeRejectsBlank(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $before = $this->countOperationTypes();

        $crawler = $client->request('GET', '/settings/operation-types');
        $form = $crawler->filter('form[name="operation_type_form"]')->form([
            'operation_type_form[type]' => '',
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertSame($before, $this->countOperationTypes());
    }

    public function testCreateOperationTypeRejectsExactDuplicate(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $name = $this->uniqueOperationType('Aporte');
        $this->createOperationType($name);
        $before = $this->countOperationTypes();

        $crawler = $client->request('GET', '/settings/operation-types');
        $form = $crawler->filter('form[name="operation_type_form"]')->form([
            'operation_type_form[type]' => $name,
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertSame($before, $this->countOperationTypes());
    }

    public function testCreateOperationTypeRejectsCaseInsensitiveDuplicate(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $name = $this->uniqueOperationType('Aporte');
        $this->createOperationType($name);
        $before = $this->countOperationTypes();

        $crawler = $client->request('GET', '/settings/operation-types');
        $form = $crawler->filter('form[name="operation_type_form"]')->form([
            'operation_type_form[type]' => strtoupper($name),
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertSame($before, $this->countOperationTypes());
    }

    public function testCreateOperationTypeTrimsWhitespaceBeforeComparing(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $name = $this->uniqueOperationType('Aporte');
        $this->createOperationType($name);
        $before = $this->countOperationTypes();

        $crawler = $client->request('GET', '/settings/operation-types');
        $form = $crawler->filter('form[name="operation_type_form"]')->form([
            'operation_type_form[type]' => sprintf('   %s   ', $name),
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertSame($before, $this->countOperationTypes());
    }

    public function testEditOperationTypeCannotTakeAnotherName(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $taken = $this->uniqueOperationType('Aporte');
        $this->createOperationType($taken);
        $target = $this->createOperationType($this->uniqueOperationType('Dividendo'));

        $crawler = $client->request('GET', sprintf('/settings/operation-types/%d/edit', $target->getId()));
        $form = $crawler->filter('form[name="operation_type_form"]')->form([
            'operation_type_form[type]' => strtolower($taken),
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        // The original name must be untouched.
        self::assertNotNull($this->findOperationType($target->getType()));
    }

    public function testEditOperationTypeCanKeepItsOwnName(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $name = $this->uniqueOperationType('Aporte');
        $type = $this->createOperationType($name);

        $crawler = $client->request('GET', sprintf('/settings/operation-types/%d/edit', $type->getId()));
        $form = $crawler->filter('form[name="operation_type_form"]')->form([
            'operation_type_form[type]' => $name,
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/operation-types');
        self::assertNotNull($this->findOperationType($name));
    }

    public function testOperationTypeIsNormalizedOnSave(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $name = $this->uniqueOperationType('Renda');

        $crawler = $client->request('GET', '/settings/operation-types');
        $form = $crawler->filter('form[name="operation_type_form"]')->form([
            'operation_type_form[type]' => sprintf('  %s   Fixa  ', $name),
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/operation-types');
        // Collapsed to single spaces and trimmed, not stored verbatim.
        self::assertNotNull($this->findOperationType(sprintf('%s Fixa', $name)));
    }

    public function testDuplicateOperationTypeReachesDatabaseGuardAsLastResort(): void
    {
        // Bypasses the form entirely: even a direct INSERT of a case-variant
        // must be rejected by the unique index, not just the validator.
        $name = $this->uniqueOperationType('Aporte');
        $this->createOperationType($name);

        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);

        $this->createOperationType(strtoupper($name));
    }

    public function testEditOperationTypePageRenders(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $name = $this->uniqueOperationType('PIX');
        $type = $this->createOperationType($name);

        $crawler = $client->request('GET', sprintf('/settings/operation-types/%d/edit', $type->getId()));

        self::assertResponseIsSuccessful();
        self::assertSame($name, $crawler->filter('input[name="operation_type_form[type]"]')->attr('value'));
    }

    public function testEditOperationTypeSuccess(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $name = $this->uniqueOperationType('PIX');
        $newName = $this->uniqueOperationType('PIXInstant');
        $type = $this->createOperationType($name);

        $crawler = $client->request('GET', sprintf('/settings/operation-types/%d/edit', $type->getId()));
        $form = $crawler->filter('form[name="operation_type_form"]')->form([
            'operation_type_form[type]' => $newName,
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/operation-types');
        self::assertNotNull($this->findOperationType($newName));
        self::assertNull($this->findOperationType($name));
    }

    public function testEditOperationTypeNotFound(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $client->request('GET', '/settings/operation-types/999999/edit');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnonymousEditRedirectsToLogin(): void
    {
        static::createClient()->request('GET', '/settings/operation-types/1/edit');

        self::assertResponseRedirects('/login');
    }

    // -------------------- Tickers --------------------

    public function testSettingsListsTickers(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $first = $this->createTicker('PETR');
        $second = $this->createTicker('AAPL');

        $crawler = $client->request('GET', '/settings/tickers');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[name="ticker_form"]'));
        self::assertSelectorTextContains('.ticker-list', $first->getTicker());
        self::assertSelectorTextContains('.ticker-list', $second->getTicker());
    }

    public function testTickersPageHighlightsItsSection(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $client->request('GET', '/settings/tickers');

        self::assertSelectorTextContains('.settings-nav__item--active', 'Tickers');
    }

    public function testCreateTickerSuccess(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $symbol = $this->uniqueSymbol('PETR');

        $crawler = $client->request('GET', '/settings/tickers');
        $form = $crawler->filter('form[name="ticker_form"]')->form([
            'ticker_form[ticker]' => strtolower($symbol),
            'ticker_form[name]' => 'Petróleo Brasileiro',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/tickers');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.ticker-list', $symbol);
        self::assertSelectorTextContains('.ticker-list', 'Petróleo Brasileiro');

        // Normalized to uppercase so petr4 / PETR4 cannot both exist.
        self::assertNotNull($this->findTicker($symbol));
        self::assertNull($this->findTicker(strtolower($symbol)));
    }

    public function testCreateTickerRejectsDuplicate(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $symbol = $this->createTicker('PETR')->getTicker();
        $before = $this->countTickers();

        $crawler = $client->request('GET', '/settings/tickers');
        $form = $crawler->filter('form[name="ticker_form"]')->form([
            'ticker_form[ticker]' => $symbol,
            // Valid name: this test must fail on the duplicate symbol, not on
            // a missing required field.
            'ticker_form[name]' => 'Some Company',
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertSame($before, $this->countTickers());
    }

    public function testCreateTickerRejectsInvalidCharacters(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $before = $this->countTickers();

        $crawler = $client->request('GET', '/settings/tickers');
        $form = $crawler->filter('form[name="ticker_form"]')->form([
            'ticker_form[ticker]' => 'not a ticker!',
            'ticker_form[name]' => 'Some Company',
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertSame($before, $this->countTickers());
    }

    public function testCreateTickerRejectsBlank(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $before = $this->countTickers();

        $crawler = $client->request('GET', '/settings/tickers');
        $form = $crawler->filter('form[name="ticker_form"]')->form([
            'ticker_form[ticker]' => '',
            'ticker_form[name]' => 'Some Company',
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertSame($before, $this->countTickers());
    }

    /**
     * name is NOT NULL, so a blank one must be rejected as a 422 rather than
     * stored as an empty string by a column with no default.
     */
    public function testCreateTickerRejectsBlankName(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $symbol = $this->uniqueSymbol('NOME');
        $before = $this->countTickers();

        $crawler = $client->request('GET', '/settings/tickers');
        $form = $crawler->filter('form[name="ticker_form"]')->form([
            'ticker_form[ticker]' => $symbol,
            'ticker_form[name]' => '',
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertSame($before, $this->countTickers());
        self::assertNull($this->findTicker($symbol));
    }

    /**
     * The name is part of the record, so editing it must persist — otherwise
     * the field would render and silently never save.
     */
    public function testEditTickerNamePersists(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $ticker = $this->createTicker('PETR');

        $crawler = $client->request('GET', sprintf('/settings/tickers/%d/edit', $ticker->getId()));
        self::assertResponseIsSuccessful();
        // Prefilled with the existing name, not blank.
        self::assertSame(
            $ticker->getName(),
            $crawler->filter('input[name="ticker_form[name]"]')->attr('value')
        );

        $form = $crawler->filter('form[name="ticker_form"]')->form([
            'ticker_form[name]' => 'Renamed Company',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/tickers');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $reloaded = $entityManager->getRepository(Ticker::class)->find($ticker->getId());
        self::assertSame('Renamed Company', $reloaded?->getName());
    }

    public function testEditTickerPageRenders(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $ticker = $this->createTicker('PETR');

        $crawler = $client->request('GET', sprintf('/settings/tickers/%d/edit', $ticker->getId()));

        self::assertResponseIsSuccessful();
        self::assertSame($ticker->getTicker(), $crawler->filter('input[name="ticker_form[ticker]"]')->attr('value'));
    }

    public function testEditTickerSuccess(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $ticker = $this->createTicker('PETR');
        $newSymbol = $this->uniqueSymbol('VALE');

        $crawler = $client->request('GET', sprintf('/settings/tickers/%d/edit', $ticker->getId()));
        $form = $crawler->filter('form[name="ticker_form"]')->form([
            'ticker_form[ticker]' => strtolower($newSymbol),
            // Crawler::form() clears omitted fields, so name must be resent
            // or this would fail on the blanked name.
            'ticker_form[name]' => $ticker->getName(),
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/settings/tickers');
        self::assertNotNull($this->findTicker($newSymbol));
        self::assertNull($this->findTicker($ticker->getTicker()));
    }

    public function testEditTickerRejectsDuplicate(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $taken = $this->createTicker('VALE')->getTicker();
        $ticker = $this->createTicker('PETR');

        $crawler = $client->request('GET', sprintf('/settings/tickers/%d/edit', $ticker->getId()));
        $form = $crawler->filter('form[name="ticker_form"]')->form([
            'ticker_form[ticker]' => $taken,
            // Valid name, so a 422 here proves the duplicate symbol was caught
            // rather than the blanked name.
            'ticker_form[name]' => 'Some Company',
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertNotNull($this->findTicker($ticker->getTicker()));
    }

    public function testEditTickerNotFound(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $client->request('GET', '/settings/tickers/999999/edit');

        self::assertResponseStatusCodeSame(404);
    }

    public function testDeleteTickerSuccess(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $ticker = $this->createTicker('PETR');

        // Submit the delete form exactly as rendered (it carries the CSRF token).
        $crawler = $client->request('GET', '/settings/tickers');
        $form = $crawler->filter(sprintf('form[action="/settings/tickers/%d/delete"]', $ticker->getId()))->form();
        $client->submit($form);

        self::assertResponseRedirects('/settings/tickers');
        self::assertNull($this->findTicker($ticker->getTicker()));
    }

    public function testDeleteTickerInUseIsRefused(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $ticker = $this->createTicker('USED');
        $type = $this->createOperationType($this->uniqueOperationType('TICKER'));
        $this->attachTransactionTo($type, $ticker);

        $crawler = $client->request('GET', '/settings/tickers');
        $form = $crawler->filter(sprintf('form[action="/settings/tickers/%d/delete"]', $ticker->getId()))->form();
        $client->submit($form);

        // A redirect + flash, not a 500 from the FK violation.
        self::assertResponseRedirects('/settings/tickers');
        $client->followRedirect();
        self::assertSelectorTextContains('.alert--error', 'cannot be removed');
        self::assertNotNull($this->findTicker($ticker->getTicker()));
    }

    public function testDeleteTickerRejectsInvalidCsrfToken(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $ticker = $this->createTicker('PETR');

        $client->request('POST', sprintf('/settings/tickers/%d/delete', $ticker->getId()), [
            '_token' => 'invalid-token',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->findTicker($ticker->getTicker()));
    }

    public function testDeleteTickerRejectsGet(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $ticker = $this->createTicker('PETR');

        $client->request('GET', sprintf('/settings/tickers/%d/delete', $ticker->getId()));

        self::assertResponseStatusCodeSame(405);
        self::assertNotNull($this->findTicker($ticker->getTicker()));
    }

    /**
     * The reason this section previously had no delete: app_transaction.
     * operation_type_id is NOT NULL with a NO ACTION FK. Removing an unused
     * type must work; removing one in use must refuse with a message instead
     * of letting Doctrine surface a raw 500 from the database.
     */
    public function testDeleteOperationTypeSuccess(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $type = $this->createOperationType($this->uniqueOperationType('SOLTO'));

        // Submit the delete form exactly as rendered (it carries the CSRF token).
        $crawler = $client->request('GET', '/settings/operation-types');
        $form = $crawler->filter(sprintf('form[action="/settings/operation-types/%d/delete"]', $type->getId()))->form();
        $client->submit($form);

        self::assertResponseRedirects('/settings/operation-types');
        self::assertNull($this->findOperationType($type->getType()));
    }

    public function testDeleteOperationTypeInUseIsRefused(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $type = $this->createOperationType($this->uniqueOperationType('USADO'));
        $this->attachTransactionTo($type);
        $before = $this->countOperationTypes();

        $crawler = $client->request('GET', '/settings/operation-types');
        $form = $crawler->filter(sprintf('form[action="/settings/operation-types/%d/delete"]', $type->getId()))->form();
        $client->submit($form);

        // A redirect + flash, not a 500 from the FK violation.
        self::assertResponseRedirects('/settings/operation-types');
        $client->followRedirect();
        self::assertSelectorTextContains('.alert--error', 'cannot be removed');

        // Both the type and its transaction survive.
        self::assertNotNull($this->findOperationType($type->getType()));
        self::assertSame($before, $this->countOperationTypes());
    }

    public function testDeleteOperationTypeRejectsInvalidCsrfToken(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $type = $this->createOperationType($this->uniqueOperationType('CSRF'));

        $client->request('POST', sprintf('/settings/operation-types/%d/delete', $type->getId()), [
            '_token' => 'invalid-token',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->findOperationType($type->getType()));
    }

    public function testDeleteOperationTypeRejectsGet(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        $type = $this->createOperationType($this->uniqueOperationType('GET'));

        $client->request('GET', sprintf('/settings/operation-types/%d/delete', $type->getId()));

        self::assertResponseStatusCodeSame(405);
        self::assertNotNull($this->findOperationType($type->getType()));
    }

    public function testDeleteUnknownOperationTypeReturnsNotFound(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $client->request('POST', '/settings/operation-types/999999/delete', ['_token' => 'irrelevant']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnonymousTickerRoutesRedirectToLogin(): void
    {
        $client = static::createClient();

        $client->request('GET', '/settings/tickers/1/edit');
        self::assertResponseRedirects('/login');

        $client->request('POST', '/settings/tickers/1/delete');
        self::assertResponseRedirects('/login');
    }

    public function testAnonymousOperationTypeDeleteRedirectsToLogin(): void
    {
        $client = static::createClient();

        $client->request('POST', '/settings/operation-types/1/delete');
        self::assertResponseRedirects('/login');
    }

    /**
     * Builds a transaction pointing at $operationType, so the FK really does
     * reference it — the refusal path must be exercised against the database,
     * not a mocked count.
     */
    private function attachTransactionTo(OperationType $operationType, ?Ticker $ticker = null): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        // Re-fetch after the clear: the fixture passed in is detached, and a
        // detached reference looks like an unmanaged new entity to persist().
        $type = $em->getRepository(OperationType::class)->find($operationType->getId());
        \assert($type instanceof OperationType);

        $user = new User();
        $user->setEmail(sprintf('optx-%s@example.com', uniqid()));
        $user->setUsername(sprintf('optx-%s', uniqid()));
        $user->setPassword('irrelevant-hash');
        $em->persist($user);
        $em->flush();
        $em->clear();

        $user = $em->getRepository(User::class)->find($user->getId());
        $type = $em->getRepository(OperationType::class)->find($operationType->getId());
        $account = new Account();
        $account->setUser($user instanceof User ? $user : throw new \LogicException('user must exist'));
        $account->setName(sprintf('ACC%s', strtoupper(substr(uniqid(), -6))));
        $account->setCurrency(CurrencyEnum::BRL);
        $em->persist($account);
        $em->flush();
        $em->clear();

        $user = $em->getRepository(User::class)->find($user->getId());
        $account = $em->getRepository(Account::class)->find($account->getId());
        $type = $em->getRepository(OperationType::class)->find($operationType->getId());
        $managedTicker = null === $ticker ? null : $em->getRepository(Ticker::class)->find($ticker->getId());
        \assert($user instanceof User);
        \assert($account instanceof Account);
        \assert($type instanceof OperationType);
        \assert(null === $ticker || $managedTicker instanceof Ticker);

        $transaction = new Transaction();
        $transaction->setUser($user);
        $transaction->setAccount($account);
        $transaction->setOperationType($type);
        $transaction->setTicker($managedTicker);
        $transaction->setOperation(OperationEnum::CREDIT);
        $transaction->setMovement(new \DateTimeImmutable('2026-10-15'));
        $transaction->setLiquidation(new \DateTimeImmutable('2026-10-17'));
        $transaction->setDescription(sprintf('TX%s', strtoupper(substr(uniqid(), -6))));
        $transaction->setTotalPrice(10.00);

        $em->persist($transaction);
        $em->flush();
        $em->clear();
    }

    /**
     * Ticker symbols carry a DB unique constraint and the test database is
     * shared across test methods, so every test must use its own symbol.
     */
    private function uniqueSymbol(string $prefix): string
    {
        return sprintf('%s%s', $prefix, strtoupper(substr(uniqid(), -5)));
    }

    private function createTicker(string $prefix): Ticker
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $ticker = new Ticker();
        $ticker->setTicker($this->uniqueSymbol($prefix));
        // name is NOT NULL, so every fixture must carry one.
        $ticker->setName(sprintf('Name %s', $ticker->getTicker()));
        $entityManager->persist($ticker);
        $entityManager->flush();
        $entityManager->clear();

        return $ticker;
    }

    private function findTicker(string $symbol): ?Ticker
    {
        // Clear first so a rejected submit cannot be masked by the identity map.
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager
            ->getRepository(Ticker::class)
            ->findOneBy(['ticker' => $symbol]);
    }

    private function countTickers(): int
    {
        return static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Ticker::class)
            ->count([]);
    }

    /**
     * operation_type is unique case-insensitively, and the test database is
     * shared across methods, so every test needs its own name.
     */
    private function uniqueOperationType(string $prefix): string
    {
        return sprintf('%s %s', $prefix, strtoupper(substr(uniqid(), -5)));
    }

    private function createOperationType(string $type): OperationType
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $operationType = new OperationType();
        $operationType->setType($type);
        $entityManager->persist($operationType);
        $entityManager->flush();
        $entityManager->clear();

        return $operationType;
    }

    private function findOperationType(string $type): ?OperationType
    {
        return static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(OperationType::class)
            ->findOneBy(['type' => $type]);
    }

    private function countOperationTypes(): int
    {
        return static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(OperationType::class)
            ->count([]);
    }

    /**
     * The shared-vocabulary pages are admin-only, so most tests in this class
     * need an administrator. Pass roles: [] to exercise the restriction.
     *
     * @param list<string> $roles
     */
    private function createUser(?string $username = null, array $roles = ['ROLE_ADMIN']): User
    {
        $username ??= sprintf('settings-%s', uniqid());
        $container = static::getContainer();
        $user = new User();
        $user->setEmail(sprintf('%s@example.com', $username));
        $user->setUsername($username);
        $user->setPassword(
            $container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'password-123')
        );
        $user->setRoles($roles);

        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();

        return $user;
    }

    /**
     * Sign in through the form so the session carries the credentials digest
     * that other sessions are checked against.
     */
    private function login(KernelBrowser $client, User $user): void
    {
        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->filter('form')->form([
            '_username' => $user->getUsername(),
            '_password' => 'password-123',
        ]));

        self::assertResponseRedirects('/');
    }

    private function findUser(string $username): User
    {
        // Clear first: a rejected submit still mutates the managed entity
        // in memory, so re-fetching must hit the database, not the identity map.
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $user = $entityManager
            ->getRepository(User::class)
            ->findOneBy(['username' => $username]);

        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}
