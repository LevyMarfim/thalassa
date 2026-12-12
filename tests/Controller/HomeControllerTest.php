<?php

namespace App\Tests\Controller;

use App\Entity\Account;
use App\Entity\OperationType;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\CurrencyEnum;
use App\Enum\OperationEnum;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class HomeControllerTest extends WebTestCase
{
    public function testAnonymousHomeRedirectsToLogin(): void
    {
        static::createClient()->request('GET', '/');

        self::assertResponseRedirects('/login');
    }

    public function testAuthenticatedHomeShowsUserInSidebar(): void
    {
        $client = static::createClient();
        $username = sprintf('home-%s', uniqid());
        $client->loginUser($this->createUser($username));

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.shell-user__name', $username);
        self::assertSelectorTextContains('h1.sr-only', 'Dashboard');
    }

    /**
     * The "Recent activity" card previously rendered a hardcoded empty state
     * even when transactions existed. It must now list the owner's own
     * movements, and must not leak another user's.
     */
    public function testHomeListsRecentTransactions(): void
    {
        $client = static::createClient();
        $username = sprintf('home-act-%s', uniqid());
        $user = $this->createUser($username);
        $client->loginUser($user);

        $description = sprintf('RECENT%s', strtoupper(substr(uniqid(), -6)));
        $this->attachTransactionTo($user, $description);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#activity-heading', 'Recent activity');
        // Scoped to the activity card, where the single .type-list lives now
        // that the accounts card is gone.
        self::assertSelectorTextContains(
            'section[aria-labelledby="activity-heading"] .type-list',
            $description
        );
    }

    /**
     * The profile and accounts lists were replaced by charts: the dashboard
     * keeps an accessible heading, the balance/monthly/cash-flow/type charts, a
     * whole-ledger summary and recent activity, with no visible header block.
     */
    public function testHomeReplacesProfileAndAccountsCardsWithCharts(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser(sprintf('home-layout-%s', uniqid())));

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#profile-heading'));
        self::assertCount(0, $crawler->filter('#accounts-heading'));
        self::assertCount(0, $crawler->filter('.home-page .shell-header'));
        self::assertCount(1, $crawler->filter('.home-page h1.sr-only'));
        self::assertStringNotContainsString('Welcome back', $crawler->text());

        foreach ([
            'chart-heading',
            'monthly-heading',
            'cashflow-heading',
            'monthly-types-heading',
            'operations-heading',
            'types-heading',
            'activity-heading',
        ] as $id) {
            self::assertCount(1, $crawler->filter(sprintf('#%s', $id)));
        }

        // No rows means no overview strip to render.
        self::assertCount(0, $crawler->filter('#home-summary-heading'));
    }

    /**
     * All range-bearing charts share one period controller. Monthly movement
     * and cash flow each keep one heading selector; it is not duplicated behind
     * every currency tab. The nested yearly charts listen to the same selection
     * without adding buttons of their own. The balance card keeps its caption
     * selector.
     */
    public function testHomeChartsShareOnePeriodController(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-period-%s', uniqid()));
        $client->loginUser($user);

        $date = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))
            ->format('Y-m-10');
        $this->seedChartAccount($user, CurrencyEnum::BRL, [
            [$date, OperationEnum::CREDIT, 100.00],
        ]);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.home-page[data-controller="chart-period"]'));
        self::assertCount(2, $crawler->filter('.home-page .chart-period-group'));
        self::assertCount(0, $crawler->filter('.home-page .chart-period-group[data-currency]'));

        $participants = [
            ['chart-heading', '[data-controller="balance-chart"]'],
            ['monthly-heading', '[data-transaction-chart-kind-value="monthly"]'],
            ['cashflow-heading', '[data-transaction-chart-kind-value="cashflow"]'],
        ];
        foreach ($participants as [$heading, $selector]) {
            $section = $crawler->filter(sprintf('section[aria-labelledby="%s"]', $heading));
            self::assertCount(1, $section);
            self::assertCount(1, $section->filter($selector));
            self::assertGreaterThan(0, $section->filter('.chart-range__button')->count());
        }

        foreach (['monthly-heading', 'cashflow-heading'] as $heading) {
            self::assertCount(
                1,
                $crawler->filter(sprintf('section[aria-labelledby="%s"] .chart-period-group', $heading))
            );
        }

        // Yearly movement and cash flow live inside those same cards and follow
        // the shared period, so they must not render a second selector.
        foreach (['yearly', 'yearlyCashflow'] as $kind) {
            $panels = $crawler->filter(sprintf('[data-transaction-chart-kind-value="%s"]', $kind));
            self::assertGreaterThan(0, $panels->count());
            self::assertCount(0, $panels->first()->filter('.chart-range'));
        }

        foreach (['monthly-types-heading', 'operations-heading', 'types-heading'] as $heading) {
            self::assertCount(
                0,
                $crawler->filter(sprintf('section[aria-labelledby="%s"] .chart-range', $heading))
            );
        }
    }

    /**
     * The doughnuts now show absolute money moved instead of transaction
     * counts, sharing one Stimulus controller and one currency per panel.
     */
    public function testHomeShowsOperationAndTypeValueCharts(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-mix-%s', uniqid()));
        $client->loginUser($user);

        $date = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))
            ->format('Y-m-10');
        $this->seedChartAccount($user, CurrencyEnum::BRL, [
            [$date, OperationEnum::CREDIT, 100.00],
            [$date, OperationEnum::CREDIT, 50.00],
            [$date, OperationEnum::DEBIT, 30.00],
        ]);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $operations = $this->transactionChartData($crawler, 'operations');
        self::assertSame('BRL', $operations['currency']);
        self::assertSame('R$', $operations['symbol']);
        self::assertSame(['Crédito', 'Débito'], $operations['labels']);
        self::assertSame([150.0, 30.0], array_map('floatval', $operations['values']));
        self::assertSame(['#10b981', '#ef4444'], $operations['colors']);
        self::assertSame('All time', $operations['period']);

        $types = $this->transactionChartData($crawler, 'types');
        self::assertSame([180.0], array_map('floatval', $types['values']));
        self::assertSame('All time', $types['period']);
    }

    public function testHomeShowsMonthlyMovementCharts(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-monthly-%s', uniqid()));
        $client->loginUser($user);

        $date = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))
            ->format('Y-m-10');
        $this->seedChartAccount($user, CurrencyEnum::BRL, [
            [$date, OperationEnum::CREDIT, 100.00],
            [$date, OperationEnum::DEBIT, 30.00],
        ]);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $monthly = $this->transactionChartData($crawler, 'monthly');
        self::assertSame('BRL', $monthly['currency']);
        self::assertSame([100.0], array_map('floatval', $monthly['credits']));
        self::assertSame([30.0], array_map('floatval', $monthly['debits']));
        self::assertSame([70.0], array_map('floatval', $monthly['net']));
        self::assertSame(0, $monthly['defaultRange']);
    }

    public function testHomeShowsMonthlyCashFlowChart(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-cashflow-%s', uniqid()));
        $client->loginUser($user);

        $date = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))
            ->format('Y-m-10');
        $this->seedChartAccount($user, CurrencyEnum::BRL, [
            [$date, OperationEnum::CREDIT, 100.00],
            [$date, OperationEnum::DEBIT, 30.00],
        ]);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $panel = $crawler->filter('section[aria-labelledby="cashflow-heading"] [data-transaction-chart-kind-value="cashflow"]');
        self::assertCount(1, $panel);

        $data = $this->transactionChartData($crawler, 'cashflow');
        self::assertSame('BRL', $data['currency']);
        self::assertSame([100.0], array_map('floatval', $data['credits']));
        self::assertSame([30.0], array_map('floatval', $data['debits']));
        self::assertSame([70.0], array_map('floatval', $data['net']));
        self::assertSame(0, $data['defaultRange']);
        $headerRange = $crawler->filter(
            'section[aria-labelledby="cashflow-heading"] .chart-period-group .chart-range__button[aria-pressed="true"]'
        );
        self::assertCount(1, $headerRange);
        self::assertSame('All', $headerRange->text());
    }

    public function testHomeShowsYearlyMovementAndCashFlowCharts(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-yearly-%s', uniqid()));
        $client->loginUser($user);

        $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
        $currentYear = (int) $now->format('Y');
        $previousYear = $currentYear - 1;
        $this->seedChartAccount($user, CurrencyEnum::BRL, [
            [sprintf('%d-10-10', $previousYear), OperationEnum::CREDIT, 100.00],
            [sprintf('%d-11-12', $previousYear), OperationEnum::DEBIT, 30.00],
            [sprintf('%d-01-10', $currentYear), OperationEnum::CREDIT, 200.00],
        ]);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $expectedLabels = [(string) $previousYear, (string) $currentYear];

        $yearly = $this->transactionChartData($crawler, 'yearly', 'BRL');
        self::assertSame($expectedLabels, $yearly['labels']);
        self::assertSame([100.0, 200.0], array_map('floatval', $yearly['credits']));
        self::assertSame([30.0, 0.0], array_map('floatval', $yearly['debits']));
        self::assertSame([70.0, 200.0], array_map('floatval', $yearly['net']));
        self::assertSame(12, $yearly['defaultRange']);
        self::assertSame(1, $yearly['defaultYears']);

        $cashFlow = $this->transactionChartData($crawler, 'yearlyCashflow', 'BRL');
        self::assertSame($expectedLabels, $cashFlow['labels']);
        self::assertSame([70.0, 200.0], array_map('floatval', $cashFlow['net']));

        foreach (['yearly', 'yearlyCashflow'] as $kind) {
            $panel = $crawler->filter(sprintf('[data-transaction-chart-kind-value="%s"]', $kind));
            self::assertCount(1, $panel);
            self::assertCount(0, $panel->filter('.chart-range'));
            self::assertStringContainsString('Last 1 year', $panel->filter('.chart-summary')->text());
        }
    }

    /**
     * The dashboard shows one currency at a time in both range-bearing cards.
     * Both panels stay in the DOM so the shared period selector still reaches
     * every chart, and neither currency's values leak into the other's payload.
     */
    public function testHomeUsesCurrencyTabsForMonthlyAndCashFlowCharts(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-currency-tabs-%s', uniqid()));
        $client->loginUser($user);

        $date = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))
            ->format('Y-m-10');
        $this->seedChartAccount($user, CurrencyEnum::BRL, [
            [$date, OperationEnum::CREDIT, 100.00],
            [$date, OperationEnum::DEBIT, 30.00],
        ]);
        $this->seedChartAccount($user, CurrencyEnum::USD, [
            [$date, OperationEnum::CREDIT, 90.00],
        ]);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.home-page .chart-period-group'));

        foreach ([
            ['monthly-heading', 'monthly-currency', 'monthly'],
            ['cashflow-heading', 'cashflow-currency', 'cashflow'],
        ] as [$heading, $prefix, $kind]) {
            $section = $crawler->filter(sprintf('section[aria-labelledby="%s"]', $heading));
            self::assertCount(1, $section->filter('[data-controller="chart-currency-tabs"]'));

            // Title, currency tabs and this card's single period selector share
            // one row; no copy is rendered behind each currency panel.
            $headingRow = $section->filter('.chart-heading-row');
            self::assertCount(1, $headingRow);
            self::assertCount(1, $headingRow->filter(sprintf('h2#%s', $heading)));
            self::assertCount(1, $headingRow->filter('[role="tablist"]'));

            $tabs = $headingRow->filter('[role="tab"]');
            self::assertCount(2, $tabs);
            self::assertSame('BRL', trim($tabs->eq(0)->text()));
            self::assertSame('USD', trim($tabs->eq(1)->text()));
            self::assertSame($prefix.'-tab-brl', $tabs->eq(0)->attr('id'));
            self::assertSame($prefix.'-panel-brl', $tabs->eq(0)->attr('aria-controls'));
            self::assertSame('true', $tabs->eq(0)->attr('aria-selected'));
            self::assertSame('false', $tabs->eq(1)->attr('aria-selected'));
            self::assertSame('0', $tabs->eq(0)->attr('tabindex'));
            self::assertSame('-1', $tabs->eq(1)->attr('tabindex'));
            self::assertStringContainsString('chart-tabs__tab--active', (string) $tabs->eq(0)->attr('class'));
            self::assertStringNotContainsString('chart-tabs__tab--active', (string) $tabs->eq(1)->attr('class'));
            self::assertStringContainsString('chart-currency-tabs#select', (string) $tabs->eq(0)->attr('data-action'));
            self::assertStringContainsString('chart-currency-tabs#navigate', (string) $tabs->eq(0)->attr('data-action'));

            $panels = $section->filter('[role="tabpanel"]');
            self::assertCount(2, $panels);
            self::assertNull($panels->eq(0)->attr('hidden'));
            self::assertNotNull($panels->eq(1)->attr('hidden'));
            self::assertSame($prefix.'-panel-usd', $panels->eq(1)->attr('id'));
            self::assertSame($prefix.'-tab-usd', $panels->eq(1)->attr('aria-labelledby'));

            $period = $headingRow->filter('.chart-period-group');
            self::assertCount(1, $period);
            self::assertNull($period->attr('data-currency'));
            self::assertGreaterThan(0, $period->filter('.chart-range__button')->count());
            self::assertStringContainsString(
                'chart-period#showRange',
                (string) $period->filter('.chart-range__button')->first()->attr('data-action')
            );
            self::assertSame(
                'All',
                $period->filter('.chart-range__button[aria-pressed="true"]')->text()
            );
            self::assertCount(0, $section->filter('.chart-period-group[data-currency]'));

            $brl = $this->transactionChartData($crawler, $kind, 'BRL');
            $usd = $this->transactionChartData($crawler, $kind, 'USD');

            self::assertSame('BRL', $brl['currency']);
            self::assertSame([100.0], array_map('floatval', $brl['credits']));
            self::assertSame([30.0], array_map('floatval', $brl['debits']));
            self::assertSame([70.0], array_map('floatval', $brl['net']));

            self::assertSame('USD', $usd['currency']);
            self::assertSame([90.0], array_map('floatval', $usd['credits']));
            self::assertSame([0.0], array_map('floatval', $usd['debits']));
            self::assertSame([90.0], array_map('floatval', $usd['net']));

            // Both yearly figures sit in the same currency panels and stay
            // split by currency, with no additional range buttons.
            $yearlyKind = 'monthly' === $kind ? 'yearly' : 'yearlyCashflow';
            $yearlyPanels = $section->filter(sprintf('[data-transaction-chart-kind-value="%s"]', $yearlyKind));
            self::assertCount(2, $yearlyPanels);
            self::assertCount(0, $yearlyPanels->filter('.chart-range'));

            // Monthly is the left column, yearly the right one for each currency.
            $pairs = $section->filter('.chart-pair');
            self::assertCount(2, $pairs);
            foreach ($pairs as $pairNode) {
                $items = (new Crawler($pairNode))->filter('.chart-pair__item');
                self::assertCount(2, $items);
                self::assertCount(1, $items->eq(0)->filter(sprintf('[data-transaction-chart-kind-value="%s"]', $kind)));
                self::assertCount(1, $items->eq(1)->filter(sprintf('[data-transaction-chart-kind-value="%s"]', $yearlyKind)));
            }

            $expectedYear = [substr($date, 0, 4)];
            $yearlyBrl = $this->transactionChartData($crawler, $yearlyKind, 'BRL');
            $yearlyUsd = $this->transactionChartData($crawler, $yearlyKind, 'USD');

            self::assertSame($expectedYear, $yearlyBrl['labels']);
            self::assertSame([100.0], array_map('floatval', $yearlyBrl['credits']));
            self::assertSame([30.0], array_map('floatval', $yearlyBrl['debits']));
            self::assertSame([70.0], array_map('floatval', $yearlyBrl['net']));

            self::assertSame($expectedYear, $yearlyUsd['labels']);
            self::assertSame([90.0], array_map('floatval', $yearlyUsd['credits']));
            self::assertSame([0.0], array_map('floatval', $yearlyUsd['debits']));
            self::assertSame([90.0], array_map('floatval', $yearlyUsd['net']));
        }
    }

    public function testHomeShowsMonthlyMovementByOperationTypeWithPicker(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-monthly-type-%s', uniqid()));
        $client->loginUser($user);

        $date = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))
            ->format('Y-m-10');
        $this->seedChartAccount($user, CurrencyEnum::BRL, [
            [$date, OperationEnum::CREDIT, 100.00],
            [$date, OperationEnum::DEBIT, 30.00],
        ]);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $panel = $crawler->filter('section[aria-labelledby="monthly-types-heading"] [data-controller="monthly-type-chart"]');
        self::assertCount(1, $panel);

        $data = json_decode(
            html_entity_decode((string) $panel->attr('data-monthly-type-chart-data-value'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            true,
            512,
            \JSON_THROW_ON_ERROR
        );
        self::assertSame('BRL', $data['currency']);
        self::assertCount(1, $data['types']);
        self::assertSame([130.0], array_map('floatval', $data['types'][0]['values']));

        $type = $data['types'][0]['type'];
        $buttons = $panel->filter('.chart-type-picker .chart-range__button');
        self::assertCount(1, $buttons);
        self::assertSame($type, trim($buttons->first()->text()));
        self::assertSame('true', $buttons->first()->attr('aria-pressed'));
    }

    /**
     * A debit is money out, so the activity card shows it negative — the same
     * direction the account balance sums with.
     */
    public function testHomeShowsDebitsAsNegativeAmounts(): void
    {
        $client = static::createClient();
        $username = sprintf('home-debit-%s', uniqid());
        $user = $this->createUser($username);
        $client->loginUser($user);

        $description = sprintf('DEBIT%s', strtoupper(substr(uniqid(), -6)));
        $this->attachTransactionTo($user, $description, OperationEnum::DEBIT, 250.00);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();

        $row = $crawler->filter('section[aria-labelledby="activity-heading"] .type-list__row')->reduce(
            static fn (Crawler $tr): bool => str_contains($tr->text(), $description)
        );
        self::assertCount(1, $row);
        self::assertStringContainsString('-250,00', $row->text());
    }

    /**
     * A user with no transactions still gets the empty state rather than a
     * broken card.
     */
    public function testHomeShowsEmptyActivityWhenNoTransactions(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser(sprintf('home-empty-%s', uniqid())));

        $client->request('GET', '/');

        // Scoped to the activity card: the chart cards carry their own empty
        // states, and assertSelectorTextContains reads only the first match.
        self::assertSelectorTextContains(
            'section[aria-labelledby="activity-heading"] .empty-state',
            'No recent activity.'
        );
    }

    /**
     * The server hands Chart.js one cumulative series per account from the
     * first transaction onward: an opening credit carries through the later
     * months, a debit lowers the line, and a later credit raises it. Stimulus
     * turns the JSON into an interactive chart on the client, so the data
     * attribute is the contract this test can verify.
     */
    public function testHomePlotsMonthEndBalancesPerAccount(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-chart-%s', uniqid()));
        $client->loginUser($user);

        $firstOfMonth = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))
            ->modify('first day of this month');
        $lastMonth = $firstOfMonth->modify('-1 month');
        $beforeWindow = $firstOfMonth->modify('-13 months');

        $account = $this->seedChartAccount($user, CurrencyEnum::BRL, [
            [$beforeWindow->format('Y-m-10'), OperationEnum::CREDIT, 1000.00],
            [$lastMonth->format('Y-m-15'), OperationEnum::DEBIT, 200.00],
            [$firstOfMonth->format('Y-m-05'), OperationEnum::CREDIT, 50.00],
        ]);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#chart-heading', 'Account value by month');
        $balancePanel = $crawler->filter('section[aria-labelledby="chart-heading"] .chart-panel')->first();
        self::assertSelectorTextContains(
            'section[aria-labelledby="chart-heading"] .chart-summary',
            'Last 12 months'
        );
        self::assertSame(
            '1Y',
            $balancePanel->filter('.chart-range__button[aria-pressed="true"]')->text(),
        );

        // Fourteen months of history: the year and all-time options are
        // offered, but the two-year window is not.
        $ranges = $balancePanel
            ->filter('.chart-range__button')->each(
                static fn (Crawler $button): string => $button->text()
            );
        self::assertContains('1Y', $ranges);
        self::assertContains('All', $ranges);
        self::assertNotContains('2Y', $ranges);
        self::assertNotContains('3Y', $ranges);
        self::assertNotContains('5Y', $ranges);

        $data = $this->panelData($crawler, 'Real (BRL)');
        self::assertSame('BRL', $data['currency']);
        self::assertSame('R$', $data['symbol']);
        // The server sends the whole history; the default 1Y view is sliced
        // client-side, so the data attribute holds all fourteen months.
        self::assertCount(14, $data['labels']);
        self::assertCount(1, $data['datasets']);

        $dataset = $data['datasets'][0];
        self::assertSame($account->getId(), $dataset['accountId']);
        self::assertSame($account->getName(), $dataset['label']);
        self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $dataset['color']);

        // Opening 1.000 carried through the twelve months before the debit,
        // then 800 after the debit, then 850 after the credit.
        self::assertSame(
            [...array_fill(0, 12, 1000.0), 800.0, 850.0],
            array_map(static fn ($value): float => (float) $value, $dataset['data']),
        );
    }

    /**
     * The colour chosen on the account edit form must be the one Chart.js draws:
     * the server passes it straight through in the dataset payload.
     */
    public function testHomeUsesTheAccountsSavedChartColor(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-color-%s', uniqid()));
        $client->loginUser($user);

        $date = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))
            ->format('Y-m-05');
        $this->seedChartAccount(
            $user,
            CurrencyEnum::BRL,
            [[$date, OperationEnum::CREDIT, 100.00]],
            '#ec4899',
        );

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $data = $this->panelData($crawler, 'Real (BRL)');
        self::assertSame('#ec4899', $data['datasets'][0]['color']);
    }

    public function testHomeShowsEmptyChartWhenNoTransactions(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser(sprintf('home-chart-empty-%s', uniqid())));

        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(
            'section[aria-labelledby="chart-heading"] .empty-state',
            'No account history yet.'
        );
    }

    /**
     * A BRL line and a USD line on the same axis would look comparable when
     * they are not, so each currency gets its own panel and scale.
     */
    public function testHomeKeepsCurrenciesOnSeparateChartPanels(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-chart-curr-%s', uniqid()));
        $client->loginUser($user);

        $date = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-05');
        $brl = $this->seedChartAccount($user, CurrencyEnum::BRL, [[$date, OperationEnum::CREDIT, 500.00]]);
        $usd = $this->seedChartAccount($user, CurrencyEnum::USD, [[$date, OperationEnum::CREDIT, 90.00]]);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        // Other cards now render their own panels, so scope this to balances.
        $balancePanels = $crawler->filter('section[aria-labelledby="chart-heading"] .chart-panel');
        self::assertCount(2, $balancePanels);

        $captions = implode(' | ', $balancePanels->each(
            static fn (Crawler $panel): string => $panel->filter('figcaption')->text()
        ));
        self::assertStringContainsString('Real (BRL)', $captions);
        self::assertStringContainsString('US Dollar (USD)', $captions);

        // Each panel carries only its own currency's accounts: a BRL value
        // must not leak into the USD panel or vice versa.
        $brlData = $this->panelData($crawler, 'Real (BRL)');
        $usdData = $this->panelData($crawler, 'US Dollar (USD)');

        self::assertSame('BRL', $brlData['currency']);
        self::assertSame('R$', $brlData['symbol']);
        self::assertSame([$brl->getId()], array_column($brlData['datasets'], 'accountId'));

        self::assertSame('USD', $usdData['currency']);
        self::assertSame('US$', $usdData['symbol']);
        self::assertSame([$usd->getId()], array_column($usdData['datasets'], 'accountId'));

        // Both accounts only have activity in the current month, so that is
        // the whole (one point) history.
        $usdValues = $usdData['datasets'][0]['data'];
        self::assertSame(90.0, (float) $usdValues[array_key_last($usdValues)]);
    }

    /**
     * Ranges are offered only when the ledger reaches that far back: five
     * years and nine months of history makes every option available, and the
     * whole history is sent to the browser for the All view.
     */
    public function testHomeOffersOnlyYearRangesCoveredByHistory(): void
    {
        $client = static::createClient();
        $user = $this->createUser(sprintf('home-chart-range-%s', uniqid()));
        $client->loginUser($user);

        $firstOfMonth = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))
            ->modify('first day of this month');
        $start = $firstOfMonth->modify('-65 months');

        $this->seedChartAccount($user, CurrencyEnum::BRL, [
            [$start->format('Y-m-10'), OperationEnum::CREDIT, 100.00],
        ]);

        $crawler = $client->request('GET', '/');

        $ranges = $crawler->filter('section[aria-labelledby="chart-heading"] .chart-panel')->first()
            ->filter('.chart-range__button')->each(
                static fn (Crawler $button): string => $button->text()
            );
        foreach (['3M', '6M', '1Y', '2Y', '3Y', '5Y', 'All'] as $expected) {
            self::assertContains($expected, $ranges);
        }

        $data = $this->panelData($crawler, 'Real (BRL)');
        self::assertCount(66, $data['labels'], 'One point per month from the first transaction to now');
        self::assertSame(100.0, (float) $data['datasets'][0]['data'][0]);
        self::assertSame(100.0, (float) $data['datasets'][0]['data'][65]);
        self::assertSelectorTextContains(
            'section[aria-labelledby="chart-heading"] .chart-summary',
            'Last 12 months'
        );
    }

    /**
     * Reads the JSON a chart panel hands to its Stimulus controller, selecting
     * the panel by currency title.
     *
     * @return array<string, mixed>
     */
    private function panelData(Crawler $crawler, string $title): array
    {
        // Monthly/operation/type charts also render .chart-panel, so restrict
        // the lookup to the balance card before matching the caption.
        $panel = $crawler->filter('section[aria-labelledby="chart-heading"] .chart-panel')->reduce(
            static fn (Crawler $panel): bool => str_contains($panel->filter('figcaption')->text(), $title)
        );
        self::assertCount(1, $panel);

        $json = $panel->attr('data-balance-chart-data-value');
        self::assertNotNull($json);

        return json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * Reads the JSON handed to one of the small transaction charts. When a
     * currency is given, that chart is selected from the per-currency panels
     * rendered behind the dashboard's tabs.
     *
     * @return array<string, mixed>
     */
    private function transactionChartData(Crawler $crawler, string $kind, ?string $currency = null): array
    {
        $matches = [];
        $panels = $crawler->filter(sprintf('[data-transaction-chart-kind-value="%s"]', $kind));
        foreach ($panels as $node) {
            $panel = new Crawler($node);
            $json = $panel->attr('data-transaction-chart-data-value');
            self::assertNotNull($json);

            $data = json_decode(
                html_entity_decode($json, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                true,
                512,
                \JSON_THROW_ON_ERROR
            );
            if (null === $currency || ($data['currency'] ?? null) === $currency) {
                $matches[] = $data;
            }
        }

        self::assertCount(1, $matches);

        return $matches[0];
    }

    /**
     * Creates one account and one transaction per [date, operation, amount]
     * row. Re-fetches the account after clear() so the caller gets a detached
     * entity with a usable id, the same pattern as attachTransactionTo().
     *
     * @param list<array{0: string, 1: OperationEnum, 2: float}> $movements
     */
    private function seedChartAccount(
        User $owner,
        CurrencyEnum $currency,
        array $movements,
        ?string $color = null,
    ): Account {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        $user = $em->getRepository(User::class)->find($owner->getId());
        \assert($user instanceof User);

        $account = new Account();
        $account->setUser($user);
        $account->setName(sprintf('CHART%s', strtoupper(substr(uniqid(), -6))));
        $account->setCurrency($currency);
        if (null !== $color) {
            $account->setColor($color);
        }
        $em->persist($account);
        $em->flush();

        $operationType = $em->getRepository(OperationType::class)->findOneBy([], ['id' => 'ASC']);
        if (!$operationType instanceof OperationType) {
            $operationType = new OperationType();
            $operationType->setType(sprintf('CHARTX%s', strtoupper(substr(uniqid(), -6))));
            $em->persist($operationType);
            $em->flush();
        }

        foreach ($movements as [$date, $operation, $amount]) {
            $transaction = new Transaction();
            $transaction->setUser($user);
            $transaction->setAccount($account);
            $transaction->setOperationType($operationType);
            $transaction->setOperation($operation);
            $transaction->setMovement(new \DateTimeImmutable($date));
            $transaction->setLiquidation(new \DateTimeImmutable($date));
            $transaction->setDescription(sprintf('Chart %s', $date));
            $transaction->setTotalPrice($amount);
            $em->persist($transaction);
        }

        $em->flush();
        $em->clear();

        $saved = $em->getRepository(Account::class)->find($account->getId());
        \assert($saved instanceof Account);

        return $saved;
    }

    /**
     * Builds one transaction owned by $owner. Every entity is re-fetched after
     * each flush: $em->clear() detaches anything fetched before it, and a
     * detached association looks like an unmanaged new entity to persist().
     */
    private function attachTransactionTo(
        User $owner,
        string $description,
        OperationEnum $operation = OperationEnum::CREDIT,
        float $totalPrice = 100.00,
    ): void {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        $user = $em->getRepository(User::class)->find($owner->getId());
        \assert($user instanceof User);

        $account = new Account();
        $account->setUser($user);
        $account->setName(sprintf('HACC%s', strtoupper(substr(uniqid(), -6))));
        $account->setCurrency(CurrencyEnum::BRL);
        $em->persist($account);
        $em->flush();
        $em->clear();

        $user = $em->getRepository(User::class)->find($owner->getId());
        $account = $em->getRepository(Account::class)->find($account->getId());
        $operationType = $em->getRepository(OperationType::class)->findOneBy([], ['id' => 'ASC']);
        if (!$operationType instanceof OperationType) {
            $operationType = new OperationType();
            $operationType->setType(sprintf('HOMEX%s', strtoupper(substr(uniqid(), -6))));
            $em->persist($operationType);
            $em->flush();
            $em->clear();
            $operationType = $em->getRepository(OperationType::class)->find($operationType->getId());
        }

        \assert($user instanceof User);
        \assert($account instanceof Account);
        \assert($operationType instanceof OperationType);

        $transaction = new Transaction();
        $transaction->setUser($user);
        $transaction->setAccount($account);
        $transaction->setOperationType($operationType);
        $transaction->setOperation($operation);
        $transaction->setMovement(new \DateTimeImmutable('2026-10-15'));
        $transaction->setLiquidation(new \DateTimeImmutable('2026-10-17'));
        $transaction->setDescription($description);
        $transaction->setTotalPrice($totalPrice);

        $em->persist($transaction);
        $em->flush();
        $em->clear();
    }

    private function createUser(string $username): User
    {
        $container = static::getContainer();
        $user = new User();
        $user->setEmail(sprintf('%s@example.com', $username));
        $user->setUsername($username);
        $user->setPassword(
            $container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'password-123')
        );

        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();

        return $user;
    }
}
