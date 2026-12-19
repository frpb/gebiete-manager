<?php

namespace App\Module\Authentication\Controller;

use App\Module\Authentication\Entity\Role;
use App\Module\Authentication\Entity\User;
use App\Module\Authentication\Form\UserFormData;
use App\Module\Authentication\Form\UserType;
use Doctrine\ORM\EntityManagerInterface;
use App\Module\Listing\Controller\AbstractListController;
use App\Module\Listing\ListDefinition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Form\FormError;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/users')]
final class UserController extends AbstractListController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    #[Route('', name: 'app_authentication_user_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('u', 'r')
            ->from(User::class, 'u')
            ->leftJoin('u.roles', 'r');

        $users = $this->paginate($queryBuilder, new ListDefinition(
            sortable: ['email' => 'u.email'],
            defaultSort: 'email',
            tiebreakers: ['u.id'],
            fetchJoinCollection: true,
        ), $request, 'app_authentication_user_index');

        return $this->render('authentication/user/index.html.twig', [
            'users' => $users,
        ]);
    }

    #[Route('/new', name: 'app_authentication_user_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $formData = new UserFormData();
        $form = $this->createForm(UserType::class, $formData, [
            'password_required' => true,
            'allow_role_changes' => true,
        ]);
        $form->handleRequest($request);

        $email = null !== $formData->email ? mb_strtolower(trim($formData->email)) : null;
        if ($form->isSubmitted() && $form->isValid()) {
            if ($this->isEmailTaken($email)) {
                $form->get('email')->addError(new FormError('Diese E-Mail-Adresse ist bereits vergeben.'));
            } else {
                $user = new User($email);
                $user->setPassword($this->passwordHasher->hashPassword($user, (string) $formData->plainPassword));
                $user->addRole($this->findUserRole());
                $this->applySelectedRoles($user, $formData->roles);

                $this->entityManager->persist($user);
                $this->entityManager->flush();

                $this->addFlash('success', sprintf('Der Benutzer %s wurde angelegt.', $user->getEmail()));

                return $this->redirectToList('app_authentication_user_index', $request);
            }
        }

        return $this->render('authentication/user/form.html.twig', [
            'form' => $form,
            'user' => null,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/edit', name: 'app_authentication_user_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, int $id): Response
    {
        $user = $this->findUserOrFail($id);
        $isOwnAccount = $user->getUserIdentifier() === $this->getUser()?->getUserIdentifier();

        $formData = new UserFormData();
        $formData->email = $user->getEmail();
        $formData->roles = $this->selectableRoles($user);

        $form = $this->createForm(UserType::class, $formData, [
            'password_required' => false,
            'allow_role_changes' => !$isOwnAccount,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $email = mb_strtolower(trim((string) $formData->email));

            if ($this->isEmailTaken($email, $user)) {
                $form->get('email')->addError(new FormError('Diese E-Mail-Adresse ist bereits vergeben.'));
            } else {
                $user->setEmail($email);

                if (null !== $formData->plainPassword && '' !== $formData->plainPassword) {
                    $user->setPassword($this->passwordHasher->hashPassword($user, $formData->plainPassword));
                }

                if (!$isOwnAccount) {
                    $this->applySelectedRoles($user, $formData->roles);
                }

                $this->entityManager->flush();

                $this->addFlash('success', sprintf('Der Benutzer %s wurde gespeichert.', $user->getEmail()));

                return $this->redirectToList('app_authentication_user_index', $request);
            }
        }

        return $this->render('authentication/user/form.html.twig', [
            'form' => $form,
            'user' => $user,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/delete', name: 'app_authentication_user_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $user = $this->findUserOrFail($id);

        if ($user->getUserIdentifier() === $this->getUser()?->getUserIdentifier()) {
            $this->addFlash('danger', 'Das eigene Konto kann nicht gelöscht werden.');

            return $this->redirectToList('app_authentication_user_index', $request);
        }

        $email = $user->getEmail();
        $this->entityManager->remove($user);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Der Benutzer %s wurde gelöscht.', $email));

        return $this->redirectToList('app_authentication_user_index', $request);
    }

    /** Anmeldesperre (zu viele Fehlversuche) vorzeitig aufheben. */
    #[Route('/{id}/unlock', name: 'app_authentication_user_unlock', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function unlock(Request $request, int $id): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $user = $this->findUserOrFail($id);
        $user->resetLoginLock();
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Die Anmeldesperre für %s wurde aufgehoben.', $user->getEmail()));

        return $this->redirectToList('app_authentication_user_index', $request);
    }

    private function findUserOrFail(int $id): User
    {
        $user = $this->entityManager->find(User::class, $id);
        if (null === $user) {
            throw $this->createNotFoundException('Der Benutzer wurde nicht gefunden.');
        }

        return $user;
    }

    private function isEmailTaken(?string $email, ?User $current = null): bool
    {
        if (null === $email || '' === $email) {
            return false;
        }

        $existing = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);

        return null !== $existing && $existing !== $current;
    }

    private function findUserRole(): Role
    {
        $userRole = $this->entityManager->getRepository(Role::class)->findOneBy(['name' => 'ROLE_USER']);
        if (null === $userRole) {
            $userRole = new Role('ROLE_USER');
            $this->entityManager->persist($userRole);
        }

        return $userRole;
    }

    /**
     * @return list<Role>
     */
    private function selectableRoles(User $user): array
    {
        return array_values(array_filter(
            $user->getAssignedRoles(),
            static fn (Role $role): bool => 'ROLE_USER' !== $role->getName(),
        ));
    }

    /**
     * Replaces all selectable roles of the user; the ROLE_USER assignment is kept.
     *
     * @param list<Role> $selectedRoles
     */
    private function applySelectedRoles(User $user, array $selectedRoles): void
    {
        foreach ($this->selectableRoles($user) as $role) {
            $user->removeRole($role);
        }

        foreach ($selectedRoles as $role) {
            if ('ROLE_USER' !== $role->getName()) {
                $user->addRole($role);
            }
        }

        $user->addRole($this->findUserRole());
    }
}
