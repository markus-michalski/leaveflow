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
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use App\Presentation\Mail\UserInvitationMailer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Account actions from the user list: activate/deactivate, reset 2FA,
 * re-send the invitation / password link.
 */
#[Route('/admin/users', name: 'app_admin_user_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminUserAccountController extends AbstractController
{
    public function __construct(
        private readonly UserAdminService $users,
        private readonly UserInvitationMailer $invitations,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/{id}/toggle-active', name: 'toggle_active', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function toggleActive(Request $request, User $user): Response
    {
        if (!$this->isCsrfTokenValid('toggle-active-'.$user->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if ($user->isActive()) {
            $user->deactivate();
            $flashKey = 'admin.users.flash.deactivated';
        } else {
            $user->activate();
            $flashKey = 'admin.users.flash.activated';
        }

        $this->users->save($user);

        $this->addFlash(
            'success',
            $this->translator->trans($flashKey, ['%email%' => $user->getEmail()])
        );

        return $this->redirectToRoute('app_admin_user_index');
    }

    #[Route('/{id}/2fa-reset', name: 'reset_2fa', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reset2fa(Request $request, User $user): Response
    {
        if (!$this->isCsrfTokenValid('reset-2fa-'.$user->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        // Lockout recovery only — there's no other admin reason to nuke
        // 2FA for a user. The user has to enable it again on next login;
        // the company-pflicht banner pushes them there automatically.
        $user->disableTotp();
        $this->users->save($user);

        $this->addFlash(
            'success',
            $this->translator->trans('admin.users.flash.2fa_reset', ['%email%' => $user->getEmail()])
        );

        return $this->redirectToRoute('app_admin_user_index');
    }

    #[Route('/{id}/send-reset', name: 'send_reset', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function sendReset(Request $request, User $user): Response
    {
        if (!$this->isCsrfTokenValid('send-reset-'.$user->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->invitations->send($user);

        $this->addFlash(
            'success',
            $this->translator->trans('admin.users.flash.reset_sent', ['%email%' => $user->getEmail()])
        );

        return $this->redirectToRoute('app_admin_user_index');
    }
}
