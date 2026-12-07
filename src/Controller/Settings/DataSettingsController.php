<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Dto\UserDataImport;
use App\Entity\User;
use App\Form\UserDataImportFormType;
use App\Repository\AccountRepository;
use App\Repository\TransactionRepository;
use App\Transfer\InvalidUserDataFile;
use App\Transfer\UserDataExporter;
use App\Transfer\UserDataImporter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Export and import of a user's own data. The export is a JSON file; the import
 * replaces the user's accounts and transactions and restores the profile that
 * the file carries.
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

    private function createImportForm(): FormInterface
    {
        return $this->createForm(UserDataImportFormType::class, new UserDataImport());
    }

    private function renderPage(
        User $user,
        FormInterface $form,
        AccountRepository $accountRepository,
        TransactionRepository $transactionRepository,
        int $status = Response::HTTP_OK,
    ): Response {
        $response = $this->render('settings/data.html.twig', [
            'importForm' => $form,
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
