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

namespace App\Tests\Unit\Application\Security;

use App\Application\Security\UserAccountService;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use App\Tests\Support\EntityManagerCallLog;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[CoversClass(UserAccountService::class)]
final class UserAccountServiceTest extends TestCase
{
    #[Test]
    public function aMissingIcalTokenIsGeneratedAndStored(): void
    {
        $user = $this->user();
        [$service, $log] = $this->service();

        $token = $service->ensureIcalToken($user);

        self::assertSame($user->getIcalToken(), $token);
        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function anExistingIcalTokenIsReturnedWithoutWriting(): void
    {
        $user = $this->user();
        $existing = $user->ensureIcalToken();
        [$service, $log] = $this->service();

        self::assertSame($existing, $service->ensureIcalToken($user));
        self::assertSame([], $log->names());
    }

    #[Test]
    public function resetIcalTokenReplacesTheTokenAndFlushes(): void
    {
        $user = $this->user();
        $old = $user->ensureIcalToken();
        [$service, $log] = $this->service();

        $service->resetIcalToken($user);

        self::assertNotSame($old, $user->getIcalToken());
        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function changeLocaleStoresTheLocaleAndFlushes(): void
    {
        $user = $this->user();
        [$service, $log] = $this->service();

        $service->changeLocale($user, 'en');

        self::assertSame('en', $user->getLocale());
        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function changePasswordStoresTheHashAndFlushes(): void
    {
        $user = $this->user();
        $hasher = $this->createMock(UserPasswordHasherInterface::class);
        $hasher->expects(self::once())->method('hashPassword')->with($user, 'correct horse battery')->willReturn('hashed!');
        [$service, $log] = $this->service($hasher);

        $service->changePassword($user, 'correct horse battery');

        self::assertSame('hashed!', $user->getPassword());
        self::assertSame(['flush'], $log->names());
    }

    /**
     * @return array{UserAccountService, EntityManagerCallLog}
     */
    private function service(?UserPasswordHasherInterface $hasher = null): array
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);

        return [
            new UserAccountService($entityManager, $hasher ?? $this->createStub(UserPasswordHasherInterface::class)),
            $log,
        ];
    }

    private function user(): User
    {
        return new User(new Company('Acme GmbH'), 'jane@example.com', UserRole::Employee);
    }
}
