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

namespace App\Application\Notification;

use App\Domain\Entity\Notification;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Writes for single entries of the in-app inbox. The caller has already
 * checked that the notification belongs to the current user. Bulk actions
 * (mark all read, delete all read) run as queries in the repository.
 */
final readonly class NotificationInboxService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function markAsRead(Notification $notification): void
    {
        $notification->markAsRead($this->clock->now());
        $this->entityManager->flush();
    }

    public function delete(Notification $notification): void
    {
        $this->entityManager->remove($notification);
        $this->entityManager->flush();
    }
}
