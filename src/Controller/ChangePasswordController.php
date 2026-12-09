<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Form\ChangePasswordFormType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Lets an account with a temporary password choose its own password. The
 * RequirePasswordChange listener sends every other request here until the flag
 * is cleared.
 */
final class ChangePasswordController extends AbstractController
{
    #[Route('/change-password', name: 'app_change_password')]
    public function change(
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
        Security $security,
    ): Response {
        $user = $this->getUser();
        \assert($user instanceof User);

        if (!$user->mustChangePassword()) {
            return $this->redirectToRoute('app_home');
        }

        $form = $this->createForm(ChangePasswordFormType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (!$passwordHasher->isPasswordValid($user, (string) $form->get('currentPassword')->getData())) {
                $form->get('currentPassword')->addError(new FormError('The current password is incorrect.'));
            } else {
                $user->setPassword($passwordHasher->hashPassword($user, (string) $form->get('newPassword')->getData()));
                $user->setMustChangePassword(false);
                $entityManager->flush();
                // The token stores the old password hash, so sign this session
                // in again with the fresh one before the next request refreshes
                // the user and logs it out.
                $security->login($user, 'form_login');
                $this->addFlash('success', 'Your password has been updated.');

                return $this->redirectToRoute('app_home');
            }
        }

        return $this->render('security/change_password.html.twig', [
            'form' => $form,
        ]);
    }
}
