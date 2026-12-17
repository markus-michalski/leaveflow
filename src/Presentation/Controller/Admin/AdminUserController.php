<?php

declare(strict_types=1);

/*
 * This file is part of LeaveFlow.
 *
 * (c) Markus Michalski <ich@markus-michalski.net>
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace App\Presentation\Controller\Admin;

use App\Application\Admin\UserAdminService;
use App\Application\Company\CurrentCompanyResolver;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\UserRepository;
use App\Presentation\Form\AdminUserType;
use App\Presentation\Mail\UserInvitationMailer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/admin/users', name: 'app_admin_user_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminUserController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly CurrentCompanyResolver $companies,
        private readonly UserAdminService $users,
        private readonly UserInvitationMailer $invitations,
        private readonly TranslatorInterface $translator,
    ) {
    }

    private const int PER_PAGE = 25;

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $statusParam = $request->query->get('status');
        $activeFilter = match ($statusParam) {
            'active' => true,
            'inactive' => false,
            default => null,
        };

        $rawQuery = trim((string) $request->query->get('q', ''));
        $query = '' === $rawQuery ? null : $rawQuery;

        $page = max(1, (int) $request->query->get('page', 1));

        $total = $this->userRepository->countSearch($activeFilter, $query);
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        // Clamp out-of-range page numbers — friendlier than a 404 when the
        // user lands on ?page=99 after deactivating a bunch of accounts.
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $users = $this->userRepository->searchPaginated($activeFilter, $query, $page, self::PER_PAGE);

        return $this->render('admin/users/index.html.twig', [
            'users' => $users,
            'total' => $total,
            'page' => $page,
            'totalPages' => $totalPages,
            'perPage' => self::PER_PAGE,
            'status' => $statusParam,
            'q' => $rawQuery,
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $company = $this->companies->require();

        $user = new User($company, 'placeholder@local', UserRole::Employee);

        $form = $this->createForm(AdminUserType::class, $user, [
            'is_edit' => false,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var string $email */
            $email = $form->get('email')->getData();

            /** @var string|null $locale */
            $locale = $form->get('locale')->getData();
            $user = $this->users->invite($company, $email, $user->getRole(), $locale);

            $this->invitations->send($user);

            $this->addFlash(
                'success',
                $this->translator->trans('admin.users.flash.created', ['%email%' => $user->getEmail()])
            );

            return $this->redirectToRoute('app_admin_user_index');
        }

        return $this->render('admin/users/form.html.twig', [
            'form' => $form,
            'is_new' => true,
        ]);
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, User $user): Response
    {
        $form = $this->createForm(AdminUserType::class, $user, [
            'is_edit' => true,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->users->save($user);

            $this->addFlash(
                'success',
                $this->translator->trans('admin.users.flash.updated', ['%email%' => $user->getEmail()])
            );

            return $this->redirectToRoute('app_admin_user_index');
        }

        return $this->render('admin/users/form.html.twig', [
            'form' => $form,
            'is_new' => false,
            'user' => $user,
        ]);
    }
}
