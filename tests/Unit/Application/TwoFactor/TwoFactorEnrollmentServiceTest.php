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

namespace App\Tests\Unit\Application\TwoFactor;

use App\Application\TwoFactor\BackupCodeGenerator;
use App\Application\TwoFactor\TwoFactorEnrollmentService;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use App\Tests\Support\EntityManagerCallLog;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;

#[CoversClass(TwoFactorEnrollmentService::class)]
final class TwoFactorEnrollmentServiceTest extends TestCase
{
    private const string SECRET = 'JBSWY3DPEHPK3PXP';

    #[Test]
    public function aValidCodeEnablesTotpWithTenBackupCodesAndFlushes(): void
    {
        $user = $this->user();
        [$service, $log] = $this->service(validCode: '123456', expectSecretDuringCheck: self::SECRET);

        $bundle = $service->confirm($user, self::SECRET, '123456');

        self::assertNotNull($bundle);
        self::assertCount(10, $bundle->plaintextCodes);
        self::assertTrue($user->isTotpEnabled());
        self::assertSame(self::SECRET, $user->getTotpSecret());
        self::assertSame($bundle->hashedCodes, $user->getBackupCodes());
        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function aWrongCodeLeavesNoSecretBehindAndDetachesTheUser(): void
    {
        $user = $this->user();
        [$service, $log] = $this->service(validCode: '123456', expectSecretDuringCheck: self::SECRET);

        self::assertNull($service->confirm($user, self::SECRET, '000000'));
        self::assertNull($user->getTotpSecret());
        self::assertFalse($user->isTotpEnabled());
        self::assertSame([['detach', $user]], $log->calls());
    }

    #[Test]
    public function regenerateReplacesTheBackupCodesOnAValidCode(): void
    {
        $user = $this->user();
        $user->enableTotp(self::SECRET, ['old']);
        [$service, $log] = $this->service(validCode: '654321');

        $bundle = $service->regenerateBackupCodes($user, '654321');

        self::assertNotNull($bundle);
        self::assertSame($bundle->hashedCodes, $user->getBackupCodes());
        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function regenerateKeepsTheCodesOnAWrongCode(): void
    {
        $user = $this->user();
        $user->enableTotp(self::SECRET, ['old']);
        [$service, $log] = $this->service(validCode: '654321');

        self::assertNull($service->regenerateBackupCodes($user, '111111'));
        self::assertSame(['old'], $user->getBackupCodes());
        self::assertSame([], $log->names());
    }

    #[Test]
    public function disableDropsTotpOnAValidCode(): void
    {
        $user = $this->user();
        $user->enableTotp(self::SECRET, ['old']);
        [$service, $log] = $this->service(validCode: '654321');

        self::assertTrue($service->disable($user, '654321'));
        self::assertFalse($user->isTotpEnabled());
        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function disableKeepsTotpOnAWrongCode(): void
    {
        $user = $this->user();
        $user->enableTotp(self::SECRET, ['old']);
        [$service, $log] = $this->service(validCode: '654321');

        self::assertFalse($service->disable($user, '111111'));
        self::assertTrue($user->isTotpEnabled());
        self::assertSame([], $log->names());
    }

    /**
     * @return array{TwoFactorEnrollmentService, EntityManagerCallLog}
     */
    private function service(string $validCode, ?string $expectSecretDuringCheck = null): array
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);
        $totp = $this->createStub(TotpAuthenticatorInterface::class);
        $totp->method('checkCode')->willReturnCallback(
            static function (TwoFactorInterface $user, string $code) use ($validCode, $expectSecretDuringCheck): bool {
                // The code is checked against the candidate secret, so it has
                // to sit on the user while checkCode() runs.
                if (null !== $expectSecretDuringCheck && $user instanceof User) {
                    self::assertSame($expectSecretDuringCheck, $user->getTotpSecret());
                }

                return $code === $validCode;
            },
        );

        return [new TwoFactorEnrollmentService($totp, new BackupCodeGenerator(), $entityManager), $log];
    }

    private function user(): User
    {
        return new User(new Company('Acme GmbH'), 'jane@example.com', UserRole::Employee);
    }
}
