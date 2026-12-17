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

namespace App\Application\TwoFactor;

use App\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;

/**
 * The user's own TOTP lifecycle on /profile/2fa: confirm the setup,
 * rotate the backup codes, switch 2FA off. Every step needs a current code
 * from the authenticator app; with a wrong code nothing is written.
 */
final readonly class TwoFactorEnrollmentService
{
    private const int BACKUP_CODE_COUNT = 10;

    public function __construct(
        private TotpAuthenticatorInterface $totpAuthenticator,
        private BackupCodeGenerator $codeGenerator,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Checks the code against the candidate secret from the setup page and,
     * when it matches, enables TOTP with fresh backup codes.
     *
     * @return BackupCodeBundle|null the codes to show once, or null for a wrong code
     */
    public function confirm(User $user, string $candidateSecret, string $code): ?BackupCodeBundle
    {
        // The authenticator reads the secret from the user, so the candidate
        // has to sit there while the code is checked.
        $user->setTotpSecret($candidateSecret);
        if (!$this->totpAuthenticator->checkCode($user, $code)) {
            $user->setTotpSecret(null);
            // Keep the candidate out of any later flush in this request.
            $this->entityManager->detach($user);

            return null;
        }

        $bundle = $this->codeGenerator->generate(self::BACKUP_CODE_COUNT);
        $user->enableTotp($candidateSecret, $bundle->hashedCodes);
        $this->entityManager->flush();

        return $bundle;
    }

    /**
     * @return BackupCodeBundle|null the new codes to show once, or null for a wrong code
     */
    public function regenerateBackupCodes(User $user, string $code): ?BackupCodeBundle
    {
        if (!$this->totpAuthenticator->checkCode($user, $code)) {
            return null;
        }

        $bundle = $this->codeGenerator->generate(self::BACKUP_CODE_COUNT);
        $user->replaceBackupCodes($bundle->hashedCodes);
        $this->entityManager->flush();

        return $bundle;
    }

    /**
     * @return bool false for a wrong code
     */
    public function disable(User $user, string $code): bool
    {
        if (!$this->totpAuthenticator->checkCode($user, $code)) {
            return false;
        }

        $user->disableTotp();
        $this->entityManager->flush();

        return true;
    }
}
