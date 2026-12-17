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
 * Thrown when hours cannot be given back because the entitlements hold fewer
 * consumed hours than the request would release (for example after an admin
 * lowered the booked hours or a year transition moved them).
 */
final class EntitlementReleaseException extends \DomainException
{
    public function __construct(
        public readonly float $requestedHours,
        public readonly float $consumedHours,
    ) {
        parent::__construct(\sprintf(
            'Cannot release %.2fh: only %.2fh have been consumed across entitlements.',
            $requestedHours,
            $consumedHours,
        ));
    }
}
