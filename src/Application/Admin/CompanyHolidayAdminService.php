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

namespace App\Application\Admin;

use App\Domain\Entity\CompanyHoliday;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes company-specific holidays maintained under /admin/holidays/company.
 *
 * The caller validates and mutates the entity through its domain methods;
 * this service owns the write: every method ends with its own flush, so a
 * database error (for example a unique-constraint violation) surfaces from
 * the call.
 */
final readonly class CompanyHolidayAdminService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function create(CompanyHoliday $holiday): void
    {
        $this->entityManager->persist($holiday);
        $this->entityManager->flush();
    }

    /**
     * Flushes the unit of work after the caller changed the company holiday through its
     * domain methods; anything else pending is written in the same flush.
     */
    public function save(CompanyHoliday $holiday): void
    {
        $this->entityManager->flush();
    }

    public function delete(CompanyHoliday $holiday): void
    {
        $this->entityManager->remove($holiday);
        $this->entityManager->flush();
    }
}
