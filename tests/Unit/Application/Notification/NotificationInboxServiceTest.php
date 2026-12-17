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

use App\Application\Notification\NotificationInboxService;
use App\Domain\Entity\Company;
use App\Domain\Entity\Notification;
use App\Domain\Entity\User;
use App\Domain\Enum\NotificationType;
use App\Domain\Enum\UserRole;
use App\Tests\Support\EntityManagerCallLog;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(NotificationInboxService::class)]
final class NotificationInboxServiceTest extends TestCase
{
    #[Test]
    public function markAsReadStampsTheCurrentTimeAndFlushes(): void
    {
        $notification = $this->notification();
        [$service, $log] = $this->service();

        $service->markAsRead($notification);

        self::assertEquals(new \DateTimeImmutable('2026-05-04 08:00:00'), $notification->getReadAt());
        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function deleteRemovesTheNotificationAndFlushes(): void
    {
        $notification = $this->notification();
        [$service, $log] = $this->service();

        $service->delete($notification);

        self::assertSame([['remove', $notification], ['flush']], $log->calls());
    }

    /**
     * @return array{NotificationInboxService, EntityManagerCallLog}
     */
    private function service(): array
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);

        return [new NotificationInboxService($entityManager, new MockClock(new \DateTimeImmutable('2026-05-04 08:00:00'))), $log];
    }

    private function notification(): Notification
    {
        return new Notification(
            new User(new Company('Acme GmbH'), 'jane@example.com', UserRole::Employee),
            NotificationType::ApprovalDecided,
            [],
            new \DateTimeImmutable('2026-05-01 10:00:00'),
        );
    }
}
