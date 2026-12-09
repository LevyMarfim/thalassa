<?php
// src/Controller/Settings/TickerSettingsController.php

namespace App\Controller\Settings;

use App\Entity\Ticker;
use App\Form\TickerFormType;
use App\Repository\TickerRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Tickers are a shared, app-wide vocabulary rather than per-user data, so only
 * administrators can change them.
 */
#[Route('/settings/tickers')]
#[IsGranted('ROLE_ADMIN')]
final class TickerSettingsController extends AbstractController
{
    #[Route('', name: 'app_settings_tickers', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        EntityManagerInterface $entityManager,
        TickerRepository $tickerRepository,
    ): Response {
        $form = $this->createForm(TickerFormType::class, new Ticker());
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($form->getData());
            $entityManager->flush();
            $this->addFlash('success', 'Ticker added.');

            return $this->redirectToRoute('app_settings_tickers');
        }

        return $this->render('settings/tickers.html.twig', [
            'form' => $form,
            'tickers' => $tickerRepository->findBy([], ['ticker' => 'ASC']),
        ]);
    }

    #[Route('/{id}/edit', name: 'app_settings_ticker_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        Ticker $ticker,
        EntityManagerInterface $entityManager,
    ): Response {
        $form = $this->createForm(TickerFormType::class, $ticker);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();
            $this->addFlash('success', 'Ticker updated.');

            return $this->redirectToRoute('app_settings_tickers');
        }

        return $this->render('settings/ticker_edit.html.twig', [
            'ticker' => $ticker,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/delete', name: 'app_settings_ticker_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        Ticker $ticker,
        EntityManagerInterface $entityManager,
        TickerRepository $tickerRepository,
    ): Response {
        if (!$this->isCsrfTokenValid('delete-ticker', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        // ticker_id is nullable with a NO ACTION FK. A ticker that a
        // transaction still references cannot be deleted, so report it instead
        // of letting the database raise a raw 500.
        $inUse = $tickerRepository->countTransactions($ticker);
        if ($inUse > 0) {
            $this->addFlash('error', sprintf(
                '“%s” is used by %d transaction%s and cannot be removed. Reassign %s first.',
                $ticker->getTicker(),
                $inUse,
                1 === $inUse ? '' : 's',
                1 === $inUse ? 'it' : 'them'
            ));

            return $this->redirectToRoute('app_settings_tickers');
        }

        $entityManager->remove($ticker);
        $entityManager->flush();
        $this->addFlash('success', 'Ticker removed.');

        return $this->redirectToRoute('app_settings_tickers');
    }
}
