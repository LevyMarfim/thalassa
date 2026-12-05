<?php
// src/Controller/TransactionController.php

namespace App\Controller;

use App\Chart\TransactionChartBuilder;
use App\Dto\OfxDraft;
use App\Dto\OfxUpload;
use App\Dto\TransactionFilter;
use App\Entity\Account;
use App\Entity\OperationType;
use App\Entity\Ticker;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\CurrencyEnum;
use App\Form\OfxReviewFormType;
use App\Form\OfxUploadFormType;
use App\Form\TransactionFilterType;
use App\Form\TransactionFormType;
use App\Ofx\InvalidOfxFile;
use App\Ofx\OfxDraftStore;
use App\Ofx\OfxDuplicateDetector;
use App\Ofx\OfxImporter;
use App\Ofx\OfxParser;
use App\Repository\AccountRepository;
use App\Repository\OperationTypeRepository;
use App\Repository\TickerRepository;
use App\Repository\TransactionRepository;
use App\Transaction\OperationTypePredictor;
use Doctrine\ORM\EntityManagerInterface;
use SortDirection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/transactions')]
final class TransactionController extends AbstractController
{
    #[Route('', name: 'app_transactions', methods: ['GET'])]
    public function index(
        Request $request,
        AccountRepository $accountRepository,
        TransactionRepository $transactionRepository,
        TransactionChartBuilder $chartBuilder,
    ): Response {
        $user = $this->getUser();
        \assert($user instanceof User);

        $filter = new TransactionFilter();

        // Backwards-compatible ?account= link from the accounts list. It seeds
        // the filter form; submitting the form itself produces
        // transaction_filter[account]=… instead.
        if ($request->query->has('account')) {
            $filter->setAccount($this->resolveAccount($request, $accountRepository, $user));
        }

        $filterForm = $this->createForm(TransactionFilterType::class, $filter, ['user' => $user]);
        $filterForm->handleRequest($request);

        // Carried into edit/delete links so those round-trips can return to
        // exactly this filtered view instead of the full ledger.
        $listQuery = $this->listQuery($request);

        $transactions = $transactionRepository->findByUser($user, $filter);

        // The summary strip follows the same filter as the table and charts.
        $currencySummaries = [];
        foreach ($transactionRepository->findTotalsByUser($user, $filter) as $total) {
            $currency = CurrencyEnum::from($total['currency']);
            $currencySummaries[] = [
                'currency' => $currency,
                'symbol' => $currency->symbol(),
                'total' => $total['total'],
                'count' => $total['count'],
            ];
        }

        // Charts follow the same filter as the table and summary strip. The
        // monthly chart receives the full filtered history and lets the browser
        // pick the visible range; the yearly chart beneath it follows that same
        // range, rounded to whole years. The type chart keeps at most seven slices.
        $monthlyActivity = $transactionRepository->findMonthlyActivityByUser($user, $filter);
        $monthlyCharts = $chartBuilder->buildMonthly(
            $monthlyActivity['months'],
            $monthlyActivity['rows'],
        );
        $yearlyCharts = $chartBuilder->buildYearly(
            $monthlyActivity['months'],
            $monthlyActivity['rows'],
        );

        // Both cards share one payload, so each heading gets a single selector
        // for both currencies instead of a button set behind every tab.
        $monthlyPeriodMonths = 0;
        foreach ($monthlyCharts as $series) {
            $monthlyPeriodMonths = max($monthlyPeriodMonths, \count($series['labels']));
        }
        $monthlyPeriodChart = $monthlyCharts[0] ?? null;

        $typeCharts = $chartBuilder->buildTypeValueMix(
            $transactionRepository->findOperationTypeTotalsByUser($user, $filter),
            $filter->isActive(),
        );

        return $this->render('transactions/index.html.twig', [
            'filterForm' => $filterForm,
            'filter' => $filter,
            'listQuery' => $listQuery,
            'transactions' => $transactions,
            'filteredAccount' => $filter->getAccount(),
            'transactionCount' => $transactionRepository->countByUser($user, $filter),
            'currencySummaries' => $currencySummaries,
            'monthlyCharts' => $monthlyCharts,
            'yearlyCharts' => $yearlyCharts,
            'monthlyPeriodChart' => $monthlyPeriodChart,
            'monthlyPeriodMonths' => $monthlyPeriodMonths,
            'typeCharts' => $typeCharts,
        ]);
    }

