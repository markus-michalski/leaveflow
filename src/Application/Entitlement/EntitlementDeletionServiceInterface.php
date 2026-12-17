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

/**
 * Extracted purely so that controller tests can replace the deletion with a
 * stub; there is a single implementation.
 */
interface EntitlementDeletionServiceInterface
{
    /**
     * @return float 0.0 when the entitlement was deleted, otherwise the hours already booked on it
     *
     * @throws ApprovalConflictException when the row could not be locked in time
     */
    public function deleteIfUnused(LeaveEntitlement $entitlement): float;
}
