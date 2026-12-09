<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Form\UserEditFormType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Lists the accounts registered in the application and lets administrators
 * edit them, including their own account.
 */
#[Route('/settings/users')]
#[IsGranted('ROLE_ADMIN')]
final class UserSettingsController extends AbstractController
{
    #[Route('', name: 'app_settings_users', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager): Response
    {
        return $this->render('settings/users.html.twig', [
            'users' => $entityManager->getRepository(User::class)->findBy([], ['username' => 'ASC']),
        ]);
    }

    #[Route('/{id}/edit', name: 'app_settings_user_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        User $user,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
        Security $security,
    ): Response {
        $currentUser = $this->getUser();
        \assert($currentUser instanceof User);
        $editingSelf = $user->getId() === $currentUser->getId();

        $form = $this->createForm(UserEditFormType::class, $user);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // getRoles() appends ROLE_USER, which this form does not manage.
            // Keep any other stored roles so the form only toggles ROLE_ADMIN.
            $roles = array_values(array_diff($user->getRoles(), ['ROLE_USER', 'ROLE_ADMIN']));
            if ('ROLE_ADMIN' === $form->get('role')->getData()) {
                $roles[] = 'ROLE_ADMIN';
            }
            $user->setRoles($roles);

            if ($form->get('active')->getData()) {
                $user->setInactivatedAt(null);
            } elseif ($user->isActive()) {
                $user->setInactivatedAt(new \DateTimeImmutable());
            }

            $plainPassword = $form->get('plainPassword')->getData();
            if (is_string($plainPassword) && '' !== $plainPassword) {
                $user->setPassword($passwordHasher->hashPassword($user, $plainPassword));
            }

            $entityManager->flush();

            if ($editingSelf) {
                if (!$user->isActive()) {
                    // The user checker rejects an inactive account on the next
                    // request, so end this session now instead of showing a
                    // page the user can no longer use.
                    $security->logout(false);
                    $this->addFlash('success', 'Your account has been deactivated.');

                    return $this->redirectToRoute('app_login');
                }

                // Username, password and roles are stored in the token; sign
                // in again so this session reflects the changes immediately.
                $security->login($user, 'form_login');
            }

            $this->addFlash('success', 'User updated.');

            return $this->redirectToRoute($editingSelf ? 'app_settings' : 'app_settings_users');
        }

        return $this->render('settings/user_edit.html.twig', [
            'user' => $user,
            'form' => $form,
        ]);
    }
}
