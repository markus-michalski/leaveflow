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

namespace App\Tests\Unit\Application\Notification;

use App\Application\Notification\NotificationPreferenceService;
use App\Domain\Entity\Company;
use App\Domain\Entity\NotificationPreference;
use App\Domain\Entity\User;
use App\Domain\Enum\NotificationType;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\NotificationPreferenceRepository;
use App\Tests\Support\EntityManagerCallLog;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(NotificationPreferenceService::class)]
final class NotificationPreferenceServiceTest extends TestCase
{
    #[Test]
    public function optingOutWithoutARowPersistsADisabledRow(): void
    {
        $user = $this->user();
        [$service, $log] = $this->service([]);

        $service->saveEmailChoices($user, [NotificationType::ApprovalDecided->value => false]);

        self::assertSame(['persist', 'flush'], $log->names());
        $pref = $log->calls()[0][1] ?? null;
        self::assertInstanceOf(NotificationPreference::class, $pref);
        self::assertSame($user, $pref->getUser());
        self::assertSame(NotificationType::ApprovalDecided, $pref->getType());
        self::assertFalse($pref->isEmailEnabled());
    }

    #[Test]
    public function optingInWithoutARowKeepsTheDefaultAndWritesNoRow(): void
    {
        [$service, $log] = $this->service([]);

        $service->saveEmailChoices($this->user(), [NotificationType::ApprovalDecided->value => true]);

        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function existingRowsAreToggledInPlace(): void
    {
        $user = $this->user();
        $disabled = new NotificationPreference($user, NotificationType::ApprovalDecided);
        $disabled->disableEmail();
        $enabled = new NotificationPreference($user, NotificationType::CancelDecided);
        [$service, $log] = $this->service([
            NotificationType::ApprovalDecided->value => $disabled,
            NotificationType::CancelDecided->value => $enabled,
        ]);

        $service->saveEmailChoices($user, [
            NotificationType::ApprovalDecided->value => true,
            NotificationType::CancelDecided->value => false,
        ]);

        self::assertTrue($disabled->isEmailEnabled());
        self::assertFalse($enabled->isEmailEnabled());
        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function typesThatAreNotPassedKeepTheirState(): void
    {
        $user = $this->user();
        $disabled = new NotificationPreference($user, NotificationType::EscalationTriggered);
        $disabled->disableEmail();
        [$service, $log] = $this->service([NotificationType::EscalationTriggered->value => $disabled]);

        $service->saveEmailChoices($user, []);

        self::assertFalse($disabled->isEmailEnabled());
        self::assertSame(['flush'], $log->names());
    }

    /**
     * @param array<string, NotificationPreference> $existing
     *
     * @return array{NotificationPreferenceService, EntityManagerCallLog}
     */
    private function service(array $existing): array
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);
        $repository = $this->createStub(NotificationPreferenceRepository::class);
        $repository->method('findAllForUserKeyedByType')->willReturn($existing);

        return [new NotificationPreferenceService($repository, $entityManager), $log];
    }

    private function user(): User
    {
        return new User(new Company('Acme GmbH'), 'jane@example.com', UserRole::Admin);
    }
}
