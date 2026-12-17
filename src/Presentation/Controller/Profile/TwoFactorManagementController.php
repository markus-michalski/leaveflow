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

namespace App\Presentation\Controller\Profile;

use App\Application\TwoFactor\TwoFactorEnrollmentService;
use App\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Changes to an active 2FA setup: new backup codes, switching 2FA off. Both
 * need a current TOTP code.
 */
#[Route('/profile/2fa', name: 'app_profile_2fa_')]
#[IsGranted('ROLE_USER')]
final class TwoFactorManagementController extends AbstractController
{
    public function __construct(
        private readonly TwoFactorEnrollmentService $enrollment,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Regenerates backup codes. Requires the user to already have 2FA
     * enabled and to confirm with a current TOTP code so a hijacked
     * session can't simply rotate the recovery path away from them.
     */
    #[Route('/regenerate-codes', name: 'regenerate_codes', methods: ['POST'])]
    public function regenerateCodes(Request $request, #[CurrentUser] User $user): Response
    {
        if (!$this->isCsrfTokenValid('profile_2fa_regenerate', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if (!$user->isTotpAuthenticationEnabled()) {
            return $this->redirectToRoute('app_profile');
        }

        $code = trim((string) $request->request->get('code'));
        $bundle = $this->enrollment->regenerateBackupCodes($user, $code);
        if (null === $bundle) {
            $this->addFlash('error', $this->translator->trans('profile.2fa.flash.code_invalid'));

            return $this->redirectToRoute('app_profile');
        }

        $request->getSession()->set(TwoFactorController::CODES_SESSION_KEY, $bundle->plaintextCodes);

        return $this->redirectToRoute('app_profile_2fa_codes_shown');
    }

    #[Route('/disable', name: 'disable', methods: ['POST'])]
    public function disable(Request $request, #[CurrentUser] User $user): Response
    {
        if (!$this->isCsrfTokenValid('profile_2fa_disable', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if (!$user->isTotpAuthenticationEnabled()) {
            return $this->redirectToRoute('app_profile');
        }

        $code = trim((string) $request->request->get('code'));
        if (!$this->enrollment->disable($user, $code)) {
            $this->addFlash('error', $this->translator->trans('profile.2fa.flash.code_invalid'));

            return $this->redirectToRoute('app_profile');
        }
        $this->addFlash('success', $this->translator->trans('profile.2fa.flash.disabled'));

        return $this->redirectToRoute('app_profile');
    }
}
