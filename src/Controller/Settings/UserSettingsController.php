<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Dto\UserRole;
use App\Entity\User;
use App\Form\UserRoleFormType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Lists the accounts registered in the application and lets administrators
 * change another account's role. An administrator cannot change their own
 * role, so the last administrator cannot lock themselves out.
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
    public function edit(Request $request, User $user, EntityManagerInterface $entityManager): Response
    {
        $currentUser = $this->getUser();
        \assert($currentUser instanceof User);
        if ($user->getId() === $currentUser->getId()) {
            $this->addFlash('error', 'You cannot change your own role.');

            return $this->redirectToRoute('app_settings_users');
        }

        $data = new UserRole();
        $data->role = $this->hasAdminRole($user) ? UserRole::ADMIN : UserRole::USER;

        $form = $this->createForm(UserRoleFormType::class, $data);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // getRoles() appends ROLE_USER, which this form does not manage.
            // Keep any other stored roles so the form only toggles ROLE_ADMIN.
            $roles = array_values(array_diff($user->getRoles(), [UserRole::USER, UserRole::ADMIN]));
            if (UserRole::ADMIN === $data->role) {
                $roles[] = UserRole::ADMIN;
            }

            $user->setRoles($roles);
            $entityManager->flush();
            $this->addFlash('success', 'User role updated.');

            return $this->redirectToRoute('app_settings_users');
        }

        return $this->render('settings/user_edit.html.twig', [
            'user' => $user,
            'form' => $form,
        ]);
    }

    private function hasAdminRole(User $user): bool
    {
        return in_array(UserRole::ADMIN, $user->getRoles(), true);
    }
}
