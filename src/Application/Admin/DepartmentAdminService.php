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

use App\Domain\Entity\Department;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes departments maintained under /admin/departments.
 *
 * The caller validates and mutates the entity through its domain methods;
 * this service owns the write: every method ends with its own flush, so a
 * database error (for example a unique-constraint violation) surfaces from
 * the call.
 */
final readonly class DepartmentAdminService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function create(Department $department): void
    {
        $this->entityManager->persist($department);
        $this->entityManager->flush();
    }

    /**
     * Flushes the unit of work after the caller changed the department through its
     * domain methods; anything else pending is written in the same flush.
     */
    public function save(Department $department): void
    {
        $this->entityManager->flush();
    }

    public function delete(Department $department): void
    {
        $this->entityManager->remove($department);
        $this->entityManager->flush();
    }
}
