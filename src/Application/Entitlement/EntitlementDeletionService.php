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

namespace App\Application\Entitlement;

use App\Application\Approval\ApprovalConflictException;
use App\Domain\Entity\LeaveEntitlement;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes an entitlement that has no hours booked.
 *
 * An entitlement that already booked hours must stay: deleting it would leave
 * the hours of the approved requests without a source and corrupt the balance.
 * An approval can book hours between the moment the admin saw the entitlement
 * and the delete, and Doctrine does not version-check a DELETE. The row is
 * therefore locked and read again inside the transaction; a concurrent
 * approval then either waits for the delete or is turned away by its own
 * version check.
 */
final readonly class EntitlementDeletionService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return float 0.0 when the entitlement was deleted, otherwise the hours already booked on it
     *
     * @throws ApprovalConflictException when the row could not be locked in time
     */
    public function deleteIfUnused(LeaveEntitlement $entitlement): float
    {
        try {
            return $this->entityManager->wrapInTransaction(function () use ($entitlement): float {
                $this->entityManager->refresh($entitlement, LockMode::PESSIMISTIC_WRITE);

                if ($entitlement->getHoursUsed() > 0) {
                    return $entitlement->getHoursUsed();
                }

                $this->entityManager->remove($entitlement);

                return 0.0;
            });
        } catch (LockWaitTimeoutException|DeadlockException $e) {
            throw new ApprovalConflictException($e);
        }
    }
}
