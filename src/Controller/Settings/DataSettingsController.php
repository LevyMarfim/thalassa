<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Backup\DatabaseDump;
use App\Dto\DatabaseDumpImport;
use App\Dto\UserDataImport;
use App\Entity\User;
use App\Form\DatabaseDumpImportFormType;
use App\Form\UserDataImportFormType;
use App\Repository\AccountRepository;
use App\Repository\TransactionRepository;
use App\Transfer\InvalidUserDataFile;
use App\Transfer\UserDataExporter;
use App\Transfer\UserDataImporter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Export and import of a user's own data. The JSON import replaces the user's
 * accounts and transactions and restores the profile the file carries.
 *
 * Administrators also get a full pg_dump and a restore that replaces the whole
 * public schema. Those two actions are deliberately not scoped to one user.
 */
#[Route('/settings/data')]
final class DataSettingsController extends AbstractController
{
    #[Route('', name: 'app_settings_data', methods: ['GET'])]
    public function index(
        AccountRepository $accountRepository,
        TransactionRepository $transactionRepository,
    ): Response {
        return $this->renderPage(
            $this->currentUser(),
            $this->createImportForm(),
            $this->createDatabaseDumpForm(),
            $accountRepository,
            $transactionRepository,
        );
    }

    #[Route('/export', name: 'app_settings_data_export', methods: ['GET'])]
    public function export(UserDataExporter $exporter): Response
    {
        $filename = sprintf('thalassa-export-%s.json', (new \DateTimeImmutable())->format('Ymd-His'));

        return new Response($exporter->toJson($this->currentUser()), Response::HTTP_OK, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
        ]);
    }

    #[Route('/import', name: 'app_settings_data_import', methods: ['POST'])]
    public function import(
        Request $request,
        UserDataImporter $importer,
        AccountRepository $accountRepository,
        TransactionRepository $transactionRepository,
        EntityManagerInterface $entityManager,
        Security $security,
    ): Response {
        $user = $this->currentUser();
        $form = $this->createImportForm();
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderPage(
                $user,
                $form,
                $this->createDatabaseDumpForm(),
                $accountRepository,
                $transactionRepository,
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $data = $form->getData();
        \assert($data instanceof UserDataImport);
        $file = $data->file;
        \assert($file instanceof UploadedFile);

        $json = file_get_contents($file->getPathname());
        if (false === $json) {
            $form->addError(new FormError('The file could not be read.'));

            return $this->renderPage(
                $user,
                $form,
                $this->createDatabaseDumpForm(),
                $accountRepository,
                $transactionRepository,
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $result = $importer->import($user, $json);
        } catch (InvalidUserDataFile $exception) {
            $form->addError(new FormError($exception->getMessage()));

            return $this->renderPage(
                $user,
                $form,
                $this->createDatabaseDumpForm(),
                $accountRepository,
                $transactionRepository,
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        // Import can change the username or password. Rebuild the session
        // token from the fresh row so the context listener does not
        // deauthenticate the request that follows this redirect.
        $entityManager->clear();
        $freshUser = $entityManager->find(User::class, $user->getId());
        if ($freshUser instanceof User) {
            $security->login($freshUser, 'form_login');
        }

        $this->addFlash('success', sprintf(
            'Imported %d account(s) and %d transaction(s).',
            $result->accounts,
            $result->transactions,
        ));

        return $this->redirectToRoute('app_settings_data');
    }

    #[Route('/database/export', name: 'app_settings_data_database_export', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function exportDatabase(DatabaseDump $databaseDump): Response
    {
        set_time_limit(0);

        $path = $databaseDump->dump();
        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            sprintf('thalassa-database-%s.sql', (new \DateTimeImmutable())->format('Ymd-His')),
        );
        $response->headers->set('Content-Type', 'application/sql; charset=UTF-8');
        $response->deleteFileAfterSend(true);

        return $response;
    }

    #[Route('/database/restore', name: 'app_settings_data_database_restore', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function restoreDatabase(
        Request $request,
        DatabaseDump $databaseDump,
        AccountRepository $accountRepository,
        TransactionRepository $transactionRepository,
        EntityManagerInterface $entityManager,
        Security $security,
        LoggerInterface $logger,
    ): Response {
        $user = $this->currentUser();
        $form = $this->createDatabaseDumpForm();
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderPage(
                $user,
                $this->createImportForm(),
                $form,
                $accountRepository,
                $transactionRepository,
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $data = $form->getData();
        \assert($data instanceof DatabaseDumpImport);
        $file = $data->file;
        \assert($file instanceof UploadedFile);

        set_time_limit(0);

        try {
            $databaseDump->restore($file->getPathname());
        } catch (\Throwable $exception) {
            // psql output can contain row data, so log it instead of showing it.
            $logger->error('Database restore failed.', ['exception' => $exception]);

            $form->addError(new FormError(
                'The database dump could not be restored. Check the application log for details.',
            ));

            return $this->renderPage(
                $user,
                $this->createImportForm(),
                $form,
                $accountRepository,
                $transactionRepository,
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        // The restore replaces every row, so the identity map and the session
        // refer to objects that no longer exist. A dump from this account
        // still contains the current user, and re-login keeps the request after
        // the redirect authenticated. A dump without it sends the admin to the
        // login page on the next request.
        $entityManager->clear();
        $freshUser = $entityManager->find(User::class, $user->getId());
        if (!$freshUser instanceof User) {
            return $this->redirectToRoute('app_login');
        }

        $security->login($freshUser, 'form_login');
        $this->addFlash('success', 'Database restored.');

        return $this->redirectToRoute('app_settings_data');
    }

    private function createImportForm(): FormInterface
    {
        return $this->createForm(UserDataImportFormType::class, new UserDataImport());
    }

    private function createDatabaseDumpForm(): FormInterface
    {
        return $this->createForm(DatabaseDumpImportFormType::class, new DatabaseDumpImport());
    }

    private function renderPage(
        User $user,
        FormInterface $importForm,
        FormInterface $databaseDumpForm,
        AccountRepository $accountRepository,
        TransactionRepository $transactionRepository,
        int $status = Response::HTTP_OK,
    ): Response {
        $response = $this->render('settings/data.html.twig', [
            'importForm' => $importForm,
            'databaseDumpForm' => $databaseDumpForm,
            'accountCount' => \count($accountRepository->findByUser($user)),
            'transactionCount' => $transactionRepository->countByUser($user),
        ]);
        $response->setStatusCode($status);

        return $response;
    }

    private function currentUser(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }
}
