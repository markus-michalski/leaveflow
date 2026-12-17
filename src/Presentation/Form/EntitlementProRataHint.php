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

namespace App\Presentation\Form;

use App\Domain\Calculator\ProRataEntitlementCalculator;
use App\Domain\Entity\Employee;
use App\Domain\Enum\LeaveEntitlementType;

/**
 * Pro-rata banner on the entitlement form: shown when an employee joined
 * mid-year and a Regular entitlement is being created for that year.
 */
final readonly class EntitlementProRataHint
{
    public function __construct(
        private ProRataEntitlementCalculator $proRataCalculator,
    ) {
    }

    /**
     * Returns null when no banner applies, so the template can skip it.
     *
     * @return array{joinedAt: \DateTimeImmutable, effectiveMonths: int, year: int}|null
     */
    public function for(mixed $employee, mixed $year, mixed $type): ?array
    {
        if (!$employee instanceof Employee || !\is_int($year) || LeaveEntitlementType::Regular !== $type) {
            return null;
        }

        $effectiveMonths = $this->proRataCalculator->effectiveMonthsForPeriod(
            $employee->getJoinedAt(),
            null,
            $year,
        );

        if ($effectiveMonths >= 12 || 0 === $effectiveMonths) {
            return null;
        }

        return [
            'joinedAt' => $employee->getJoinedAt(),
            'effectiveMonths' => $effectiveMonths,
            'year' => $year,
        ];
    }
}
