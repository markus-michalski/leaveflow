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
use App\Presentation\TwoFactor\TotpQrCode;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Setting up 2FA: QR code, confirmation with a first code, and the one-time
 * display of the backup codes. Changes to an active setup live in
 * TwoFactorManagementController.
 */
#[Route('/profile/2fa', name: 'app_profile_2fa_')]
#[IsGranted('ROLE_USER')]
final class TwoFactorController extends AbstractController
{
    /** Plaintext backup codes on their single way to the codes page. */
    public const string CODES_SESSION_KEY = '_2fa_backup_codes_plaintext';

    public function __construct(
        private readonly TotpAuthenticatorInterface $totpAuthenticator,
        private readonly TwoFactorEnrollmentService $enrollment,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Step 1 of the setup flow: show a fresh QR code + manual secret so
     * the user can scan it with their authenticator app. The candidate
     * secret lives only in the session until step 2 confirms it — that
     * way an abandoned setup doesn't leave a half-configured User row.
     */
    #[Route('/setup', name: 'setup', methods: ['GET'])]
    public function setup(Request $request, #[CurrentUser] User $user): Response
    {
        if ($user->isTotpAuthenticationEnabled()) {
            return $this->redirectToRoute('app_profile');
        }

        $session = $request->getSession();
        /** @var string|null $candidate */
        $candidate = $session->get('2fa_setup_secret');
        if (null === $candidate) {
            $candidate = $this->totpAuthenticator->generateSecret();
            $session->set('2fa_setup_secret', $candidate);
        }

        $qrSvg = TotpQrCode::svg($user->getEmail(), $candidate);

        return $this->render('profile/2fa/setup.html.twig', [
            'secret' => $candidate,
            'qrSvg' => $qrSvg,
        ]);
    }

    /**
     * Step 2: verify the 6-digit code against the in-session candidate
     * secret, persist it on the user, generate backup codes, and show
     * them exactly once. The plaintext is never recoverable after this
     * response — users must download / write down the codes here.
     */
    #[Route('/confirm', name: 'confirm', methods: ['POST'])]
    public function confirm(Request $request, #[CurrentUser] User $user): Response
    {
        if (!$this->isCsrfTokenValid('profile_2fa_confirm', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $session = $request->getSession();
        /** @var string|null $candidate */
        $candidate = $session->get('2fa_setup_secret');
        if (null === $candidate) {
            return $this->redirectToRoute('app_profile_2fa_setup');
        }

        $code = trim((string) $request->request->get('code'));
        $bundle = $this->enrollment->confirm($user, $candidate, $code);
        if (null === $bundle) {
            $this->addFlash('error', $this->translator->trans('profile.2fa.flash.code_invalid'));

            return $this->redirectToRoute('app_profile_2fa_setup');
        }

        $session->remove('2fa_setup_secret');

        // The plaintext codes hop through the session to the next page
        // and the codesShown action eats them on first read — so a
        // browser back-button or session restore can't re-fetch them
        // after the user leaves the page.
        $session->set(self::CODES_SESSION_KEY, $bundle->plaintextCodes);

        return $this->redirectToRoute('app_profile_2fa_codes_shown');
    }

    #[Route('/codes', name: 'codes_shown', methods: ['GET'])]
    public function codesShown(Request $request): Response
    {
        $session = $request->getSession();
        $raw = $session->get(self::CODES_SESSION_KEY);
        if (!\is_array($raw) || [] === $raw) {
            return $this->redirectToRoute('app_profile');
        }
        /** @var list<string> $codes */
        $codes = array_values(array_filter($raw, 'is_string'));
        $session->remove(self::CODES_SESSION_KEY);

        return $this->render('profile/2fa/codes_shown.html.twig', [
            'codes' => $codes,
        ]);
    }
}