    #[Route('/new', name: 'app_transactions_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        AccountRepository $accountRepository,
        OperationTypeRepository $operationTypeRepository,
        OperationTypePredictor $operationTypePredictor,
    ): Response {
        $user = $this->getUser();
        \assert($user instanceof User);

        // Arriving from a filtered list pre-selects that account; the query
        // parameter is also used below to return to the same filtered view.
        $account = null;
        if ($request->query->has('account')) {
            $account = $this->resolveAccount($request, $accountRepository, $user);
        }

        $transaction = new Transaction();
        $transaction->setUser($user);
        if (null !== $account) {
            $transaction->setAccount($account);
        }

        $form = $this->createForm(TransactionFormType::class, $transaction, [
            // A blank liquidation date falls back to the movement date.
            'fill_liquidation_from_movement' => true,
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($transaction);
            $entityManager->flush();
            $this->addFlash('success', 'Transaction added.');

            // Stay on the filtered view rather than dumping the user back on
            // the full list they just navigated away from.
            return $this->redirectToRoute(
                'app_transactions',
                null === $account ? [] : ['account' => $account->getId()]
            );
        }

        // A separate form posts to its own action so the file never travels
        // through (or competes with) the manual transaction form. OFX rows fall
        // back to Transferência when their description does not suggest a type.
        $operationTypes = $this->operationTypeChoices($operationTypeRepository);
        $defaultOperationType = $operationTypePredictor->resolveType('Transferência', $operationTypes);

        $uploadForm = $this->createForm(
            OfxUploadFormType::class,
            new OfxUpload($account, $defaultOperationType),
            [
                'user' => $user,
                'operation_types' => $operationTypes,
            ],
        );

        return $this->render('transactions/new.html.twig', [
            'form' => $form,
            'uploadForm' => $uploadForm,
            'operationTypeRules' => $operationTypePredictor->rulesFor($operationTypes),
            // Carries the incoming account filter through the "Back" link so
            // leaving the form returns to the same filtered list.
            'filteredAccount' => $account,
        ]);
    }

    /**
     * Upload parses into a session-backed draft; no ledger row is written until
     * the user reviews every line and approves it.
     */
    #[Route('/ofx/upload', name: 'app_transactions_ofx_upload', methods: ['POST'])]
    public function ofxUpload(
        Request $request,
        AccountRepository $accountRepository,
        OperationTypeRepository $operationTypeRepository,
        TickerRepository $tickerRepository,
        OfxParser $parser,
        OfxDraftStore $draftStore,
        OfxDuplicateDetector $duplicateDetector,
        OperationTypePredictor $operationTypePredictor,
    ): Response {
        $user = $this->getUser();
        \assert($user instanceof User);

        $account = null;
        if ($request->query->has('account')) {
            $account = $this->resolveAccount($request, $accountRepository, $user);
        }

        $operationTypes = $this->operationTypeChoices($operationTypeRepository);
        $upload = new OfxUpload($account);
        $form = $this->createForm(OfxUploadFormType::class, $upload, [
            'user' => $user,
            'operation_types' => $operationTypes,
        ]);
        $form->handleRequest($request);

        $returnAccount = $upload->account?->getId();
        if (!$form->isSubmitted() || !$form->isValid()) {
            foreach ($form->getErrors(true) as $error) {
                $this->addFlash('error', (string) $error->getMessage());
            }

            return $this->redirectToNew($returnAccount);
        }

        \assert(null !== $upload->file);
        \assert(null !== $upload->account);
        if ($upload->account->getUser()?->getId() !== $user->getId()) {
            throw $this->createNotFoundException('Account not found.');
        }

        try {
            $contents = file_get_contents($upload->file->getPathname());
            if (false === $contents) {
                throw new InvalidOfxFile('The uploaded file could not be read.');
            }

            $statement = $parser->parse($contents, (string) $upload->operationTypeName);
            if ([] === $statement->lines) {
                throw new InvalidOfxFile('No transactions were found in this OFX statement.');
            }

            // Suggest the operation type from the description. The upload
            // form's type is only the fallback; every row remains editable and
            // needs an explicit Approve/Skip decision before it is written.
            foreach ($statement->lines as $line) {
                $line->operationTypeName = $operationTypePredictor->predict(
                    (string) $line->description,
                    $operationTypes,
                ) ?? (string) $upload->operationTypeName;

                // Only symbols already in the ledger are attached. An unknown
                // ticker stays available in the description for the user to
                // read, but never creates a new ticker behind their back.
                if (null === $line->tickerSymbol || '' === $line->tickerSymbol) {
                    continue;
                }

                $ticker = $tickerRepository->findOneBy([
                    'ticker' => strtoupper(trim($line->tickerSymbol)),
                ]);
                $line->tickerSymbol = $ticker instanceof Ticker ? (string) $ticker->getTicker() : null;
            }
        } catch (InvalidOfxFile $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToNew($returnAccount);
        }

        $account = $upload->account;
        $draft = new OfxDraft(
            token: bin2hex(random_bytes(16)),
            userId: $user->getId() ?? 0,
            accountId: (int) $account->getId(),
            accountName: (string) $account->getName(),
            accountCurrency: $account->getCurrency()?->value ?? '',
            filename: $upload->file->getClientOriginalName(),
            statementCurrency: $statement->currency,
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            lines: $statement->lines,
            unmappedKinds: $statement->unmappedKinds,
        );
        $duplicateDetector->mark($draft, $user, $account);
        $draftStore->save($draft);

        return $this->redirectToRoute('app_transactions_ofx_review', ['token' => $draft->token]);
    }

    /**
     * Every row must carry an explicit Approve/Skip decision before the form
     * validates, so a half-reviewed statement can never be imported.
     */
    #[Route(
        '/ofx/{token}/review',
        name: 'app_transactions_ofx_review',
        requirements: ['token' => '[A-Za-z0-9_-]{32}'],
        methods: ['GET', 'POST'],
    )]
    public function ofxReview(
        string $token,
        Request $request,
        OperationTypeRepository $operationTypeRepository,
        TickerRepository $tickerRepository,
        OfxDraftStore $draftStore,
        OfxImporter $importer,
    ): Response {
        $user = $this->getUser();
        \assert($user instanceof User);

        $draft = $draftStore->find($token, $user->getId() ?? 0);
        if (null === $draft) {
            throw $this->createNotFoundException('OFX import not found.');
        }

        $form = $this->createForm(OfxReviewFormType::class, $draft, [
            'operation_types' => $this->operationTypeChoices($operationTypeRepository),
            'tickers' => $this->tickerChoices($tickerRepository),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if ($form->isValid()) {
                $inserted = $importer->import($draft);
                $draftStore->remove($token);

                if (0 === $inserted) {
                    $this->addFlash('info', 'No transactions were imported.');
                } else {
                    $this->addFlash('success', sprintf('%d transaction(s) imported from OFX.', $inserted));
                }

                return $this->redirectToRoute('app_transactions', ['account' => $draft->accountId]);
            }

            // Keep the user's edits and decisions so a validation error does
            // not send them back to the beginning of a long review.
            $draftStore->save($draft);
        }

        return $this->render('transactions/ofx_review.html.twig', [
            'draft' => $draft,
            'form' => $form,
            'token' => $token,
            'currencyMismatch' => null !== $draft->statementCurrency
                && '' !== $draft->accountCurrency
                && strtoupper($draft->statementCurrency) !== strtoupper($draft->accountCurrency),
        ]);
    }

    #[Route(
        '/ofx/{token}/cancel',
        name: 'app_transactions_ofx_cancel',
        requirements: ['token' => '[A-Za-z0-9_-]{32}'],
        methods: ['POST'],
    )]
    public function ofxCancel(
        string $token,
        Request $request,
        OfxDraftStore $draftStore,
    ): Response {
        $user = $this->getUser();
        \assert($user instanceof User);

        $draft = $draftStore->find($token, $user->getId() ?? 0);
        if (null === $draft) {
            throw $this->createNotFoundException('OFX import not found.');
        }

        if (!$this->isCsrfTokenValid('cancel-ofx-import', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $draftStore->remove($token);
        $this->addFlash('info', 'OFX import cancelled.');

        return $this->redirectToNew($draft->accountId);
    }

    #[Route('/{id}/edit', name: 'app_transactions_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        Transaction $transaction,
        EntityManagerInterface $entityManager,
    ): Response {
        $this->denyAccessUnlessOwned($transaction);

        // The edit link, form action and final redirect all carry the same
        // filter query, so saving (or cancelling) returns to the user's view.
        $listQuery = $this->listQuery($request);

        $form = $this->createForm(TransactionFormType::class, $transaction);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();
            $this->addFlash('success', 'Transaction updated.');

            return $this->redirectToRoute('app_transactions', $listQuery);
        }

        return $this->render('transactions/edit.html.twig', [
            'transaction' => $transaction,
            'form' => $form,
            'listQuery' => $listQuery,
        ]);
    }

    #[Route('/{id}/delete', name: 'app_transactions_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        Transaction $transaction,
        EntityManagerInterface $entityManager,
    ): Response {
        $this->denyAccessUnlessOwned($transaction);

        if (!$this->isCsrfTokenValid('delete-transaction', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $listQuery = $this->listQuery($request);

        $entityManager->remove($transaction);
        $entityManager->flush();
        $this->addFlash('success', 'Transaction removed.');

        return $this->redirectToRoute('app_transactions', $listQuery);
    }

    /**
     * @return array<string, string> label => value
     */
    private function operationTypeChoices(OperationTypeRepository $repository): array
    {
        $types = $repository->createQueryBuilder('o')
            ->orderBy('LOWER(o.type)', SortDirection::Ascending)
            ->addOrderBy('o.type', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $choices = [];
        foreach ($types as $type) {
            \assert($type instanceof OperationType);
            $name = (string) $type->getType();
            $choices[$name] = $name;
        }

        return $choices;
    }

    /**
     * @return array<string, string> value => label
     */
    private function tickerChoices(TickerRepository $repository): array
    {
        $choices = [];
        foreach ($repository->findBy([], ['ticker' => 'ASC']) as $ticker) {
            \assert($ticker instanceof Ticker);
            $label = sprintf(
                '%s · %s',
                $ticker->getTicker(),
                $ticker->getName() ?? '',
            );
            $choices[$label] = (string) $ticker->getTicker();
        }

        return $choices;
    }

    private function redirectToNew(?int $accountId): Response
    {
        return $this->redirectToRoute(
            'app_transactions_new',
            null === $accountId ? [] : ['account' => $accountId],
        );
    }

    /**
     * The filter parameters worth carrying through an edit/delete round-trip.
     * Both the legacy ?account= link and the filter form's nested
     * transaction_filter[...] values are preserved; unrelated query keys are
     * dropped so they cannot leak into the redirected listing.
     *
     * @return array<string, mixed>
     */
    private function listQuery(Request $request): array
    {
        $query = $request->query->all();
        $params = [];

        if (isset($query['account']) && \is_scalar($query['account'])) {
            $params['account'] = $query['account'];
        }

        if (isset($query['transaction_filter']) && \is_array($query['transaction_filter'])) {
            $params['transaction_filter'] = $query['transaction_filter'];
        }

        return $params;
    }

    /**
     * Resolves the optional ?account= quick filter. Anything that is not an
     * account of the current user is a 404 — never a 403, which would confirm
     * the id exists.
     */
    private function resolveAccount(Request $request, AccountRepository $accountRepository, User $user): Account
    {
        $raw = $request->query->get('account');
        $account = \is_string($raw) && ctype_digit($raw)
            ? $accountRepository->find((int) $raw)
            : null;

        if (!$account instanceof Account || $account->getUser()?->getId() !== $user->getId()) {
            throw $this->createNotFoundException('Account not found.');
        }

        return $account;
    }

    /**
     * The {id} route param is an unauthenticated handle on someone else's row,
     * so ownership is checked explicitly rather than relying on the query scope.
     * 404 (not 403) so we do not confirm that the id exists at all.
     */
    private function denyAccessUnlessOwned(Transaction $transaction): void
    {
        if ($transaction->getUser()?->getId() !== $this->getUser()?->getId()) {
            throw $this->createNotFoundException('Transaction not found.');
        }
    }
}
