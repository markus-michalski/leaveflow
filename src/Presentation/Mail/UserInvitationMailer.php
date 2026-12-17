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

namespace App\Presentation\Mail;

use App\Domain\Entity\User;
use App\Domain\Repository\ResetPasswordRequestRepository;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * Invitation / password-set mail an admin sends to a local account. The link
 * is a regular password-reset token.
 */
final readonly class UserInvitationMailer
{
    public function __construct(
        private ResetPasswordRequestRepository $resetPasswordRequestRepository,
        private ResetPasswordHelperInterface $resetPasswordHelper,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
    ) {
    }

    public function send(User $user): void
    {
        // SSO users authenticate via their IdP — no local password to set.
        if (!$user->getAuthSource()->isLocal()) {
            return;
        }

        // Admin-triggered invitations must override any pending reset request
        // so the admin can re-send without waiting out the bundle throttle.
        $this->resetPasswordRequestRepository->removeRequests($user);

        $resetToken = $this->resetPasswordHelper->generateResetToken($user);

        $email = (new TemplatedEmail())
            ->from(new Address('no-reply@leaveflow.test', 'LeaveFlow'))
            ->to((string) $user->getEmail())
            ->subject($this->translator->trans('admin.users.invitation.subject'))
            ->htmlTemplate('admin/users/invitation_email.html.twig')
            ->context([
                'resetToken' => $resetToken,
                'user' => $user,
            ]);

        $this->mailer->send($email);
    }
}
