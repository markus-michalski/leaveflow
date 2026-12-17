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

use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveEntitlement;
use App\Domain\Entity\LeaveEntitlementAuditEntry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Admin writes on leave entitlements: creating one, and the audited
 * corrections of the granted hours and the carryover expiry.
 *
 * A correction and its audit entry are written in the same flush, so the
 * history never shows a change that did not happen or misses one that did.
 * When the entity refuses the change, nothing is written. The flush runs the
 * entitlement's version check; a concurrent change surfaces as
 * {@see \Doctrine\ORM\OptimisticLockException}.
 *
 * Deleting goes through {@see EntitlementDeletionServiceInterface}.
 */
final readonly class EntitlementAdminService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function create(LeaveEntitlement $entitlement): void
    {
        $this->entityManager->persist($entitlement);
        $this->entityManager->flush();
    }

    /**
     * @param Employee|null $actor null for admin accounts without an HR record
     *
     * @throws \InvalidArgumentException when the grant is negative or the reason is empty
     * @throws \DomainException          when the grant drops below the hours already booked
     */
    public function adjustGrantedHours(LeaveEntitlement $entitlement, float $newGrant, ?Employee $actor, string $reason): void
    {
        $oldGrant = $entitlement->getHoursGranted();
        $entitlement->adjustGrantedHours($newGrant);
        $this->entityManager->persist(LeaveEntitlementAuditEntry::forHoursAdjustment(
            entitlement: $entitlement,
            actor: $actor,
            oldHoursGranted: $oldGrant,
            newHoursGranted: $newGrant,
            occurredAt: $this->clock->now(),
            reason: $reason,
        ));
        $this->entityManager->flush();
    }

    /**
     * @param Employee|null $actor null for admin accounts without an HR record
     *
     * @throws \InvalidArgumentException when the expiry is not allowed or the reason is empty
     */
    public function adjustExpiry(LeaveEntitlement $entitlement, ?\DateTimeImmutable $expiresAt, ?Employee $actor, string $reason): void
    {
        $oldExpiresAt = $entitlement->getExpiresAt();
        $entitlement->adjustExpiresAt($expiresAt);
        $this->entityManager->persist(LeaveEntitlementAuditEntry::forExpiryAdjustment(
            entitlement: $entitlement,
            actor: $actor,
            oldExpiresAt: $oldExpiresAt,
            newExpiresAt: $expiresAt,
            occurredAt: $this->clock->now(),
            reason: $reason,
        ));
        $this->entityManager->flush();
    }
}
