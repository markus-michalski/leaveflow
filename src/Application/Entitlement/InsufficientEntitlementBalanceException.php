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

/**
 * Thrown by EntitlementConsumer::consume when the entitlements cannot cover
 * the requested hours, typically when a request is approved after the
 * balance was used up by other approvals or reduced by an admin.
 */
final class InsufficientEntitlementBalanceException extends \DomainException
{
    public function __construct(
        public readonly float $requestedHours,
        public readonly float $availableHours,
    ) {
        parent::__construct(\sprintf('Insufficient entitlement balance: requested %.2fh, available %.2fh.', $requestedHours, $availableHours));
    }
}
